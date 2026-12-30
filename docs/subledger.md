# Subbuku besar piutang dan utang (AR/AP subledger, 5.1)

Open items (pos terbuka), settlement (alokasi pelunasan), Umur Piutang / Umur Utang (aging) and Kartu Piutang /
Kartu Utang (statement of account), built from posted journal lines. Gap inventory S1. Bank reconciliation is in
[bank-reconciliation.md](bank-reconciliation.md).

## Model

- **Open item** (`acc_open_items`, `Models\Subledger\OpenItem`): one row per posted journal line on an account mapped
  to a subledger role. Roles come from `accounting.subledger.roles` (default `piutang_usaha => receivable`,
  `utang_usaha => payable`); every account mapped to the role counts, including scoped overrides (entity, branch,
  counterparty, product). Add your own, e.g. `'piutang_lain_lain' => 'receivable'`.
- The item copies the line's counterparty (`counterparty_type`, `counterparty_id`), the journal's `entity_id` /
  `branch_id` and date, and keeps `document_ref` (default the journal `reference_no`), `due_date` (default journal
  date + `accounting.subledger.default_due_days`, 30) and `open_amount`.
- Foreign-currency lines: the item also copies `currency_code` and `amount_foreign` (the line's `debit_foreign` /
  `credit_foreign`), both null for rupiah lines. Allocation and aging stay in rupiah (the ledger amount).
- A **charge** raises the balance (debit on a receivable, credit on a payable: faktur penjualan, tagihan pemasok); the
  other side is a **settlement** (pembayaran, nota kredit, retur).
- **Allocation** (`acc_open_item_allocations`): a debit item against a credit item of the same account and
  counterparty, for any amount up to both open amounts (partial, many-to-many). Allocations are never deleted: a
  release stamps `released_on`, so aging as of an earlier date is reproducible. Allocations are audited
  (`acc_audit_logs`).
- Posted journal lines are never touched. Items are written by a hook on the journal's draft -> posted transition, in
  the posting transaction (manual, mapped, tax, opening balance and legacy-import journals alike).
  Deliberate: if writing the items fails, the posting fails and rolls back, so the subledger never misses a posted
  line. A journal without lines on a subledger account costs one roles lookup and one query.
- FX revaluation journals (`FX_REVALUATION`, `FX_REVALUATION_REVERSAL`, `OpenItemService::EXCLUDED_SOURCE_TYPES`)
  never become open items: they restate a control account without a document or counterparty. Aging and Kartu
  Piutang/Utang stay in historical rupiah; the GL control balance at a month end where a revaluation is posted =
  subledger + the unrealised selisih kurs on that account (reversed on the first day of the next month). The doctor
  check `subledger_control` leaves those journals out of the ledger side, so it still reconciles.

## Settlement

- **By document reference** (`accounting.subledger.auto_allocate`, default on): when an item is posted, open opposite
  items of the same account, counterparty and `document_ref` are settled oldest first. Post the payment with the
  invoice number as `reference_no` and the invoice is settled.
- **Explicit**: `Accounting::openItems()->allocate($debitItemId, $creditItemId, $amount = null)` (null = the smaller
  open amount), `release($allocationId, $date = null)`; HTTP `POST open-items/allocations`,
  `POST open-items/allocations/{id}/release`.
- **Closed periods stay as reported**: an allocation's `effective_date` and a release's `released_on` never fall in a
  closed fiscal period (`acc_fiscal_periods.is_closed`); they are moved to the first day after the closed months
  (settling a December invoice in March after December was closed takes effect on the first open day, so the
  December aging that was reported does not change). This applies to user actions taken now: `allocate()`,
  `release()` and settlement triggered by `describe()` / `update()`. Allocations made when a journal is posted, by a
  reversal, or by `accounting:open-items:backfill` mirror posted journals and keep their real dates, so a backfill
  over a closed year reproduces that year's aging.
- **Due date and reference after posting**: `Accounting::openItems()->describe($journalId, ['due_date' => '2026-02-28',
  'document_ref' => 'INV-001'])` (all items of the journal) or `update($itemId, [...])`, HTTP `PATCH open-items/{id}`.
  A new reference triggers settlement by reference.
- **Reversals reopen items**: when a journal is reversed, every active allocation of its items is released on the
  reversal date (a bounced payment reopens the invoices it settled; a cancelled invoice returns its payment to
  "belum dialokasikan"), and each original item is settled against its mirror line.

```php
$invoice = Accounting::journal()->journalByMapping([... 'reference_no' => 'INV-001', 'items' => [
    ['mapping_key' => 'ar_d', 'amount' => '1110000', 'counterparty_type' => 'customer', 'counterparty_id' => '42'], ...]]);
Accounting::openItems()->describe($invoice->id, ['due_date' => '2026-02-28']);
// payment with reference_no INV-001 and the same counterparty settles it automatically
```

## Reports

| Report | PHP | HTTP (`Accounting.Receivables.View` / `Accounting.Payables.View`) |
|---|---|---|
| Umur Piutang / Umur Utang | `Accounting::subledger()->aging('receivable'\|'payable', $asOf, $filters, $buckets = null, $detail = false)` | `GET receivables/aging`, `GET payables/aging` (`as_of`, `buckets=30,60,90`, `detail`) |
| Kartu Piutang / Kartu Utang | `statementOfAccount($kind, $counterpartyId, $from, $to, $filters)` | `GET receivables/statement`, `GET payables/statement` (`counterparty_id`, `from`, `to`) |
| Open items | `items($kind, $filters)` (query) | `GET receivables/open-items`, `GET payables/open-items` (`status=open\|all`, paginated) |

- Filters: `entity_id`, `branch_id`, `account_id`, `counterparty_type`, `counterparty_id`. `format=csv` needs
  `Accounting.Reports.Export` too; CSV headers are Indonesian (`lang/id/subledger.php`).
- Aging buckets: `accounting.subledger.aging_buckets` (default `[30, 60, 90]` = Belum Jatuh Tempo, 1-30 hari, 31-60
  hari, 61-90 hari, > 90 hari) by days past `due_date`. Unallocated settlements are a separate column
  (`unapplied`, Pembayaran Belum Dialokasikan); `total` = charges - unapplied = the subledger balance.
- As of a past date, an allocation counts when its `effective_date` (the later of the two items' dates) is on or
  before the date and it was not released by then.
- Aging reads items and allocation totals in SQL (joined aggregate subqueries, streamed in chunks of 1,000), so the
  query size does not grow with the number of items (no `IN (...)` id lists, safe for the PostgreSQL bind limit).
- Counterparty names are the app's: the package returns `counterparty_type` / `counterparty_id`.

## Control account check and backfill

- `accounting:doctor` finding `subledger_control` (warning, never an error): per subledger account, the open items'
  net open amount must equal the account's posted balance. A difference means posted lines without items.
- `php artisan accounting:open-items:backfill [--from= --to= --dry-run --json --tenant=]` creates the missing items
  (journals in date order, reversals last), settles them by document reference (heuristic) and lists what stays
  open. Idempotent and resumable: a month at a time, one transaction per 200 journals, so memory stays flat on large
  ledgers (about 7 ms per journal on SQLite). `--summary` prints the count line only. `accounting:install` runs it up
  to `accounting.subledger.install_backfill_limit` pending journals (default 5000; `--skip-backfill` to skip). Run it
  once after upgrading to 5.1 and after mapping a further account to a subledger role. A
  4.x/5.0 ledger without counterparties gets items without a counterparty (reported as one group); allocate those
  explicitly.

## Permissions

`Accounting.Receivables.View`, `Accounting.Payables.View`, `Accounting.OpenItems.Allocate` (allocate, release,
`PATCH open-items/{id}`); config keys `permissions.receivables.view`, `permissions.payables.view`,
`permissions.open_items.allocate`. `accounting:install` syncs them.

## Tenancy and integrity

Both tables carry `tenant_id` (column tenancy scopes every query; unique key `(tenant_id, journal_entry_detail_id)`),
live on the transaction connection, and every write runs in a transaction with row locks on the items involved.
Money is bcmath decimal strings.
