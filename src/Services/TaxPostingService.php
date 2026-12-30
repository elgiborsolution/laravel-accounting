<?php

namespace ESolution\LaravelAccounting\Services;

use ESolution\LaravelAccounting\Enums\AccountingServiceCode;
use Closure;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Exceptions\TaxSettlementOutdatedException;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\Service;
use ESolution\LaravelAccounting\Models\ServiceAccount;
use ESolution\LaravelAccounting\Models\JournalTaxLine;
use ESolution\LaravelAccounting\Models\TaxCode;
use ESolution\LaravelAccounting\Support\Money;
use ESolution\LaravelAccounting\Support\Tax\TaxIdentity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Tax posting templates (5.0 G3, gap T3/T4/T5), facade Accounting::taxPosting(). Each method computes the
 * amounts with TaxService, builds the items of a seeded TAX_* service (mapping lines resolve through account
 * roles) and posts through JournalService::journalByMapping(), so balance, period lock, idempotency
 * (`idempotency_key`) and immutability apply, and writes the acc_journal_tax_lines in the same transaction.
 *
 * Common keys of $data: trx_date, idempotency_key, reference_no, description, source_type, source_id, entity_id,
 * branch_id, counterparty {name, npwp, nik, nitku, country, id_type}, document_number, document_date, facility_code.
 * Journal examples: docs/tax.md.
 */
class TaxPostingService
{
    public function __construct(protected TaxService $tax, protected JournalService $journals) {}

    /**
     * Sale with PPN (faktur keluaran). Keys: price (DPP, excl. PPN), tax_code (PPN_*, default PPN_UMUM),
     * ppnbm_rate, dpp_ratio, rate, kode_transaksi, receivable_account_id (e.g. cash for a cash sale),
     * revenue_account_id, cost + inventory_account_id (optional COGS). Kode 02/03: the receivable excludes the PPN,
     * which goes to the ppn_dipungut_pemungut clearing role. Dibebaskan / tidak dipungut / DTP: no PPN posted,
     * the tax line still records it for the Rekap PPN.
     */
    public function salesWithPpn(array $data): JournalEntry
    {
        $this->validate($data, ['price' => 'required|numeric|min:0', 'cost' => 'nullable|numeric|min:0']);
        $date = $this->date($data);
        $ppn = $this->ppn($data, $date);
        $byBuyer = $ppn['collected_by_buyer'];
        // shortcut: with a collector (02/03) only the PPN goes to the clearing role; PPnBM stays on the receivable.
        $receivable = Money::add(Money::add($ppn['dpp'], $byBuyer ? '0' : $ppn['ppn_collected']), $ppn['ppnbm']);

        return $this->post(AccountingServiceCode::TAX_SALES_PPN, $data, [
            $this->item('tax_sales_receivable_d', $receivable, $data['receivable_account_id'] ?? null),
            $this->item('tax_sales_ppn_collected_d', $byBuyer ? $ppn['ppn_collected'] : '0'),
            $this->item('tax_sales_revenue_k', $ppn['dpp'], $data['revenue_account_id'] ?? null, $this->ppnTaxLines($ppn, 'output', 'faktur', $data, $date)),
            $this->item('tax_sales_ppn_k', $ppn['ppn_collected']),
            $this->item('tax_sales_ppnbm_k', $ppn['ppnbm']),
            $this->item('tax_sales_cogs_d', Money::of($data['cost'] ?? 0)),
            $this->item('tax_sales_inventory_k', Money::of($data['cost'] ?? 0), $data['inventory_account_id'] ?? null),
        ]);
    }

    /**
     * Sales return under a Nota Retur (reduces PPN Keluaran in the retur masa = trx_date). Keys as salesWithPpn plus
     * document_number (nota retur no.) and reference_document_number (original faktur, 17 digits).
     */
    public function salesReturn(array $data): JournalEntry
    {
        $this->validate($data, ['price' => 'required|numeric|min:0', 'cost' => 'nullable|numeric|min:0', 'reference_document_number' => 'required|string']);
        $date = $this->date($data);
        $ppn = $this->ppn($data, $date);
        $byBuyer = $ppn['collected_by_buyer'];
        $receivable = Money::add(Money::add($ppn['dpp'], $byBuyer ? '0' : $ppn['ppn_collected']), $ppn['ppnbm']);

        return $this->post(AccountingServiceCode::TAX_SALES_RETURN_PPN, $data, [
            $this->item('tax_sales_return_return_d', $ppn['dpp'], $data['return_account_id'] ?? null, $this->ppnTaxLines($ppn, 'output', 'nota_retur', $data, $date)),
            $this->item('tax_sales_return_ppn_d', $ppn['ppn_collected']),
            $this->item('tax_sales_return_ppnbm_d', $ppn['ppnbm']),
            $this->item('tax_sales_return_ppn_collected_k', $byBuyer ? $ppn['ppn_collected'] : '0'),
            $this->item('tax_sales_return_receivable_k', $receivable, $data['receivable_account_id'] ?? null),
            $this->item('tax_sales_return_inventory_d', Money::of($data['cost'] ?? 0), $data['inventory_account_id'] ?? null),
            $this->item('tax_sales_return_cogs_k', Money::of($data['cost'] ?? 0)),
        ]);
    }

    /**
     * Purchase with PPN Masukan (faktur masukan). Keys: price, tax_code, creditable (default from the code;
     * false = PPN capitalised/expensed into cost_account_id), credit_masa (<= 3 masa after the faktur masa),
     * cost_account_id (inventory/expense/asset; default role persediaan), payable_account_id (or cash),
     * withholding {tax_code, has_npwp, gross (default price), rate + facility_code, document_number, document_date}
     * for PPh withheld when the cost is accrued (compliance §3.8).
     */
    public function purchaseWithPpn(array $data): JournalEntry
    {
        $this->validate($data, ['price' => 'required|numeric|min:0', 'creditable' => 'nullable|boolean', 'withholding' => 'nullable|array']);
        $date = $this->date($data);
        $ppn = $this->ppn($data, $date);
        $creditable = (bool) ($data['creditable'] ?? $ppn['ppn_creditable']);
        $cost = Money::add(Money::add($ppn['dpp'], $creditable ? '0' : $ppn['ppn_collected']), $ppn['ppnbm']);
        $wht = isset($data['withholding']) ? $this->withholding($data['withholding'], $ppn['dpp'], $date) : null;
        $payable = Money::sub(Money::add(Money::add($ppn['dpp'], $ppn['ppn_collected']), $ppn['ppnbm']), $wht['amount'] ?? '0');
        $ppnLines = $this->ppnTaxLines($ppn, 'input', 'faktur', $data + ['ppn_creditable' => $creditable], $date);
        [$whtLines, $costLines] = $this->split($wht, $data['withholding'] ?? [], 'output', $data, $date, $ppnLines);

        return $this->post(AccountingServiceCode::TAX_PURCHASE_PPN, $data, [
            $this->item('tax_purchase_cost_d', $cost, $data['cost_account_id'] ?? null, $costLines),
            $this->item('tax_purchase_ppn_d', $creditable ? $ppn['ppn_collected'] : '0'),
            $this->item('tax_purchase_payable_k', $payable, $data['payable_account_id'] ?? null),
            $this->item('tax_purchase_withholding_k', $wht['amount'] ?? '0', $wht ? $this->roleAccount($wht['gl_role'], $data) : null, $whtLines),
        ]);
    }

    /** Purchase return under a Nota Retur (reduces PPN Masukan in the retur masa). Keys as purchaseWithPpn (no withholding). */
    public function purchaseReturn(array $data): JournalEntry
    {
        $this->validate($data, ['price' => 'required|numeric|min:0', 'creditable' => 'nullable|boolean', 'reference_document_number' => 'required|string']);
        $date = $this->date($data);
        $ppn = $this->ppn($data, $date);
        $creditable = (bool) ($data['creditable'] ?? $ppn['ppn_creditable']);
        $cost = Money::add(Money::add($ppn['dpp'], $creditable ? '0' : $ppn['ppn_collected']), $ppn['ppnbm']);

        return $this->post(AccountingServiceCode::TAX_PURCHASE_RETURN_PPN, $data, [
            $this->item('tax_purchase_return_payable_d', Money::add($cost, $creditable ? $ppn['ppn_collected'] : '0'), $data['payable_account_id'] ?? null),
            $this->item('tax_purchase_return_cost_k', $cost, $data['cost_account_id'] ?? null, $this->ppnTaxLines($ppn, 'input', 'nota_retur', $data + ['ppn_creditable' => $creditable], $date)),
            $this->item('tax_purchase_return_ppn_k', $creditable ? $ppn['ppn_collected'] : '0'),
        ]);
    }

    /**
     * Month-end PPN netting for a masa (YYYY-MM), from the posted tax lines: PPN Keluaran (net of retur; kode 07/08
     * excluded) - PPN dipungut by collectors (02/03) - PPN Masukan credited in this masa (credit_masa, net of retur)
     * - PPN Lebih Bayar brought forward. Positive: Kurang Bayar (pay by the end of next month, VAT_PAYMENT);
     * negative: Lebih Bayar carried forward. A negative net figure (e.g. a sale reversed in a later masa) clears the
     * account on the opposite side. Posted on the last day of the masa; idempotent per masa (and entity_id) by default.
     */
    public function ppnNetting(string $masa, array $data = []): JournalEntry
    {
        if ($error = TaxIdentity::masaError($masa)) {
            throw ValidationException::withMessages(['masa' => [$error]]);
        }
        // PPN is settled per NPWP (entity); a branch-level netting would collide with the entity's.
        if (! empty($data['branch_id'])) {
            throw ValidationException::withMessages(['branch_id' => [__('accounting::tax.errors.netting_branch')]]);
        }
        $key = (string) ($data['idempotency_key'] ?? 'tax:ppn-netting:'.$masa.(empty($data['entity_id']) ? '' : ':'.$data['entity_id']));

        return $this->settle(AccountingServiceCode::TAX_PPN_NETTING, $key, fn (?JournalEntry $existing) => $this->nettingItems($masa, $data, $existing, $key));
    }

    /** @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} header data and items of a masa's netting */
    protected function nettingItems(string $masa, array $data, ?JournalEntry $existing, string $baseKey): array
    {
        $date = Carbon::parse($masa.'-01')->endOfMonth()->startOfDay();
        $sum = app(TaxReportService::class)->ppnSummary($masa, $this->dimensions($data));
        $output = $sum['keluaran_net'];
        $collected = $sum['dipungut_pemungut_net'];
        $input = $sum['masukan_net'];
        $positive = fn (string $v) => Money::cmp($v, '0') > 0 ? $v : '0';
        $negative = fn (string $v) => Money::cmp($v, '0') < 0 ? Money::sub('0', $v) : '0';

        $overpaidAccount = app(AccountRoleService::class)->resolve('ppn_lebih_bayar');
        // Excluding every netting of this masa (all versions and their reversals, whatever their date): the carry-forward
        // is what earlier masa left, not what a previous version of this netting used.
        $broughtForward = $overpaidAccount === null ? '0' : Money::sub(Money::of(app(StatementService::class)->totals(null, $date, $this->dimensions($data))[$overpaidAccount] ?? '0'), $this->familyEffect($baseKey, $date, $overpaidAccount));
        $broughtForward = Money::cmp($broughtForward, '0') > 0 ? $broughtForward : '0';
        $balance = Money::sub(Money::sub($output, $collected), $input);
        $used = Money::cmp($balance, '0') > 0 ? (Money::cmp($balance, $broughtForward) < 0 ? $balance : $broughtForward) : '0';

        if ($existing === null && Money::isZero($output) && Money::isZero($input) && Money::isZero($collected)) {
            throw ValidationException::withMessages(['masa' => [__('accounting::tax.errors.netting_empty', ['masa' => $masa])]]);
        }

        return [['trx_date' => $date->toDateString()] + $data, [
            $this->item('tax_ppn_netting_output_d', $positive($output)),
            $this->item('tax_ppn_netting_output_k', $negative($output)),
            $this->item('tax_ppn_netting_overpaid_d', $negative($balance)),
            $this->item('tax_ppn_netting_input_k', $positive($input)),
            $this->item('tax_ppn_netting_input_d', $negative($input)),
            $this->item('tax_ppn_netting_collected_k', $positive($collected)),
            $this->item('tax_ppn_netting_collected_d', $negative($collected)),
            $this->item('tax_ppn_netting_overpaid_k', $used),
            $this->item('tax_ppn_netting_payable_k', Money::cmp($balance, '0') > 0 ? Money::sub($balance, $used) : '0'),
        ]];
    }

    /**
     * Supplier payment net of PPh 23 / 4(2) / 15 / 21 / 26 (withheld at payment). Keys: amount (payable settled),
     * cash_account_id, payable_account_id, withholding {tax_code, gross (DPP excl. PPN, required), has_npwp,
     * rate + facility_code (treaty / SKB), document_number (bupot), document_date}. PPh 26 needs counterparty.country.
     */
    public function vendorPaymentWithholding(array $data): JournalEntry
    {
        // The payable may include PPN: the withholding base (DPP) must be explicit.
        $this->validate($data, ['amount' => 'required|numeric|min:0', 'withholding' => 'required|array', 'withholding.gross' => 'required|numeric|min:0']);
        $date = $this->date($data);
        $amount = Money::of($data['amount']);
        $wht = $this->withholding($data['withholding'], $amount, $date);
        if ($wht['tax_type'] === 'pph26' && empty($data['counterparty']['country'])) {
            throw ValidationException::withMessages(['counterparty.country' => [__('accounting::tax.validation.country_required')]]);
        }
        [$whtLines, $baseLines] = $this->split($wht, $data['withholding'], 'output', $data, $date);

        return $this->post(AccountingServiceCode::TAX_VENDOR_PAYMENT_WHT, $data, [
            $this->item('tax_vendor_payment_payable_d', $amount, $data['payable_account_id'] ?? null, $baseLines),
            $this->item('tax_vendor_payment_cash_k', Money::sub($amount, $wht['amount']), $data['cash_account_id'] ?? null),
            $this->item('tax_vendor_payment_withholding_k', $wht['amount'], $this->roleAccount($wht['gl_role'], $data), $whtLines),
        ]);
    }

    /**
     * Customer receipt with PPh withheld by the customer: PPh 23 -> pph23_dibayar_di_muka (prepaid credit), final PPh
     * 4(2)/15 -> beban_pph_final. Keys: amount (receivable settled), cash_account_id, receivable_account_id,
     * withholding {tax_code, gross, has_npwp (ours), document_number (customer's bupot), document_date}.
     */
    public function customerPaymentWithholding(array $data): JournalEntry
    {
        $this->validate($data, ['amount' => 'required|numeric|min:0', 'withholding' => 'required|array']);
        $date = $this->date($data);
        $amount = Money::of($data['amount']);
        $wht = $this->withholding($data['withholding'], $amount, $date);
        $role = $wht['gl_role_input'] ?? throw ValidationException::withMessages(['withholding.tax_code' => [__('accounting::tax.errors.no_input_role', ['code' => $wht['tax_code']])]]);
        [$whtLines, $baseLines] = $this->split($wht, $data['withholding'], 'input', $data, $date);

        return $this->post(AccountingServiceCode::TAX_CUSTOMER_PAYMENT_WHT, $data, [
            $this->item('tax_customer_payment_cash_d', Money::sub($amount, $wht['amount']), $data['cash_account_id'] ?? null),
            $this->item('tax_customer_payment_prepaid_d', $wht['amount'], $this->roleAccount($role, $data), $whtLines),
            $this->item('tax_customer_payment_receivable_k', $amount, $data['receivable_account_id'] ?? null, $baseLines),
        ]);
    }

    /**
     * Payroll with PPh 21. Keys: employees[] {name, nik, npwp, ptkp_status, gross (TER base), pph21 (optional;
     * default TER bulanan), annual (last masa: TaxService::pph21Annual() input without ptkp_status/has_npwp ->
     * BPA1, may refund), bpjs_employee, bpjs_employer, dtp (PPh 21 DTP: computed and reported, paid to the employee)},
     * salary_account_id, net_account_id (utang_gaji role or a bank account).
     */
    public function payroll(array $data): JournalEntry
    {
        $this->validate($data, [
            'employees' => 'required|array|min:1',
            'employees.*.gross' => 'required|numeric|min:0',
            'employees.*.ptkp_status' => 'required|string',
            'employees.*.pph21' => 'nullable|numeric',
            'employees.*.bpjs_employee' => 'nullable|numeric|min:0',
            'employees.*.bpjs_employer' => 'nullable|numeric|min:0',
            'employees.*.annual' => 'nullable|array',
            'employees.*.dtp' => 'nullable|boolean',
        ]);
        $date = $this->date($data);
        $gross = $employer = $employee = $withheld = '0.00';
        $taxLines = [];

        foreach ($data['employees'] as $i => $person) {
            $hasNpwp = ! empty($person['npwp']) || ! empty($person['nik']);
            $code = 'PPH21_TER_'.$this->tax->terCategory($person['ptkp_status']);
            $doc = 'bupot_bpmp';
            $dpp = Money::of($person['gross']);
            if (isset($person['annual'])) {
                $annual = $this->tax->pph21Annual($person['annual'] + ['ptkp_status' => $person['ptkp_status'], 'has_npwp' => $hasNpwp, 'date' => $date]);
                [$amount, $code, $doc, $dpp] = [$annual['last_masa_amount'], 'PPH21_PASAL17', 'bupot_bpa1', $annual['gross']];
            } else {
                $amount = isset($person['pph21']) ? Money::of($person['pph21']) : $this->tax->pph21Monthly($person['gross'], $person['ptkp_status'], $hasNpwp, $date)['amount'];
            }
            $dtp = (bool) ($person['dtp'] ?? false);
            $gross = Money::add($gross, Money::of($person['gross']));
            $employer = Money::add($employer, Money::of($person['bpjs_employer'] ?? 0));
            $employee = Money::add($employee, Money::of($person['bpjs_employee'] ?? 0));
            $withheld = $dtp ? $withheld : Money::add($withheld, $amount);
            $taxLines[] = array_filter([
                'tax_code' => $code, 'direction' => 'output', 'dpp' => $dpp, 'amount' => $amount,
                'counterparty_name' => $person['name'] ?? null, 'counterparty_nik' => $person['nik'] ?? null,
                'counterparty_npwp' => $person['npwp'] ?? null, 'counterparty_id_type' => ! empty($person['nik']) ? 'National ID' : null,
                'document_type' => $doc, 'document_number' => $person['document_number'] ?? null,
                'facility_code' => $dtp ? 'DTP' : null, 'counterparty_country' => 'IDN',
            ], fn ($v) => $v !== null);
        }

        $refund = Money::cmp($withheld, '0') < 0;
        $net = Money::sub(Money::sub($gross, $withheld), $employee);
        $taxItem = $refund ? 'tax_payroll_pph21_refund_d' : 'tax_payroll_pph21_k';
        $attachToTax = ! Money::isZero($withheld);

        return $this->post(AccountingServiceCode::TAX_PAYROLL_PPH21, $data, [
            $this->item('tax_payroll_salary_d', $gross, $data['salary_account_id'] ?? null, $attachToTax ? [] : $taxLines),
            $this->item('tax_payroll_bpjs_employer_d', $employer, $data['salary_account_id'] ?? null),
            $this->item($taxItem, $refund ? Money::sub('0', $withheld) : $withheld, null, $attachToTax ? $taxLines : []),
            $this->item('tax_payroll_bpjs_k', Money::add($employee, $employer)),
            $this->item('tax_payroll_net_k', $net, $data['net_account_id'] ?? null),
        ]);
    }

    /** PPh 25 instalment payment. Keys: amount, cash_account_id, masa (default trx_date), document_number (NTPN, type ssp) or billing. */
    public function pph25Installment(array $data): JournalEntry
    {
        $this->validate($data, ['amount' => 'required|numeric|gt:0', 'document_type' => 'nullable|in:ssp,billing']);
        $date = $this->date($data);
        $amount = Money::of($data['amount']);

        return $this->post(AccountingServiceCode::TAX_PPH25_INSTALLMENT, $data, [
            $this->item('tax_pph25_prepaid_d', $amount, null, [array_filter([
                'tax_code' => 'PPH25', 'direction' => 'input', 'dpp' => '0', 'amount' => $amount, 'masa' => $data['masa'] ?? null,
                'document_type' => $data['document_type'] ?? 'ssp', 'document_number' => $data['document_number'] ?? null,
                'document_date' => $data['document_date'] ?? null,
            ], fn ($v) => $v !== null)]),
            $this->item('tax_pph25_cash_k', $amount, $data['cash_account_id'] ?? null),
        ]);
    }

    /**
     * Year-end current tax and PPh 29: Dr Beban Pajak Kini, Cr PPh 22/23/24/25 Dibayar di Muka (credits), Cr Utang
     * PPh 29 (or Dr PPh Lebih Bayar when credits exceed the tax). Keys: year (fiscal year), current_tax, or pkp +
     * turnover (TaxService::corporateIncomeTax, Ps. 31E applied); credits {pph22, pph23, pph24, pph25} (default:
     * balances of those roles at year end). Posted on the last day of the fiscal year; idempotent per year by default.
     */
    public function currentIncomeTax(array $data): JournalEntry
    {
        $this->validate($data, ['year' => 'required|integer|min:2000|max:2999', 'current_tax' => 'nullable|numeric|min:0', 'pkp' => 'nullable|numeric', 'turnover' => 'nullable|numeric|min:0', 'credits' => 'nullable|array']);
        $idempotencyKey = (string) ($data['idempotency_key'] ?? 'tax:current-income-tax:'.$data['year'].(empty($data['entity_id']) ? '' : ':'.$data['entity_id']));

        return $this->settle(AccountingServiceCode::TAX_CURRENT_INCOME_TAX, $idempotencyKey, fn () => $this->currentTaxItems($data, $idempotencyKey));
    }

    /** @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} */
    protected function currentTaxItems(array $data, string $baseKey): array
    {
        [, $end] = app(ClosingService::class)->fiscalYearRange((int) $data['year']);
        $end = Carbon::parse($end)->startOfDay();
        $pkp = null;
        if (isset($data['current_tax'])) {
            $currentTax = Money::of($data['current_tax']);
        } elseif (isset($data['pkp'], $data['turnover'])) {
            $calc = $this->tax->corporateIncomeTax((string) $data['pkp'], (string) $data['turnover'], $end);
            [$currentTax, $pkp] = [$calc['amount'], $calc['pkp']];
        } else {
            throw ValidationException::withMessages(['current_tax' => [__('accounting::tax.validation.current_tax_required')]]);
        }

        $roles = app(AccountRoleService::class);
        $balances = null;
        $credits = [];
        foreach (['pph22', 'pph23', 'pph24', 'pph25'] as $key) {
            if (isset($data['credits'][$key])) {
                $credits[$key] = Money::of($data['credits'][$key]);
                continue;
            }
            $account = $roles->resolve($key.'_dibayar_di_muka');
            $balances ??= app(StatementService::class)->totals(null, $end->copy()->endOfDay(), $this->dimensions($data));
            $credits[$key] = $account === null ? '0.00' : Money::sub(Money::of($balances[$account] ?? '0'), $this->familyEffect($baseKey, $end, $account));
            $credits[$key] = Money::cmp($credits[$key], '0') > 0 ? $credits[$key] : '0.00';
        }
        $balance = Money::sub($currentTax, Money::sum($credits));
        $taxLine = array_filter(['tax_code' => 'PPH_BADAN', 'direction' => 'output', 'dpp' => $pkp ?? '0', 'amount' => $currentTax, 'masa' => $end->format('Y-m'), 'document_number' => $data['document_number'] ?? null, 'document_date' => $data['document_date'] ?? null], fn ($v) => $v !== null);
        $positive = Money::cmp($balance, '0') > 0;

        return [['trx_date' => $end->toDateString()] + $data, [
            $this->item('tax_current_expense_d', $currentTax, null, Money::isZero($currentTax) ? [] : [$taxLine]),
            $this->item('tax_current_overpaid_d', $positive ? '0' : Money::sub('0', $balance)),
            $this->item('tax_current_pph22_k', $credits['pph22']),
            $this->item('tax_current_pph23_k', $credits['pph23']),
            $this->item('tax_current_pph24_k', $credits['pph24']),
            $this->item('tax_current_pph25_k', $credits['pph25']),
            $this->item('tax_current_payable_k', $positive ? $balance : '0'),
        ]];
    }

    /**
     * Deferred tax (PSAK 212). Keys: kind asset|liability, temporary_difference (signed; amount = difference x 22%)
     * or amount (signed). Positive increases the DTA/DTL, negative reverses it. Not available under SAK EMKM.
     */
    public function deferredTax(array $data): JournalEntry
    {
        $this->validate($data, ['kind' => 'required|in:asset,liability', 'temporary_difference' => 'required_without:amount|nullable|numeric', 'amount' => 'nullable|numeric']);
        $date = $this->date($data);
        $amount = isset($data['amount']) ? Money::of($data['amount']) : $this->tax->deferredTax((string) $data['temporary_difference'], $date);
        $up = Money::cmp($amount, '0') >= 0;
        $abs = $up ? $amount : Money::sub('0', $amount);
        $asset = $data['kind'] === 'asset';

        return $this->post(AccountingServiceCode::TAX_DEFERRED, $data, [
            $this->item('tax_deferred_asset_d', $asset && $up ? $abs : '0'),
            $this->item('tax_deferred_liability_d', ! $asset && ! $up ? $abs : '0'),
            $this->item('tax_deferred_expense_d', ($asset && ! $up) || (! $asset && $up) ? $abs : '0'),
            $this->item('tax_deferred_asset_k', $asset && ! $up ? $abs : '0'),
            $this->item('tax_deferred_liability_k', ! $asset && $up ? $abs : '0'),
            $this->item('tax_deferred_benefit_k', ($asset && $up) || (! $asset && ! $up) ? $abs : '0'),
        ]);
    }

    /**
     * Fill a posted tax line's document number/date once DJP returns it (faktur NSFP, bupot number). Only empty
     * fields may be filled; the number is validated, never generated.
     */
    public function attachDocument(string $taxLineId, string $number, mixed $date = null): JournalTaxLine
    {
        $line = JournalTaxLine::query()->findOrFail($taxLineId);
        $number = $line->document_type === 'faktur' ? (string) TaxIdentity::digits($number) : trim($number);
        if ($error = TaxIdentity::documentNumberError($line->document_type, $number, $line->document_type === 'faktur' ? $line->kode_transaksi : null)) {
            throw ValidationException::withMessages(['document_number' => [$error]]);
        }
        if ($line->document_number !== null && $line->document_number !== $number) {
            throw ValidationException::withMessages(['document_number' => [__('accounting::tax.validation.document_already_set')]]);
        }
        $line->document_number = $number;
        if ($date !== null && $line->document_date === null) {
            $line->document_date = Carbon::parse($date);
        }
        $line->save();

        return $line;
    }

    // ------------------------------------------------------------------ helpers

    protected function post(AccountingServiceCode $service, array $data, array $items): JournalEntry
    {
        return $this->journals->journalByMapping($this->payload($service, $data, $items));
    }

    protected function payload(AccountingServiceCode $service, array $data, array $items): array
    {
        $header = array_intersect_key($data, array_flip(['trx_date', 'idempotency_key', 'reference_no', 'description', 'source_type', 'source_id', 'entity_id', 'branch_id', 'counterparty_id']));

        return ['service_code' => $service->value, 'items' => $items] + $header;
    }

    /**
     * Period settlements (PPN netting, current income tax) are always recomputed. Same figures: the posted journal.
     * Other figures while it is posted: TaxSettlementOutdatedException (reverse it, then run again). Reversed: a new
     * journal under the next versioned key (`<key>:v2`, `:v3`, ...).
     *
     * @param  Closure(?JournalEntry): array{0: array<string, mixed>, 1: list<array<string, mixed>>}  $build
     */
    protected function settle(AccountingServiceCode $service, string $baseKey, Closure $build): JournalEntry
    {
        for ($version = 1; ; $version++) {
            $key = $version === 1 ? $baseKey : $baseKey.':v'.$version;
            $existing = JournalEntry::query()->where('idempotency_key', $key)->first();
            if ($existing !== null && $existing->status === JournalStatus::REVERSED) {
                continue;
            }
            [$data, $items] = $build($existing);
            $payload = $this->payload($service, ['idempotency_key' => $key] + $data, $items);
            if ($existing === null) {
                return $this->journals->journalByMapping($payload);
            }
            if (hash_equals((string) $existing->idempotency_hash, JournalService::payloadHash($payload))) {
                return $existing;
            }

            throw new TaxSettlementOutdatedException((string) $existing->journal_no, $this->postedFigures($service, $existing), $this->itemFigures($service, $items));
        }
    }

    /**
     * Debit - credit on an account of every journal of a settlement key family (base key, `:vN` versions and their
     * reversals) dated up to $asOf: the part of a balance that the settlement itself put there.
     */
    protected function familyEffect(string $baseKey, Carbon $asOf, string $accountId): string
    {
        // LIKE wildcards in the key may over-match; the exact family is filtered in PHP.
        $family = JournalEntry::query()->where('idempotency_key', 'like', $baseKey.'%')->get(['id', 'idempotency_key'])
            ->filter(fn (JournalEntry $j) => $j->idempotency_key === $baseKey || preg_match('/^'.preg_quote($baseKey, '/').':v\d+$/', (string) $j->idempotency_key) === 1)
            ->pluck('id');
        if ($family->isEmpty()) {
            return '0';
        }
        $journals = JournalEntry::query()->whereIn('status', JournalStatus::ledgerValues())->where('trx_date', '<', $asOf->copy()->startOfDay()->addDay())
            ->where(fn ($q) => $q->whereIn('id', $family)->orWhereIn('reversal_of_id', $family))->get();

        return Money::sum($journals->map(fn (JournalEntry $journal) => $this->effect($journal, $accountId)));
    }

    /** Debit - credit of a journal on an account ('0' without a journal). */
    protected function effect(?JournalEntry $journal, ?string $accountId): string
    {
        if ($journal === null || $accountId === null) {
            return '0';
        }

        return Money::sum($journal->details()->where('account_id', $accountId)->get()->map(fn ($d) => Money::sub(Money::of($d->getRawOriginal('debit') ?? 0), Money::of($d->getRawOriginal('credit') ?? 0))));
    }

    /** @return array<string, string> role => debit - credit of the posted journal */
    protected function postedFigures(AccountingServiceCode $service, JournalEntry $journal): array
    {
        $roles = app(AccountRoleService::class);
        $figures = [];
        foreach ($this->mappingRoles($service) as $role) {
            $figures[$role] = Money::of($this->effect($journal, $roles->resolve($role)));
        }

        return $figures;
    }

    /** @return array<string, string> role => debit - credit of the recomputed items */
    protected function itemFigures(AccountingServiceCode $service, array $items): array
    {
        $lines = ServiceAccount::query()->whereIn('service_id', Service::query()->where('service_code', $service->value)->select('id'))->get()->keyBy('mapping_key');
        $figures = array_fill_keys($this->mappingRoles($service), '0.00');
        foreach ($items as $item) {
            $line = $lines->get($item['mapping_key']);
            if ($line?->role_key !== null) {
                $figures[$line->role_key] = Money::add($figures[$line->role_key], $line->position === 'D' ? $item['amount'] : Money::sub('0', $item['amount']));
            }
        }

        return $figures;
    }

    /** @return list<string> */
    protected function mappingRoles(AccountingServiceCode $service): array
    {
        return ServiceAccount::query()->whereIn('service_id', Service::query()->where('service_code', $service->value)->select('id'))
            ->whereNotNull('role_key')->orderBy('mapping_key')->pluck('role_key')->unique()->values()->all();
    }

    protected function item(string $key, string $amount, ?string $accountId = null, array $taxLines = []): array
    {
        return array_filter(['mapping_key' => $key, 'amount' => $amount, 'account_id' => $accountId, 'tax_lines' => $taxLines], fn ($v) => $v !== null && $v !== []);
    }

    protected function ppn(array $data, Carbon $date): array
    {
        $code = (string) ($data['tax_code'] ?? 'PPN_UMUM');

        return $this->tax->ppn((string) $data['price'], $code, $date, array_intersect_key($data, array_flip(['ppnbm_rate', 'dpp_ratio', 'rate', 'kode_transaksi'])));
    }

    /** PPN (+ PPnBM) tax lines of a faktur / nota retur. */
    protected function ppnTaxLines(array $ppn, string $direction, string $docType, array $data, Carbon $date): array
    {
        $common = $this->counterparty($data) + array_filter([
            'document_type' => $docType,
            'document_number' => $data['document_number'] ?? null,
            'document_date' => $data['document_date'] ?? null,
            'reference_document_number' => $data['reference_document_number'] ?? null,
            'facility_code' => $data['facility_code'] ?? null,
            'kode_transaksi' => $ppn['kode_transaksi'],
        ], fn ($v) => $v !== null);
        $lines = [$common + array_filter([
            'tax_code' => $ppn['tax_code'], 'direction' => $direction, 'dpp' => $ppn['dpp'], 'dpp_nilai_lain' => $ppn['dpp_nilai_lain'],
            'rate' => $ppn['rate'], 'amount' => $ppn['ppn'],
            'ppn_creditable' => $direction === 'input' ? ($data['ppn_creditable'] ?? null) : null,
            'credit_masa' => $direction === 'input' && $docType === 'faktur' && ($data['ppn_creditable'] ?? true) ? ($data['credit_masa'] ?? null) : null,
        ], fn ($v) => $v !== null)];
        if (Money::cmp($ppn['ppnbm'], '0') > 0) {
            $lines[] = $common + ['tax_code' => 'PPNBM', 'direction' => $direction, 'dpp' => $ppn['dpp'], 'rate' => $ppn['ppnbm_rate'], 'amount' => $ppn['ppnbm']];
        }

        return $lines;
    }

    protected function withholding(array $wht, string $defaultGross, Carbon $date): array
    {
        $this->validate($wht, ['tax_code' => 'required|string', 'gross' => 'nullable|numeric|min:0', 'has_npwp' => 'nullable|boolean', 'rate' => 'nullable|numeric|min:0|max:100'], 'withholding');

        return $this->tax->withholding((string) $wht['tax_code'], (string) ($wht['gross'] ?? $defaultGross), (bool) ($wht['has_npwp'] ?? true), $date, array_intersect_key($wht, array_flip(['rate', 'facility_code'])));
    }

    /**
     * Tax lines for the withholding item when its amount is > 0, else on the base item (a nil bupot under an SKB
     * facility still needs its line, compliance §4.4). Returns [withholding item lines, base item lines].
     */
    protected function split(?array $wht, array $input, string $direction, array $data, Carbon $date, array $baseLines = []): array
    {
        if ($wht === null) {
            return [[], $baseLines];
        }
        $line = $this->counterparty($data) + array_filter([
            'tax_code' => $wht['tax_code'], 'direction' => $direction, 'dpp' => $wht['base'], 'rate' => $wht['effective_rate'],
            'amount' => $wht['amount'], 'document_type' => $input['document_type'] ?? $wht['document_type'],
            'document_number' => $input['document_number'] ?? null, 'document_date' => $input['document_date'] ?? null,
            'facility_code' => $input['facility_code'] ?? null, 'coretax_object_code' => $input['coretax_object_code'] ?? null,
        ], fn ($v) => $v !== null);

        return Money::isZero($wht['amount']) ? [[], [...$baseLines, $line]] : [[$line], $baseLines];
    }

    protected function counterparty(array $data): array
    {
        $party = (array) ($data['counterparty'] ?? []);

        return array_filter([
            'counterparty_name' => $party['name'] ?? null,
            'counterparty_id_type' => $party['id_type'] ?? null,
            'counterparty_npwp' => $party['npwp'] ?? null,
            'counterparty_nik' => $party['nik'] ?? null,
            'counterparty_nitku' => $party['nitku'] ?? null,
            'counterparty_country' => $party['country'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    protected function roleAccount(?string $role, array $data): ?string
    {
        if ($role === null) {
            return null;
        }
        $context = array_filter(array_intersect_key($data, array_flip(['entity_id', 'branch_id', 'counterparty_id'])), fn ($v) => is_scalar($v) && (string) $v !== '');

        return app(AccountRoleService::class)->resolveOrFail($role, array_map('strval', $context));
    }

    protected function dimensions(array $data): array
    {
        return array_intersect_key($data, array_flip(['entity_id', 'branch_id']));
    }

    protected function date(array $data): Carbon
    {
        return Carbon::parse($data['trx_date'] ?? now())->startOfDay();
    }

    protected function validate(array $data, array $rules, string $prefix = ''): void
    {
        $validator = Validator::make($data, $rules);
        if ($validator->fails()) {
            throw ValidationException::withMessages(collect($validator->errors()->messages())->mapWithKeys(fn ($m, $field) => [($prefix === '' ? '' : $prefix.'.').$field => $m])->all());
        }
    }

    /** Version of a tax code in force on a date (shortcut for apps building custom templates). */
    public function code(string $code, mixed $date = null): TaxCode
    {
        return $this->tax->code($code, $date);
    }
}
