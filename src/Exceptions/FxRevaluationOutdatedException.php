<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ESolution\LaravelAccounting\Support\Trans;

/** The period's revaluation journal is posted with other figures than the ledger and rates give now: rerun with redo. */
class FxRevaluationOutdatedException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'FX_REVALUATION_OUTDATED';

    public function __construct(public string $journalNo)
    {
        parent::__construct(Trans::get('fx.errors.outdated', ['journal' => $journalNo]));
    }
}
