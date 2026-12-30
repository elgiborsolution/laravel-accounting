<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Contracts\LegacyChartSource;
use ESolution\LaravelAccounting\Enums\AccountType;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Exceptions\StructureLockedException;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AccountCategory;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Support\Coa\AccountAttributes;
use ESolution\LaravelAccounting\Support\Coa\CoaTemplate;
use ESolution\LaravelAccounting\Support\Coa\LegacyTerms;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * Adopt an existing chart of accounts with its own codes (5.2, `accounting:coa:import`): every row is validated
 * first (fail closed, full report), then upserted by code in one transaction. Accounts that already have postings
 * never get a structural field changed (5.0 lock): the difference is reported and kept. Every write goes through
 * Eloquent, so it is validated by AccountAttributes and written to acc_audit_logs.
 *
 * Accounts without a parent or category_code go to the template's root category for their type
 * (1/11/12 aset, 2/21/22 liabilitas, 3 ekuitas, 4 pendapatan, 5 beban pokok, 6 beban usaha, 7/8 lain-lain,
 * 9 beban pajak), created on demand; no template account is added.
 */
class ChartImportService
{
    public const REQUIRED_COLUMNS = ['code', 'name', 'account_type'];

    /** Indonesian / element names accepted in account_type, besides the AccountType values. */
    public const TYPE_ALIASES = [
        'aset' => 'asset',
        'liabilitas' => 'liability',
        'ekuitas' => 'equity',
        'pendapatan' => 'revenue',
        'beban_pokok' => 'cost_of_revenue',
        'beban_pokok_pendapatan' => 'cost_of_revenue',
        'beban_pokok_penjualan' => 'cost_of_revenue',
        'beban' => 'operating_expense',
        'beban_usaha' => 'operating_expense',
        'expense' => 'operating_expense',
        'pendapatan_lain' => 'other_income',
        'pendapatan_lain_lain' => 'other_income',
        'beban_lain' => 'other_expense',
        'beban_lain_lain' => 'other_expense',
        'beban_pajak' => 'income_tax',
        'beban_pajak_penghasilan' => 'income_tax',
    ];

    /** Template root category per type (asset/liability split by current_class). */
    protected const ROOT_CATEGORIES = [
        'asset' => ['lancar' => '11', 'tidak_lancar' => '12', '' => '1'],
        'liability' => ['lancar' => '21', 'tidak_lancar' => '22', '' => '2'],
        'equity' => '3', 'revenue' => '4', 'cost_of_revenue' => '5', 'operating_expense' => '6',
        'other_income' => '7', 'other_expense' => '8', 'income_tax' => '9',
    ];

    /** Classification columns copied as given (account_type / normal_balance are handled separately). */
    protected const ATTRIBUTE_COLUMNS = ['is_contra', 'current_class', 'cash_flow_activity', 'cash_flow_tag', 'expense_function', 'expense_nature', 'oci_recycle', 'fiscal_treatment', 'fiscal_line', 'psak118_category'];

    protected const BOOLEAN_COLUMNS = ['is_contra', 'oci_recycle', 'is_monetary', 'active'];

    protected array $categoryIds = [];

    /** @return list<array<string, mixed>> rows of a CSV file (header row = column names), with their line numbers */
    public function readCsv(string $file): array
    {
        if (! is_file($file) || ($handle = fopen($file, 'r')) === false) {
            throw new InvalidArgumentException(Trans::get('adoption.import.file_missing', ['file' => $file]));
        }
        $delimiter = self::csvDelimiter($handle);
        $header = array_map(fn ($column) => strtolower(trim((string) $column, " \t\n\r\0\x0B\xEF\xBB\xBF")), (array) fgetcsv($handle, separator: $delimiter, escape: '\\'));
        $missing = array_diff(self::REQUIRED_COLUMNS, $header);
        if ($missing !== []) {
            fclose($handle);

            throw new InvalidArgumentException(Trans::get('adoption.import.header_invalid', ['columns' => implode(', ', $missing)]));
        }

        $rows = [];
        $line = 1;
        while (($values = fgetcsv($handle, separator: $delimiter, escape: '\\')) !== false) {
            $line++;
            if ($values === [null]) {
                continue;
            }
            $rows[] = ['_line' => $line] + array_combine($header, array_slice(array_pad($values, count($header), ''), 0, count($header)));
        }
        fclose($handle);

        return $rows;
    }

    /**
     * ';' or ',' from the header line (spreadsheets in an Indonesian locale save CSV with ';'); the handle is rewound.
     *
     * @param  resource  $handle
     */
    public static function csvDelimiter($handle): string
    {
        $first = (string) fgets($handle);
        rewind($handle);

        return substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
    }

    /** @return list<array<string, mixed>> */
    public function readSource(LegacyChartSource $source): array
    {
        $rows = [];
        $line = 0;
        foreach ($source->accounts() as $row) {
            $rows[] = ['_line' => ++$line] + (array) $row;
        }

        return $rows;
    }

    /**
     * @param  iterable<array<string, mixed>>  $rows
     * @param  array{update?: bool, dry_run?: bool, rename_legacy_terms?: bool}  $options
     * @return array{created: list<string>, updated: list<string>, unchanged: list<string>, locked: list<array{code: string, fields: list<string>}>, naming: list<array{code: string, name: string, suggestion: string}>, errors: list<string>, written: bool}
     */
    public function import(iterable $rows, array $options = []): array
    {
        $update = (bool) ($options['update'] ?? false);
        $report = ['created' => [], 'updated' => [], 'unchanged' => [], 'locked' => [], 'naming' => [], 'errors' => [], 'written' => false];

        $rows = $this->normalize($rows, $report['errors']);
        foreach ($rows as $code => $row) {
            if (($suggestion = LegacyTerms::suggest($row['name'])) !== null) {
                $report['naming'][] = ['code' => $row['code'], 'name' => $row['name'], 'suggestion' => $suggestion];
                if ($options['rename_legacy_terms'] ?? false) {
                    $rows[$code]['name'] = $suggestion;
                }
            }
        }

        $db = Account::query()->get()->keyBy(fn (Account $a) => (string) $a->code);
        $codeById = $db->mapWithKeys(fn (Account $a) => [(string) $a->id => (string) $a->code])->all();
        // The chart as it will be: a file row replaces its account unless it exists and --update is off.
        $replaces = fn (string $code) => isset($rows[$code]) && ($update || ! $db->has($code));
        $parentOf = [];
        $typeOf = [];
        foreach ($db as $account) {
            $code = (string) $account->code;
            $parentOf[$code] = $account->parent_id ? ($codeById[(string) $account->parent_id] ?? null) : null;
            $typeOf[$code] = AccountType::tryFrom((string) $account->account_type);
        }
        // Existing accounts with postings that the file would update: their parent and type stay (structure lock),
        // so the tree is validated and the header flags are computed as it will really be.
        $posted = $update ? $this->postedIds($db->filter(fn (Account $a, $code) => isset($rows[$code]))->map(fn (Account $a) => (string) $a->id)->values()->all()) : [];
        foreach ($rows as $row) {
            $code = $row['code'];
            if ($replaces($code) && ! ($db->has($code) && isset($posted[(string) $db->get($code)->id]))) {
                $parentOf[$code] = $row['parent_code'];
                $typeOf[$code] = $row['type'];
            }
        }

        $this->validateStructure($rows, $db, $parentOf, $typeOf, $report['errors']);
        if ($report['errors'] !== []) {
            return $report;
        }

        $headers = array_flip(array_filter($parentOf, fn ($p) => $p !== null));
        $connection = DB::connection((new Account)->getConnectionName());
        $connection->beginTransaction();
        try {
            $this->categoryIds = [];
            $ids = $db->map(fn (Account $a) => (string) $a->id)->all();
            // Insert-missing: an existing postable account (without postings, checked above) that gets sub-accounts
            // becomes a header; only is_postable changes (audited).
            foreach ($db as $code => $account) {
                if (isset($headers[$code]) && $account->is_postable && ! $replaces((string) $code)) {
                    $account->update(['is_postable' => false]);
                    $report['updated'][] = (string) $code;
                }
            }
            foreach ($this->depthOrder(array_keys($rows), $parentOf) as $code) {
                $this->upsert($rows[$code], $db->get($code), $replaces($code), isset($headers[$code]), $ids, $report, $posted);
            }

            if ($report['errors'] !== [] || ($options['dry_run'] ?? false)) {
                $connection->rollBack();
            } else {
                $connection->commit();
                $report['written'] = true;
            }
        } catch (Throwable $e) {
            $connection->rollBack();

            throw $e;
        }

        return $report;
    }

    /** @return array<string, array{line: int, code: string, name: string, type: AccountType, parent_code: ?string, category_code: ?string, attributes: array, status: ?bool, is_monetary: ?bool}> */
    protected function normalize(iterable $rows, array &$errors): array
    {
        $result = [];
        $lines = [];
        $attributeRules = array_intersect_key(AccountAttributes::rules(), array_flip(self::ATTRIBUTE_COLUMNS));

        foreach ($rows as $index => $raw) {
            $data = [];
            foreach ((array) $raw as $key => $value) {
                $data[strtolower(trim((string) $key))] = is_string($value) ? trim($value) : $value;
            }
            $line = (int) ($data['_line'] ?? $index + 1);
            $code = (string) ($data['code'] ?? '');
            $at = ['line' => $line, 'code' => $code];

            if ($code === '' || mb_strlen($code) > 30) {
                $errors[] = Trans::get('adoption.import.code_invalid', $at);

                continue;
            }
            if (isset($lines[$code])) {
                $errors[] = Trans::get('adoption.import.duplicate', $at + ['first' => $lines[$code]]);

                continue;
            }
            $lines[$code] = $line;

            $name = (string) ($data['name'] ?? '');
            $nameValid = $name !== '' && mb_strlen($name) <= 200;
            if (! $nameValid) {
                $errors[] = Trans::get('adoption.import.name_invalid', $at);
            }

            $value = strtolower(str_replace([' ', '-'], '_', (string) ($data['account_type'] ?? '')));
            $type = AccountType::tryFrom(self::TYPE_ALIASES[$value] ?? $value);
            if (! $type) {
                $errors[] = Trans::get('adoption.import.type_unknown', $at + ['value' => $data['account_type'] ?? '', 'allowed' => implode(', ', array_merge(array_column(AccountType::cases(), 'value'), array_keys(self::TYPE_ALIASES)))]);
            }

            $booleans = [];
            foreach (self::BOOLEAN_COLUMNS as $column) {
                $booleans[$column] = $this->boolean($data[$column] ?? null);
                if ($booleans[$column] === 'invalid') {
                    $booleans[$column] = null;
                    $errors[] = Trans::get('adoption.import.boolean_invalid', $at + ['column' => $column, 'value' => (string) $data[$column]]);
                }
            }

            $attributes = [];
            foreach (self::ATTRIBUTE_COLUMNS as $column) {
                if (in_array($column, self::BOOLEAN_COLUMNS, true)) {
                    if ($booleans[$column] !== null) {
                        $attributes[$column] = $booleans[$column];
                    }
                } elseif ((string) ($data[$column] ?? '') !== '') {
                    $attributes[$column] = (string) $data[$column];
                }
            }
            $validator = Validator::make($attributes, $attributeRules);
            if ($validator->fails()) {
                $errors[] = Trans::get('adoption.import.attribute_invalid', $at + ['messages' => implode(' ', $validator->errors()->all())]);
            }

            $normal = match (strtolower((string) ($data['normal_balance'] ?? ''))) {
                '' => null,
                'd', 'debit', 'debet' => 'debit',
                'k', 'c', 'credit', 'kredit' => 'credit',
                default => false,
            };
            if ($normal === false) {
                $errors[] = Trans::get('adoption.import.normal_balance_invalid', $at + ['value' => (string) $data['normal_balance']]);
            } elseif ($normal !== null && $type) {
                $attributes['normal_balance'] = $normal;
                // Opposite of the type's normal balance (e.g. Akumulasi Penyusutan): a contra account.
                $attributes['is_contra'] ??= $normal !== $type->normalBalance()->value;
            }

            if (! $type || ! $nameValid) {
                continue;
            }

            $result[$code] = [
                'line' => $line, 'code' => $code, 'name' => $name, 'type' => $type,
                'parent_code' => ($data['parent_code'] ?? '') === '' ? null : (string) $data['parent_code'],
                'category_code' => ($data['category_code'] ?? '') === '' ? null : (string) $data['category_code'],
                'attributes' => ['account_type' => $type->value] + $attributes,
                'status' => $booleans['active'],
                'is_monetary' => $booleans['is_monetary'],
            ];
        }

        return $result;
    }

    /** Missing / cyclic / type-inconsistent parents, unknown categories, posted accounts that would become headers. */
    protected function validateStructure(array $rows, $db, array $parentOf, array $typeOf, array &$errors): void
    {
        foreach ($rows as $row) {
            $code = $row['code']; // array keys turn numeric codes into ints
            $at = ['line' => $row['line'], 'code' => $code];
            $parent = $row['parent_code'];

            if ($parent !== null) {
                if ($parent === $code) {
                    $errors[] = Trans::get('adoption.import.cycle', $at + ['path' => $code.' → '.$code]);
                } elseif (! array_key_exists($parent, $typeOf)) {
                    $errors[] = Trans::get('adoption.import.parent_missing', $at + ['parent' => $parent]);
                } elseif ($typeOf[$parent] !== null && $typeOf[$parent]->element() !== $row['type']->element()) {
                    $errors[] = Trans::get('adoption.import.parent_type_mismatch', $at + ['type' => $row['type']->value, 'parent' => $parent, 'parent_type' => $typeOf[$parent]->value]);
                }
            }

            $path = [$code];
            for ($node = $parentOf[$code] ?? null; $node !== null && $node !== $code; $node = $parentOf[$node] ?? null) {
                if (in_array($node, $path, true)) {
                    break; // a cycle above this row, reported on its own rows
                }
                $path[] = $node;
            }
            if ($node === $code && $parent !== $code) {
                $errors[] = Trans::get('adoption.import.cycle', $at + ['path' => implode(' → ', array_merge($path, [$code]))]);
            }

            if ($row['category_code'] !== null) {
                $category = AccountCategory::query()->where('category_code', $row['category_code'])->first();
                if (! $category) {
                    $errors[] = Trans::get('adoption.import.category_missing', $at + ['category' => $row['category_code']]);
                } elseif (strtolower((string) $category->type) !== $row['type']->element()) {
                    $errors[] = Trans::get('adoption.import.category_type_mismatch', $at + ['category' => $row['category_code'], 'type' => strtolower((string) $category->type)]);
                }
            }
        }

        // An existing postable account with postings cannot become a header (its balance would hide in the tree).
        foreach (array_unique(array_filter($parentOf, fn ($p) => $p !== null)) as $header) {
            $account = $db->get($header);
            if ($account && $account->is_postable && Account::anyHasLedgerLines([(string) $account->id])) {
                $errors[] = Trans::get('adoption.import.parent_has_postings', ['code' => $header]);
            }
        }
    }

    /** File codes, parents before children (cycles were rejected). */
    protected function depthOrder(array $codes, array $parentOf): array
    {
        $depth = [];
        foreach ($codes as $code) {
            $d = 0;
            for ($node = $parentOf[$code] ?? null; $node !== null && $d < 1000; $node = $parentOf[$node] ?? null) {
                $d++;
            }
            $depth[$code] = $d;
        }
        uksort($depth, fn ($a, $b) => [$depth[$a], (string) $a] <=> [$depth[$b], (string) $b]);

        return array_map('strval', array_keys($depth));
    }

    /** @return array<string, true> ids of these accounts that have posted (or reversed) journal lines */
    protected function postedIds(array $accountIds): array
    {
        $lines = (new JournalEntryDetail)->getTable();
        $headers = (new JournalEntry)->getTable();
        $posted = [];
        foreach (array_chunk($accountIds, 500) as $chunk) {
            JournalEntryDetail::query()->join($headers, $headers.'.id', '=', $lines.'.journal_entry_id')
                ->whereIn($lines.'.account_id', $chunk)->whereIn($headers.'.status', JournalStatus::ledgerValues())
                ->distinct()->pluck($lines.'.account_id')->each(function ($id) use (&$posted) {
                    $posted[(string) $id] = true;
                });
        }

        return $posted;
    }

    protected function upsert(array $row, ?Account $account, bool $write, bool $isHeader, array &$ids, array &$report, array $posted = []): void
    {
        $code = $row['code'];
        $at = ['line' => $row['line'], 'code' => $code];
        if (! $write) {
            $report['unchanged'][] = $code;

            return;
        }

        $parentId = null;
        $parentLocked = false;
        if ($account && isset($posted[(string) $account->id])) {
            // Structure lock: a posted account keeps its parent (the new parent may not even be created yet).
            $parentId = $account->parent_id === null ? null : (string) $account->parent_id;
            $wanted = $row['parent_code'] === null ? null : ($ids[$row['parent_code']] ?? '?');
            $parentLocked = $wanted !== $parentId;
        } elseif ($row['parent_code'] !== null) {
            $parentId = $ids[$row['parent_code']] ?? null;
            if ($parentId === null) {
                $report['errors'][] = Trans::get('adoption.import.parent_failed', $at + ['parent' => $row['parent_code']]);

                return;
            }
        }

        $values = ['name' => $row['name'], 'parent_id' => $parentId, 'is_postable' => ! $isHeader] + $row['attributes']
            + array_filter(['status' => $row['status'], 'is_monetary' => $row['is_monetary']], fn ($v) => $v !== null);

        try {
            if ($row['category_code'] !== null) {
                $values['category_id'] = (string) AccountCategory::query()->where('category_code', $row['category_code'])->value('id');
            } elseif (! $account) {
                $values['category_id'] = $parentId !== null
                    ? (string) Account::query()->whereKey($parentId)->value('category_id')
                    : $this->rootCategory($row['type'], $row['attributes']['current_class'] ?? null);
            }

            if ($account && ! isset($row['attributes']['normal_balance']) && $account->account_type !== $row['type']->value) {
                // A new type without an explicit normal balance: let AccountAttributes derive it again.
                $values['normal_balance'] = null;
            }

            if (! $account) {
                $created = Account::create($values + ['code' => $code, 'status' => true]);
                $ids[$code] = (string) $created->id;
                $report['created'][] = $code;

                return;
            }

            $account->fill($values);
            $locked = [];
            if (isset($posted[(string) $account->id]) && $account->isDirty(Account::STRUCTURAL_FIELDS)) {
                // Same rule as the model's structure lock: a set value never changes; an empty (4.x) one may only
                // receive its category default.
                $category = $account->getOriginal('category_id') ? AccountCategory::query()->find($account->getOriginal('category_id')) : null;
                $defaults = $category ? AccountAttributes::categoryDefaults($category) : [];
                foreach (Account::STRUCTURAL_FIELDS as $field) {
                    $value = $account->getAttribute($field);
                    if ($account->isDirty($field) && ($account->getRawOriginal($field) !== null
                        || ($value !== null && (string) $value !== (string) ($defaults[$field] ?? '')))) {
                        $account->setAttribute($field, $account->getOriginal($field));
                        $locked[] = $field;
                    }
                }
            }
            if ($parentLocked) {
                $locked[] = 'parent_id';
            }
            if ($locked !== []) {
                $report['locked'][] = ['code' => $code, 'fields' => $locked];
            }

            if ($account->isDirty()) {
                $account->save();
                $report['updated'][] = $code;
            } else {
                $report['unchanged'][] = $code;
            }
            $ids[$code] = (string) $account->id;
        } catch (ValidationException $e) {
            $report['errors'][] = Trans::get('adoption.import.save_failed', $at + ['messages' => implode(' ', $e->validator->errors()->all())]);
        } catch (StructureLockedException $e) {
            $report['errors'][] = Trans::get('adoption.import.save_failed', $at + ['messages' => $e->getMessage()]);
        }
    }

    /** Template root category for the type (created with its parent on first use); throws on a code clash. */
    protected function rootCategory(AccountType $type, ?string $currentClass): string
    {
        $code = self::ROOT_CATEGORIES[$type->value];
        if (is_array($code)) {
            $code = $code[(string) $currentClass] ?? $code[''];
        }

        return $this->category($code);
    }

    protected function category(string $code): string
    {
        if (isset($this->categoryIds[$code])) {
            return $this->categoryIds[$code];
        }
        $definitions = collect(CoaTemplate::make()->categories())->keyBy('code');
        $definition = $definitions->get($code);
        $category = AccountCategory::query()->where('category_code', $code)->first();

        if ($category && strtolower((string) $category->type) !== $definition['type']) {
            throw ValidationException::withMessages(['category_id' => [Trans::get('adoption.import.category_clash', ['category' => $code, 'type' => strtolower((string) $category->type), 'expected' => $definition['type']])]]);
        }
        if (! $category) {
            $index = (int) $definitions->keys()->search($code);
            $category = AccountCategory::create([
                'parent_id' => $definition['parent'] === null ? null : $this->category($definition['parent']),
                'category_code' => $code,
                'type' => $definition['type'],
                'category_name' => $definition['name'],
                'report_type' => in_array($definition['type'], ['asset', 'liability', 'equity'], true) ? 'BS' : 'PL',
                'sequence_no' => ($index + 1) * 10,
                'status' => true,
                'account_defaults' => $definition['defaults'],
            ]);
        }

        return $this->categoryIds[$code] = (string) $category->id;
    }

    /** true / false / null (empty), or 'invalid'. */
    protected function boolean(mixed $value): bool|string|null
    {
        if ($value === null || $value === '' || is_bool($value)) {
            return $value === '' ? null : $value;
        }

        return match (strtolower(trim((string) $value))) {
            '1', 'true', 'yes', 'ya', 'y' => true,
            '0', 'false', 'no', 'tidak', 'n' => false,
            default => 'invalid',
        };
    }
}
