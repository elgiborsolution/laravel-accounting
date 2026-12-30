<?php

namespace ESolution\LaravelAccounting\Tests\Support;

use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Services\JournalService;

/** The shared test ledger: tenant n books every amount x n (kas account code varies). */
final class ConsolidatedLedger
{
    public static function book(int $n, string $kas): void
    {
        self::journal('2025-01-10', $kas, '4101', 200 * $n);   // last year (YoY)
        self::journal('2025-12-10', $kas, '4101', 400 * $n);   // previous month (MoM)
        self::journal('2026-01-05', $kas, '3101', 1000 * $n);  // capital
        self::journal('2026-01-10', $kas, '4101', 500 * $n);   // sales
        self::journal('2026-01-11', '5101', $kas, 300 * $n);   // cost of sales
        self::journal('2026-01-20', '6204', $kas, 100 * $n);   // rent
    }

    public static function sale(string $date, string $kas, int $amount): void
    {
        self::journal($date, $kas, '4101', $amount);
    }

    private static function journal(string $date, string $debit, string $credit, int $amount): void
    {
        $id = fn (string $code) => Account::query()->where('code', $code)->value('id');
        app(JournalService::class)->journalManual([
            'trx_date' => $date,
            'details' => [
                ['account_id' => $id($debit), 'type' => 'D', 'amount' => $amount],
                ['account_id' => $id($credit), 'type' => 'K', 'amount' => $amount],
            ],
        ]);
    }
}
