<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Contracts\LegacyJournalSource;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Exceptions\AccountingException;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use ESolution\LaravelAccounting\Support\AccountingTableResolver;
use ESolution\LaravelAccounting\Support\AccountingTenancy;
use ESolution\LaravelAccounting\Support\Csv;
use ESolution\LaravelAccounting\Support\Legacy\LegacyJournal;
use ESolution\LaravelAccounting\Support\Money;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Adopts a legacy ledger (gap I2): posts each balanced legacy journal once as a LEGACY_IMPORT journal
 * (idempotency key legacy:<source>:<legacy id>, reference_no = legacy id), so a re-run skips what is already
 * imported (resumable). Unbalanced or unmapped legacy journals are reported, never fixed or posted. The report
 * ends with a per-period verification: legacy totals per mapped account vs what the package holds.
 */
class LegacyImportService
{
    public const SOURCE_TYPE = 'LEGACY_IMPORT';

    /**
     * Account map CSV (legacy_code, account_code) => [legacy code => ['id' => account id, 'code' => package code]].
     *
     * @throws ValidationException errors keyed map.<line>
     */
    public function loadMap(string $path): array
    {
        $rows = Csv::read($path, ['legacy_code', 'account_code']);
        $accounts = Account::query()->whereIn('code', array_values(array_unique(array_column($rows, 'account_code'))))->get()->keyBy('code');
        $map = [];
        $errors = [];

        foreach ($rows as $line => $row) {
            $account = $accounts->get($row['account_code']);
            $error = match (true) {
                $row['legacy_code'] === '' || $row['account_code'] === '' => Trans::get('integration.legacy.map_row_incomplete', ['line' => $line]),
                $account === null => Trans::get('integration.opening_balance.account_unknown', ['line' => $line, 'code' => $row['account_code']]),
                ! $account->status => Trans::get('integration.opening_balance.account_inactive', ['line' => $line, 'code' => $row['account_code']]),
                ! $account->is_postable => Trans::get('integration.opening_balance.account_not_postable', ['line' => $line, 'code' => $row['account_code']]),
                isset($map[$row['legacy_code']]) && $map[$row['legacy_code']]['code'] !== $row['account_code'] => Trans::get('integration.legacy.map_duplicate', ['line' => $line, 'code' => $row['legacy_code']]),
                default => null,
            };
            if ($error !== null) {
                $errors["map.{$line}"][] = $error;

                continue;
            }
            $map[$row['legacy_code']] = ['id' => (string) $account->id, 'code' => (string) $account->code];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $map;
    }

    /**
     * @param  array<string, array{id: string, code: string}>  $map  from loadMap()
     * @param  bool  $force  also post legacy ids already imported under another source name (reported as duplicates)
     * @return array{source: string, dry_run: bool, imported: int, existing: int, unbalanced: list<array>, unmapped: list<array>, failed: list<array>, duplicates: list<array>, last: ?array, verification: list<array>}
     */
    public function import(LegacyJournalSource $source, array $map, ?string $from = null, ?string $to = null, bool $dryRun = false, bool $force = false): array
    {
        $name = $source->name();
        $report = ['source' => $name, 'dry_run' => $dryRun, 'imported' => 0, 'existing' => 0, 'unbalanced' => [], 'unmapped' => [], 'failed' => [], 'duplicates' => [], 'last' => null, 'verification' => []];
        $legacyTotals = [];
        $expectedTotals = [];
        // Per period, journals the totals cannot show (invalid amounts, duplicates): the period fails verification.
        $problems = [];
        $journals = app(JournalService::class);

        foreach ($source->journals($from, $to) as $legacy) {
            [$details, $debit, $credit, $unmapped, $invalid] = $this->lines($legacy, $map);
            $this->accumulate($legacyTotals, $legacy->date, $details);

            if ($invalid !== null) {
                $report['failed'][] = ['legacy_id' => $legacy->id, 'date' => $legacy->date, 'message' => $invalid];
                $problems[substr($legacy->date, 0, 7)][] = ['legacy_id' => $legacy->id, 'problem' => $invalid];

                continue;
            }
            if ($unmapped !== []) {
                $report['unmapped'][] = ['legacy_id' => $legacy->id, 'date' => $legacy->date, 'codes' => $unmapped];

                continue;
            }
            if (Money::cmp($debit, $credit) !== 0 || Money::isZero($debit) || count($details) < 2) {
                $report['unbalanced'][] = ['legacy_id' => $legacy->id, 'date' => $legacy->date, 'debit' => $debit, 'credit' => $credit, 'difference' => Money::sub($debit, $credit)];

                continue;
            }

            $key = "legacy:{$name}:{$legacy->id}";
            if (JournalEntry::query()->where('idempotency_key', $key)->exists()) {
                $report['existing']++;
                $this->accumulate($expectedTotals, $legacy->date, $details);

                continue;
            }

            // The same legacy id under another source name (e.g. a renamed CSV export) would post it twice.
            $otherSource = JournalEntry::query()->where('source_type', self::SOURCE_TYPE)->where('source_id', '!=', $name)
                ->where('reference_no', substr($legacy->id, 0, 100))->value('source_id');
            if ($otherSource !== null) {
                $report['duplicates'][] = ['legacy_id' => $legacy->id, 'date' => $legacy->date, 'source' => $otherSource, 'posted' => $force && ! $dryRun];
                $problems[substr($legacy->date, 0, 7)][] = ['legacy_id' => $legacy->id, 'problem' => Trans::get('integration.legacy.duplicate', ['id' => $legacy->id, 'source' => $otherSource])];
                if (! $force) {
                    $this->accumulate($expectedTotals, $legacy->date, $details);

                    continue;
                }
            }

            if (! $dryRun) {
                try {
                    $journals->journalManualForPackage(self::SOURCE_TYPE, [
                        'trx_date' => $legacy->date,
                        'idempotency_key' => $key,
                        'source_id' => $name,
                        'reference_no' => substr($legacy->id, 0, 100),
                        'description' => $legacy->description ?? Trans::get('integration.legacy.description', ['id' => $legacy->id]),
                        'entity_id' => $legacy->entityId,
                        'branch_id' => $legacy->branchId,
                        'details' => array_map(fn ($line) => array_diff_key($line, ['account_code' => true]), $details),
                    ]);
                } catch (ValidationException $e) {
                    $report['failed'][] = ['legacy_id' => $legacy->id, 'date' => $legacy->date, 'message' => collect($e->errors())->flatten()->first()];

                    continue;
                } catch (AccountingException|InvalidArgumentException $e) {
                    $report['failed'][] = ['legacy_id' => $legacy->id, 'date' => $legacy->date, 'message' => $e->getMessage()];

                    continue;
                }
            }

            $report['imported']++;
            $report['last'] = ['legacy_id' => $legacy->id, 'date' => $legacy->date];
            $this->accumulate($expectedTotals, $legacy->date, $details);
        }

        $packageTotals = $dryRun ? $expectedTotals : $this->packageTotals($name, array_keys($legacyTotals), $from, $to);
        $report['verification'] = $this->verify($legacyTotals, $packageTotals, $map, $problems);

        return $report;
    }

    /**
     * Mapped journalManual details (account_id, account_code, type, amount, dimensions); a line carrying both
     * sides is netted.
     *
     * @return array{0: list<array>, 1: string, 2: string, 3: list<string>, 4: ?string} details, debit, credit, unmapped codes, invalid message
     */
    protected function lines(LegacyJournal $legacy, array $map): array
    {
        $details = [];
        $unmapped = [];
        $debit = Money::of(0);
        $credit = Money::of(0);

        foreach ($legacy->lines as $line) {
            $code = trim((string) ($line['account_code'] ?? ''));
            try {
                $net = Money::sub(Money::of(($line['debit'] ?? '') === '' ? 0 : $line['debit']), Money::of(($line['credit'] ?? '') === '' ? 0 : $line['credit']));
            } catch (InvalidArgumentException) {
                return [[], $debit, $credit, [], Trans::get('integration.legacy.amount_invalid', ['code' => $code])];
            }
            if (Money::isZero($net)) {
                continue;
            }
            if (! isset($map[$code])) {
                $unmapped[$code] = $code;

                continue;
            }

            $isDebit = Money::cmp($net, '0') > 0;
            $amount = $isDebit ? $net : Money::sub('0', $net);
            if ($isDebit) {
                $debit = Money::add($debit, $amount);
            } else {
                $credit = Money::add($credit, $amount);
            }
            $details[] = array_filter([
                'account_id' => $map[$code]['id'],
                'account_code' => $map[$code]['code'],
                'type' => $isDebit ? 'D' : 'K',
                'amount' => $amount,
                'description' => $line['description'] ?? null,
                'project_id' => $line['project_id'] ?? null,
                'cost_center_id' => $line['cost_center_id'] ?? null,
                'counterparty_type' => $line['counterparty_type'] ?? null,
                'counterparty_id' => $line['counterparty_id'] ?? null,
            ], fn ($v) => $v !== null && $v !== '');
        }

        return [$details, $debit, $credit, array_values($unmapped), null];
    }

    /** $totals[Y-m][account id] = [debit, credit] */
    protected function accumulate(array &$totals, string $date, array $details): void
    {
        $period = substr($date, 0, 7);
        foreach ($details as $line) {
            $current = $totals[$period][$line['account_id']] ?? ['0.00', '0.00'];
            $side = $line['type'] === 'D' ? 0 : 1;
            $current[$side] = Money::add($current[$side], $line['amount']);
            $totals[$period][$line['account_id']] = $current;
        }
    }

    /** Posted LEGACY_IMPORT totals of this source per period and account, for the given periods within from..to. */
    protected function packageTotals(string $source, array $periods, ?string $from = null, ?string $to = null): array
    {
        if ($periods === []) {
            return [];
        }
        sort($periods);
        $tables = app(AccountingTableResolver::class);
        [$headers, $lines] = [$tables->table('journal_entries'), $tables->table('journal_entry_details')];
        $db = DB::connection(app(AccountingConnectionResolver::class)->resolveTransactionDataConnection());
        $grammar = $db->getQueryGrammar();

        $query = $db->table($lines)->join($headers, $headers.'.id', '=', $lines.'.journal_entry_id')
            ->where($headers.'.source_type', self::SOURCE_TYPE)
            ->where($headers.'.source_id', $source)
            ->whereIn($headers.'.status', JournalStatus::ledgerValues())
            ->whereDate($headers.'.trx_date', '>=', max($periods[0].'-01', $from === null ? '' : Carbon::parse($from)->toDateString()))
            ->whereDate($headers.'.trx_date', '<=', min(Carbon::parse(end($periods).'-01')->endOfMonth()->toDateString(), $to === null ? '9999-12-31' : Carbon::parse($to)->toDateString()))
            ->groupBy($headers.'.trx_date', $lines.'.account_id')
            ->select($headers.'.trx_date', $lines.'.account_id')
            ->selectRaw('SUM('.$grammar->wrap($lines.'.debit').') as debit')
            ->selectRaw('SUM('.$grammar->wrap($lines.'.credit').') as credit');
        AccountingTenancy::scope($query, $headers);

        $totals = [];
        foreach ($query->get() as $row) {
            $period = Carbon::parse($row->trx_date)->format('Y-m');
            $current = $totals[$period][(string) $row->account_id] ?? ['0.00', '0.00'];
            $totals[$period][(string) $row->account_id] = [Money::add($current[0], Money::of($row->debit ?? 0)), Money::add($current[1], Money::of($row->credit ?? 0))];
        }

        return $totals;
    }

    /** @return list<array{period: string, ok: bool, legacy_debit: string, legacy_credit: string, package_debit: string, package_credit: string, differences: list<array>, problems: list<array>}> */
    protected function verify(array $legacy, array $package, array $map, array $problems = []): array
    {
        $codes = array_column($map, 'code', 'id');
        $periods = array_unique(array_merge(array_keys($legacy), array_keys($package), array_keys($problems)));
        sort($periods);
        $result = [];

        foreach ($periods as $period) {
            $row = ['period' => $period, 'ok' => ! isset($problems[$period]), 'legacy_debit' => '0.00', 'legacy_credit' => '0.00', 'package_debit' => '0.00', 'package_credit' => '0.00', 'differences' => [], 'problems' => $problems[$period] ?? []];
            $accounts = array_unique(array_merge(array_keys($legacy[$period] ?? []), array_keys($package[$period] ?? [])));
            sort($accounts);
            foreach ($accounts as $accountId) {
                [$ld, $lc] = $legacy[$period][$accountId] ?? ['0.00', '0.00'];
                [$pd, $pc] = $package[$period][$accountId] ?? ['0.00', '0.00'];
                $row['legacy_debit'] = Money::add($row['legacy_debit'], $ld);
                $row['legacy_credit'] = Money::add($row['legacy_credit'], $lc);
                $row['package_debit'] = Money::add($row['package_debit'], $pd);
                $row['package_credit'] = Money::add($row['package_credit'], $pc);
                $legacyNet = Money::sub($ld, $lc);
                $packageNet = Money::sub($pd, $pc);
                if (Money::cmp($legacyNet, $packageNet) !== 0) {
                    $row['ok'] = false;
                    $row['differences'][] = ['account_code' => $codes[$accountId] ?? (string) $accountId, 'legacy' => $legacyNet, 'package' => $packageNet, 'difference' => Money::sub($legacyNet, $packageNet)];
                }
            }
            $result[] = $row;
        }

        return $result;
    }
}
