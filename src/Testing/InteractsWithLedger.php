<?php

namespace ESolution\LaravelAccounting\Testing;

use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Support\Money;
use PHPUnit\Framework\Assert as PHPUnit;

/**
 * For consumer tests against a real (test) database, with RefreshDatabase:
 *
 *   use InteractsWithLedger;
 *   $this->installLedger(['industry' => 'jasa']);
 *   ... post through your app ...
 *   $this->assertLedgerBalanced();
 *   $this->assertAccountBalance('piutang_usaha', '1110000.00');
 */
trait InteractsWithLedger
{
    protected function installLedger(array $options = []): array
    {
        return LedgerFactory::install($options);
    }

    protected function ledgerAccount(string $roleOrCode): Account
    {
        return LedgerFactory::account($roleOrCode);
    }

    /** Every posted (or reversed) journal balances. */
    protected function assertLedgerBalanced(): void
    {
        $journals = JournalEntry::query()->whereIn('status', JournalStatus::ledgerValues())->pluck('journal_no', 'id');
        PHPUnit::assertNotEmpty($journals, 'No posted journal in the ledger.');

        foreach (JournalEntryDetail::query()->whereIn('journal_entry_id', $journals->keys())->get()->groupBy('journal_entry_id') as $id => $lines) {
            $debit = Money::sum($lines->map(fn ($l) => $l->getRawOriginal('debit')));
            $credit = Money::sum($lines->map(fn ($l) => $l->getRawOriginal('credit')));
            PHPUnit::assertSame(0, Money::cmp($debit, $credit), "Journal {$journals[$id]} is not balanced: debit {$debit}, credit {$credit}.");
        }
    }

    /** Posted debit - credit of an account (role or code), optionally up to a date. */
    protected function assertAccountBalance(string $roleOrCode, string $expected, ?string $asOf = null): void
    {
        $account = LedgerFactory::account($roleOrCode);
        $journalIds = JournalEntry::query()->whereIn('status', JournalStatus::ledgerValues())
            ->when($asOf, fn ($q) => $q->whereDate('trx_date', '<=', $asOf))->pluck('id');
        $lines = JournalEntryDetail::query()->where('account_id', $account->id)->whereIn('journal_entry_id', $journalIds)->get();
        $balance = Money::sub(Money::sum($lines->map(fn ($l) => $l->getRawOriginal('debit'))), Money::sum($lines->map(fn ($l) => $l->getRawOriginal('credit'))));

        PHPUnit::assertSame(0, Money::cmp($balance, Money::of($expected)), "Balance of {$roleOrCode} ({$account->code}) is {$balance}, expected {$expected}.");
    }
}
