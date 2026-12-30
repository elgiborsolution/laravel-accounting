<?php

namespace ESolution\LaravelAccounting\Enums;

use ESolution\LaravelAccounting\Support\Trans;

/** Budget lifecycle: draft (editable) -> approved -> locked (final; a change is a new version). */
enum BudgetStatus: string
{
    case DRAFT = 'draft';
    case APPROVED = 'approved';
    case LOCKED = 'locked';

    public function label(): string
    {
        return Trans::get('budgets.status.'.$this->value);
    }
}
