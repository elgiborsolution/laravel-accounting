<?php

namespace ESolution\LaravelAccounting\Exceptions;

use ElgiborSolution\Support\Http\ApiResponse;
use ElgiborSolution\Support\Http\PackageRoutes;
use ESolution\LaravelAccounting\Support\Money;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A PPN netting / current income tax journal of the period is posted with other figures than the ledger gives now
 * (late postings): reverse it and post again. Figures are per account role (debit - credit).
 */
class TaxSettlementOutdatedException extends AccountingException
{
    public const STATUS = 409;

    public const ERROR_CODE = 'TAX_NETTING_OUTDATED';

    /** @var array<string, string> */
    public array $delta = [];

    /**
     * @param  array<string, string>  $posted
     * @param  array<string, string>  $current
     */
    public function __construct(public string $journalNo, public array $posted, public array $current)
    {
        foreach (array_unique([...array_keys($posted), ...array_keys($current)]) as $role) {
            $delta = Money::sub($current[$role] ?? '0', $posted[$role] ?? '0');
            if (! Money::isZero($delta)) {
                $this->delta[$role] = $delta;
            }
        }
        $summary = implode(', ', array_map(fn ($role, $value) => "{$role} {$value}", array_keys($this->delta), $this->delta));
        parent::__construct(Trans::get('tax.errors.settlement_outdated', ['journal' => $journalNo, 'delta' => $summary]));
    }

    public function responseData(): array
    {
        return ['posted' => $this->posted, 'current' => $this->current, 'delta' => $this->delta];
    }

    /** Envelope mode (laravel-support renders package errors without extra fields): same body plus the figures. */
    public function render(Request $request): ?JsonResponse
    {
        if (! ApiResponse::enabled() || PackageRoutes::packageOf($request) === null) {
            return null;
        }
        $response = ApiResponse::error($this->getMessage(), $this->status(), null, $this->errorCode());

        return $response->setData((array) $response->getData(true) + $this->responseData());
    }
}
