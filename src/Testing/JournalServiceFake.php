<?php

namespace ESolution\LaravelAccounting\Testing;

use ESolution\LaravelAccounting\Contracts\AccountRoleResolver;
use ESolution\LaravelAccounting\Support\Trans;
use ESolution\LaravelAccounting\Enums\AccountingServiceCode;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Enums\ReversalDate;
use ESolution\LaravelAccounting\Exceptions\IdempotencyKeyReusedException;
use ESolution\LaravelAccounting\Exceptions\InvalidJournalLineException;
use ESolution\LaravelAccounting\Exceptions\JournalAlreadyReversedException;
use ESolution\LaravelAccounting\Exceptions\JournalNotReversibleException;
use ESolution\LaravelAccounting\Exceptions\UnbalancedJournalException;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Services\JournalService;
use ESolution\LaravelAccounting\Support\Coa\CoaTemplate;
use ESolution\LaravelAccounting\Support\Money;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * In-memory JournalService for Accounting::fake(): no database. Keeps the posting rules of the real service:
 * known service and mapping keys, no reserved source_type, required keys present, amounts >= 0, every line's account role mapped in the
 * template, journal total > 0 and balanced, idempotency_key replays (a different payload under the same key is refused). Manual journals: >= 2 lines, D/K, amounts
 * > 0, template account codes must exist and be postable, balanced. Not covered (use LedgerFactory with a real
 * database): period locks, approval gates, tax line validation, account active/postable checks on account_id.
 * Contracts\JournalGuard is not consulted (no database, no transaction): test guards with the real JournalService.
 */
class JournalServiceFake extends JournalService
{
    /** @var array<string, RecordedJournal> */
    public array $recorded = [];

    /** @var array<string, string> idempotency key => journal id */
    protected array $keys = [];

    /** @var array<string, string> idempotency key => payload hash */
    protected array $hashes = [];

    /** @var array<string, array{lines: list<array>}> service code => definition */
    protected array $catalog = [];

    public function __construct(protected CoaTemplate $template, protected AccountRoleResolver $roles)
    {
        foreach ($template->services() as $code => $service) {
            $this->catalog[$code] = ['lines' => $service['lines']];
        }
    }

    /**
     * Register an app service: lines of [mapping_key, position D|K, role, is_dynamic, is_required] like
     * database/seeders/data/coa/services.php.
     */
    public function withService(string $code, array $lines): void
    {
        $this->catalog[$code] = ['lines' => array_map(fn ($l) => ['mapping_key' => $l[0], 'position' => $l[1], 'role' => $l[2], 'is_dynamic' => (bool) ($l[3] ?? false), 'is_required' => (bool) ($l[4] ?? true)], $lines)];
    }

    public function journalByMapping(array $data)
    {
        $this->assertCallerSourceType($data['source_type'] ?? null);
        if ($lengthErrors = self::headerLengthErrors($data)) {
            throw new InvalidJournalLineException(reset($lengthErrors)[0]);
        }
        if ($replay = $this->recordedReplay($data)) {
            return $replay;
        }

        $serviceCode = $data['service_code'] ?? null;
        if (! $serviceCode) {
            throw new InvalidJournalLineException(Trans::get('messages.journal.service_code_required'));
        }
        $serviceCode = $serviceCode instanceof AccountingServiceCode ? $serviceCode->value : (string) $serviceCode;
        if (! isset($this->catalog[$serviceCode])) {
            throw new InvalidJournalLineException(Trans::get('messages.journal.service_not_found', ['code' => $serviceCode]));
        }
        $mappings = collect($this->catalog[$serviceCode]['lines'])->keyBy('mapping_key');
        $items = collect($data['items'] ?? []);
        if ($items->isEmpty()) {
            throw new InvalidJournalLineException(Trans::get('messages.journal.items_empty'));
        }

        $lines = [];
        foreach ($items as $item) {
            $key = $item['mapping_key'] ?? null;
            if (! $key) {
                throw new InvalidJournalLineException(Trans::get('messages.journal.mapping_key_required'));
            }
            if (! $mappings->has($key)) {
                throw new InvalidJournalLineException(Trans::get('messages.journal.mapping_key_unknown', ['key' => $key, 'service' => $serviceCode]));
            }
            $mapping = $mappings->get($key);
            try {
                $amount = Money::of($item['amount'] ?? null);
            } catch (InvalidArgumentException) {
                throw new InvalidJournalLineException(Trans::get('messages.journal.mapping_amount_numeric', ['key' => $key]));
            }
            if (Money::cmp($amount, '0') < 0) {
                throw new InvalidJournalLineException(Trans::get('messages.journal.mapping_amount_negative', ['key' => $key]));
            }
            if (Money::isZero($amount)) {
                if (! empty($item['tax_lines'])) {
                    throw new InvalidJournalLineException(Trans::get('messages.journal.mapping_tax_zero', ['key' => $key]));
                }

                continue;
            }

            $account = ($mapping['is_dynamic'] && isset($item['account_id'])) ? (string) $item['account_id'] : $this->roles->resolve($mapping['role']);
            if ($account === null) {
                throw new InvalidJournalLineException(Trans::get('messages.journal.mapping_role_unmapped', ['role' => $mapping['role'], 'key' => $key]));
            }

            $isDebit = $mapping['position'] === 'D';
            $lines[] = [
                'mapping_key' => $key,
                'role' => $mapping['role'],
                'account' => $account,
                'debit' => $isDebit ? $amount : Money::of(0),
                'credit' => $isDebit ? Money::of(0) : $amount,
                'description' => $item['description'] ?? null,
                'tax_lines' => $item['tax_lines'] ?? [],
            ] + array_intersect_key($item, array_flip(['project_id', 'cost_center_id', 'counterparty_type', 'counterparty_id']));
        }

        if ($lines === [] || Money::isZero(Money::sum(array_column($lines, 'debit')))) {
            throw new InvalidJournalLineException(Trans::get('messages.journal.total_zero'));
        }
        foreach ($mappings as $key => $mapping) {
            if ($mapping['is_required'] && ! $items->firstWhere('mapping_key', $key)) {
                throw new InvalidJournalLineException(Trans::get('messages.journal.mapping_key_missing', ['key' => $key, 'service' => $serviceCode]));
            }
        }
        $this->assertBalanced($lines, false);

        return $this->record($serviceCode, $lines, $data, (bool) ($data['post'] ?? config('accounting.journal.auto_post', true)));
    }

    public function journalManual(array $data)
    {
        self::assertManualSourceType($data['source_type'] ?? null);
        if ($lengthErrors = self::headerLengthErrors($data)) {
            throw ValidationException::withMessages($lengthErrors);
        }

        return $this->recordManual($data);
    }

    public function journalManualForPackage(string $sourceType, array $data)
    {
        if (! in_array($sourceType, self::PACKAGE_MANUAL_SOURCE_TYPES, true)) {
            throw new InvalidArgumentException("{$sourceType} is not a package manual source type.");
        }

        return $this->recordManual(['source_type' => $sourceType] + $data);
    }

    protected function recordManual(array $data)
    {
        if ($replay = $this->recordedReplay(self::withoutManualDefaults($data))) {
            return $replay;
        }

        $items = array_values($data['details'] ?? $data['items'] ?? []);
        if (count($items) < 2) {
            throw ValidationException::withMessages(['details' => [Trans::get('messages.journal.min_lines')]]);
        }

        $errors = [];
        $lines = [];
        foreach ($items as $i => $item) {
            $account = $item['account_id'] ?? null;
            if ($account === null && isset($item['account_code'])) {
                $row = $this->template->account((string) $item['account_code']);
                $account = $row === null ? null : (string) $item['account_code'];
                if ($row === null) {
                    $errors["details.{$i}.account_id"][] = Trans::get('messages.journal.account_code_not_found', ['code' => $item['account_code']]);
                } elseif (! $row['is_postable']) {
                    $errors["details.{$i}.account_id"][] = Trans::get('messages.journal.account_not_postable', ['account' => $item['account_code']]);
                }
            } elseif ($account === null) {
                $errors["details.{$i}.account_id"][] = Trans::get('messages.journal.account_or_code_required');
            }
            if (! in_array($item['type'] ?? null, ['D', 'K'], true)) {
                $errors["details.{$i}.type"][] = Trans::get('messages.journal.type_invalid');
            }
            try {
                $amount = Money::of($item['amount'] ?? null);
            } catch (InvalidArgumentException) {
                $amount = '0';
            }
            if (Money::cmp($amount, '0') <= 0) {
                $errors["details.{$i}.amount"][] = Trans::get('messages.journal.amount_positive');
            }
            $isDebit = ($item['type'] ?? null) === 'D';
            $lines[] = [
                'mapping_key' => null,
                'role' => null,
                'account' => (string) $account,
                'debit' => $isDebit ? $amount : Money::of(0),
                'credit' => $isDebit ? Money::of(0) : $amount,
                'description' => $item['description'] ?? null,
                'tax_lines' => [],
            ] + array_intersect_key($item, array_flip(['project_id', 'cost_center_id', 'counterparty_type', 'counterparty_id']));
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $this->assertBalanced($lines, true);

        $journal = $this->record($data['source_type'] ?? 'MANUAL_JOURNAL', $lines, $data, (bool) ($data['post'] ?? true));
        if (isset($this->hashes[(string) ($data['idempotency_key'] ?? '')])) {
            $this->hashes[(string) $data['idempotency_key']] = self::payloadHash(self::withoutManualDefaults($data));
        }

        return $journal;
    }

    public function reverse($journalId, string $reason, ReversalDate|string|array|null $date = null, array $options = [])
    {
        $original = $this->recorded[(string) $journalId] ?? throw (new ModelNotFoundException)->setModel(JournalEntry::class, [$journalId]);
        if ($original->status === JournalStatus::REVERSED->value) {
            throw new JournalAlreadyReversedException;
        }
        if ($original->reversalOf !== null || $original->status !== JournalStatus::POSTED->value) {
            throw new JournalNotReversibleException(Trans::get('messages.journal.not_reversible'));
        }

        $lines = array_map(fn ($line) => ['debit' => $line['credit'], 'credit' => $line['debit'], 'tax_lines' => []] + $line, $original->lines);
        $original->status = JournalStatus::REVERSED->value;
        $reversalDate = match (true) {
            $date === ReversalDate::ORIGINAL || $date === 'original' => $original->date,
            is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 => $date,
            default => now()->toDateString(),
        };

        return $this->record($original->service, $lines, ['trx_date' => $reversalDate, 'reason' => $reason], true, $original->id);
    }

    public function post($id)
    {
        $journal = $this->recorded[(string) $id] ?? throw (new ModelNotFoundException)->setModel(JournalEntry::class, [$id]);
        if ($journal->status === JournalStatus::DRAFT->value) {
            $journal->status = JournalStatus::POSTED->value;
        }

        return $this->model($journal);
    }

    // ------------------------------------------------------------------ helpers

    protected function recordedReplay(array $data): ?JournalEntry
    {
        $key = $data['idempotency_key'] ?? null;

        if ($key === null || $key === '' || ! isset($this->keys[(string) $key])) {
            return null;
        }
        // Same key + different payload: refused like the real service.
        if ($this->hashes[(string) $key] !== self::payloadHash($data)) {
            throw new IdempotencyKeyReusedException(null, ['key' => (string) $key]);
        }

        return $this->model($this->recorded[$this->keys[(string) $key]]);
    }

    protected function assertBalanced(array $lines, bool $validation): void
    {
        $debit = Money::sum(array_column($lines, 'debit'));
        $credit = Money::sum(array_column($lines, 'credit'));
        if (Money::cmp($debit, $credit) === 0) {
            return;
        }

        throw $validation
            ? ValidationException::withMessages(['details' => [Trans::get('messages.journal.unbalanced_lines', ['debit' => $debit, 'credit' => $credit])]])
            : new UnbalancedJournalException("Journal is not balanced. Total debit: {$debit}, total credit: {$credit}.");
    }

    protected function record(string $service, array $lines, array $data, bool $post = true, ?string $reversalOf = null): JournalEntry
    {
        $id = (string) Str::uuid();
        $journal = new RecordedJournal(
            $id,
            sprintf('FAKE/%06d', count($this->recorded) + 1),
            $service,
            Carbon::parse($data['trx_date'] ?? now())->toDateString(),
            ($post ? JournalStatus::POSTED : JournalStatus::DRAFT)->value,
            $lines,
            $data,
            $reversalOf,
        );
        $this->recorded[$id] = $journal;
        if (($key = $data['idempotency_key'] ?? null) !== null && $key !== '') {
            $this->keys[(string) $key] = $id;
            $this->hashes[(string) $key] = self::payloadHash($data);
        }

        return $this->model($journal);
    }

    /** An unsaved JournalEntry with its lines (relation `details`) for callers that read the return value. */
    protected function model(RecordedJournal $journal): JournalEntry
    {
        $model = (new JournalEntry)->forceFill([
            'id' => $journal->id,
            'journal_no' => $journal->journalNo,
            'trx_date' => $journal->date,
            'source_type' => $journal->data['source_type'] ?? null,
            'source_id' => $journal->data['source_id'] ?? null,
            'reference_no' => $journal->data['reference_no'] ?? $journal->journalNo,
            'idempotency_key' => $journal->data['idempotency_key'] ?? null,
            'description' => $journal->data['description'] ?? null,
            'status' => $journal->status,
            'reversal_of_id' => $journal->reversalOf,
            'is_reversal' => $journal->reversalOf !== null,
            'entity_id' => $journal->data['entity_id'] ?? null,
            'branch_id' => $journal->data['branch_id'] ?? null,
        ]);

        return $model->setRelation('details', collect($journal->lines)->map(fn ($line) => (new JournalEntryDetail)->forceFill([
            'journal_entry_id' => $journal->id,
            'account_id' => $line['account'],
            'debit' => $line['debit'],
            'credit' => $line['credit'],
            'description' => $line['description'],
        ])));
    }
}
