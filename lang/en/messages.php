<?php

// Validation and error messages of the 5.0 CoA, roles and statements features.
return [
    'account' => [
        'type_required' => 'The account type (account_type) is required and must be one of the available types.',
        'type_category_mismatch' => 'Account type :type does not match a category of type :category.',
        'normal_balance_mismatch' => 'The normal balance must be :expected for this account type (contra accounts use the opposite side).',
        'attribute_not_applicable' => 'The :attribute attribute does not apply to this account type.',
        'fiscal_treatment_invalid' => 'The fiscal treatment must be one of: :allowed.',
        'invalid_value' => 'The :attribute value is invalid.',
        'cash_tag_asset_only' => 'The "cash" cash-flow tag is for asset accounts (cash and cash equivalents) only.',
        'parent_missing' => 'The parent account was not found.',
        'parent_cycle' => 'The parent account cannot be the account itself or one of its descendants.',
        'parent_postable' => 'The parent account must be a header (non-postable) account.',
        'parent_type_mismatch' => 'The parent account must have the same statement element (asset, liability, equity, revenue or expense).',
        'header_has_children' => 'A header account with sub-accounts cannot become a postable account.',
    ],
    'roles' => [
        'unknown' => 'Unknown account role ":role".',
        'unmapped' => 'Account role ":role" is not mapped to an account.',
        'required_unmap' => 'Account role ":role" is a required role; map it to another account instead of removing the mapping.',
        'account_invalid' => 'The account for role ":role" must be active, postable and of element :type.',
        'scope_invalid' => 'The mapping scope must be one of: entity, branch, counterparty, product.',
    ],
    'template' => [
        'required_role_unmapped' => 'Required account role ":role" could not be mapped (its template account was skipped); map it with PUT account-roles/:role before posting or closing.',
        'invalid_option' => 'Invalid template :option ":value". Choose one of: :allowed.',
        'legacy_coa' => 'The existing chart of accounts was not created from a 5.0 template (legacy CoA). The template was not installed so the accounts do not mix; map them with accounting:coa:migrate or run with the allow_legacy option.',
        'code_conflict' => 'Account code :code is already used by another account (":name"); the template does not overwrite it. Use accounting:coa:migrate.',
    ],
    'migrate' => [
        'file_missing' => 'Mapping file :file not found.',
        'header_invalid' => 'Required mapping file columns: account_code and template_code or roles.',
        'account_missing' => 'Line :line: no account with code :code.',
        'template_missing' => 'Line :line: template code :code is not in the selected template.',
        'role_unknown' => 'Line :line: unknown account role ":role".',
    ],
    'statements' => [
        'dimension_unavailable' => 'The :dimension filter is not available in the journal schema yet (missing column).',
        'account_required' => 'An account is required for the general ledger.',
    ],
];
