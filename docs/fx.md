# Kurs dan selisih kurs (foreign exchange, 5.1)

PSAK 221 (ex-PSAK 10, *Pengaruh Perubahan Kurs Valuta Asing*); compliance reference §1.1, §5.3. Gap inventory C1-C3.

## Kurs (exchange rates)

`acc_exchange_rates` (master connection, audited): `currency_code`, `rate_date`, `rate` (base-currency units per 1 unit,
decimal(18,6)), `source`, `reference`. One row per tenant x currency x source x date.

| `source` | Meaning | Use |
|---|---|---|
| `bi_kurs_transaksi` | Kurs transaksi Bank Indonesia (kurs tengah) | Default closing rate of the revaluation |
| `bi_jisdor` | JISDOR (USD/IDR) | Closing rate when configured |
| `kmk_pajak` | Kurs pajak, weekly KMK (Wednesday to Tuesday) | **Tax lines** (UU PPN Ps. 8A, UU PPh Ps. 6) |
| `bank`, `manual` | Bank / hand-entered rate | Settlements, special cases |

```php
$rates = Accounting::exchangeRates();
$rates->rateFor('USD', '2026-03-10', 'kmk_pajak');   // "15500.000000"; IDR = 1; ExchangeRateNotFoundException (422)
$rates->convert('1000', 'USD', '2026-03-10', 'bi_kurs_transaksi');  // money.scale, same arithmetic as journal lines
$rates->taxBase('1000.50', 'USD', '2026-03-10');     // whole rupiah at the KMK rate (accounting.tax.rounding)
```

A date without a rate takes the **nearest earlier rate of the same source**, at most `accounting.fx.max_rate_age_days`
(default 7: weekends and the weekly KMK) old; another source never substitutes. Tax amounts: convert the foreign DPP or
gross with `taxBase()` and give the rupiah figure to `Tax::ppn()` / `Tax::withholding()` / `taxPosting()`. The 5.0 tax
calculator itself has no currency handling (it takes rupiah); nothing there changed.

API: `GET exchange-rates` (`currency_code`, `source`, `from`, `to`), `GET exchange-rates/lookup?currency_code=&date=&source=`,
`POST exchange-rates`, `PUT/PATCH exchange-rates/{id}` (`rate`, `reference`), `DELETE exchange-rates/{id}`; permissions
`Accounting.ExchangeRates.{View,Create,Edit,Delete}`.

## Akun moneter (monetary accounts)

Only monetary items are revalued (PSAK 221.16: money and amounts to be received or paid in a fixed number of currency
units). Column `acc_accounts.is_monetary` (nullable boolean, asset/liability accounts only, not structural):

- `true` / `false`: explicit;
- `null` (default): monetary when `cash_flow_tag` is one of `cash`, `receivables`, `other_current_assets`, `deposits`,
  `payables`, `accruals`, `other_current_liabilities`, `borrowings`, `lease_liabilities`
  (`FxRevaluationService::MONETARY_TAGS`). Advances, prepayments, inventories, fixed assets, contract liabilities and
  equity keep their historical rate.

Chosen over a pure classification rule so existing 5.0 charts work without a data migration while any account can be
overridden (`PUT accounts/{id}` with `is_monetary`).

## Selisih kurs belum direalisasi (unrealised, month end)

```bash
php artisan accounting:fx-revalue --period=2026-03 [--entity=PT-A] [--branch=JKT] [--source=bi_jisdor] [--dry-run] [--redo] [--tenant=ID]
```
`POST fx/revaluations {period, entity_id?, branch_id?, source?, dry_run?, redo?}` (`Accounting.Fx.Revalue`), or
`Accounting::fx()->revalue('2026-03', [...])`.

For each entity x branch (branch only while the `branch` dimension is enabled; absent = every one with foreign-currency
lines; `null` = journals without one) and each monetary
account x currency: foreign balance = sum of `debit_foreign - credit_foreign` up to the month end; booked = sum of the
base `debit - credit` of the lines in that currency; revalued = foreign x closing rate (`revaluation_source` on the last
day, nearest earlier rate); difference = revalued - booked.

- One `FX_REVALUATION` journal per entity x branch (header `entity_id` / `branch_id`, so each branch stays balanced)
  on the last day of the month: each difference on its account, the net on the role
  **`laba_rugi_selisih_kurs_belum_direalisasi`** (Laba (Rugi) Selisih Kurs Belum Direalisasi; net gain credit, net
  loss debit). Lines are in the base currency.
- One `FX_REVALUATION_REVERSAL` journal on the first day of the next month reverses it in full (separate journal, so a
  redo can reverse both). The next month therefore again revalues the historical amounts (reversal method).
- Idempotent per month x entity x branch (`source_id` `YYYY-MM|entity|branch`): same figures = `unchanged` (nothing written); other figures (late postings, a changed
  rate) = 409 `FX_REVALUATION_OUTDATED` unless `redo`, which reverses the posted pair on their own dates and posts again.
  A revaluation reversed by hand: the next run reverses its leftover auto-reversal and posts again.
- A closed month = 409 `ACCOUNTING_PERIOD_LOCKED`; so is a closed (or, without `Accounting.Periods.PostSoftClosed`,
  soft-closed) next month, which must take the reversal (nothing is posted). Missing rates = 422
  `EXCHANGE_RATE_NOT_FOUND` listing every currency. The period row lock serializes concurrent runs.
- Both source types are reserved (`JournalService::RESERVED_SOURCE_TYPES`): callers cannot post them.
- **Residuals**: a foreign balance of zero with a base amount left (a settlement booked at another rate without
  `settlementLines()`) is a *realised* difference. It is not revalued (an unrealised entry would repeat every month);
  the result lists it under `residuals` and the command prints a warning. Clear it once with a journal whose line on
  that account keeps the currency with `amount_foreign` `0` and the residual as explicit `amount` (any `exchange_rate`
  > 0; amount_foreign 0 is accepted only with an explicit amount and only in `journalManual()` / manual API journals,
  never in `journalByMapping()`), against the `laba_rugi_selisih_kurs_direalisasi`
  role, e.g. for a residual `booked` -1000000.00 (credit) on a USD receivable (realised gain):
  `['account_id' => $receivable, 'type' => 'D', 'currency_code' => 'USD', 'exchange_rate' => '16000', 'amount_foreign' => '0', 'amount' => '1000000']`
  plus `['account_id' => $realised, 'type' => 'K', 'amount' => '1000000']`. The pair then nets to zero in base and
  foreign, and the warning is gone. (A base-currency line without `currency_code` does not clear it: residuals are per
  currency.)

## Selisih kurs direalisasi (realised, settlement)

```php
$result = Accounting::fx()->settlementLines([
    'currency_code' => 'USD', 'amount_foreign' => '1000', 'booked_rate' => '15000', 'settlement_rate' => '16200',
    'settled_account_id' => $receivableId, 'cash_account_id' => $bankUsdId, 'side' => 'receivable', // or payable
]);
Accounting::journal()->journalManual(['trx_date' => '2026-04-05', 'details' => $result['lines'], 'idempotency_key' => 'receipt:42']);
// $result['difference'] = "1200000.00" (gain > 0, loss < 0)
```

Lines: the settled account at the booked rate and the cash/bank account at the settlement rate (both with
`currency_code` / `exchange_rate` / `amount_foreign`, so the foreign balance clears), and the difference on the role
**`laba_rugi_selisih_kurs_direalisasi`** (Laba (Rugi) Selisih Kurs Direalisasi). `entity_id` / `branch_id` in the input
select role overrides.

## Roles and accounts

Both roles are in every template (accounts 7110 / 7111 under Pendapatan Lain-lain, `cash_flow_tag` `fx`, type
`other_income`; a loss shows as a negative other income, "Laba (Rugi)") and not required, so existing doctor runs stay
green. Existing 5.0 installs: `php artisan accounting:install` (as in UPGRADE.md; also syncs permissions) or
`accounting:coa:seed` adds the accounts and roles (both insert-missing). 4.x charts: `accounting:coa:migrate` inserts
the two template accounts and maps the roles (like the `TAX_*` roles). Which role for which flow:

| Flow | Role(s) |
|---|---|
| `accounting:fx-revalue` / `revalue()` (unrealised, auto-reversed) | `laba_rugi_selisih_kurs_belum_direalisasi` |
| `settlementLines()` (realised on settlement), booking a residual | `laba_rugi_selisih_kurs_direalisasi` |
| App services / manual journals that post exchange gains and losses themselves (5.0, unchanged) | `laba_selisih_kurs` / `rugi_selisih_kurs` |

The package never posts to the 5.0 pair; keep using it only where your app already does.

## Per-currency scale (C3)

Deferred. Amount columns are decimal(18,2) and `money.scale` is global; rounding IDR documents to 0 decimals per currency
would change journal-line arithmetic (`amount = round(amount_foreign x rate, 2)`) and idempotency hashes of 5.0 data.
Round document totals in the app before posting; tax amounts are already whole rupiah.
