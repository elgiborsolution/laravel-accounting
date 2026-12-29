<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Enums\AccountingServiceCode;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Exceptions\PeriodLockedException;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\FiscalPeriod;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Models\JournalTaxLine;
use ESolution\LaravelAccounting\Support\Tax\TaxIdentity;
use ESolution\LaravelAccounting\Support\Tax\TaxLineData;
use Illuminate\Support\Arr;
use ESolution\LaravelAccounting\Repositories\AccountRepository;
use ESolution\LaravelAccounting\Repositories\FiscalPeriodRepository;
use ESolution\LaravelAccounting\Repositories\JournalRepository;
use ESolution\LaravelAccounting\Repositories\ServiceAccountRepository;
use ESolution\LaravelAccounting\Repositories\ServiceRepository;
use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use ESolution\LaravelAccounting\Support\ServiceCatalog;
use ESolution\LaravelAccounting\Support\AccountingTableResolver;
use ESolution\LaravelAccounting\Support\Money;
use Exception;
use ESolution\LaravelAccounting\Exceptions\DuplicateJournalException;
use ESolution\LaravelAccounting\Exceptions\InvalidJournalLineException;
use ESolution\LaravelAccounting\Exceptions\JournalAlreadyReversedException;
use ESolution\LaravelAccounting\Exceptions\JournalNotReversibleException;
use ESolution\LaravelAccounting\Exceptions\UnbalancedJournalException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;
use Illuminate\Support\Carbon;
use ESolution\LaravelAccounting\Support\AccountingCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class JournalService
{
    public function __construct(
        protected ServiceCatalog $serviceCatalog,
        protected ServiceRepository $services,
        protected ServiceAccountRepository $mappings,
        protected AccountRepository $accounts,
        protected JournalRepository $journals,
        protected FiscalPeriodRepository $periods
    ) {}

    /**
     * Create a journal entry using account mapping.
     *
     * Optional $data['idempotency_key'] (string|int, max 191): a repeated call with the same key returns the
     * journal created by the first call (even if it was reversed since) and writes nothing. Concurrent calls
     * resolve to the winner when not inside a caller's transaction; inside one, the loser may get
     * DuplicateJournalException and should retry after its transaction ends.
     */
    public function journalByMapping(array $data)
    {
        $this->logConnectionSnapshot('journalByMapping:start');

        $idempotencyKey = $data['idempotency_key'] ?? null;

        if ($idempotencyKey !== null && (! (is_string($idempotencyKey) || is_int($idempotencyKey)) || strlen((string) $idempotencyKey) > 191)) {
            throw new InvalidJournalLineException('idempotency_key must be a string or integer of at most 191 characters');
        }

        $idempotencyKey = $idempotencyKey === null || $idempotencyKey === '' ? null : (string) $idempotencyKey;

        // Before validation: a retry must succeed even if the period closed or mappings changed since.
        if ($idempotencyKey !== null && $existing = $this->findByIdempotencyKey($idempotencyKey)) {
            return $existing;
        }

        try {
            return $this->createJournalByMapping($data, $idempotencyKey);
        } catch (UniqueConstraintViolationException $e) {
            // A concurrent call with the same key committed first; our transaction (or savepoint) rolled back.
            // Driver message only (the SQL text lists every column): MySQL/PG name the index, SQLite the column.
            if ($idempotencyKey === null || ! str_contains((string) ($e->errorInfo[2] ?? ''), 'idempotency_key')) {
                throw $e;
            }

            // Invisible winner: the caller's outer transaction snapshot predates it.
            return $this->findByIdempotencyKey($idempotencyKey) ?? throw new DuplicateJournalException($idempotencyKey, $e);
        }
    }

    protected function findByIdempotencyKey(string $idempotencyKey): ?JournalEntry
    {
        return JournalEntry::query()->where('idempotency_key', $idempotencyKey)->first();
    }

    protected function createJournalByMapping(array $data, ?string $idempotencyKey)
    {
        return DB::connection($this->transactionConnection())->transaction(function () use ($data, $idempotencyKey) {
            // 1. Validate service_code exists
            $serviceCode = $data['service_code'] ?? null;
            if (! $serviceCode) {
                throw new InvalidJournalLineException('service_code is required for journal mapping');
            }

            $serviceCode = $this->normalizeServiceCode($serviceCode);

            $service = $this->services->findByCode($serviceCode);

            if (! $service || ! $service->is_active) {
                throw new InvalidJournalLineException("Service code not found or inactive: {$serviceCode}");
            }

            // 2. Load active mappings for this service
            $serviceMappings = $this->mappings->forServiceId($service->id)->keyBy('mapping_key');

            $totalDebit = Money::of(0);
            $totalCredit = Money::of(0);
            $details = [];

            // 3. Validate items provided in data against service mappings
            $providedItems = collect($data['items'] ?? []);

            if ($providedItems->isEmpty()) {
                throw new InvalidJournalLineException('Journal items cannot be empty');
            }

            foreach ($providedItems as $itemIndex => $item) {
                $mappingKey = $item['mapping_key'] ?? null;
                if (! $mappingKey) {
                    throw new InvalidJournalLineException('mapping_key is required for each item');
                }

                if (! $serviceMappings->has($mappingKey)) {
                    throw new InvalidJournalLineException("Mapping key '{$mappingKey}' is not associated with service '{$serviceCode}'");
                }

                $mapping = $serviceMappings->get($mappingKey);

                $isDebit = $mapping->position === 'D';
                $isCredit = $mapping->position === 'K';

                if (! $isDebit && ! $isCredit) {
                    throw new InvalidJournalLineException("Mapping key '{$mappingKey}' has an invalid position");
                }

                try {
                    $amount = Money::of($item['amount'] ?? null);
                } catch (InvalidArgumentException) {
                    throw new InvalidJournalLineException("Amount for mapping key '{$mappingKey}' must be numeric");
                }

                if (Money::cmp($amount, '0') < 0) {
                    throw new InvalidJournalLineException("Amount for mapping key '{$mappingKey}' cannot be negative");
                }

                // Zero lines carry no ledger effect; callers may send them for optional mappings.
                if (Money::isZero($amount)) {
                    if (! empty($item['tax_lines'])) {
                        throw new InvalidJournalLineException("Tax lines on mapping key '{$mappingKey}' need a non-zero amount; put them on a line with an amount");
                    }

                    continue;
                }

                // Dynamic lines take the caller's account; others resolve through account roles (scoped overrides first).
                $accountId = ($mapping->is_dynamic && isset($item['account_id']))
                    ? $item['account_id']
                    : app(AccountRoleService::class)->accountForMapping($mapping, $this->roleContext($data, $item));

                if (! $accountId) {
                    throw new InvalidJournalLineException("Account mapping required but account_id not provided for dynamic key: {$mappingKey}");
                }

                $this->assertPostableAccount((string) $accountId, $mappingKey);

                $debit = $isDebit ? $amount : Money::of(0);
                $credit = $isCredit ? $amount : Money::of(0);

                $totalDebit = Money::add($totalDebit, $debit);
                $totalCredit = Money::add($totalCredit, $credit);

                $details[] = [
                    'account_id' => $accountId,
                    'debit' => $debit,
                    'credit' => $credit,
                    'description' => $item['description'] ?? $mapping->mapping_name,
                    'tax_lines' => $item['tax_lines'] ?? [],
                    'item_index' => $itemIndex,
                ];
            }

            if ($details === [] || Money::isZero($totalDebit)) {
                throw new InvalidJournalLineException('Journal total must be greater than zero');
            }

            // 4. Validate all required mappings for the service are provided
            foreach ($serviceMappings as $key => $mapping) {
                if ($mapping->is_required) {
                    $provided = $providedItems->firstWhere('mapping_key', $key);
                    if (! $provided) {
                        throw new InvalidJournalLineException("Required mapping key '{$key}' is missing for service '{$serviceCode}'");
                    }
                }
            }

            $trxDate = isset($data['trx_date']) ? Carbon::parse($data['trx_date']) : now();

            $this->checkPeriodLocked($trxDate);

            if (Money::cmp($totalDebit, $totalCredit) !== 0) {
                throw new UnbalancedJournalException("Journal is not balanced. Total debit: {$totalDebit}, total credit: {$totalCredit}.");
            }

            // Key column only when used: keyless calls keep working before the migration ran (e.g. tenant DBs).
            $journal = JournalEntry::create(($idempotencyKey === null ? [] : ['idempotency_key' => $idempotencyKey]) + [
                'journal_no' => $this->generateJournalNo($trxDate),
                'trx_date' => $trxDate,
                'service_id' => $service->id,
                'source_type' => $data['source_type'] ?? null,
                'source_id' => $data['source_id'] ?? null,
                'reference_no' => $data['reference_no'] ?? null,
                'description' => $data['description'] ?? null,
                'status' => JournalStatus::DRAFT,
            ]);

            foreach ($details as $detail) {
                $line = JournalEntryDetail::create(Arr::except($detail, ['tax_lines', 'item_index']) + ['journal_entry_id' => $journal->id]);
                $this->writeTaxLines($journal, $line, $detail['tax_lines'], $trxDate, "items.{$detail['item_index']}.tax_lines");
            }

            if (config('accounting.journal.auto_post', true)) {
                $journal = $this->post($journal->id);
            }

            $this->clearCache();

            return $journal;
        });
    }

    /**
     * Tax lines of one journal line (5.0 G3): validated + normalised by TaxLineData, written before posting so they
     * share the journal's transaction, idempotency and immutability.
     */
    protected function writeTaxLines(JournalEntry $journal, JournalEntryDetail $detail, mixed $taxLines, Carbon $trxDate, string $path): void
    {
        if (! is_array($taxLines)) {
            throw new InvalidJournalLineException('tax_lines must be a list');
        }

        foreach (array_values($taxLines) as $i => $taxLine) {
            if (! is_array($taxLine)) {
                throw new InvalidJournalLineException('Each tax line must be an object');
            }
            JournalTaxLine::create(TaxLineData::normalize($taxLine, $trxDate, "{$path}.{$i}") + [
                'journal_entry_id' => $journal->id,
                'journal_entry_detail_id' => $detail->id,
            ]);
        }
    }

    /** Validated reversal tax document: ['type' => 'pembatalan'|'nota_retur', 'number' => ?, 'date' => ?]. */
    protected function reversalTaxDocument(mixed $document): array
    {
        $document = is_array($document) ? $document : [];
        $type = $document['type'] ?? 'pembatalan';
        $number = isset($document['number']) ? trim((string) $document['number']) : null;
        $errors = [];
        if (! in_array($type, ['pembatalan', 'nota_retur'], true)) {
            $errors['tax_document.type'][] = __('validation.in', ['attribute' => 'tax_document.type']);
        } elseif ($type === 'nota_retur' && ($number === null || $number === '')) {
            $errors['tax_document.number'][] = __('accounting::tax.validation.reversal_document_required');
        } elseif ($number !== null && ($error = TaxIdentity::documentNumberError('nota_retur', $number))) {
            $errors['tax_document.number'][] = $error;
        }
        if (isset($document['date']) && strtotime((string) $document['date']) === false) {
            $errors['tax_document.date'][] = __('validation.date', ['attribute' => 'tax_document.date']);
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['type' => $type, 'number' => $number, 'date' => $document['date'] ?? null];
    }

    /**
     * Mirror the original's tax lines on the reversal, in the reversal masa (or the original's, if later). A same-masa
     * reversal nets to zero in the reports; a later one leaves the filed masa untouched and corrects the current one.
     *
     * @param  array<string, string>  $detailMap  original detail id => reversal detail id
     */
    protected function reverseTaxLines(JournalEntry $journal, JournalEntry $reversal, Carbon $trxDate, array $detailMap, array $document): void
    {
        $masa = $trxDate->format('Y-m');
        foreach (JournalTaxLine::query()->where('journal_entry_id', $journal->id)->get() as $line) {
            $copy = Arr::except($line->getAttributes(), ['id', 'created_at', 'updated_at', 'journal_entry_id', 'journal_entry_detail_id']);
            $copy['journal_entry_id'] = $reversal->id;
            $copy['journal_entry_detail_id'] = $detailMap[$line->journal_entry_detail_id] ?? null;
            $copy['masa'] = max($masa, $line->masa);
            $copy['credit_masa'] = $line->credit_masa === null ? null : max($masa, $line->credit_masa);
            $copy['reference_document_number'] = $line->document_number ?? $line->reference_document_number;
            $copy['cancels_tax_line_id'] = $line->id;

            if ($document['type'] === 'nota_retur' && in_array($line->tax_type, ['ppn', 'ppnbm'], true) && $line->document_type === 'faktur') {
                // Retur sections hold positive amounts and are subtracted; a nota retur is never credited.
                $copy = array_merge($copy, ['document_type' => 'nota_retur', 'document_number' => $document['number'], 'credit_masa' => null,
                    'document_date' => ($document['date'] === null ? $trxDate : Carbon::parse($document['date']))->toDateString(), 'cancels_tax_line_id' => null]);
            } else {
                foreach (['dpp', 'dpp_nilai_lain', 'amount'] as $field) {
                    $copy[$field] = $line->{$field} === null ? null : Money::sub('0', (string) $line->{$field});
                }
                $copy['document_number'] = null;
                $copy['document_date'] = null;
            }
            JournalTaxLine::create($copy);
        }
    }

    /**
     * Create a manual journal entry.
     */
    public function journalManual(array $data)
    {
        return DB::connection($this->transactionConnection())->transaction(function () use ($data) {
            $detailItems = collect($data['details'] ?? $data['items'] ?? [])->values();

            if ($detailItems->count() < 2) {
                throw ValidationException::withMessages([
                    'details' => ['At least 2 journal detail lines are required.'],
                ]);
            }

            $totalDebit = Money::of(0);
            $totalCredit = Money::of(0);
            $journalDetails = [];
            $errors = [];
            $trxDate = isset($data['trx_date']) ? Carbon::parse($data['trx_date']) : now();

            try {
                $this->checkPeriodLocked($trxDate);
            } catch (PeriodLockedException $e) {
                throw ValidationException::withMessages([
                    'trx_date' => [$e->getMessage()],
                ]);
            }

            foreach ($detailItems as $index => $item) {
                // 1. Resolve Account ID
                $accountId = $item['account_id'] ?? null;
                $accountCode = $item['account_code'] ?? null;

                if (! $accountId && ! $accountCode) {
                    $errors["details.{$index}.account_id"][] = 'Either account_id or account_code is required.';
                    continue;
                }

                if (! $accountId) {
                    $account = $this->accounts->findByCode($accountCode);
                    if (! $account) {
                        $errors["details.{$index}.account_id"][] = "Account code not found: {$accountCode}";
                        continue;
                    }
                    $accountId = $account->id;
                } else {
                    $account = $this->accounts->findById($accountId);

                    if (! $account) {
                        $errors["details.{$index}.account_id"][] = "Account ID not found: {$accountId}";
                        continue;
                    }
                }

                if (! $account->status) {
                    $errors["details.{$index}.account_id"][] = "Account is inactive: {$accountId}";
                    continue;
                }

                if (! $account->is_postable) {
                    $errors["details.{$index}.account_id"][] = "Account is not postable: {$accountId}";
                    continue;
                }

                // 2. Calculate Debit/Credit
                $type = strtolower($item['type'] ?? '');
                $amount = $item['amount'] ?? 0;

                $isDebit = in_array($type, ['d', 'debit']);
                $isCredit = in_array($type, ['k', 'credit']);

                if (! $isDebit && ! $isCredit) {
                    $errors["details.{$index}.type"][] = 'The type must be D or K.';
                    continue;
                }

                try {
                    $amount = Money::of($amount);
                } catch (InvalidArgumentException) {
                    $amount = '0';
                }

                if (Money::cmp($amount, '0') <= 0) {
                    $errors["details.{$index}.amount"][] = 'The amount must be greater than 0.';
                    continue;
                }

                $debit = $isDebit ? $amount : Money::of(0);
                $credit = $isCredit ? $amount : Money::of(0);

                $totalDebit = Money::add($totalDebit, $debit);
                $totalCredit = Money::add($totalCredit, $credit);

                $journalDetails[] = [
                    'account_id' => $accountId,
                    'debit' => $debit,
                    'credit' => $credit,
                    'description' => $item['description'] ?? null,
                ];
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            if (Money::cmp($totalDebit, $totalCredit) !== 0) {
                throw ValidationException::withMessages([
                    'details' => ["Journal is not balanced. Total Debit: $totalDebit, Total Credit: $totalCredit"],
                ]);
            }

            $journalNo = $this->generateJournalNo($trxDate);
            $referenceNo = trim((string) ($data['reference_no'] ?? ''));

            $journal = JournalEntry::create([
                'journal_no' => $journalNo,
                'trx_date' => $trxDate,
                'service_id' => null,
                'source_type' => 'MANUAL_JOURNAL',
                'source_id' => null,
                'reference_no' => $referenceNo !== '' ? $referenceNo : $journalNo,
                'description' => $data['description'] ?? null,
                'status' => JournalStatus::DRAFT,
            ]);

            // Lines first, then post: lines cannot be added to a posted journal.
            foreach ($journalDetails as $detail) {
                JournalEntryDetail::create($detail + ['journal_entry_id' => $journal->id]);
            }

            $journal->update([
                'status' => JournalStatus::POSTED,
                'posted_at' => now(),
                'posted_by' => $this->currentUserKey(),
            ]);

            $this->clearCache();

            return $journal;
        });
    }

    /**
     * Reverse a posted journal entry by creating a new reversing journal. Its tax lines are mirrored in the reversal's
     * masa (an earlier, filed masa is never restated): by default a negated copy marking the cancellation
     * (pembatalan, cancels_tax_line_id); with $options['tax_document'] = ['type' => 'nota_retur', 'number', 'date']
     * the PPN/PPnBM faktur lines become a nota retur instead.
     */
    public function reverse($journalId, string $reason, array $options = [])
    {
        $taxDocument = $this->reversalTaxDocument($options['tax_document'] ?? null);

        return DB::connection($this->transactionConnection())->transaction(function () use ($journalId, $reason, $taxDocument) {
            $journal = $this->journals->findWithDetails($journalId);

            if (! $journal) {
                throw (new ModelNotFoundException)->setModel(JournalEntry::class, [$journalId]);
            }

            // Serialize concurrent reversals of the same journal.
            JournalEntry::query()->whereKey($journal->id)->lockForUpdate()->first();

            $trxDate = now();

            $this->validateReversal($journal);

            // The reversal is posted today, so today's period must be open (the original's may be closed).
            $this->checkPeriodLocked($trxDate);

            $reversal = JournalEntry::create([
                'journal_no' => $this->generateJournalNo($trxDate),
                'trx_date' => $trxDate,
                'service_id' => $journal->service_id,
                'source_type' => $journal->source_type,
                'source_id' => $journal->source_id,
                'reference_no' => $journal->reference_no,
                'description' => $this->buildReversalDescription($journal, $reason),
                'status' => JournalStatus::DRAFT,
                'reversal_of_id' => $journal->id,
                'reversal_reason' => $reason,
                'reversed_at' => $trxDate,
                'is_reversal' => true,
            ]);

            $detailMap = [];
            foreach ($journal->getRelation('details') as $detail) {
                $detailMap[$detail->id] = JournalEntryDetail::create([
                    'journal_entry_id' => $reversal->id,
                    'account_id' => $detail->account_id,
                    'debit' => $detail->credit,
                    'credit' => $detail->debit,
                    'description' => $detail->description,
                ])->id;
            }
            $this->reverseTaxLines($journal, $reversal, $trxDate, $detailMap, $taxDocument);

            $reversal->update([
                'status' => JournalStatus::POSTED,
                'posted_at' => $trxDate,
                'posted_by' => $this->currentUserKey(),
            ]);

            $this->clearCache();

            return $this->journals->attachViewRelations($reversal);
        });
    }

    /**
     * Post a journal entry.
     */
    public function post($id)
    {
        $journal = JournalEntry::query()->lockForUpdate()->findOrFail($id);

        $this->checkPeriodLocked($journal->trx_date);

        if ($journal->status === JournalStatus::POSTED) {
            $this->clearCache();

            return $journal;
        }

        $journal->update([
            'status' => JournalStatus::POSTED,
            'posted_at' => now(),
            'posted_by' => $this->currentUserKey(),
        ]);

        $this->clearCache();

        return $journal;
    }

    protected function getTenantId()
    {
        if (function_exists('tenancy') && tenancy()->initialized) {
            return tenancy()->tenant->id;
        }

        return null;
    }

    protected function clearCache()
    {
        $tenantId = $this->getTenantId();
        $tags = ['acc_journals'];

        if ($tenantId) {
            $tags[] = 'acc_journals_tenant_'.$tenantId;
        }

        AccountingCache::flush($tags);
    }

    protected function checkPeriodLocked($date)
    {
        $date = Carbon::parse($date);

        app(FiscalPeriodService::class)->ensureForJournalDate($date);

        // Row lock: a concurrent month close waits for this posting (and vice versa).
        $period = FiscalPeriod::where('year', $date->year)
            ->where('month', $date->month)
            ->lockForUpdate()
            ->first();

        if ($period && $period->is_closed) {
            throw new PeriodLockedException;
        }
    }

    protected function validateReversal(JournalEntry $journal): void
    {
        if ($journal->status !== JournalStatus::POSTED) {
            throw new JournalNotReversibleException('Only posted journals can be reversed.');
        }

        if ($journal->is_reversal) {
            throw new JournalNotReversibleException('A reversal journal cannot be reversed.');
        }

        if (JournalEntry::where('reversal_of_id', $journal->id)->lockForUpdate()->exists()) {
            throw new JournalAlreadyReversedException;
        }
    }

    protected function assertPostableAccount(string $accountId, string $mappingKey): void
    {
        $account = $this->accounts->findById($accountId);

        if (! $account) {
            throw new InvalidJournalLineException("Account not found for mapping key '{$mappingKey}': {$accountId}");
        }

        if (! $account->status) {
            throw new InvalidJournalLineException("Account is inactive for mapping key '{$mappingKey}': {$account->code}");
        }

        if (! $account->is_postable) {
            throw new InvalidJournalLineException("Account is not postable for mapping key '{$mappingKey}': {$account->code}");
        }
    }

    protected function currentUserKey(): ?string
    {
        $id = auth()->id();

        return $id === null ? null : (string) $id;
    }

    protected function buildReversalDescription(JournalEntry $journal, string $reason): string
    {
        $base = 'Reversal of '.$journal->journal_no;

        if ($reason !== '') {
            return $base.' - '.$reason;
        }

        return $base;
    }

    /**
     * Allocate the next journal number for a date. Call inside the posting transaction.
     */
    public function nextJournalNo($date): string
    {
        return $this->generateJournalNo($date);
    }

    /**
     * Next journal number from acc_journal_sequences, incremented under a row lock.
     * Must run inside the posting transaction so the number is released on rollback.
     */
    protected function generateJournalNo($date = null)
    {
        $format = config('accounting.journal.number_format', 'JV/{YEAR}/{MONTH}/{SEQ}');
        $date = $date ? Carbon::parse($date) : now();

        if (! str_contains($format, '{SEQ}')) {
            $format .= '{SEQ}';
        }

        $key = str_replace(['{YEAR}', '{MONTH}'], [$date->format('Y'), $date->format('m')], $format);
        $connection = DB::connection($this->transactionConnection());
        $table = app(AccountingTableResolver::class)->table('journal_sequences');

        if (! $connection->table($table)->where('key', $key)->exists()) {
            // insertOrIgnore: a concurrent first insert must not abort the transaction (Postgres).
            $connection->table($table)->insertOrIgnore([
                'key' => $key,
                'last_value' => $this->highestExistingSequence($key),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $current = (int) $connection->table($table)->where('key', $key)->lockForUpdate()->value('last_value');
        $next = $current + 1;

        $connection->table($table)->where('key', $key)->update(['last_value' => $next, 'updated_at' => now()]);

        // Minimum 4 digits; grows past 9999 instead of wrapping.
        return str_replace('{SEQ}', str_pad((string) $next, 4, '0', STR_PAD_LEFT), $key);
    }

    /**
     * Seed a new counter from numbers issued before the sequence table existed.
     */
    protected function highestExistingSequence(string $key): int
    {
        [$before, $after] = explode('{SEQ}', $key, 2);

        // LIKE may over-match on "%"/"_" in the format; prefix/suffix are re-checked below.
        return (int) JournalEntry::query()
            ->where('journal_no', 'like', $before.'%')
            ->pluck('journal_no')
            ->map(function (string $no) use ($before, $after) {
                if (! str_starts_with($no, $before) || ($after !== '' && ! str_ends_with($no, $after))) {
                    return 0;
                }

                $seq = substr($no, strlen($before), strlen($no) - strlen($before) - strlen($after));

                return ctype_digit($seq) ? (int) $seq : 0;
            })
            ->max();
    }

    protected function normalizeServiceCode(string|AccountingServiceCode $serviceCode): string
    {
        return $this->serviceCatalog->normalizeCode($serviceCode);
    }

    protected function logConnectionSnapshot(string $context): void
    {
        Log::debug('[Accounting] '.$context, [
            'transaction_connection' => $this->transactionConnection(),
            'journal_entry_connection' => (new JournalEntry)->getConnectionName(),
            'journal_detail_connection' => (new JournalEntryDetail)->getConnectionName(),
            'service_connection' => (new \ESolution\LaravelAccounting\Models\Service)->getConnectionName(),
            'account_connection' => (new Account)->getConnectionName(),
            'category_connection' => (new \ESolution\LaravelAccounting\Models\AccountCategory)->getConnectionName(),
            'service_account_connection' => (new \ESolution\LaravelAccounting\Models\ServiceAccount)->getConnectionName(),
            'default_connection' => DB::getDefaultConnection(),
            'shared_master_enabled' => config('accounting.master_data.use_shared_database', false),
            'master_connection' => config('accounting.master_data.connection'),
        ]);
    }

    protected function transactionConnection(): ?string
    {
        return app(AccountingConnectionResolver::class)->resolveTransactionDataConnection();
    }

    /** Role override context of a mapping line: entity/branch from the journal, counterparty/product from the line or journal. */
    protected function roleContext(array $data, array $item): array
    {
        $context = [];
        foreach (['entity_id', 'branch_id', 'counterparty_id', 'product_id'] as $field) {
            $value = $item[$field] ?? $data[$field] ?? null;
            if (is_scalar($value) && (string) $value !== '') {
                $context[$field] = (string) $value;
            }
        }

        return $context;
    }
}
