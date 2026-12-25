<?php

namespace ESolution\LaravelAccounting\Models;

class FiscalYearClosing extends TransactionDataModel
{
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
