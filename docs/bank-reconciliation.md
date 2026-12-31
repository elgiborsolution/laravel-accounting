# Rekonsiliasi bank (bank reconciliation, 5.1)

Statement import, matching statement lines to posted bank/cash journal lines, adjusting journals, Laporan
Rekonsiliasi Bank, close and (5.3) reopen. Gap inventory S4. AR/AP open items are in [subledger.md](subledger.md).

## Model

| Table | Model | Holds |
|---|---|---|
| `acc_bank_reconciliations` | `Subledger\BankReconciliation` | Session: one bank/cash account x statement period, `statement_closing_balance` (saldo menurut bank), `statement_opening_balance?`, `status` open/closed, `report_snapshot` (frozen at close). Periods of one account never overlap. Audited. |
| `acc_bank_statement_lines` | `Subledger\BankStatementLine` | Imported mutasi rekening: `line_date`, `description`, `reference`, signed `amount` (money in > 0, out < 0), `balance?`, `line_hash` (unique per account: dedupe), `match_id`, `journal_entry_id` (adjusting journal). |
| `acc_bank_matches` | `Subledger\BankMatch` | Match group (`auto`, `manual`, `adjustment`). Audited. |
| `acc_bank_match_lines` | `Subledger\BankMatchLine` | Book side: a posted journal line (`journal_entry_detail_id`, unique per tenant: reconciled at most once) with its signed movement (debit - credit). |

Posted journal lines are never changed; reconciliation state lives only in these tables. All carry `tenant_id`.

**Reconcilable accounts**: accounts mapped (any scope) to `accounting.bank_reconciliation.roles` (default `bank`,
`kas`, `kas_kecil`) or with `cash_flow_tag = cash`. 5.3: the rule is `Contracts\ReconcilableAccountPolicy`
(`accountIds(): array`, default `Support\Subledger\DefaultReconcilableAccountPolicy`); bind your own to change it:

```php
$this->app->bind(\ESolution\LaravelAccounting\Contracts\ReconcilableAccountPolicy::class, MyReconcilableAccounts::class);
```

Applies to new sessions only; existing sessions of an account the policy no longer lists keep working.

## Flow

```php
$rec = Accounting::bankReconciliation();
$session = $rec->create(['account_id' => Accounting::roles()->resolveOrFail('bank'), 'period_start' => '2026-01-01',
    'period_end' => '2026-01-31', 'statement_closing_balance' => '11334000.00']);
$rec->importFile($session->id, '/path/mutasi-januari.csv', 'default');   // or importLines($id, [['date', 'amount', ...]])
$rec->autoMatch($session->id);                                          // exact amount, date window, reference first
$rec->match($session->id, [$statementLineId], [$detailId1, $detailId2]);// manual 1:1, 1:n, n:1, n:n
$rec->adjust($session->id, $feeLineId, 'bank_charge');                  // adjusting journal through roles, matched
$rec->report($session->id);                                             // Laporan Rekonsiliasi Bank
$rec->close($session->id);                                              // difference must be 0; matches locked
```

### Statement import (CSV profiles)

`accounting.bank_reconciliation.profiles.<name>`:

| Key | Meaning |
|---|---|
| `columns` | `date`, `description`, `reference`, `balance` and either `debit` + `credit` or `amount`; header names (case-insensitive) or 0-based indexes |
| `amount` | `debit_credit` (two columns; `debit_is_outflow` true = the bank's view, debit is money out) or `signed` (one column: leading `-`, `(...)`, trailing `DB`/`D` = out, `CR`/`K` = in) |
| `decimal` | `comma` = Indonesian `1.234.567,89`; `dot` = `1,234,567.89`; thousands separators are checked, not guessed |
| `date_format` | PHP format, e.g. `d/m/Y` (strict: 31/02 is refused) |
| `delimiter`, `skip_rows` | separator (`;` for Excel with an Indonesian locale); preamble rows before the header |

Shipped profiles: `default` (Tanggal, Keterangan, Referensi, Debit, Kredit, Saldo; `d/m/Y`; comma decimals) and `signed`
(date, description, reference, amount, balance; `Y-m-d`; dot decimals). Add one per bank export in your config.
Invalid rows are all reported (`rows.<line>`), lines outside the session period are refused, and nothing is stored
unless the whole file is valid.

- **Encoding**: UTF-8 is read as is; anything else is converted from Windows-1252 (Excel's default export). A file
  that is neither (bytes undefined in Windows-1252) is refused with 422 on `file`.
- **Sign markers in `debit_credit` mode**: the column decides the direction, so a cell with `-`, `+`, `(...)` or a
  `CR`/`DB`/`K`/`D` suffix is ambiguous and refused (`rows.<line>`); use the `signed` mode for such exports.
- **Dedupe**: `sha256(account, date, amount, description, reference, balance, occurrence in the file)`. Two identical
  fees on one day in one file stay two lines. When a line's hash already exists: with a running balance it is the
  same line and is skipped (`duplicates`); without one it is only probably the same, so it is skipped but returned in
  `possible_duplicates` ("Kemungkinan duplikat", with its file line) for review. Re-import with
  `allow_duplicates: [<line>, ...]` (`importFile($id, $file, $profile, [2, 5])`) to store the confirmed ones.

### Matching

- **Auto** (`autoMatch`): one statement line to one unreconciled book line with exactly the same signed amount, dated
  within `match_window_days` (default 3) of each other; pairs whose statement reference/description contains the
  journal's `reference_no` or `journal_no` win, then the smallest date gap.
- **Manual** (`match`): any statement lines of the session with any posted, unreconciled lines of the account dated
  up to the period end, when the signed totals are equal (at least two lines; book-only groups summing to zero, e.g.
  a journal and its reversal, are allowed). `unmatch($id, $matchId)` while the session is open.
- Book lines dated after `period_end` belong to the next session.

### Adjusting journals

`adjust($sessionId, $statementLineId, $type, ['entity_id'?, 'branch_id'?, 'description'?])` posts a manual journal on
the statement date against the bank account, with the contra account from the type's role, then matches it:

| Type (`accounting.bank_reconciliation.adjustments`) | Direction | Contra role |
|---|---|---|
| `bank_charge` (biaya administrasi bank) | out | `beban_administrasi_bank` |
| `interest_income` (pendapatan bunga / jasa giro) | in | `pendapatan_bunga` |
| `interest_tax` (PPh final Pasal 4 ayat 2 atas bunga, withheld by the bank) | out | `beban_pph_final` |

Add types (e.g. `'interest_expense' => ['role' => 'beban_bunga', 'direction' => 'out']`). Journals carry
`source_type = bank_reconciliation`, `source_id` = statement line, idempotency key `bank-reconciliation:<line id>`
(5.4: `bank-reconciliation:<line id>:<n>` for the n-th attempt after earlier adjusting journals of the line were
reversed, so a fresh adjustment posts while a retry of the same attempt stays idempotent).
**Period close applies**: a closed month refuses the journal (422 `trx_date`, the soft-close permission rules of
`JournalService`), and nothing is matched.

### Laporan Rekonsiliasi Bank

```
Saldo menurut bank                                   statement_balance
  + setoran dalam perjalanan                         deposits_in_transit   (unreconciled book debits)
  - cek/transfer beredar                             outstanding_payments  (unreconciled book credits)
= Saldo bank setelah penyesuaian                     adjusted_bank_balance
Saldo menurut buku                                   book_balance          (all posted lines up to period_end)
  + penerimaan di bank belum dicatat                 unrecorded_credits    (unmatched statement money in)
  - pengeluaran di bank belum dicatat                unrecorded_debits     (unmatched statement money out)
= Saldo buku setelah penyesuaian                     adjusted_book_balance
Selisih                                              difference            (0 = reconciled)
```

With `outstanding_book_lines` and `unmatched_statement_lines`. Outstanding book lines start at the account's first
session (`period_start` of the earliest session is the cut-over: older lines are taken as reconciled) and count
only matches of sessions ending on or before this one. `close()` requires `difference = 0`, freezes the report
(`report_snapshot`) and locks the session: import, match, unmatch, adjust and close then answer 409
`ACCOUNTING_SUBLEDGER_STATE`.

### Reopen (5.3)

```php
$rec->reopen($session->id, 'Mutasi bank terlambat diterima', $userId = null); // $userId default: the acting user
$rec->reopenHistory($session->id);                                          // newest first
```

Puts a closed session back to `open`: matches are kept (unmatch, match, adjust and close work again), `closed_at` /
`closed_by` / `report_snapshot` are cleared and the report is live again. One row goes to
`acc_bank_reconciliation_reopen_histories` (`Subledger\BankReconciliationReopenHistory`, per tenant, append-only, same
transaction): `reconciliation_id`, `account_id`, period, `closed_at` / `closed_by` of the close it undid,
`reopened_at`, `reopened_by`, `reason`, and the frozen `report_snapshot`. Event `BankReconciliationReopened`
(`reconciliation`, `history`, `userId`, `tenantId`; after commit).

Refused (409, a `SubledgerStateException` subclass `BankReconciliationReopenException` with its own `code`; nothing
written):

| `code` | When |
|---|---|
| `ACCOUNTING_BANK_RECONCILIATION_NOT_CLOSED` | the session is open |
| `ACCOUNTING_BANK_RECONCILIATION_NOT_LATEST` | the account has a later session (open or closed): only the latest closed session can be reopened, because later sessions' outstanding items build on its matches |
| `ACCOUNTING_BANK_RECONCILIATION_PERIOD_CLOSED` | the session's `period_end` lies in a closed (hard-closed) fiscal month: reopen the month first (soft-closed months do not block) |

While a reopened session is open, `create()` refuses a later session of the same account (409
`ACCOUNTING_BANK_RECONCILIATION_EARLIER_REOPENED`): close the reopened one first, so no later report is frozen on top of
matches that may still change. An earlier session that is merely open (never reopened, e.g. a migrated historic
session that does not balance) does not block, as in 5.1/5.2. `create()` and `reopen()` lock every session row of
the account before checking, so a concurrent create and reopen cannot both pass.

An explicit `$userId` longer than 64 characters answers 422 on `user_id`. `reason` is **required** (1 to 1000 characters, 422 on `reason`), unlike the optional reason of a month reopen: a
closed Laporan Rekonsiliasi Bank is evidence an auditor may already hold, and the history row is its only trace.
If the history table is not migrated in the tenant the reopen is refused (409 `ACCOUNTING_SUBLEDGER_STATE`) rather
than losing the frozen report. Posted journals are not touched, so `JournalGuard`s, the doctor and combined reports
are unaffected.

### Correcting statement lines and the statement balance (5.4)

```php
$rec->updateLine($session->id, $lineId, ['date' => '2026-01-08', 'amount' => '-5000', 'description' => 'Biaya admin', 'reference' => 'ADM']);
$rec->deleteLine($session->id, $lineId);
$rec->updateStatementBalance($session->id, ['statement_closing_balance' => '11334000.00']); // and/or statement_opening_balance (null clears)
```

For a mistyped manual import, a wrong file row or a corrected saldo menurut bank while the session is **open**
(including a reopened one). `updateLine()` takes any of `date` (Y-m-d inside the period), `description` (max 500),
`amount` (signed, non-zero), `reference` (max 100) and `balance` (the running balance printed by the bank; null
clears it); empty text becomes null. Fix `balance` together with `amount` when the bank's running balance was
mistyped too: it is part of the dedupe key (a line with a balance is a certain duplicate on re-import, one without
only a probable one), so a stale balance would stop the corrected file row from being recognised.

The dedupe hash is recomputed as if the corrected row had been imported (the next free occurrence number), so
re-importing the corrected row is caught as a duplicate and a correction into a copy of another line keeps both.
The line's first import hash is kept in `original_hash` (5.4 migration, rerun-safe) and checked on import too, so
re-importing the **original** file still skips the row that was corrected instead of adding the uncorrected copy
back. Before that migration runs, corrections work but keep no such tombstone. `deleteLine()` keeps no tombstone:
deleting is for lines that should not exist in this session (a manual typo, a row of another account); re-importing
the same file row adds it again.

Refused (409, `BankStatementLineException`, a `SubledgerStateException`; nothing written):

| `code` | When |
|---|---|
| `ACCOUNTING_BANK_RECONCILIATION_CLOSED` | the session is closed (reopen it first); also for `updateStatementBalance()` |
| `ACCOUNTING_BANK_STATEMENT_LINE_MATCHED` | the line is matched: `unmatch()` first |
| `ACCOUNTING_BANK_STATEMENT_LINE_ADJUSTED` | the line has an adjusting journal that is not reversed (even after unmatching it): unmatch, `Accounting::journal()->reverse()` the adjusting journal, then correct or delete the line (a correction clears the link to the reversed journal) |

**Zero amounts stay refused** (422 `amount`), as on import: a statement line without a movement changes neither
saldo menurut bank nor the books and has nothing to match, so it would only sit in the unmatched list. Banks'
zero-value information rows (balance notices) are dropped at import for the same reason.

Audit: corrections and deletions write `acc_audit_logs` (`updated` with the changed fields before/after, `deleted`
with the row), `user_id` = `Accounting::actingAs()` key or `auth()->id()`; statement lines are not otherwise audited
(imports would write a row per line). The session balance change is audited by the session model.

## HTTP

| Method | Path | Permission |
|---|---|---|
| GET | `bank-reconciliations` (`account_id`, `status`), `bank-reconciliations/{id}`, `bank-reconciliations/{id}/report` (`format=csv` + `Accounting.Reports.Export`) | `Accounting.BankReconciliations.View` |
| POST | `bank-reconciliations`, `bank-reconciliations/{id}/statement-lines` (`file` + `profile`, or `lines[]`) | `Accounting.BankReconciliations.Create` |
| POST / DELETE | `bank-reconciliations/{id}/auto-match`, `.../matches`, DELETE `.../matches/{matchId}` | `Accounting.BankReconciliations.Match` |
| POST | `bank-reconciliations/{id}/adjustments` | `Accounting.BankReconciliations.Match` + `Accounting.Journals.Create` |
| POST | `bank-reconciliations/{id}/close` | `Accounting.BankReconciliations.Close` |
| POST | `bank-reconciliations/{id}/reopen` (`reason` required, max 1000) | `Accounting.BankReconciliations.Reopen` (5.3) |
| PATCH | `bank-reconciliations/{id}` (`statement_closing_balance`, `statement_opening_balance`) | `Accounting.BankReconciliations.Update` (5.4) |
| PUT / DELETE | `bank-reconciliations/{id}/statement-lines/{lineId}` (PUT: any of `date`, `amount`, `description`, `reference`, `balance`) | `Accounting.BankReconciliations.Update` (5.4) |

## Migrating toko-bengkel off its reconciliation columns

toko-bengkel (`api/database/migrations/tenant/2026_09_16_1000*`) keeps sessions in `reconciliation_sessions`,
statement rows in `reconciliation_bank_statements`, matches in `reconciliation_match_groups` /
`reconciliation_match_lines`, and adds `is_reconciled`, `is_locked`, `reconciliation_session_id`,
`reconciliation_match_group_id`, `reconciliation_category`, `reconciliation_notes` to `acc_journal_entry_details`
(`2026_09_16_100005`). Since 5.0 the MySQL/PostgreSQL ledger triggers refuse every UPDATE of a posted journal line,
so those columns can no longer be written on posted lines; 5.1 keeps the same facts outside the ledger:

| toko-bengkel | 5.1 |
|---|---|
| `reconciliation_sessions` (type bank/kas, account_id, start/end_date, end_external_balance, status) | `acc_bank_reconciliations` (`account_id`, `period_start`/`period_end`, `statement_closing_balance` = `end_external_balance`, `statement_opening_balance` = `start_external_balance`); `completed` -> `close()`, `draft`/`running` -> open; `cancelled` -> not migrated |
| `reconciliation_bank_statements` (trx_date, description, reference_no, direction, amount, running_balance, hash_baris) | `acc_bank_statement_lines` via `importLines()`: `amount` = `direction == 'in' ? amount : -amount`, `balance` = `running_balance`; the package recomputes the hash |
| `reconciliation_match_groups` + `reconciliation_match_lines` (line_type book/external) | `match($sessionId, $statementLineIds, $journalEntryDetailIds)` per group (book lines = `acc_journal_entry_details_id`, external = mapped statement line ids) |
| `acc_journal_entry_details.is_reconciled` | the line exists in `acc_bank_match_lines` |
| `.is_locked` | its match belongs to a `closed` session |
| reopening a completed session | `reopen($sessionId, $reason)` (5.3): latest closed session of the account only, history in `acc_bank_reconciliation_reopen_histories` |
| editing / deleting a statement row, changing `end_external_balance` of a draft session | `updateLine()` / `deleteLine()` (unmatched lines) and `updateStatementBalance()` (5.4), open sessions only |
| `.reconciliation_session_id` / `.reconciliation_match_group_id` | `acc_bank_match_lines.reconciliation_id` / `.match_id` |
| `.reconciliation_category` / `.reconciliation_notes`, statement `category` / `contra_account_id` | adjustment `type` (config `adjustments`, add the shop's categories with their roles) and the adjusting journal; free-text notes stay in an app table keyed by `match_id` |
| kas sessions with `cash_denominations` | the kas account is reconcilable (role `kas`); the physical count stays app-side, entered as the session's `statement_closing_balance` |

Steps (per tenant, `TenantResolver::runAs()` / `--tenant`):

1. Upgrade to 5.1 and `php artisan migrate`.
2. For each non-cancelled session ordered by `start_date`: `create()`, then `importLines()` with its statement rows
   keyed by their old id (`[$old->id => [...]]`): the returned `lines` are keyed the same way, so the old id -> new id
   map comes from the keys, never from positions (rows skipped as duplicates are absent from it; look those up by
   `hash_baris` / the (date, amount, description, reference) tuple in the earlier session). Pass every old id as
   `allow_duplicates`: historic rows were already deduped by toko-bengkel. Then one `match()` per match group, then
   `close()` the completed ones; a historic session that does not balance stays open and shows its difference.
   - `start_date` null: use the earliest statement `trx_date` of the session (or `end_date` when it has none).
   - Overlapping sessions on one account: 5.1 refuses overlaps; start the later one at the previous `end_date` + 1
     day and move its rows dated before that into the previous session.
   - Statement rows outside the session dates are refused by `importLines()`: widen the session period to cover
     them, or move them to the session that covers their date.
3. Switch reads: `is_reconciled` -> `whereIn('id', BankMatchLine::query()->select('journal_entry_detail_id'))`; the
   reconciliation screens read `report()` / `bookLines()`.
4. Verify per account that the closed sessions' `report_snapshot.difference` is 0 and the counts of reconciled lines
   match, then drop the six columns in a toko-bengkel migration and run `php artisan accounting:doctor`.
