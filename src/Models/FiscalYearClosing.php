<?php

namespace ESolution\LaravelAccounting\Models;

use ESolution\LaravelAccounting\Models\Concerns\Audited;

class FiscalYearClosing extends TransactionDataModel
{
    use Audited;

    protected string $baseTable = 'fiscal_year_closings';

    protected $fillable = [
        'fiscal_year',
        'journal_entry_id',
        'closed_at',
        'closed_by',
    ];

    protected $casts = [
        'fiscal_year' => 'integer',
        'closed_at' => 'datetime',
    ];
}
