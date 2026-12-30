# Aset tetap dan aset takberwujud (fixed assets)

Since 5.1. Facade `Accounting::fixedAssets()` (`FixedAssetService`), routes under `api/accounting/fixed-asset-categories`
and `api/accounting/fixed-assets`, command `accounting:depreciate`. Commercial accounting follows SAK (PSAK 216 Aset
Tetap, PSAK 238 Aset Takberwujud); fiscal depreciation follows UU PPh Pasal 11 / 11A as amended by UU HPP and
**PMK 72/2023** (Penyusutan Harta Berwujud dan/atau Amortisasi Harta Tak Berwujud untuk Keperluan Perpajakan).

## Data

| Table | Holds |
|---|---|
| `acc_fixed_asset_categories` | Defaults for new assets (method, useful life, declining rate, fiscal group and method) and optional accounts |
| `acc_fixed_assets` | The register: category, code, name, `entity_id` / `branch_id`, acquisition date and cost, residual value, commercial method and life, fiscal group / method / longer life, `opening_period`, disposal data |
| `acc_fixed_asset_depreciations` | One row per posted depreciation: asset x period (`YYYY-MM`), amount, journal. Unique per tenant x asset x period |

Every table has `tenant_id` (column tenancy, `tenant_id` = `''` in connection mode) and lives on the transaction
connection with the journals. Categories and assets are audited (`acc_audit_logs`). Once an asset has a posted
depreciation or is disposed, its acquisition and depreciation fields are locked (409 `ACCOUNTING_STRUCTURE_LOCKED`);
only code, name and description change. A change in estimate (useful life / residual, PSAK 216) after posting is not
supported yet: reverse the postings first, or dispose and re-register. An asset that was never depreciated can be deleted; a category only without assets.

## Accounts and roles

Each posting takes the account from the category, or from the account role when the category leaves it empty
(resolved with the asset's `entity_id` / `branch_id` overrides):

| Account | Aset tetap (tangible) | Aset takberwujud (fiscal group `takberwujud_*`) |
|---|---|---|
| Asset (cost) | `aset_tetap` | `aset_takberwujud` (new in 5.1) |
| Accumulated | `akumulasi_penyusutan` | `akumulasi_amortisasi` (new in 5.1) |
| Expense | `beban_penyusutan` | `beban_amortisasi` |
| Disposal gain / loss | `laba_pelepasan_aset_tetap` / `rugi_pelepasan_aset_tetap` | same |

At the first posting the asset and accumulated accounts are stored on the asset, and every depreciation row stores
the expense and accumulated account it posted to; later postings and the disposal use these stored accounts, so a
later role re-mapping never splits an asset's balances. A category's asset / accumulated accounts cannot change
(409) while any of its assets has a posting, an `opening_period` (opening accumulated depreciation) or is disposed; the expense account may change (future postings only).

The two new roles are optional (not required: the doctor does not flag them) and map to template accounts 1205 Aset
Takberwujud and 1206 Akumulasi Amortisasi Aset Takberwujud in every template. Existing 5.0 ledgers get them with
`php artisan accounting:install` (as in UPGRADE.md; also syncs permissions) or `accounting:coa:seed` (both
insert-missing), or map them with `PUT account-roles/{role}`; 4.x charts have no intangible accounts and
`accounting:coa:migrate` does not add them, so map them yourself before registering intangibles. Gains and losses keep the two 5.0 roles (pendapatan
lain-lain vs beban lain-lain under SAK) instead of a single combined role.

Use one category per asset class with its own accounts, e.g. Kendaraan: asset 120103 Kendaraan, accumulated 120203
Akumulasi Penyusutan Kendaraan. The acquisition itself is a normal purchase journal (e.g.
`Accounting::taxPosting()->purchaseWithPpn([... 'cost_account_id' => <asset account>])`); the module does not post it.

## Fiscal groups (PMK 72/2023)

| `fiscal_group` | Useful life | Garis lurus | Saldo menurun | Source |
|---|---|---|---|---|
| `bukan_bangunan_1` | 4 tahun (48 bulan) | 25% | 50% | PMK 72/2023 Ps. 2(3); UU PPh Ps. 11(6) |
| `bukan_bangunan_2` | 8 tahun | 12,5% | 25% | idem |
| `bukan_bangunan_3` | 16 tahun | 6,25% | 12,5% | idem (default group for asset types not listed, Ps. 4) |
| `bukan_bangunan_4` | 20 tahun | 5% | 10% | idem |
| `bangunan_permanen` | 20 tahun, or the longer actual life per the books | 5% | not allowed | Ps. 2(2), 6(1)-(2); UU PPh Ps. 11(6a) |
| `bangunan_tidak_permanen` | 10 tahun | 10% | not allowed | Ps. 2(2), 6(1) |
| `tanah` | not depreciated | | | Ps. 2(1); UU PPh Ps. 11(1) |
| `takberwujud_1` ... `takberwujud_4` | 4 / 8 / 16 / 20 tahun; group 4 or the longer actual life when > 20 years | as above | as above | Ps. 9(3)-(4); UU PPh Ps. 11A(2), (2a) |

- Fiscal depreciation starts in the **month of acquisition** (month the cost is paid; month of completion for
  assets under construction), PMK 72/2023 Ps. 5(1), Ps. 9(2). Enter that date as `acquisition_date`. The DJP-approved
  later start (month first used / production starts, Ps. 5(1)b) is not modelled.
- Declining balance: annual rate x book value at the start of the fiscal year, prorated by months in the
  acquisition year; the book value left at the end of the useful life is depreciated at once ("pada akhir masa
  manfaat nilai sisa buku disusutkan sekaligus", Ps. 2(2), Ps. 9(1)).
- `fiscal_useful_life_months` (longer actual life) is accepted only for `bangunan_permanen` and `takberwujud_4`,
  must exceed 240 months and uses straight-line (consistently, "taat asas").
- Buildings always use straight-line; a fiscal residual value is never used.
- Not modelled: special software rules (Ps. 10-11), biaya pendirian, units-of-production for mining rights (UU PPh
  Ps. 11A(3)-(5)), the pre-2022 building transition (Ps. 6(3)-(5)), and the Ps. 4(3) transfers without loss.

Official text: <https://jdih.kemenkeu.go.id/dok/pmk-72-tahun-2023/overview>,
<https://peraturan.go.id/files/permenkeu-no-72-tahun-2023.pdf> (in force 17 July 2023, repealing PMK 248/2008,
249/2008 and 96/2009). Compliance reference §3.7.

## Schedules

`DepreciationCalculator::schedule()` (bcmath, money scale 2) returns `YYYY-MM => amount`:

- **straight_line**: (cost - residual) in equal monthly parts with cumulative rounding: month *m* books
  round(base x m / life) - round(base x (m-1) / life), so the parts add up to the base exactly.
- **declining_balance**: as the fiscal rule above, on cost with the residual as a floor. Default annual rate =
  2 x 12 / life months (double declining); `declining_rate` (annual %) overrides it on the category or asset.
- **none**: not depreciated (assets under construction; land always: fiscal group `tanah` forces `none`, another
  method is refused).

Fiscal year boundaries follow `accounting.fiscal.start_month`.

Commercial start (`accounting.fixed_assets.commercial_convention`, env `ACCOUNTING_FIXED_ASSETS_CONVENTION`):
`full_month` (default; the acquisition month, same as the fiscal rule), `next_month`, `mid_month` (acquired on day
1-15: that month, else the next). The convention applies to the first month only: there is never commercial
depreciation in the month of disposal, whatever the convention. Fiscal always starts in the acquisition month.

Worked example (tests `FixedAssetsTest`), cost Rp100.000.000 acquired April 2026, fiscal saldo menurun kelompok 1:
2026 37.500.000 (100 jt x 50% x 9/12), 2027 31.250.000, 2028 15.625.000, 2029 7.812.500, 2030 976.562,50 + the
remaining 6.835.937,50 in March 2030 = 7.812.500; total 100.000.000.

## Monthly run

```php
Accounting::fixedAssets()->depreciate('2026-03', ['entity_id' => 'PT-1', 'dry_run' => true]);
```

```bash
php artisan accounting:depreciate --period=2026-03 [--entity=] [--branch=] [--tenant=] [--dry-run]
```

`POST fixed-assets/depreciate {period, entity_id?, branch_id?, dry_run?}` (permission
`Accounting.FixedAssets.Depreciate`). The command defaults to last month; schedule it monthly.

- Posts, for every active asset with an amount due in the period and no row for it yet, **one journal per entity
  x branch** dated the last day of the period (`source_type` `FIXED_ASSET_DEPRECIATION`, `source_id` the period),
  with one debit (expense) and one credit (accumulated) line per asset described with the asset code.
- Why per entity x branch rather than per asset: a month with hundreds of assets stays one reviewable journal per
  dimension set, while idempotency is still exact per asset x period through the unique
  `acc_fixed_asset_depreciations` row. A rerun posts only the assets still missing (e.g. registered late); a complete
  period posts nothing. The journal's idempotency key is `fixed-assets:depreciation:{period}:{hash of entity, branch,
  assets}` (`:v2`... after a reversal).
- Refuses a closed period (409 `ACCOUNTING_PERIOD_LOCKED`); a soft-closed period needs
  `Accounting.Periods.PostSoftClosed`. The run is one transaction holding the period row lock and the asset row
  locks: a concurrent second run of the same month waits and then posts nothing (a residual unique-key race answers
  409, never a 500).
- Months can be posted in any order: each amount comes from the deterministic schedule.
- Reversing a depreciation journal (`POST journals/{id}/reverse`) deletes its rows (inside the reversal
  transaction), so the period can be run again. It is refused (409, nothing changes) while one of its assets is
  disposed: reverse the disposal first.
- `opening_period` (`YYYY-MM`) adopts an asset mid-life: months up to it are never posted and count as already
  depreciated (they must be in the opening balance, accumulated per the same schedule).

## Disposal

`Accounting::fixedAssets()->dispose($asset, ['disposed_at' => '2026-04-15', 'type' => 'sale', 'proceeds' => 115000000,
'proceeds_account_id' => $bankId])`, or `POST fixed-assets/{id}/dispose` (`Accounting.FixedAssets.Dispose`).

| Line | Amount |
|---|---|
| Dr accumulated | accumulated depreciation, per stored account (posted rows; opening part on the asset's account) |
| Dr proceeds account (cash, bank, receivable) | proceeds (`sale`; `write_off` = 0) |
| Dr `rugi_pelepasan_aset_tetap` | book value - proceeds, when positive |
| Cr asset | cost |
| Cr `laba_pelepasan_aset_tetap` | proceeds - book value, when positive |

Every scheduled month before the disposal month must be posted (422 names the first missing one), and no
depreciation may be posted for the disposal month or later. The asset becomes `disposed`; reversing the disposal
journal makes it active again. PPN on the sale of an asset is not posted here (use the tax posting templates).
Fiscally the remaining fiscal book value is the loss / the proceeds are income in the year of withdrawal (UU PPh
Ps. 11(8), 11A(7)); fiscal depreciation runs through the end of the disposal month (PMK 72/2023 Ps. 8 applies this
for insured losses; confirm the general case with your tax adviser).

## Reports and deferred-tax feed

- **Daftar Aset Tetap**: `GET fixed-assets/register?as_of=&entity_id=&branch_id=&category_id=` /
  `register($asOf, $filters)`. Per asset: cost, commercial accumulated and book value, fiscal accumulated and book
  value, `temporary_difference` = commercial - fiscal book value (positive = taxable temporary difference, a deferred
  tax liability at the tax rate; negative = deductible, a deferred tax asset). Months count when they end on or
  before `as_of`. This is the input for the PSAK 212 deferred-tax computation (the module posts no deferred tax).
- **Kartu Aset**: `GET fixed-assets/{id}` / `card($asset)`: per month the commercial amount (status `posted`,
  `opening` or `scheduled`, with the journal) and the fiscal amount, each with accumulated and book value.
- **Beda waktu**: `annualDifferences($year)` per asset: commercial depreciation booked in the fiscal year, fiscal
  depreciation of the year, disposal difference (commercial - fiscal book value disposed) and
  `koreksi` = commercial - fiscal + disposal difference (positive = koreksi positif). The fiscal reconciliation
  report (`GET tax/reports/fiscal-reconciliation`) includes it as `beda_waktu_aset_tetap` when assets exist; its
  `totals` are unchanged (timing items stay outside `penghasilan_neto_fiskal`, as in 5.0).

## Permissions

`Accounting.FixedAssets.View` (lists, card, register), `.Create`, `.Edit`, `.Delete` (assets and categories),
`.Depreciate` (run), `.Dispose`. `accounting:install` syncs them with laravel-authentication.

## Not included

Revaluation (PSAK 216 model revaluasi), impairment, change of estimate after posting (life / residual are locked:
dispose and re-register, or reverse the postings first), transfers between branches, partial disposal, components,
right-of-use assets (PSAK 116), and posting deferred tax.
