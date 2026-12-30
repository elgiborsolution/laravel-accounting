# Anggaran (budgets, 5.1)

Gap inventory S3. Financia's `budget` / `budget_detail` (fiscal year x account x month) is the behavioural reference.

## Data

- `acc_budgets`: `fiscal_year` (months from `accounting.fiscal.start_month`), `name`, `version`, `entity_id?`,
  `branch_id?`, `status` (`draft` -> `approved` -> `locked`), `notes`, `approved_by`, `approved_at`, `locked_at`. Unique
  per tenant x year x entity x branch x name x version (no entity / branch is stored as `''`, returned as null), so
  another entity's budget of the same name starts at version 1; a concurrent duplicate answers 409
  `BUDGET_VERSION_CONFLICT` (retry). Audited (`acc_audit_logs`).
- `acc_budget_lines`: `account_id` (postable account), `period` 1..12 (month of the fiscal year), `project_id?`,
  `cost_center_id?`, `amount` in the account's **normal-balance direction** (revenue and expense budgets are positive).

Actuals per account: a line with a project / cost centre gets the actuals of exactly those dimensions; the account's
line without dimensions gets the rest (account total minus the dimensioned actuals). Without such a line, the rest is
shown as an extra row with `is_remainder: true` and a zero budget. Every account's rows therefore add up to its ledger
movement and the report totals equal the profit or loss. Dimensioned lines of one account must therefore not overlap:
(P1, C1) next to (P1, no cost centre), or (P1, -) next to (-, C1), is refused with 422 `lines.N` (`budgets.errors.overlap`);
use disjoint combinations and the line without dimensions for the rest.

## Lifecycle

Only drafts are edited, re-lined or deleted (409 `BUDGET_STATUS_INVALID` otherwise). `approve` (records the user)
needs `Accounting.Budgets.Approve`, as does `lock`. A change after approval is a **new version**: copy the budget with the
same year and name (version + 1). No approval-flow contract exists in the package (journals only have
`JournalApprovalGate`), so approval is a status plus permission.

## Lines

```php
Accounting::budgets()->create(['fiscal_year' => 2027, 'name' => 'Anggaran 2027', 'entity_id' => 'PT-A', 'lines' => [
    ['account_code' => '4101', 'annual' => '1200000000'],                          // spread evenly
    ['account_code' => '6201', 'amounts' => array_fill(0, 12, '100000000')],      // per month
    ['account_code' => '6215', 'annual' => '60000000', 'spread' => 'pattern', 'pattern' => [1,1,1,1,1,2,2,1,1,1,1,3]],
    ['account_code' => '6299', 'project_id' => 'PRJ-1', 'annual' => '12000000'],
]]);
```
Rounding remainders go to the last month that gets an amount. `replaceLines($id, $lines)` replaces all lines.

## Copy

- `copyFromBudget($id, ['fiscal_year', 'name', 'adjust_percent'?])`: lines x (1 + adjust_percent / 100).
- `copyFromActuals($sourceYear, ['fiscal_year', 'name', 'adjust_percent'?, 'entity_id'?, 'branch_id'?, 'include_balance_sheet'?])`:
  posted monthly movements of the source year (closing and opening-balance journals excluded), P&L accounts unless
  `include_balance_sheet`.

API: `POST budgets/copy {source: budget|actuals, source_budget_id | source_fiscal_year, fiscal_year, name, adjust_percent?}`.

## CSV

`GET budgets/{id}/export`, `POST budgets/{id}/import` (file): columns `account_code, project_id, cost_center_id, m01..m12`
(months of the fiscal year; plain amounts with a dot decimal point, no thousands separators; empty = 0). Import
replaces the draft's lines; errors are keyed `lines.{file line}`.

## Laporan Anggaran vs Realisasi

`GET budgets/{id}/report?period=1..12&include_balance_sheet=&format=json|csv` or `Accounting::budgets()->report($id, $period)`.
Per budget line group: `budget_period`, `actual_period`, `variance_period`, `variance_period_percent`, `budget_ytd`,
`actual_ytd`, `variance_ytd`, `variance_ytd_percent`, `budget_annual`, `favourable` (revenue above / expense below
budget; null for balance-sheet lines). Variance = actual - budget; % of budget, null when the budget is 0. Actuals are
posted movements (statement totals, `acc_daily_balances` when the filters allow), closing and opening-balance journals
excluded, filtered by the budget's entity / branch and the line's project / cost centre. P&L accounts with actuals and
no budget line are listed with a zero budget. Totals per element and `laba_rugi` (revenue - expense). Balance-sheet
lines (budgeted movements) only with `include_balance_sheet`.

## Routes and permissions

| Method | Path | Permission |
|---|---|---|
| GET | `budgets`, `budgets/{id}`, `budgets/{id}/report`, `budgets/{id}/export` | `Accounting.Budgets.View` |
| POST | `budgets`, `budgets/copy` | `Accounting.Budgets.Create` |
| PUT/PATCH | `budgets/{id}`; PUT `budgets/{id}/lines`; POST `budgets/{id}/import` | `Accounting.Budgets.Edit` |
| POST | `budgets/{id}/approve`, `budgets/{id}/lock` | `Accounting.Budgets.Approve` |
| DELETE | `budgets/{id}` | `Accounting.Budgets.Delete` |
