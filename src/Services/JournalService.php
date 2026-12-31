<?php

namespace ESolution\LaravelAccounting\Services;

use Closure;
use ESolution\LaravelAccounting\Contracts\JournalApprovalGate;
use ESolution\LaravelAccounting\Contracts\JournalGuard;
use ESolution\LaravelAccounting\Enums\AccountingServiceCode;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Enums\PeriodStatus;
use ESolution\LaravelAccounting\Enums\ReversalDate;
use ESolution\LaravelAccounting\Events\JournalReversed;
use ESolution\LaravelAccounting\Exceptions\DuplicateJournalException;
use ESolution\LaravelAccounting\Exceptions\IdempotencyKeyReusedException;
use ESolution\LaravelAccounting\Exceptions\InvalidJournalLineException;
use ESolution\LaravelAccounting\Exceptions\JournalAlreadyReversedException;
use ESolution\LaravelAccounting\Exceptions\JournalApprovalPendingException;
use ESolution\LaravelAccounting\Exceptions\JournalNotDraftException;
use ESolution\LaravelAccounting\Exceptions\JournalNotReversibleException;
use ESolution\LaravelAccounting\Exceptions\PeriodLockedException;
use ESolution\LaravelAccounting\Exceptions\TaxLinesRequiredException;
use ESolution\LaravelAccounting\Exceptions\UnbalancedJournalException;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\AuditLog;
use ESolution\LaravelAccounting\Models\FiscalPeriod;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Models\JournalTaxLine;
use ESolution\LaravelAccounting\Repositories\AccountRepository;
use ESolution\LaravelAccounting\Repositories\FiscalPeriodRepository;
use ESolution\LaravelAccounting\Repositories\JournalRepository;
use ESolution\LaravelAccounting\Repositories\ServiceAccountRepository;
use ESolution\LaravelAccounting\Repositories\ServiceRepository;
use ESolution\LaravelAccounting\Support\ActingUser;
use ESolution\LaravelAccounting\Support\AccountingCache;
use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use ESolution\LaravelAccounting\Support\AccountingTableResolver;
use ESolution\LaravelAccounting\Support\AccountingTenancy;
use ESolution\LaravelAccounting\Support\Dimensions;
use ESolution\LaravelAccounting\Support\Money;
use ESolution\LaravelAccounting\Support\ServiceCatalog;
use ESolution\LaravelAccounting\Support\Tax\TaxIdentity;
use ESolution\LaravelAccounting\Support\Tax\TaxLineData;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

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
     * Optional keys besides 4.x: `post` (bool, default accounting.journal.auto_post), header dimensions
     * `entity_id`, `branch_id`, and per item `project_id`, `cost_center_id`, `counterparty_type`,
     * `counterparty_id`, `currency_code`, `exchange_rate`, `amount_foreign`.
     *
     * Optional $data['idempotency_key'] (string|int, max 191): a repeated call with the same key returns the
     * journal created by the first call (even if it was reversed since) and writes nothing. Concurrent calls
     * resolve to the winner when not inside a caller's transaction; inside one, the loser may get
     * DuplicateJournalException and should retry after its transaction ends.
     */
    public function journalByMapping(array $data)
    {
        $this->assertCallerSourceType($data['source_type'] ?? null);
        if ($lengthErrors = self::headerLengthErrors($data)) {
            throw new InvalidJournalLineException(Arr::first($lengthErrors)[0]);
        }

        return $this->idempotent($data, false, fn (array $keyAttributes) => $this->createJournalByMapping($data, $keyAttributes));
    }

    protected function createJournalByMapping(array $data, array $keyAttributes)
    {
        return $this->transaction(function () use ($data, $keyAttributes) {
            $serviceCode = $data['service_code'] ?? null;
            if (! $serviceCode) {
                throw new InvalidJournalLineException(Trans::get('messages.journal.service_code_required'));
            }

            $serviceCode = $this->normalizeServiceCode($serviceCode);
            $service = $this->services->findByCode($serviceCode);

            if (! $service || ! $service->is_active) {
                throw new InvalidJournalLineException(Trans::get('messages.journal.service_not_found', ['code' => $serviceCode]));
            }

            $serviceMappings = $this->mappings->forServiceId($service->id)->keyBy('mapping_key');

            $totalDebit = Money::of(0);
            $totalCredit = Money::of(0);
            $details = [];
            $providedItems = collect($data['items'] ?? []);

            if ($providedItems->isEmpty()) {
                throw new InvalidJournalLineException(Trans::get('messages.journal.items_empty'));
            }

            foreach ($providedItems as $itemIndex => $item) {
                $mappingKey = $item['mapping_key'] ?? null;
                if (! $mappingKey) {
                    throw new InvalidJournalLineException(Trans::get('messages.journal.mapping_key_required'));
                }

                if (! $serviceMappings->has($mappingKey)) {
                    throw new InvalidJournalLineException(Trans::get('messages.journal.mapping_key_unknown', ['key' => $mappingKey, 'service' => $serviceCode]));
                }

                $mapping = $serviceMappings->get($mappingKey);
                $isDebit = $mapping->position === 'D';

                if (! $isDebit && $mapping->position !== 'K') {
                    throw new InvalidJournalLineException(Trans::get('messages.journal.mapping_position_invalid', ['key' => $mappingKey]));
                }

                try {
                    $amount = array_key_exists('amount', $item) && $item['amount'] !== null ? Money::of($item['amount']) : null;
                } catch (InvalidArgumentException) {
                    throw new InvalidJournalLineException(Trans::get('messages.journal.mapping_amount_numeric', ['key' => $mappingKey]));
                }

                try {
                    [$lineAttributes, $amount] = $this->lineAttributes($item, $amount, $isDebit);
                } catch (InvalidArgumentException $e) {
                    throw new InvalidJournalLineException(Trans::get('messages.journal.mapping_line_invalid', ['key' => $mappingKey, 'error' => $e->getMessage()]));
                }

                if ($amount === null) {
                    throw new InvalidJournalLineException(Trans::get('messages.journal.mapping_amount_numeric', ['key' => $mappingKey]));
                }

                if (Money::cmp($amount, '0') < 0) {
                    throw new InvalidJournalLineException(Trans::get('messages.journal.mapping_amount_negative', ['key' => $mappingKey]));
                }

                // Zero lines carry no ledger effect; callers may send them for optional mappings.
                if (Money::isZero($amount)) {
                    if (! empty($item['tax_lines'])) {
                        throw new InvalidJournalLineException(Trans::get('messages.journal.mapping_tax_zero', ['key' => $mappingKey]));
                    }

                    continue;
                }

                // Dynamic lines take the caller's account; others resolve through account roles (scoped overrides first).
                $accountId = ($mapping->is_dynamic && isset($item['account_id']))
                    ? $item['account_id']
                    : app(AccountRoleService::class)->accountForMapping($mapping, $this->roleContext($data, $item));

                if (! $accountId) {
                    throw new InvalidJournalLineException(! $mapping->is_dynamic && $mapping->role_key
                        ? Trans::get('messages.journal.mapping_role_unmapped', ['role' => $mapping->role_key, 'key' => $mappingKey])
                        : Trans::get('messages.journal.mapping_account_required', ['key' => $mappingKey]));
                }

                $this->assertPostableAccount((string) $accountId, $mappingKey);

                $debit = $isDebit ? $amount : Money::of(0);
                $credit = $isDebit ? Money::of(0) : $amount;
                $totalDebit = Money::add($totalDebit, $debit);
                $totalCredit = Money::add($totalCredit, $credit);

                $details[] = [
                    'account_id' => $accountId,
                    'debit' => $debit,
                    'credit' => $credit,
                    'description' => $item['description'] ?? $mapping->mapping_name,
                    'tax_lines' => $item['tax_lines'] ?? [],
                    'item_index' => $itemIndex,
                ] + $lineAttributes;
            }

            if ($details === [] || Money::isZero($totalDebit)) {
                throw new InvalidJournalLineException(Trans::get('messages.journal.total_zero'));
            }

            foreach ($serviceMappings as $key => $mapping) {
                if ($mapping->is_required && ! $providedItems->firstWhere('mapping_key', $key)) {
                    throw new InvalidJournalLineException(Trans::get('messages.journal.mapping_key_missing', ['key' => $key, 'service' => $serviceCode]));
                }
            }

            $trxDate = isset($data['trx_date']) ? Carbon::parse($data['trx_date']) : now();
            $post = (bool) ($data['post'] ?? config('accounting.journal.auto_post', true));

            if ($post) {
                $this->checkPeriodLocked($trxDate);
            }

            if (Money::cmp($totalDebit, $totalCredit) !== 0) {
                throw new UnbalancedJournalException(Trans::get('messages.journal.unbalanced', ['debit' => $totalDebit, 'credit' => $totalCredit]));
            }

            // Key column only when used: keyless calls keep working before the migration ran (e.g. tenant DBs).
            $journal = JournalEntry::create($keyAttributes + [
                'journal_no' => $this->generateJournalNo($trxDate),
                'trx_date' => $trxDate,
                'service_id' => $service->id,
                'source_type' => $data['source_type'] ?? null,
                'source_id' => $data['source_id'] ?? null,
                'reference_no' => $data['reference_no'] ?? null,
                'description' => $data['description'] ?? null,
                'status' => JournalStatus::DRAFT,
            ] + $this->headerAttributes($data));

            foreach ($details as $detail) {
                $line = JournalEntryDetail::create(Arr::except($detail, ['tax_lines', 'item_index']) + ['journal_entry_id' => $journal->id]);
                $this->writeTaxLines($journal, $line, $detail['tax_lines'], $trxDate, "items.{$detail['item_index']}.tax_lines");
            }

            if ($post) {
                $this->postJournal($journal, true);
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
            throw new InvalidJournalLineException(Trans::get('messages.journal.tax_lines_list'));
        }

        foreach (array_values($taxLines) as $i => $taxLine) {
            if (! is_array($taxLine)) {
                throw new InvalidJournalLineException(Trans::get('messages.journal.tax_line_object'));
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
     * Create a manual journal entry: `details[] {account_id|account_code, type D/K, amount}` (>= 2 lines).
     * Optional: `post` (default true; false keeps a draft), `idempotency_key` (same semantics as
     * journalByMapping), `entity_id`, `branch_id`, and per line `project_id`, `cost_center_id`,
     * `counterparty_type`, `counterparty_id`, `currency_code`, `exchange_rate`, `amount_foreign`
     * (amount may then be omitted: amount = amount_foreign x exchange_rate) (amount_foreign 0 with an explicit amount = a base-only
     * correction in that currency, e.g. to clear an FX residual), `tax_lines` (G3, as in journalByMapping).
     * Errors: ValidationException.
     */
    public function journalManual(array $data)
    {
        self::assertManualSourceType($data['source_type'] ?? null);
        if ($lengthErrors = self::headerLengthErrors($data)) {
            throw ValidationException::withMessages($lengthErrors);
        }

        return $this->createManual($data);
    }

    /**
     * @internal Package services only (OpeningBalanceService, LegacyImportService): a manual journal tagged with a
     *           reserved source type that callers of journalManual() may not set.
     */
    public function journalManualForPackage(string $sourceType, array $data)
    {
        if (! in_array($sourceType, self::PACKAGE_MANUAL_SOURCE_TYPES, true)) {
            throw new InvalidArgumentException("{$sourceType} is not a package manual source type.");
        }

        return $this->createManual(['source_type' => $sourceType] + $data);
    }

    /** Header string columns and their sizes: longer input is a 422, not a database error (MySQL strict mode). */
    protected const HEADER_MAX_LENGTHS = ['source_type' => 100, 'source_id' => 64, 'reference_no' => 100];

    /** @return array<string, list<string>> field => [message] */
    protected static function headerLengthErrors(array $data): array
    {
        $errors = [];
        foreach (self::HEADER_MAX_LENGTHS as $field => $max) {
            $value = $data[$field] ?? null;
            if ($value !== null && (! is_scalar($value) || mb_strlen((string) $value) > $max)) {
                $errors[$field] = [__('validation.max.string', ['attribute' => str_replace('_', ' ', $field), 'max' => $max])];
            }
        }

        return $errors;
    }

    /** Reserved types (except the default MANUAL_JOURNAL) are refused from callers, like journalByMapping(). */
    protected static function assertManualSourceType(mixed $sourceType): void
    {
        if ($sourceType !== null && self::isReservedSourceType($sourceType) && strtoupper(trim((string) $sourceType)) !== 'MANUAL_JOURNAL') {
            throw ValidationException::withMessages(['source_type' => [Trans::get('messages.source_type_reserved', ['type' => strtoupper(trim((string) $sourceType))])]]);
        }
    }

    protected function createManual(array $data)
    {
        return $this->idempotent(self::withoutManualDefaults($data), true, fn (array $keyAttributes) => $this->transaction(function () use ($data, $keyAttributes) {
            $post = (bool) ($data['post'] ?? true);
            $trxDate = isset($data['trx_date']) ? Carbon::parse($data['trx_date']) : now();

            if ($post) {
                try {
                    $this->checkPeriodLocked($trxDate);
                } catch (PeriodLockedException $e) {
                    throw ValidationException::withMessages(['trx_date' => [$e->getMessage()]]);
                }
            }

            $details = $this->buildManualLines($data);
            $journalNo = $this->generateJournalNo($trxDate);
            $referenceNo = trim((string) ($data['reference_no'] ?? ''));

            $journal = JournalEntry::create($keyAttributes + [
                'journal_no' => $journalNo,
                'trx_date' => $trxDate,
                'service_id' => null,
                // Reserved types only arrive through journalManualForPackage(); HTTP input never carries these.
                'source_type' => $data['source_type'] ?? 'MANUAL_JOURNAL',
                'source_id' => $data['source_id'] ?? null,
                'reference_no' => $referenceNo !== '' ? $referenceNo : $journalNo,
                'description' => $data['description'] ?? null,
                'status' => JournalStatus::DRAFT,
            ] + $this->headerAttributes($data));

            // Lines (and their tax lines) first, then post: lines cannot be added to a posted journal.
            $items = collect($data['details'] ?? $data['items'] ?? [])->values();
            foreach ($details as $index => $detail) {
                $line = JournalEntryDetail::create($detail + ['journal_entry_id' => $journal->id]);
                $this->writeTaxLines($journal, $line, $items[$index]['tax_lines'] ?? [], $trxDate, "details.{$index}.tax_lines");
            }

            if ($post) {
                $this->postJournal($journal, true);
            }

            $this->clearCache();

            return $journal;
        }));
    }

    /**
     * Replace the header fields and lines of a draft journal (same input as journalManual(), without `post`).
     *
     * @throws JournalNotDraftException
     */
    public function updateDraft($id, array $data): JournalEntry
    {
        if ($lengthErrors = self::headerLengthErrors($data)) {
            throw ValidationException::withMessages($lengthErrors);
        }

        return $this->transaction(function () use ($id, $data) {
            $journal = $this->lockedDraft($id);
            $this->guard(JournalGuard::UPDATE_DRAFT, $journal, ['data' => $data]);
            $before = $this->draftSnapshot($journal);
            $details = $this->buildManualLines($data);
            // Tax lines hang on the lines being replaced: the update must restate them (G3), never drop them silently.
            $items = collect($data['details'] ?? $data['items'] ?? [])->values();
            $restatesTax = $items->contains(fn ($item) => is_array($item) && array_key_exists('tax_lines', $item));
            if (! $restatesTax && JournalTaxLine::query()->where('journal_entry_id', $journal->id)->exists()) {
                throw new TaxLinesRequiredException;
            }

            $journal->update(array_filter([
                'trx_date' => isset($data['trx_date']) ? Carbon::parse($data['trx_date']) : null,
                'reference_no' => array_key_exists('reference_no', $data) ? $data['reference_no'] : null,
                'description' => array_key_exists('description', $data) ? $data['description'] : null,
            ], fn ($value) => $value !== null) + $this->headerAttributes($data));

            JournalTaxLine::query()->where('journal_entry_id', $journal->id)->get()->each->delete();
            JournalEntryDetail::query()->where('journal_entry_id', $journal->id)->get()->each->delete();
            $trxDate = Carbon::parse($journal->getAttribute('trx_date'));
            foreach ($details as $index => $detail) {
                $line = JournalEntryDetail::create($detail + ['journal_entry_id' => $journal->id]);
                $this->writeTaxLines($journal, $line, $items[$index]['tax_lines'] ?? [], $trxDate, "details.{$index}.tax_lines");
            }

            AuditLog::record($journal, 'updated', $before, $this->draftSnapshot($journal));
            $this->clearCache();

            return $this->journals->attachViewRelations($journal->unsetRelation('details'));
        });
    }

    /** Deleting a draft also deletes its tax lines (foreign key cascade). @throws JournalNotDraftException */
    public function deleteDraft($id): void
    {
        $this->transaction(function () use ($id) {
            $journal = $this->lockedDraft($id);
            $this->guard(JournalGuard::DELETE_DRAFT, $journal);
            AuditLog::record($journal, 'deleted', $this->draftSnapshot($journal), null);
            JournalEntryDetail::query()->where('journal_entry_id', $journal->id)->get()->each->delete();
            $journal->delete();
            $this->clearCache();
        });
    }

    /**
     * Post a draft journal (checks balance, accounts, the approval gate and the period lock).
     * A journal that is already posted or reversed is returned unchanged, even in a closed period.
     *
     * @throws JournalApprovalPendingException|PeriodLockedException|UnbalancedJournalException
     */
    public function post($id)
    {
        return $this->transaction(function () use ($id) {
            $journal = JournalEntry::query()->lockForUpdate()->findOrFail($id);

            if ($journal->status !== JournalStatus::DRAFT) {
                return $journal;
            }

            $this->assertDraftPostable($journal);
            $this->postJournal($journal, false);
            $this->clearCache();

            return $journal;
        });
    }

    /**
     * Reverse a posted journal with a mirror journal; the original becomes status `reversed`. Its tax lines are
     * mirrored in the reversal masa (= reversal date; an earlier, filed masa is never restated): by default a negated
     * copy marking the cancellation (pembatalan, cancels_tax_line_id); with $options['tax_document'] =
     * ['type' => 'nota_retur', 'number', 'date'] the PPN/PPnBM faktur lines become a nota retur instead.
     *
     * @param  ReversalDate|string|null  $date  original | today | next_open_period | a Y-m-d date. Null: today, except a
     *                                          journal with tax lines: original if its period is open, else next_open_period
     */
    public function reverse($journalId, string $reason, ReversalDate|string|null $date = null, array $options = [])
    {
        $taxDocument = $this->reversalTaxDocument($options['tax_document'] ?? null);

        return $this->transaction(function () use ($journalId, $reason, $date, $taxDocument) {
            // Row lock serializes concurrent reversals of the same journal.
            $journal = JournalEntry::query()->lockForUpdate()->find($journalId);

            if (! $journal) {
                throw (new ModelNotFoundException)->setModel(JournalEntry::class, [$journalId]);
            }

            $this->validateReversal($journal);
            $this->guard(JournalGuard::REVERSE, $journal, ['reason' => $reason, 'date' => $date]);
            $journal = $this->journals->findWithDetails($journal->id);
            $trxDate = $this->reversalDate($journal, $date);

            // The reversal's period must be open (the original's may be closed).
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
                'entity_id' => $journal->entity_id,
                'branch_id' => $journal->branch_id,
            ]);

            $detailMap = [];
            foreach ($journal->getRelation('details') as $detail) {
                $detailMap[$detail->id] = JournalEntryDetail::create([
                    'journal_entry_id' => $reversal->id,
                    'account_id' => $detail->account_id,
                    'debit' => Money::of($detail->getRawOriginal('credit') ?? 0),
                    'credit' => Money::of($detail->getRawOriginal('debit') ?? 0),
                    'description' => $detail->description,
                    'project_id' => $detail->project_id,
                    'cost_center_id' => $detail->cost_center_id,
                    'counterparty_type' => $detail->counterparty_type,
                    'counterparty_id' => $detail->counterparty_id,
                    'currency_code' => $detail->currency_code,
                    'exchange_rate' => $detail->getRawOriginal('exchange_rate'),
                    'debit_foreign' => $detail->getRawOriginal('credit_foreign'),
                    'credit_foreign' => $detail->getRawOriginal('debit_foreign'),
                ])->id;
            }
            $this->reverseTaxLines($journal, $reversal, $trxDate, $detailMap, $taxDocument);

            $this->postJournal($reversal, false);
            $journal->unsetRelation('details')->update(['status' => JournalStatus::REVERSED, 'reversed_at' => now()]);

            event(new JournalReversed($journal, $reversal, AccountingTenancy::current()));
            $this->clearCache();

            return $this->journals->attachViewRelations($reversal);
        });
    }

    /**
     * Allocate the next journal number for a date. Call inside the posting transaction.
     */
    public function nextJournalNo($date): string
    {
        return $this->generateJournalNo($date);
    }

    /**
     * Mark a draft posted when the approval gate allows it. Daily balances and JournalPosted follow from the
     * JournalEntry "updated" hook. $keepDraftIfUnapproved: creation flows keep the draft for later approval.
     */
    protected function postJournal(JournalEntry $journal, bool $keepDraftIfUnapproved): JournalEntry
    {
        if (! app(JournalApprovalGate::class)->allows($journal)) {
            if ($keepDraftIfUnapproved) {
                return $journal;
            }

            throw new JournalApprovalPendingException(null, ['journal_no' => $journal->journal_no]);
        }

        $this->guard(JournalGuard::POST, $journal);
        $this->checkPeriodLocked($journal->trx_date);

        $journal->update([
            'status' => JournalStatus::POSTED,
            'posted_at' => now(),
            'posted_by' => $this->currentUserKey(),
        ]);

        return $journal;
    }

    /** A draft posted later: lines must still balance and use active, postable accounts. */
    protected function assertDraftPostable(JournalEntry $journal): void
    {
        $lines = JournalEntryDetail::query()->where('journal_entry_id', $journal->id)->get();
        $debit = Money::sum($lines->map(fn ($l) => $l->getRawOriginal('debit')));
        $credit = Money::sum($lines->map(fn ($l) => $l->getRawOriginal('credit')));

        if ($lines->count() < 2 || Money::isZero($debit) || Money::cmp($debit, $credit) !== 0) {
            throw new UnbalancedJournalException(Trans::get('messages.journal.unbalanced', ['debit' => $debit, 'credit' => $credit]));
        }

        foreach ($lines->pluck('account_id')->unique() as $accountId) {
            $this->assertPostableAccount((string) $accountId, (string) $journal->journal_no);
        }
    }

    /** Header and lines of a draft for the audit log (drafts are editable, so their history is kept). */
    protected function draftSnapshot(JournalEntry $journal): array
    {
        return $journal->fresh()->attributesToArray() + [
            'details' => JournalEntryDetail::query()->where('journal_entry_id', $journal->id)->orderBy('id')->get()
                ->map(fn (JournalEntryDetail $line) => $line->attributesToArray())->all(),
        ];
    }

    protected function lockedDraft($id): JournalEntry
    {
        $journal = JournalEntry::query()->lockForUpdate()->findOrFail($id);

        if ($journal->status !== JournalStatus::DRAFT) {
            throw new JournalNotDraftException;
        }

        return $journal;
    }

    /**
     * Validate manual lines into journal_entry_details attributes.
     *
     * @throws ValidationException
     */
    protected function buildManualLines(array $data): array
    {
        $detailItems = collect($data['details'] ?? $data['items'] ?? [])->values();

        if ($detailItems->count() < 2) {
            throw ValidationException::withMessages([
                'details' => [Trans::get('messages.journal.min_lines')],
            ]);
        }

        $totalDebit = Money::of(0);
        $totalCredit = Money::of(0);
        $journalDetails = [];
        $errors = [];

        foreach ($detailItems as $index => $item) {
            $accountId = $item['account_id'] ?? null;
            $accountCode = $item['account_code'] ?? null;

            if (! $accountId && ! $accountCode) {
                $errors["details.{$index}.account_id"][] = Trans::get('messages.journal.account_or_code_required');

                continue;
            }

            $account = $accountId ? $this->accounts->findById($accountId) : $this->accounts->findByCode($accountCode);

            if (! $account) {
                $errors["details.{$index}.account_id"][] = $accountId ? Trans::get('messages.journal.account_id_not_found', ['id' => $accountId]) : Trans::get('messages.journal.account_code_not_found', ['code' => $accountCode]);

                continue;
            }

            $accountId = $account->id;

            if (! $account->status) {
                $errors["details.{$index}.account_id"][] = Trans::get('messages.journal.account_inactive', ['account' => $accountId]);

                continue;
            }

            if (! $account->is_postable) {
                $errors["details.{$index}.account_id"][] = Trans::get('messages.journal.account_not_postable', ['account' => $accountId]);

                continue;
            }

            $type = strtolower((string) ($item['type'] ?? ''));
            $isDebit = in_array($type, ['d', 'debit'], true);

            if (! $isDebit && ! in_array($type, ['k', 'credit'], true)) {
                $errors["details.{$index}.type"][] = Trans::get('messages.journal.type_invalid');

                continue;
            }

            try {
                $amount = isset($item['amount']) ? Money::of($item['amount']) : null;
            } catch (InvalidArgumentException) {
                $amount = '0';
            }

            try {
                [$lineAttributes, $amount] = $this->lineAttributes($item, $amount, $isDebit, true);
            } catch (InvalidArgumentException $e) {
                $errors["details.{$index}.currency_code"][] = $e->getMessage();

                continue;
            }

            if ($amount === null || Money::cmp($amount, '0') <= 0) {
                $errors["details.{$index}.amount"][] = Trans::get('messages.journal.amount_positive');

                continue;
            }

            $debit = $isDebit ? $amount : Money::of(0);
            $credit = $isDebit ? Money::of(0) : $amount;
            $totalDebit = Money::add($totalDebit, $debit);
            $totalCredit = Money::add($totalCredit, $credit);

            $journalDetails[] = [
                'account_id' => $accountId,
                'debit' => $debit,
                'credit' => $credit,
                'description' => $item['description'] ?? null,
            ] + $lineAttributes;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if (Money::cmp($totalDebit, $totalCredit) !== 0) {
            throw ValidationException::withMessages([
                'details' => [Trans::get('messages.journal.unbalanced_lines', ['debit' => $totalDebit, 'credit' => $totalCredit])],
            ]);
        }

        return $journalDetails;
    }

    /** Header dimensions (entity_id, branch_id) for enabled dimensions present in $data. */
    protected function headerAttributes(array $data): array
    {
        $attributes = [];
        foreach (['entity' => 'entity_id', 'branch' => 'branch_id'] as $dimension => $column) {
            if (Dimensions::enabled($dimension) && array_key_exists($column, $data)) {
                $attributes[$column] = $this->dimensionValue($data[$column]);
            }
        }

        return $attributes;
    }

    /**
     * Line dimensions and currency. Returns [attributes, base amount]; the base amount is computed from
     * amount_foreign x exchange_rate when not given.
     *
     * @throws InvalidArgumentException with a user-facing message
     */
    protected function lineAttributes(array $item, ?string $amount, bool $isDebit, bool $allowZeroForeign = false): array
    {
        $attributes = [];

        foreach (['project' => 'project_id', 'cost_center' => 'cost_center_id'] as $dimension => $column) {
            if (Dimensions::enabled($dimension)) {
                $attributes[$column] = $this->dimensionValue($item[$column] ?? null);
            }
        }

        if (Dimensions::enabled('counterparty')) {
            $attributes['counterparty_type'] = $this->dimensionValue($item['counterparty_type'] ?? null);
            $attributes['counterparty_id'] = $this->dimensionValue($item['counterparty_id'] ?? null);
        }

        if (! Dimensions::enabled('currency')) {
            return [$attributes, $amount];
        }

        $base = Dimensions::baseCurrency();
        $code = strtoupper(trim((string) ($item['currency_code'] ?? $base)));

        if (! preg_match('/^[A-Z]{3}$/', $code)) {
            throw new InvalidArgumentException(Trans::get('messages.currency_invalid'));
        }

        // Plain decimals only (no exponent): bcmath and Money reject "1e3", whose error text is not localized.
        $decimal = fn ($v) => (is_int($v) || is_float($v) || is_string($v)) && preg_match('/^\+?(\d+(\.\d*)?|\.\d+)$/', trim((string) $v)) === 1;
        $rate = $item['exchange_rate'] ?? null;
        $foreign = $item['amount_foreign'] ?? null;
        $rate = $rate !== null && $decimal($rate) ? trim((string) $rate) : $rate;

        if ($code === $base) {
            if ($foreign !== null || ($rate !== null && (! $decimal($rate) || bccomp((string) $rate, '1', 6) !== 0))) {
                throw new InvalidArgumentException(Trans::get('messages.exchange_rate_base', ['currency' => $base]));
            }

            return [$attributes + ['currency_code' => $base, 'exchange_rate' => '1'], $amount];
        }

        // Manual journals only: amount_foreign 0 with an explicit base amount = a base-only correction kept in the
        // currency (clears an FX residual). Mapped postings keep refusing it (5.0 behaviour).
        $zeroForeign = $allowZeroForeign && $decimal($foreign) && Money::isZero(Money::of($foreign)) && $amount !== null && Money::cmp($amount, '0') > 0;
        if (! $decimal($rate) || bccomp((string) $rate, '0', 6) <= 0 || ! $decimal($foreign) || (Money::cmp(Money::of($foreign), '0') <= 0 && ! $zeroForeign)) {
            throw new InvalidArgumentException(Trans::get('messages.exchange_rate_required', ['currency' => $code]));
        }

        $rate = bcadd((string) $rate, '0.0000005', 6);
        $foreign = Money::of($foreign);
        $expected = Money::round(bcmul($foreign, $rate, Money::scale() + 6));

        if ($amount === null) {
            $amount = $expected;
        } elseif (! $zeroForeign && Money::cmp($amount, $expected) !== 0) {
            throw new InvalidArgumentException(Trans::get('messages.foreign_amount_mismatch', ['amount' => $amount, 'expected' => $expected]));
        }

        return [$attributes + [
            'currency_code' => $code,
            'exchange_rate' => $rate,
            'debit_foreign' => $isDebit ? $foreign : null,
            'credit_foreign' => $isDebit ? null : $foreign,
        ], $amount];
    }

    protected function dimensionValue(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, 64);
    }

    /**
     * Run $create unless a journal with the caller's idempotency key exists; a concurrent duplicate resolves to
     * the winner (or DuplicateJournalException when the caller's own transaction cannot see it yet).
     */
    protected function idempotent(array $data, bool $validationErrors, Closure $create)
    {
        $key = $data['idempotency_key'] ?? null;

        if ($key !== null && (! (is_string($key) || is_int($key)) || strlen((string) $key) > 191)) {
            $message = Trans::get('messages.idempotency_key_invalid');
            throw $validationErrors ? ValidationException::withMessages(['idempotency_key' => [$message]]) : new InvalidJournalLineException($message);
        }

        $key = $key === null || $key === '' ? null : (string) $key;
        $hash = $key === null ? null : self::payloadHash($data);

        // Before validation: a retry must succeed even if the period closed or mappings changed since.
        if ($key !== null && $existing = $this->findByIdempotencyKey($key)) {
            return $this->replay($existing, $key, $hash);
        }

        try {
            // Key columns only when used: keyless calls keep working before the migrations ran (e.g. tenant DBs).
            return $create($key === null ? [] : ['idempotency_key' => $key, 'idempotency_hash' => $hash]);
        } catch (UniqueConstraintViolationException $e) {
            // Driver message only (the SQL text lists every column): MySQL/PG name the index, SQLite the column.
            if ($key === null || ! str_contains((string) ($e->errorInfo[2] ?? ''), 'idempotency_key')) {
                throw $e;
            }

            // Invisible winner: the caller's outer transaction snapshot predates it.
            $winner = $this->findByIdempotencyKey($key) ?? throw new DuplicateJournalException($key, $e);

            return $this->replay($winner, $key, $hash);
        }
    }

    /** Same key + same payload = replay; a different payload is a client bug, never silently answered. */
    protected function replay(JournalEntry $existing, string $key, ?string $hash): JournalEntry
    {
        // Journals keyed before 5.0 have no hash: replay as before.
        if ($existing->idempotency_hash !== null && $existing->idempotency_hash !== $hash) {
            throw new IdempotencyKeyReusedException(null, ['key' => $key]);
        }

        return $existing;
    }

    /**
     * Manual input minus keys equal to their default, so a retry that spells a default out (`post: true`, line
     * `currency_code` = base, `exchange_rate` 1) replays instead of hashing differently. Used for the idempotency hash only.
     */
    protected static function withoutManualDefaults(array $data): array
    {
        if (array_key_exists('post', $data) && (bool) $data['post']) {
            unset($data['post']);
        }
        $base = strtoupper((string) config('accounting.currency.base', 'IDR'));
        foreach (is_array($data['details'] ?? null) ? $data['details'] : [] as $i => $line) {
            if (! is_array($line) || strtoupper(trim((string) ($line['currency_code'] ?? $base))) !== $base) {
                continue;
            }
            unset($line['currency_code']);
            if (isset($line['exchange_rate']) && self::canonical($line['exchange_rate']) === self::canonical('1')) {
                unset($line['exchange_rate']);
            }
            $data['details'][$i] = $line;
        }

        return $data;
    }

    /** sha256 of the whole input (minus the key), with key order, nulls and number formats normalised. */
    public static function payloadHash(array $data): string
    {
        unset($data['idempotency_key']);

        return hash('sha256', json_encode(self::canonical($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    protected static function canonical(mixed $value): mixed
    {
        if (is_array($value)) {
            $value = array_filter($value, fn ($v) => $v !== null);
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map(self::canonical(...), $value);
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        // service_code may be an AccountingServiceCode.
        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }

        $string = trim((string) $value);
        // 150, "150.00", 150.0 and "+150" are the same amount.
        if (preg_match('/^([+-]?)0*(\d+?)(?:\.(\d*?)0*)?$/', $string, $m)) {
            return ($m[1] === '-' ? '-' : '').$m[2].(($m[3] ?? '') !== '' ? '.'.$m[3] : '');
        }

        return $string;
    }

    protected function findByIdempotencyKey(string $idempotencyKey): ?JournalEntry
    {
        return JournalEntry::query()->where('idempotency_key', $idempotencyKey)->first();
    }

    protected function reversalDate(JournalEntry $journal, ReversalDate|string|null $date): Carbon
    {
        if ($date === null && JournalTaxLine::query()->where('journal_entry_id', $journal->id)->exists()) {
            // Tax journals default to the original masa (pembatalan belongs to the faktur's masa), or the first open
            // period after it when that masa is closed; never "today", which could land in an unrelated masa.
            $date = app(FiscalPeriodService::class)->ensureForDate($journal->trx_date)->status() === PeriodStatus::OPEN
                ? ReversalDate::ORIGINAL
                : ReversalDate::NEXT_OPEN_PERIOD;
        }
        $mode = $date instanceof ReversalDate ? $date : ReversalDate::tryFrom((string) ($date ?? ReversalDate::TODAY->value));

        if ($mode === null) {
            if (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! strtotime($date)) {
                throw new InvalidJournalLineException(Trans::get('messages.reversal_date_invalid'));
            }

            return Carbon::parse($date)->startOfDay();
        }

        return match ($mode) {
            ReversalDate::ORIGINAL => $journal->trx_date->copy()->startOfDay(),
            ReversalDate::TODAY => now(),
            ReversalDate::NEXT_OPEN_PERIOD => $this->nextOpenPeriodStart($journal->trx_date),
        };
    }

    /** First day of the first open (not soft-closed or closed) month after $date's month. */
    protected function nextOpenPeriodStart(Carbon $date): Carbon
    {
        $month = $date->copy()->startOfMonth()->addMonth();

        for ($i = 0; $i < 120; $i++, $month->addMonth()) {
            if (app(FiscalPeriodService::class)->ensureForDate($month)->status() === PeriodStatus::OPEN) {
                return $month->copy();
            }
        }

        throw new PeriodLockedException;
    }

    protected function clearCache()
    {
        $tenantId = AccountingTenancy::current();
        $tags = ['acc_journals'];

        if ($tenantId) {
            $tags[] = 'acc_journals_tenant_'.$tenantId;
        }

        AccountingCache::flush($tags);
    }

    /**
     * Lock the date's fiscal period row (a concurrent month close waits for this posting and vice versa) and
     * refuse closed months; soft-closed months only for users with accounting.permissions.periods.post_soft_closed.
     */
    protected function checkPeriodLocked($date)
    {
        $date = Carbon::parse($date);

        app(FiscalPeriodService::class)->ensureForJournalDate($date);

        $period = FiscalPeriod::where('year', $date->year)
            ->where('month', $date->month)
            ->lockForUpdate()
            ->first();

        if (! $period) {
            return;
        }

        if ($period->is_closed) {
            throw new PeriodLockedException;
        }

        if ($period->soft_closed_at !== null) {
            $ability = config('accounting.permissions.periods.post_soft_closed');

            if (! is_string($ability) || $ability === '' || ! Gate::allows($ability)) {
                throw new PeriodLockedException(Trans::get('messages.period_soft_closed'));
            }
        }
    }

    /** source_type values the package sets itself; a caller using them could e.g. hide revenue from P&L. */
    public const RESERVED_SOURCE_TYPES = [ClosingService::CLOSING_SOURCE_TYPE, 'MANUAL_JOURNAL', 'OPENING_BALANCE', 'LEGACY_IMPORT',
        FxRevaluationService::SOURCE_TYPE, FxRevaluationService::REVERSAL_SOURCE_TYPE];

    /** Reserved types the package's own services post through journalManualForPackage(). */
    public const PACKAGE_MANUAL_SOURCE_TYPES = ['OPENING_BALANCE', 'LEGACY_IMPORT',
        FxRevaluationService::SOURCE_TYPE, FxRevaluationService::REVERSAL_SOURCE_TYPE];

    public static function isReservedSourceType(mixed $sourceType): bool
    {
        return is_scalar($sourceType) && in_array(strtoupper(trim((string) $sourceType)), self::RESERVED_SOURCE_TYPES, true);
    }

    protected function assertCallerSourceType(mixed $sourceType): void
    {
        if (self::isReservedSourceType($sourceType)) {
            throw new InvalidJournalLineException(Trans::get('messages.source_type_reserved', ['type' => strtoupper(trim((string) $sourceType))]));
        }
    }

    protected function validateReversal(JournalEntry $journal): void
    {
        if ($journal->status === JournalStatus::REVERSED) {
            throw new JournalAlreadyReversedException;
        }

        if ($journal->status !== JournalStatus::POSTED) {
            throw new JournalNotReversibleException(Trans::get('messages.journal.not_posted'));
        }

        if ($journal->is_reversal) {
            throw new JournalNotReversibleException(Trans::get('messages.journal.reversal_not_reversible'));
        }

        // Year-end closing journals are undone only by reopen-year (its permission and FiscalYearClosing record).
        if ($journal->source_type === ClosingService::CLOSING_SOURCE_TYPE) {
            throw new JournalNotReversibleException(Trans::get('messages.closing_journal_not_reversible'));
        }

        // 4.x data: reversed before the status existed.
        if (JournalEntry::where('reversal_of_id', $journal->id)->exists()) {
            throw new JournalAlreadyReversedException;
        }
    }

    protected function assertPostableAccount(string $accountId, string $mappingKey): void
    {
        $account = $this->accounts->findById($accountId);

        if (! $account) {
            throw new InvalidJournalLineException(Trans::get('messages.journal.mapping_account_not_found', ['key' => $mappingKey, 'account' => $accountId]));
        }

        if (! $account->status) {
            throw new InvalidJournalLineException(Trans::get('messages.journal.mapping_account_inactive', ['key' => $mappingKey, 'account' => $account->code]));
        }

        if (! $account->is_postable) {
            throw new InvalidJournalLineException(Trans::get('messages.journal.mapping_account_not_postable', ['key' => $mappingKey, 'account' => $account->code]));
        }
    }

    protected function currentUserKey(): ?string
    {
        return ActingUser::key();
    }

    protected function buildReversalDescription(JournalEntry $journal, string $reason): string
    {
        $base = Trans::persisted('messages.reversal_description', ['journal_no' => $journal->journal_no]);

        if ($reason !== '') {
            return $base.' - '.$reason;
        }

        return $base;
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

        $number = str_replace(['{YEAR}', '{MONTH}'], [$date->format('Y'), $date->format('m')], $format);
        // Column tenancy: one counter per tenant (journal_no is unique per tenant).
        $key = AccountingTenancy::columnMode() ? AccountingTenancy::key().'|'.$number : $number;
        $connection = DB::connection($this->transactionConnection());
        $table = app(AccountingTableResolver::class)->table('journal_sequences');

        if (! $connection->table($table)->where('key', $key)->exists()) {
            // insertOrIgnore: a concurrent first insert must not abort the transaction (Postgres).
            $connection->table($table)->insertOrIgnore([
                'key' => $key,
                'last_value' => $this->highestExistingSequence($number),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $current = (int) $connection->table($table)->where('key', $key)->lockForUpdate()->value('last_value');
        $next = $current + 1;

        $connection->table($table)->where('key', $key)->update(['last_value' => $next, 'updated_at' => now()]);

        // Minimum 4 digits; grows past 9999 instead of wrapping.
        return str_replace('{SEQ}', str_pad((string) $next, 4, '0', STR_PAD_LEFT), $number);
    }

    /**
     * Seed a new counter from numbers issued before the sequence table existed.
     */
    protected function highestExistingSequence(string $key): int
    {
        [$before, $after] = explode('{SEQ}', $key, 2);

        // Longest, then highest numbers first: with a fixed prefix/suffix that is the highest sequence,
        // so only a few rows are read. LIKE may over-match on "%"/"_"; prefix/suffix are re-checked below.
        return (int) JournalEntry::query()
            ->where('journal_no', 'like', $before.'%')
            ->orderByRaw('LENGTH(journal_no) DESC')
            ->orderByDesc('journal_no')
            ->limit(50)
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

    /** Contracts\JournalGuard: every tagged guard, inside the caller's transaction; a throw aborts the change. */
    protected function guard(string $action, JournalEntry $journal, array $context = []): void
    {
        foreach (app()->tagged(JournalGuard::TAG) as $guard) {
            $guard->check($action, $journal, $context);
        }
    }

    protected function transaction(Closure $callback)
    {
        return DB::connection($this->transactionConnection())->transaction($callback);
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
