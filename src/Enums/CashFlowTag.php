<?php

namespace ESolution\LaravelAccounting\Enums;

/**
 * Cash-flow tag per account (compliance reference §1.4): `cash` marks cash and cash equivalents; every other
 * tag places the account's movement in a section (indirect method, by the account's cash_flow_activity,
 * defaulting to defaultActivity()) and names the direct-method line its cash counterpart lands on.
 */
enum CashFlowTag: string
{
    case CASH = 'cash';

    // Operating: working capital and non-cash items (balance sheet) ...
    case RECEIVABLES = 'receivables';
    case INVENTORIES = 'inventories';
    case ADVANCES_TO_SUPPLIERS = 'advances_to_suppliers';
    case PREPAYMENTS = 'prepayments';
    case VAT = 'vat';
    case TAXES = 'taxes';
    case OTHER_CURRENT_ASSETS = 'other_current_assets';
    case PAYABLES = 'payables';
    case CONTRACT_LIABILITIES = 'contract_liabilities';
    case ACCRUALS = 'accruals';
    case EMPLOYEE_BENEFITS = 'employee_benefits';
    case OTHER_CURRENT_LIABILITIES = 'other_current_liabilities';
    case DEFERRED_TAX = 'deferred_tax';
    case DEPRECIATION = 'depreciation';
    case AMORTISATION = 'amortisation';
    case IMPAIRMENT = 'impairment';
    // ... and profit or loss accounts (direct method only)
    case REVENUE = 'revenue';
    case COST_OF_REVENUE = 'cost_of_revenue';
    case EMPLOYEE_EXPENSE = 'employee_expense';
    case OPERATING_EXPENSE = 'operating_expense';
    case OTHER_INCOME = 'other_income';
    case OTHER_EXPENSE = 'other_expense';
    case INTEREST_INCOME = 'interest_income';
    case INTEREST_EXPENSE = 'interest_expense';
    case INCOME_TAX = 'income_tax';
    case FX = 'fx';

    // Investing
    case FIXED_ASSETS = 'fixed_assets';
    case INTANGIBLE_ASSETS = 'intangible_assets';
    case INVESTMENTS = 'investments';
    case DEPOSITS = 'deposits';
    case OTHER_INVESTING = 'other_investing';

    // Financing
    case BORROWINGS = 'borrowings';
    case LEASE_LIABILITIES = 'lease_liabilities';
    case EQUITY = 'equity';
    case DIVIDENDS = 'dividends';
    case RETAINED_EARNINGS = 'retained_earnings';
    case OCI = 'oci';
    case OTHER_FINANCING = 'other_financing';

    public function defaultActivity(): ?string
    {
        return match ($this) {
            self::CASH => null,
            self::FIXED_ASSETS, self::INTANGIBLE_ASSETS, self::INVESTMENTS, self::DEPOSITS, self::OTHER_INVESTING => 'investing',
            self::BORROWINGS, self::LEASE_LIABILITIES, self::EQUITY, self::DIVIDENDS, self::RETAINED_EARNINGS, self::OCI, self::OTHER_FINANCING => 'financing',
            default => 'operating',
        };
    }

    /** Indirect method: movement shown as a non-cash adjustment (not working capital). */
    public function isNonCashAdjustment(): bool
    {
        return in_array($this, [self::DEPRECIATION, self::AMORTISATION, self::IMPAIRMENT, self::DEFERRED_TAX], true);
    }

    /** Direct method: [section, line] the cash counterpart of this account lands on. */
    public function directLine(): array
    {
        return match ($this) {
            self::RECEIVABLES, self::CONTRACT_LIABILITIES, self::REVENUE => ['operating', 'receipts_from_customers'],
            self::INVENTORIES, self::ADVANCES_TO_SUPPLIERS, self::PAYABLES, self::COST_OF_REVENUE => ['operating', 'payments_to_suppliers'],
            self::EMPLOYEE_BENEFITS, self::EMPLOYEE_EXPENSE => ['operating', 'payments_to_employees'],
            self::PREPAYMENTS, self::ACCRUALS, self::OPERATING_EXPENSE, self::OTHER_CURRENT_ASSETS, self::OTHER_CURRENT_LIABILITIES, self::IMPAIRMENT => ['operating', 'payments_for_operating_expenses'],
            self::VAT, self::TAXES, self::INCOME_TAX, self::DEFERRED_TAX => ['operating', 'taxes_paid'],
            self::INTEREST_EXPENSE => ['operating', 'interest_paid'],
            self::INTEREST_INCOME => ['operating', 'interest_received'],
            self::OTHER_INCOME, self::OTHER_EXPENSE, self::FX, self::CASH => ['operating', 'other_operating'],
            self::FIXED_ASSETS, self::DEPRECIATION => ['investing', 'fixed_assets'],
            self::INTANGIBLE_ASSETS, self::AMORTISATION => ['investing', 'intangible_assets'],
            self::INVESTMENTS, self::DEPOSITS => ['investing', 'investments'],
            self::OTHER_INVESTING => ['investing', 'other_investing'],
            self::BORROWINGS => ['financing', 'borrowings'],
            self::LEASE_LIABILITIES => ['financing', 'lease_liabilities'],
            self::EQUITY, self::OCI => ['financing', 'equity'],
            self::DIVIDENDS, self::RETAINED_EARNINGS => ['financing', 'dividends'],
            self::OTHER_FINANCING => ['financing', 'other_financing'],
        };
    }
}
