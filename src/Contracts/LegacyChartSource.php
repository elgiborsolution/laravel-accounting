<?php

namespace ESolution\LaravelAccounting\Contracts;

/**
 * An existing chart of accounts to adopt with its own codes (`accounting:coa:import`), e.g. an app reading its
 * legacy `gl_accounts` table. Bind your class and pass its class name as the command's source.
 */
interface LegacyChartSource
{
    /**
     * One array per account with the CSV column names as keys: code, name, account_type, parent_code and optionally
     * normal_balance, cash_flow_tag, is_monetary, active, category_code and the other classification attributes
     * (current_class, cash_flow_activity, expense_function, ...). See docs/coa.md "Bring your own chart".
     *
     * @return iterable<array<string, mixed>>
     */
    public function accounts(): iterable;
}
