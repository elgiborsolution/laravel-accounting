<?php

namespace ESolution\LaravelAccounting\Enums;

/**
 * Account class, stored explicitly per account (never derived from the code's first digit).
 * Order follows the Indonesian convention 1-9 (compliance reference §2.1).
 */
enum AccountType: string
{
    case ASSET = 'asset';
    case LIABILITY = 'liability';
    case EQUITY = 'equity';
    case REVENUE = 'revenue';
    case COST_OF_REVENUE = 'cost_of_revenue';
    case OPERATING_EXPENSE = 'operating_expense';
    case OTHER_INCOME = 'other_income';
    case OTHER_EXPENSE = 'other_expense';
    case INCOME_TAX = 'income_tax';

    /** Financial-statement element (the category `type` vocabulary). */
    public function element(): string
    {
        return match ($this) {
            self::ASSET => 'asset',
            self::LIABILITY => 'liability',
            self::EQUITY => 'equity',
            self::REVENUE, self::OTHER_INCOME => 'revenue',
            default => 'expense',
        };
    }

    public function normalBalance(): NormalBalance
    {
        return in_array($this->element(), ['asset', 'expense'], true) ? NormalBalance::DEBIT : NormalBalance::CREDIT;
    }

    public function isProfitOrLoss(): bool
    {
        return in_array($this->element(), ['revenue', 'expense'], true);
    }

    public function isBalanceSheet(): bool
    {
        return ! $this->isProfitOrLoss();
    }

    /** Default class for an element (accounts created without an explicit type). */
    public static function forElement(string $element): self
    {
        return match (strtolower($element)) {
            'asset' => self::ASSET,
            'liability' => self::LIABILITY,
            'equity' => self::EQUITY,
            'revenue' => self::REVENUE,
            default => self::OPERATING_EXPENSE,
        };
    }

    public function label(?string $locale = null): string
    {
        return (string) __('accounting::enums.account_type.'.$this->value, [], $locale);
    }
}
