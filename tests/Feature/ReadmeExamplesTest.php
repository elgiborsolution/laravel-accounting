<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Testing\InteractsWithLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

/** The README quick-start code runs as written against a fresh install. */
class ReadmeExamplesTest extends TestCase
{
    use InteractsWithLedger;
    use RefreshDatabase;

    public function test_quick_start_payload_posts(): void
    {
        $readme = file_get_contents(__DIR__.'/../../README.md');
        $section = substr($readme, strpos($readme, '## Quick start'));
        $this->assertSame(1, preg_match('/```php\n(.*?)```/s', $section, $m), 'Quick start has a php block.');

        $this->installLedger();
        eval($m[1]);

        $journal = JournalEntry::query()->where('idempotency_key', 'invoice:INV/2026/03/0001')->sole();
        $this->assertSame('posted', $journal->status->value);
        $this->assertLedgerBalanced();
        $this->assertAccountBalance('piutang_usaha', '1500000.00');
    }
}
