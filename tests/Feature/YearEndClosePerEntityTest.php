<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Facades\Accounting;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\FiscalYearClosing;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Services\ClosingService;
use ESolution\LaravelAccounting\Services\DoctorService;
use ESolution\LaravelAccounting\Services\OpeningBalanceService;
use ESolution\LaravelAccounting\Services\StatementService;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Support\Facades\File;

/**
 * Release review B2: the year-end close posts one closing journal per entity (and branch), stamped with it, into
 * the saldo_laba account resolved for it; per-entity statements of the next year open clean; reopen reverses all.
 * Column tenancy, 2 tenants x 2 entities.
 */
class YearEndClosePerEntityTest extends TestCase
{
    protected function tearDown(): void
    {
        File::delete(config_path('accounting.php'));

        parent::tearDown();
    }

    private function as(string $tenant, \Closure $callback): mixed
    {
        return app(TenantResolver::class)->runAs($tenant, $callback);
    }

    private function doctorError(string $code): ?array
    {
        $finding = collect(app(DoctorService::class)->run())->firstWhere('code', $code);

        return $finding['severity'] === 'error' ? $finding : null;
    }

    public function test_close_and_reopen_per_entity_and_branch(): void
    {
        foreach (['toko-a', 'toko-b'] as $tenant) {
            $this->artisan('accounting:install', ['--tenancy' => 'column', '--tenant' => $tenant, '--industry' => 'dagang', '--entity' => 'pt', '--tier' => 'sak_ep', '--no-interaction' => true])->assertSuccessful();
        }
        config(['accounting.tenancy.mode' => 'column']);

        $this->as('toko-b', function () {
            Accounting::taxPosting()->salesWithPpn(['trx_date' => '2025-03-10', 'price' => '7000000', 'entity_id' => 1, 'idempotency_key' => 'b1']);
        });

        $this->as('toko-a', function () {
            $opening = app(OpeningBalanceService::class);
            $opening->import([['account_code' => '110103', 'debit' => '100000000'], ['account_code' => '3101', 'credit' => '100000000']], '2025-01-01', ['entity_id' => 1]);
            $opening->import([['account_code' => '110103', 'debit' => '50000000'], ['account_code' => '3101', 'credit' => '50000000']], '2025-01-01', ['entity_id' => 2]);
            $tax = Accounting::taxPosting();
            $tax->salesWithPpn(['trx_date' => '2025-01-10', 'price' => '10000000', 'entity_id' => 1, 'idempotency_key' => 's1']);
            $tax->salesWithPpn(['trx_date' => '2025-01-11', 'price' => '4000000', 'entity_id' => 1, 'branch_id' => 'B1', 'idempotency_key' => 's1-b1']);
            $tax->salesWithPpn(['trx_date' => '2025-01-10', 'price' => '20000000', 'entity_id' => 2, 'idempotency_key' => 's2']);
            $tax->purchaseWithPpn(['trx_date' => '2025-01-11', 'price' => '5000000', 'entity_id' => 2, 'cost_account_id' => (string) Account::where('code', '6204')->value('id'), 'idempotency_key' => 'p2']);

            $st = app(StatementService::class);
            $profit = fn (int $entity) => $st->profitOrLoss('2025-01-01', '2025-12-31', null, null, ['entity_id' => $entity])['totals']['laba_tahun_berjalan']['current'];
            $before = [1 => $profit(1), 2 => $profit(2)];
            $this->assertSame('14000000.00', $before[1]);
            $this->assertSame('15000000.00', $before[2]);

            $closing = app(ClosingService::class);
            for ($m = 1; $m <= 12; $m++) {
                $closing->closeMonth(2025, $m);
            }
            $record = $closing->closeYear(2025);

            $journals = JournalEntry::query()->where('source_type', ClosingService::CLOSING_SOURCE_TYPE)->orderBy('id')->get();
            $this->assertEqualsCanonicalizing([['1', null], ['1', 'B1'], ['2', null]], $journals->map(fn ($j) => [(string) $j->entity_id, $j->branch_id])->all());
            $this->assertContains((string) $record->journal_entry_id, $journals->pluck('id')->map(fn ($id) => (string) $id)->all());
            $this->assertCount(3, $closing->closingJournals(2025));
            $this->assertStringContainsString('Jurnal penutup tahun buku 2025', (string) $journals->first()->description);

            foreach ([1 => '14000000.00', 2 => '15000000.00'] as $entity => $expected) {
                $fp = $st->financialPosition('2026-01-31', null, ['entity_id' => $entity]);
                $rows = collect($fp['rows']);
                $this->assertNull($rows->firstWhere('key', 'saldo_laba_belum_ditutup'), "entity $entity: no unclosed prior earnings");
                $this->assertSame($expected, $rows->firstWhere('code', '3104')['amounts']['current'], "entity $entity saldo laba");
                $this->assertTrue($fp['checks']['is_balanced']['current']);
                $this->assertSame($before[$entity], $profit($entity), 'closing does not change the closed year P&L');

                $tb = $st->trialBalance('2026-01-01', '2026-01-31', ['entity_id' => $entity]);
                $pl = collect($tb['rows'])->filter(fn ($r) => in_array($r['account_type'], ['revenue', 'cost_of_revenue', 'operating_expense', 'other_income', 'other_expense', 'income_tax'], true));
                $this->assertSame([], $pl->values()->all(), "entity $entity: P&L accounts open the next year at zero");
            }
            $branch = collect($st->financialPosition('2026-01-31', null, ['entity_id' => 1, 'branch_id' => 'B1'])['rows']);
            $this->assertNull($branch->firstWhere('key', 'saldo_laba_belum_ditutup'));
            $this->assertNull($this->doctorError('closed_year_profit_loss'));

            // Reopen reverses every closing journal; close again is clean.
            $closing->reopenYear(2025);
            $this->assertSame(0, $closing->closingJournals(2025)->count());
            $this->assertSame(3, JournalEntry::query()->where('source_type', ClosingService::CLOSING_SOURCE_TYPE)->where('is_reversal', true)->count());
            $fp = collect($st->financialPosition('2026-01-31', null, ['entity_id' => 2])['rows']);
            $this->assertSame('15000000.00', $fp->firstWhere('key', 'saldo_laba_belum_ditutup')['amounts']['current']);
            $closing->closeYear(2025);
            $this->assertCount(3, $closing->closingJournals(2025));
            $this->assertNull($this->doctorError('closed_year_profit_loss'));
        });

        // Tenant B: its own P&L untouched by tenant A's close; its open year is not flagged.
        $this->as('toko-b', function () {
            $this->assertSame(0, JournalEntry::query()->where('source_type', ClosingService::CLOSING_SOURCE_TYPE)->count());
            $this->assertNull($this->doctorError('closed_year_profit_loss'));

            // A year marked closed without closing journals (e.g. a pre-5.0 close) is an error.
            FiscalYearClosing::create(['fiscal_year' => 2025, 'closed_at' => now()]);
            $error = $this->doctorError('closed_year_profit_loss');
            $this->assertNotNull($error);
            $this->assertSame(2025, $error['details']['groups'][0]['fiscal_year']);
            $this->assertSame('1', $error['details']['groups'][0]['entity_id']);
        });
    }
}
