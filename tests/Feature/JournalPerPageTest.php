<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Tests\Support\SeedsLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

class JournalPerPageTest extends TestCase
{
    use RefreshDatabase;
    use SeedsLedger;

    public function test_per_page_is_capped_by_config_and_at_least_one(): void
    {
        $this->seedLedgerAccounts();
        foreach (['2026-07-10', '2026-07-11', '2026-07-12'] as $date) {
            $this->postJournal($date, 'cash', 'capital', 100);
        }
        config()->set('accounting.max_per_page', 2);

        $this->getJson('/api/accounting/journals?per_page=100000')->assertOk()
            ->assertJsonPath('per_page', 2)->assertJsonCount(2, 'data');
        $this->getJson('/api/accounting/journals?per_page=0')->assertOk()
            ->assertJsonPath('per_page', 1)->assertJsonCount(1, 'data');
        $this->getJson('/api/accounting/journals?per_page=2')->assertOk()->assertJsonPath('per_page', 2);
    }
}
