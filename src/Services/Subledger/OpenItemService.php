<?php

namespace ESolution\LaravelAccounting\Services\Subledger;

use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Exceptions\SubledgerStateException;
use ESolution\LaravelAccounting\Models\AccountRole;
use ESolution\LaravelAccounting\Models\FiscalPeriod;
use ESolution\LaravelAccounting\Services\FxRevaluationService;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Models\Subledger\OpenItem;
use ESolution\LaravelAccounting\Models\Subledger\OpenItemAllocation;
use ESolution\LaravelAccounting\Support\AccountingConnectionResolver;
use ESolution\LaravelAccounting\Support\Csv;
use ESolution\LaravelAccounting\Support\Money;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * AR/AP open items (5.1 G5b, gap S1). Every posted line on an account mapped to a subledger role becomes an open
 * item (posting hook, same transaction); settlements are allocations between a debit and a credit item of the same
 * account and counterparty (partial, many-to-many). A reversal releases the original's allocations (the settled
 * invoice reopens) and settles the original against its mirror. Facade: Accounting::openItems().
 */
class OpenItemService
{
    /** Tables exist (cached once true: a package upgraded before `migrate` must keep posting). */
    protected static array $ready = [];

    /**
     * System journals that restate a control account without a document: month-end FX revaluation and its reversal
     * (unrealised selisih kurs). They never become open items; the control check leaves them out of the ledger too.
     */
    public const EXCLUDED_SOURCE_TYPES = [FxRevaluationService::SOURCE_TYPE, FxRevaluationService::REVERSAL_SOURCE_TYPE];

    /**
     * @template TQuery of \Illuminate\Database\Eloquent\Builder<JournalEntry>|\Illuminate\Database\Eloquent\Builder<JournalEntryDetail>
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function withoutExcludedSources($query, ?string $table = null)
    {
        $column = ($table !== null ? $table.'.' : '').'source_type';

        return $query->where(fn ($q) => $q->whereNull($column)->orWhereNotIn($column, self::EXCLUDED_SOURCE_TYPES));
    }

    /** @return array<string, string> role => receivable|payable */
    public function roles(): array
    {
        return array_filter((array) config('accounting.subledger.roles', []), fn ($kind) => in_array($kind, [OpenItem::RECEIVABLE, OpenItem::PAYABLE], true));
    }

    /** @return array<string, array{role: string, kind: string}> account id => role (every scope of the subledger roles) */
    public function accounts(?string $kind = null): array
    {
        $roles = array_filter($this->roles(), fn ($k) => $kind === null || $k === $kind);
        if ($roles === []) {
            return [];
        }

        $accounts = [];
        foreach (AccountRole::query()->whereIn('role_key', array_keys($roles))->whereNotNull('account_id')->orderBy('scope_type')->get(['role_key', 'account_id']) as $row) {
            $accounts[(string) $row->account_id] ??= ['role' => $row->role_key, 'kind' => $roles[$row->role_key]];
        }

        return $accounts;
    }

    public function ready(): bool
    {
        $connection = $this->connection();
        // Per database, not per connection name: stancl reuses one connection name for every tenant database.
        $key = $connection.'|'.DB::connection($connection)->getDatabaseName().'|'.(new OpenItem)->getTable();

        if (! empty(static::$ready[$key])) {
            return true;
        }

        return static::$ready[$key] = DB::connection($connection)->getSchemaBuilder()->hasTable((new OpenItem)->getTable());
    }

    /**
     * Posting hook (JournalEntry draft -> posted): open items for the journal's subledger lines, then reversal pairing
     * or settlement by document reference. Idempotent (one item per journal line).
     *
     * @return list<OpenItem> items created
     */
    public function syncJournal(JournalEntry $journal, string $method = 'reference'): array
    {
        if (! $this->ready() || ! in_array($journal->getAttributes()['status'] ?? null, JournalStatus::ledgerValues(), true)
            || in_array(strtoupper((string) $journal->source_type), self::EXCLUDED_SOURCE_TYPES, true)) {
            return [];
        }
        $accounts = $this->accounts();
        if ($accounts === []) {
            return [];
        }

        // One query decides: a journal without (new) subledger lines stops here.
        $lines = JournalEntryDetail::query()->where('journal_entry_id', $journal->id)->whereIn('account_id', array_keys($accounts))
            ->whereNotIn('id', OpenItem::query()->select('journal_entry_detail_id')->where('journal_entry_id', $journal->id))->orderBy('id')->get();
        if ($lines->isEmpty()) {
            return [];
        }

        $trxDate = Carbon::parse($journal->trx_date)->startOfDay();
        $created = [];
        foreach ($lines as $line) {
            $debit = Money::of($line->getRawOriginal('debit') ?? 0);
            $side = Money::isZero($debit) ? 'K' : 'D';
            $amount = $side === 'D' ? $debit : Money::of($line->getRawOriginal('credit') ?? 0);
            $account = $accounts[(string) $line->account_id];
            $item = new OpenItem([
                'journal_entry_id' => $journal->id,
                'journal_entry_detail_id' => $line->id,
                'account_id' => $line->account_id,
                'role_key' => $account['role'],
                'kind' => $account['kind'],
                'counterparty_type' => $line->counterparty_type,
                'counterparty_id' => $line->counterparty_id,
                'entity_id' => $journal->entity_id,
                'branch_id' => $journal->branch_id,
                'trx_date' => $trxDate->toDateString(),
                'document_ref' => $journal->reference_no,
                'side' => $side,
                'amount' => $amount,
                'open_amount' => $amount,
                'currency_code' => $line->currency_code,
                'amount_foreign' => $line->getRawOriginal($side === 'D' ? 'debit_foreign' : 'credit_foreign'),
            ]);
            $item->due_date = $item->isCharge() ? $trxDate->copy()->addDays((int) config('accounting.subledger.default_due_days', 30)) : $trxDate->copy();
            $item->save();
            $created[] = $item;
        }

        if ($created === []) {
            return [];
        }

        // A reversed original whose mirror got items first (backfill, or a pre-5.1 original) pairs the same way.
        $reversal = $journal->is_reversal ? null : JournalEntry::query()->where('reversal_of_id', $journal->id)->whereIn('status', JournalStatus::ledgerValues())->first(['id', 'trx_date']);
        if ($journal->is_reversal && $journal->reversal_of_id) {
            $this->pairReversal((string) $journal->reversal_of_id, (string) $journal->id, $trxDate);
        } elseif ($reversal !== null) {
            $this->pairReversal((string) $journal->id, (string) $reversal->id, Carbon::parse($reversal->trx_date)->startOfDay());
        } elseif (config('accounting.subledger.auto_allocate', true)) {
            foreach ($created as $item) {
                $this->allocateByReference($item, $method);
            }
        }

        return $created;
    }

    /**
     * Set due date and/or document reference of a journal's open items (e.g. right after posting an invoice), then
     * settle by the new reference. $meta: due_date (Y-m-d), document_ref (max 100).
     *
     * @return Collection<int, OpenItem>
     */
    public function describe(string $journalId, array $meta): Collection
    {
        $meta = $this->validateMeta($meta);

        return $this->transaction(function () use ($journalId, $meta) {
            $items = OpenItem::query()->where('journal_entry_id', $journalId)->orderBy('id')->lockForUpdate()->get();
            if ($items->isEmpty()) {
                throw (new ModelNotFoundException)->setModel(OpenItem::class, [$journalId]);
            }

            return $items->map(fn (OpenItem $item) => $this->applyMeta($item, $meta));
        });
    }

    /** Same as describe() for one open item. */
    public function update(string $itemId, array $meta): OpenItem
    {
        $meta = $this->validateMeta($meta);

        return $this->transaction(fn () => $this->applyMeta(OpenItem::query()->lockForUpdate()->findOrFail($itemId), $meta));
    }

    /**
     * Settle a debit item with a credit item (same account and counterparty). $amount null = the smaller open amount.
     */
    public function allocate(string $debitItemId, string $creditItemId, string|int|float|null $amount = null, string $method = 'manual'): OpenItemAllocation
    {
        return $this->transaction(function () use ($debitItemId, $creditItemId, $amount, $method) {
            $items = OpenItem::query()->whereIn('id', [$debitItemId, $creditItemId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $debit = $items->get($debitItemId) ?? throw (new ModelNotFoundException)->setModel(OpenItem::class, [$debitItemId]);
            $credit = $items->get($creditItemId) ?? throw (new ModelNotFoundException)->setModel(OpenItem::class, [$creditItemId]);

            if ($debit->side !== 'D' || $credit->side !== 'K' || $debit->account_id !== $credit->account_id
                || (string) $debit->counterparty_type !== (string) $credit->counterparty_type || (string) $debit->counterparty_id !== (string) $credit->counterparty_id) {
                throw ValidationException::withMessages(['credit_item_id' => [Trans::get('subledger.errors.allocation_mismatch')]]);
            }

            $open = Money::cmp($debit->open_amount, $credit->open_amount) <= 0 ? Money::of($debit->open_amount) : Money::of($credit->open_amount);
            try {
                $amount = $amount === null ? $open : Money::of($amount);
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages(['amount' => [Trans::get('subledger.errors.amount_invalid')]]);
            }
            if (Money::isZero($open)) {
                throw new SubledgerStateException(Trans::get('subledger.errors.item_settled'));
            }
            if (Money::cmp($amount, '0') <= 0 || Money::cmp($amount, $open) > 0) {
                throw ValidationException::withMessages(['amount' => [Trans::get('subledger.errors.amount_exceeds', ['open' => $open])]]);
            }

            return $this->writeAllocation($debit, $credit, $amount, $method, true);
        });
    }

    /** Undo an allocation from $date (default today); both items reopen by its amount. */
    public function release(string $allocationId, ?string $date = null): OpenItemAllocation
    {
        return $this->transaction(function () use ($allocationId, $date) {
            // Same lock order as pairReversal(): items (id order), then the allocation.
            $peek = OpenItemAllocation::query()->findOrFail($allocationId);
            OpenItem::query()->whereIn('id', [$peek->debit_item_id, $peek->credit_item_id])->orderBy('id')->lockForUpdate()->get();
            $allocation = OpenItemAllocation::query()->lockForUpdate()->findOrFail($allocationId);
            if ($allocation->released_on !== null) {
                throw new SubledgerStateException(Trans::get('subledger.errors.allocation_released'));
            }
            $this->releaseAllocation($allocation, $date !== null ? Carbon::parse($date) : now(), true);

            return $allocation;
        });
    }

    /**
     * Open items for posted lines that have none (lines posted before 5.1, or on an account mapped to a subledger
     * role later): journals in date order, reversals last; settlement by document reference (heuristic). Reports the
     * items still open afterwards. $dryRun rolls everything back.
     */
    public function backfill(?string $from = null, ?string $to = null, bool $dryRun = false): array
    {
        if (! $this->ready()) {
            throw new SubledgerStateException(Trans::get('subledger.errors.not_migrated'));
        }

        $db = DB::connection($this->connection());
        if (! $dryRun) {
            return $this->runBackfill($from, $to, true) + ['dry_run' => false];
        }
        $db->beginTransaction();
        try {
            $report = $this->runBackfill($from, $to, false);
        } finally {
            $db->rollBack();
        }

        return $report + ['dry_run' => $dryRun];
    }

    // ------------------------------------------------------------------ internals

    /** $chunked: one transaction per 200 journals (a dry run wraps everything in one rolled-back transaction). */
    /** Posted journals with subledger lines that have no open item yet (what backfill() would process). */
    public function pendingBackfill(): int
    {
        return $this->ready() ? $this->pendingJournals(null, null)->count() : 0;
    }

    /** @return \Illuminate\Database\Eloquent\Builder<JournalEntry> */
    protected function pendingJournals(?string $from, ?string $to): \Illuminate\Database\Eloquent\Builder
    {
        $query = static::withoutExcludedSources(JournalEntry::query()->whereIn('status', JournalStatus::ledgerValues()))
            ->whereIn('id', JournalEntryDetail::query()->select('journal_entry_id')->whereIn('account_id', array_keys($this->accounts()))
                ->whereNotIn('id', OpenItem::query()->select('journal_entry_detail_id')));
        if ($from !== null) {
            $query->where('trx_date', '>=', Carbon::parse($from)->toDateString());
        }
        if ($to !== null) {
            $query->where('trx_date', '<', Carbon::parse($to)->addDay()->toDateString());
        }

        return $query;
    }

    protected function runBackfill(?string $from, ?string $to, bool $chunked): array
    {
        $journals = 0;
        $items = 0;
        $before = OpenItemAllocation::query()->count();

        foreach ([false, true] as $reversals) {
            // One month at a time (bounded memory on large ledgers), oldest first so settlement by reference is stable.
            $bounds = $this->pendingJournals($from, $to)->where('is_reversal', $reversals)->toBase()
                ->selectRaw('MIN(trx_date) as first, MAX(trx_date) as last')->first();
            if ($bounds === null || $bounds->first === null) {
                continue;
            }
            for ($month = Carbon::parse($bounds->first)->startOfMonth(); $month->lte(Carbon::parse($bounds->last)); $month = $month->copy()->addMonthNoOverflow()) {
                // Ids first: creating items changes the filter, so offset paging over the live query would skip rows.
                $ids = $this->pendingJournals($from, $to)->where('is_reversal', $reversals)
                    ->where('trx_date', '>=', $month->toDateString())->where('trx_date', '<', $month->copy()->addMonthNoOverflow()->toDateString())
                    ->orderBy('trx_date')->orderBy('created_at')->orderBy('id')->pluck('id');
                foreach ($ids->chunk(200) as $chunk) {
                    $run = function () use ($chunk, &$journals, &$items) {
                        foreach (JournalEntry::query()->whereIn('id', $chunk->all())->orderBy('trx_date')->orderBy('created_at')->orderBy('id')->get() as $journal) {
                            $created = count($this->syncJournal($journal, 'backfill'));
                            $journals += $created > 0 ? 1 : 0;
                            $items += $created;
                        }
                    };
                    $chunked ? $this->transaction($run) : $run();
                }
            }
        }

        $unmatched = OpenItem::query()->where('open_amount', '<>', 0)->orderBy('trx_date')->orderBy('id');
        $count = (clone $unmatched)->count();

        return [
            'journals' => $journals,
            'items_created' => $items,
            'allocations_created' => OpenItemAllocation::query()->count() - $before,
            'unmatched_count' => $count,
            'unmatched' => $unmatched->limit(100)->get()->map(fn (OpenItem $item) => [
                'id' => $item->id, 'kind' => $item->kind, 'account_id' => $item->account_id, 'counterparty_id' => $item->counterparty_id,
                'document_ref' => $item->document_ref, 'trx_date' => $item->trx_date->toDateString(), 'side' => $item->side,
                'open_amount' => Money::of($item->open_amount),
            ])->all(),
        ];
    }

    /** Opposite open items with the same account, counterparty and document_ref, oldest first. */
    protected function allocateByReference(OpenItem $item, string $method, bool $clamp = false): void
    {
        if ($item->document_ref === null || $item->document_ref === '' || Money::isZero(Money::of($item->open_amount))) {
            return;
        }

        $candidates = OpenItem::query()->where('account_id', $item->account_id)->where('document_ref', $item->document_ref)
            ->where('side', $item->side === 'D' ? 'K' : 'D')->where('open_amount', '>', 0)->where('id', '!=', $item->id)
            ->where(fn ($q) => $item->counterparty_id === null ? $q->whereNull('counterparty_id') : $q->where('counterparty_id', $item->counterparty_id))
            ->where(fn ($q) => $item->counterparty_type === null ? $q->whereNull('counterparty_type') : $q->where('counterparty_type', $item->counterparty_type))
            ->orderBy('trx_date')->orderBy('id')->lockForUpdate()->get();

        foreach ($candidates as $other) {
            $open = Money::of($item->open_amount);
            if (Money::isZero($open)) {
                break;
            }
            $amount = Money::cmp($open, $other->open_amount) <= 0 ? $open : Money::of($other->open_amount);
            $item->side === 'D' ? $this->writeAllocation($item, $other, $amount, $method, $clamp) : $this->writeAllocation($other, $item, $amount, $method, $clamp);
        }
    }

    /**
     * Reversal posted: release every active allocation of the original's items (the invoices they settled reopen),
     * then settle each original item with its open mirror line of the reversal journal.
     */
    protected function pairReversal(string $originalJournalId, string $reversalJournalId, Carbon $date): void
    {
        $originals = OpenItem::query()->where('journal_entry_id', $originalJournalId)->orderBy('id')->lockForUpdate()->get();
        $ids = $originals->pluck('id')->all();
        $active = OpenItemAllocation::query()->whereNull('released_on')
            ->where(fn ($q) => $q->whereIn('debit_item_id', $ids)->orWhereIn('credit_item_id', $ids))->lockForUpdate()->get();
        foreach ($active as $allocation) {
            $this->releaseAllocation($allocation, $date);
        }

        $mirrors = OpenItem::query()->where('journal_entry_id', $reversalJournalId)->where('open_amount', '>', 0)->orderBy('id')->lockForUpdate()->get()->all();
        foreach ($originals as $original) {
            $original->refresh();
            foreach ($mirrors as $i => $mirror) {
                if ($mirror->account_id === $original->account_id && $mirror->side !== $original->side
                    && (string) $mirror->counterparty_id === (string) $original->counterparty_id && Money::cmp($mirror->open_amount, $original->open_amount) === 0) {
                    $original->side === 'D' ? $this->writeAllocation($original, $mirror, Money::of($original->open_amount), 'reversal')
                        : $this->writeAllocation($mirror, $original, Money::of($original->open_amount), 'reversal');
                    unset($mirrors[$i]);
                    break;
                }
            }
        }
    }

    /**
     * $clamp: only user actions taken now (allocate, release, describe/update) are moved out of closed periods.
     * Posting-time, backfill and reversal allocations mirror posted journals and keep their real dates.
     */
    protected function writeAllocation(OpenItem $debit, OpenItem $credit, string $amount, string $method, bool $clamp = false): OpenItemAllocation
    {
        if (Money::isZero($amount)) {
            return new OpenItemAllocation;
        }
        $debit->open_amount = Money::sub(Money::of($debit->open_amount), $amount);
        $credit->open_amount = Money::sub(Money::of($credit->open_amount), $amount);
        $debit->save();
        $credit->save();

        return OpenItemAllocation::create([
            'debit_item_id' => $debit->id,
            'credit_item_id' => $credit->id,
            'amount' => $amount,
            'effective_date' => ($clamp ? $this->openDate(max($debit->trx_date, $credit->trx_date)) : max($debit->trx_date, $credit->trx_date))->toDateString(),
            'method' => $method,
            'created_by' => $this->userKey(),
        ]);
    }

    protected function releaseAllocation(OpenItemAllocation $allocation, Carbon $date, bool $clamp = false): void
    {
        foreach (OpenItem::query()->whereIn('id', [$allocation->debit_item_id, $allocation->credit_item_id])->orderBy('id')->lockForUpdate()->get() as $item) {
            $item->open_amount = Money::add(Money::of($item->open_amount), Money::of($allocation->amount));
            $item->save();
        }
        $allocation->update(['released_on' => ($clamp ? $this->openDate($date) : $date)->toDateString(), 'released_by' => $this->userKey()]);
    }

    /**
     * First day on/after $date outside a hard-closed month: an allocation or release made now never changes the
     * aging of a closed period (its effect starts on the first open day).
     */
    protected function openDate(Carbon $date): Carbon
    {
        $date = $date->copy()->startOfDay();
        // Queried every time (manual actions only): a memo on this singleton goes stale in queue/Octane workers.
        $closed = FiscalPeriod::query()->where('is_closed', true)->get(['year', 'month'])
            ->mapWithKeys(fn ($p) => [sprintf('%04d-%02d', $p->year, $p->month) => true])->all();
        while (isset($closed[$date->format('Y-m')])) {
            $date = $date->addMonthNoOverflow()->startOfMonth();
        }

        return $date;
    }

    protected function applyMeta(OpenItem $item, array $meta): OpenItem
    {
        $item->fill($meta)->save();
        if (array_key_exists('document_ref', $meta) && config('accounting.subledger.auto_allocate', true)) {
            $this->allocateByReference($item, 'reference', true); // a user action today: clamped like allocate()
        }

        return $item->refresh();
    }

    protected function validateMeta(array $meta): array
    {
        $out = [];
        if (array_key_exists('due_date', $meta)) {
            $out['due_date'] = Csv::date(is_scalar($meta['due_date']) ? (string) $meta['due_date'] : null)
                ?? throw ValidationException::withMessages(['due_date' => [Trans::get('subledger.errors.date_invalid')]]);
        }
        if (array_key_exists('document_ref', $meta)) {
            $ref = $meta['document_ref'];
            if ($ref !== null && (! is_scalar($ref) || mb_strlen((string) $ref) > 100)) {
                throw ValidationException::withMessages(['document_ref' => [Trans::get('subledger.errors.reference_invalid')]]);
            }
            $out['document_ref'] = $ref === null || trim((string) $ref) === '' ? null : trim((string) $ref);
        }

        return $out;
    }

    protected function userKey(): ?string
    {
        $id = auth()->id();

        return $id === null ? null : (string) $id;
    }

    protected function connection(): ?string
    {
        return app(AccountingConnectionResolver::class)->resolveTransactionDataConnection();
    }

    protected function transaction(\Closure $callback): mixed
    {
        return DB::connection($this->connection())->transaction($callback);
    }
}
