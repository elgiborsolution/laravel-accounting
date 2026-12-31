<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use Closure;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Contracts\TenantRunner;
use ESolution\LaravelAccounting\Events\ClosingRunCompleted;
use ESolution\LaravelAccounting\Events\ClosingRunItemFailed;
use ESolution\LaravelAccounting\Events\ClosingRunStarted;
use ESolution\LaravelAccounting\Exceptions\ClosingRunConflictException;
use ESolution\LaravelAccounting\Exceptions\TenantRequiredException;
use ESolution\LaravelAccounting\Jobs\CloseTenantMonthJob;
use ESolution\LaravelAccounting\Models\ClosingRun;
use ESolution\LaravelAccounting\Models\ClosingRunItem;
use ESolution\LaravelAccounting\Models\FiscalPeriod;
use ESolution\LaravelAccounting\Models\FiscalYearClosing;
use ESolution\LaravelAccounting\Services\ClosingRunService;
use ESolution\LaravelAccounting\Services\ClosingService;
use ESolution\LaravelAccounting\Services\DoctorService;
use ESolution\LaravelAccounting\Tests\Support\SeedsLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** 5.2 G7b: orchestrated month close across tenants (docs/closing-runs.md). */
class ClosingRunsTest extends TestCase
{
    use RefreshDatabase;
    use SeedsLedger;

    private const TENANTS = ['tenant-a', 'tenant-b', 'tenant-c'];

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('tenancy.database.central_connection', 'testbench');
    }

    private function runs(): ClosingRunService
    {
        return app(ClosingRunService::class);
    }

    // ---------------------------------------------------------------- column tenancy

    private function useColumnTenancy(): void
    {
        config(['accounting.tenancy.mode' => 'column']);
        foreach (self::TENANTS as $tenant) {
            app(TenantResolver::class)->runAs($tenant, function () {
                $this->acc = [];
                $this->seedLedgerAccounts();
                $this->postJournal('2026-01-10', 'cash', 'revenue', 100);
            });
        }
    }

    private function periodClosed(string $tenant, int $year = 2026, int $month = 1): bool
    {
        return (bool) app(TenantRunner::class)->run($tenant, fn () => FiscalPeriod::query()->where('year', $year)->where('month', $month)->value('is_closed'));
    }

    /** Draft -> posted by raw SQL (allowed by the ledger guards) leaves an unbalanced posted journal. */
    private function postUnbalancedJournal(string $tenant): void
    {
        app(TenantResolver::class)->runAs($tenant, function () use ($tenant) {
            $id = (string) Str::uuid();
            DB::table('acc_journal_entries')->insert(['id' => $id, 'tenant_id' => $tenant, 'journal_no' => 'RAW/1', 'trx_date' => '2026-01-15', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('acc_journal_entry_details')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'journal_entry_id' => $id, 'account_id' => $this->acc['cash']->id, 'debit' => 5, 'credit' => 0, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('acc_journal_entries')->where('id', $id)->update(['status' => 'posted']);
        });
    }

    public function test_column_mode_closes_every_tenant_and_rerun_is_idempotent(): void
    {
        $this->useColumnTenancy();
        Event::fake([ClosingRunStarted::class, ClosingRunCompleted::class, ClosingRunItemFailed::class]);

        $run = $this->runs()->create('2026-01', null, ['requested_by' => 7]);
        $this->assertSame(self::TENANTS, $run->items()->pluck('tenant_key')->all(), 'null = every tenant with a ledger');
        $this->assertSame('2026-01-31', $run->cutoff_date->toDateString());
        // 5.3: without requested_by the Accounting::actingAs() key is recorded (system jobs, CLI without --user).
        $this->assertSame('job:close', \ESolution\LaravelAccounting\Facades\Accounting::actingAs('job:close', fn () => $this->runs()->create('2026-02', null))->requested_by);

        $run = $this->runs()->start($run, true);

        $this->assertSame(ClosingRun::COMPLETED, $run->status);
        $this->assertNotNull($run->finished_at);
        $this->assertSame([ClosingRunItem::SUCCEEDED], $run->items()->pluck('status')->unique()->values()->all());
        $this->assertSame([1], $run->items()->pluck('attempts')->unique()->values()->all());
        foreach (self::TENANTS as $tenant) {
            $this->assertTrue($this->periodClosed($tenant));
            $this->assertSame('7', app(TenantRunner::class)->run($tenant, fn () => FiscalPeriod::query()->where('year', 2026)->where('month', 1)->value('closed_by')));
        }
        Event::assertDispatched(ClosingRunStarted::class, 1);
        Event::assertDispatched(ClosingRunCompleted::class, fn (ClosingRunCompleted $e) => $e->run->status === ClosingRun::COMPLETED);
        Event::assertNotDispatched(ClosingRunItemFailed::class);

        // Same period again: nothing left to close, every tenant skipped, run still completes.
        $again = $this->runs()->start($this->runs()->create('2026-01', ['tenant-a', 'tenant-b']), true);
        $this->assertSame(ClosingRun::COMPLETED, $again->status);
        $this->assertSame([ClosingRunItem::SKIPPED], $again->items()->pluck('status')->unique()->values()->all());
    }

    public function test_column_mode_failure_is_recorded_retried_with_attempts_and_flagged_by_doctor(): void
    {
        $this->useColumnTenancy();
        $this->postUnbalancedJournal('tenant-b');
        Event::fake([ClosingRunItemFailed::class, ClosingRunCompleted::class]);

        $run = $this->runs()->start($this->runs()->create('2026-01'), true);

        $this->assertSame(ClosingRun::FAILED, $run->status);
        $this->assertNull(ClosingRun::query()->whereKey($run->id)->value('active_key'), 'a finished run frees its period');
        $failed = $run->items()->where('tenant_key', 'tenant-b')->first();
        $this->assertSame(ClosingRunItem::FAILED, $failed->status);
        $this->assertStringContainsString('tidak seimbang', (string) $failed->last_error);
        $this->assertTrue($this->periodClosed('tenant-a'));
        $this->assertFalse($this->periodClosed('tenant-b'), 'failed close rolled back');
        Event::assertDispatched(ClosingRunItemFailed::class, fn (ClosingRunItemFailed $e) => $e->item->tenant_key === 'tenant-b');

        // Doctor (for that tenant) warns about the failed close.
        $finding = app(TenantResolver::class)->runAs('tenant-b', fn () => collect(app(DoctorService::class)->run())->firstWhere('code', 'closing_runs'));
        $this->assertSame('warning', $finding['severity']);
        $this->assertSame('tenant-b', $finding['details']['failed'][0]['tenant_key']);
        $okForA = app(TenantResolver::class)->runAs('tenant-a', fn () => collect(app(DoctorService::class)->run())->firstWhere('code', 'closing_runs'));
        $this->assertSame('ok', $okForA['severity']);

        // Retry: only the failed tenant runs again; still unbalanced -> attempts 2, still failed.
        $run = $this->runs()->retryFailed($run, null, true);
        $this->assertSame(ClosingRun::FAILED, $run->status);
        $this->assertSame(2, $run->items()->where('tenant_key', 'tenant-b')->value('attempts'));
        $this->assertSame(1, $run->items()->where('tenant_key', 'tenant-a')->value('attempts'));

        // Nothing failed among the selected tenants: 409.
        $this->expectException(ClosingRunConflictException::class);
        $this->runs()->retryFailed($run, ['tenant-a'], true);
    }

    public function test_doctor_ignores_a_failure_superseded_by_a_later_run_that_closed_the_tenant(): void
    {
        $this->useColumnTenancy();
        // Run A: tenant-b's close fails (posted journals are immutable on mysql/pgsql, so the failure is injected).
        $this->partialMock(ClosingService::class, fn ($mock) => $mock->shouldReceive('closeMonth')->andThrow(new \RuntimeException('boom')));
        $this->assertSame(ClosingRun::FAILED, $this->runs()->start($this->runs()->create('2026-01', ['tenant-b']), true)->status);
        $this->forgetMock(ClosingService::class)->forgetMock(ClosingRunService::class);

        // Run B closes tenant-b: run A's failed item no longer warns.
        $this->assertSame(ClosingRun::COMPLETED, $this->runs()->start($this->runs()->create('2026-01', ['tenant-b']), true)->status);
        $this->assertTrue($this->periodClosed('tenant-b'));

        $finding = app(TenantResolver::class)->runAs('tenant-b', fn () => collect(app(DoctorService::class)->run())->firstWhere('code', 'closing_runs'));
        $this->assertSame('ok', $finding['severity']);
    }

    public function test_close_year_scope_closes_the_fiscal_year_after_the_last_month(): void
    {
        $this->useColumnTenancy();
        app(TenantResolver::class)->runAs('tenant-a', function () {
            for ($m = 1; $m <= 11; $m++) {
                app(ClosingService::class)->closeMonth(2026, $m);
            }
        });

        try {
            $this->runs()->create('2026-11', ['tenant-a'], ['close_year' => true]);
            $this->fail('close_year outside the last fiscal month accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('close_year', $e->errors());
        }

        $run = $this->runs()->start($this->runs()->create('2026-12', ['tenant-a'], ['close_year' => true]), true);

        $this->assertSame(ClosingRun::SCOPE_MONTH_AND_YEAR, $run->scope);
        $this->assertSame(ClosingRun::COMPLETED, $run->status, (string) $run->items()->value('last_error'));
        $this->assertTrue(app(TenantResolver::class)->runAs('tenant-a', fn () => FiscalYearClosing::query()->where('fiscal_year', 2026)->exists()));
    }

    // ---------------------------------------------------------------- connection tenancy (database per tenant)

    /** Each tenant key = its own SQLite database; the runner switches the default connection like stancl does. */
    private function useConnectionTenancy(array $tenants): void
    {
        config(['accounting.tenancy.mode' => 'connection']);
        foreach ($tenants as $tenant) {
            $this->provisionTenantDatabase($tenant);
        }

        app()->instance(TenantRunner::class, new class implements TenantRunner
        {
            public function keys(): array
            {
                return [];
            }

            public function run(string $tenantKey, Closure $callback): mixed
            {
                $connection = 'db_'.str_replace('-', '_', $tenantKey);
                if (config("database.connections.{$connection}") === null) {
                    throw new TenantRequiredException('Tenant '.$tenantKey.' has no database.');
                }

                $previous = DB::getDefaultConnection();
                DB::setDefaultConnection($connection);
                try {
                    return $callback();
                } finally {
                    DB::setDefaultConnection($previous);
                }
            }
        });
    }

    private function provisionTenantDatabase(string $tenant): void
    {
        $connection = 'db_'.str_replace('-', '_', $tenant);
        Config::set("database.connections.{$connection}", ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
        DB::purge($connection);
        $this->migrateAccounting($connection);

        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection($connection);
        try {
            $this->acc = [];
            $this->seedLedgerAccounts();
            $this->postJournal('2026-01-10', 'cash', 'revenue', 100);
        } finally {
            DB::setDefaultConnection($previous);
        }
    }

    public function test_connection_mode_runs_on_the_central_connection_and_closes_each_tenant_database(): void
    {
        $this->useConnectionTenancy(['tenant-a', 'tenant-b']);

        $run = $this->runs()->start($this->runs()->create('2026-01', self::TENANTS), true);

        // Tracking rows live on the central (testbench) connection, never in a tenant database.
        $this->assertSame(1, DB::connection('testbench')->table('acc_closing_runs')->count());
        $this->assertFalse(DB::connection('db_tenant_a')->getSchemaBuilder()->hasTable('acc_closing_runs'));

        $this->assertSame(ClosingRun::FAILED, $run->status);
        $this->assertSame(['succeeded', 'succeeded', 'failed'], $run->items()->pluck('status')->all());
        $this->assertTrue((bool) DB::connection('db_tenant_a')->table('acc_fiscal_periods')->where('year', 2026)->where('month', 1)->value('is_closed'));
        $this->assertTrue((bool) DB::connection('db_tenant_b')->table('acc_fiscal_periods')->where('year', 2026)->where('month', 1)->value('is_closed'));
        $this->assertSame(0, DB::connection('testbench')->table('acc_fiscal_periods')->count(), 'central ledger untouched');

        // Provision the missing tenant, retry: only tenant-c runs, the run completes.
        $this->provisionTenantDatabase('tenant-c');
        $run = $this->runs()->retryFailed($run->id, null, true);

        $this->assertSame(ClosingRun::COMPLETED, $run->status);
        $this->assertSame([1, 1, 2], $run->items()->pluck('attempts')->all());
        $this->assertTrue((bool) DB::connection('db_tenant_c')->table('acc_fiscal_periods')->where('year', 2026)->where('month', 1)->value('is_closed'));
    }

    // ---------------------------------------------------------------- concurrency, queue, cancel

    public function test_one_active_run_per_period(): void
    {
        $this->useColumnTenancy();
        Queue::fake();

        $first = $this->runs()->start($this->runs()->create('2026-01'));
        $this->assertSame(ClosingRun::RUNNING, $first->status);
        Queue::assertPushed(CloseTenantMonthJob::class, 3);

        try {
            $this->runs()->create('2026-01', ['tenant-a']);
            $this->fail('second active run of the same period accepted');
        } catch (ClosingRunConflictException $e) {
            $this->assertSame(409, $e->status());
            $this->assertStringContainsString('2026-01', $e->getMessage());
        }

        // Another period is independent.
        $this->assertSame(ClosingRun::PENDING, $this->runs()->create('2026-02')->status);
        $this->assertSame(1, ClosingRun::query()->where('period', '2026-01')->count());
    }

    public function test_queued_job_claims_its_item_once_and_cancel_skips_the_rest(): void
    {
        $this->useColumnTenancy();
        Queue::fake();
        $run = $this->runs()->start($this->runs()->create('2026-01'));

        $jobs = Queue::pushed(CloseTenantMonthJob::class)->values();
        $jobs[0]->handle($this->runs());
        $jobs[0]->handle($this->runs()); // duplicate delivery: no-op

        $item = ClosingRunItem::query()->find($jobs[0]->itemId);
        $this->assertSame(ClosingRunItem::SUCCEEDED, $item->status);
        $this->assertSame(1, $item->attempts);

        $run = $this->runs()->cancel($run);
        $this->assertSame(ClosingRun::CANCELLED, $run->status);
        $this->assertSame(2, $run->items()->where('status', ClosingRunItem::SKIPPED)->count());

        // A late job of a cancelled run does nothing; the period is free for a new run.
        $jobs[1]->handle($this->runs());
        $this->assertSame(ClosingRunItem::SKIPPED, ClosingRunItem::query()->find($jobs[1]->itemId)->status);
        $this->assertSame(ClosingRun::PENDING, $this->runs()->create('2026-01')->status);

        $this->expectException(ClosingRunConflictException::class);
        $this->runs()->cancel($run);
    }

    // ---------------------------------------------------------------- API + CLI

    public function test_api_creates_lists_shows_retries_and_refuses_a_second_active_run(): void
    {
        $this->useColumnTenancy();
        Queue::fake();

        $created = $this->postJson('/api/accounting/closing-runs', ['period' => '2026-01', 'tenants' => ['tenant-a', 'tenant-b']])
            ->assertCreated()
            ->assertJsonPath('data.status', 'running')
            ->assertJsonPath('data.counts.pending', 2)
            ->assertJsonPath('data.items.0.tenant_key', 'tenant-a');
        $id = $created->json('data.id');
        $this->assertArrayNotHasKey('active_key', $created->json('data'));

        $this->postJson('/api/accounting/closing-runs', ['period' => '2026-01'])
            ->assertStatus(409)->assertJsonPath('code', 'ACCOUNTING_CLOSING_RUN_CONFLICT');
        $this->postJson('/api/accounting/closing-runs', ['period' => '2026-13'])->assertStatus(422);

        Queue::pushed(CloseTenantMonthJob::class)->each(fn (CloseTenantMonthJob $job) => $job->handle($this->runs()));

        $this->getJson('/api/accounting/closing-runs?period=2026-01')->assertOk()->assertJsonPath('data.data.0.id', $id)->assertJsonPath('data.data.0.status', 'completed');
        $this->getJson("/api/accounting/closing-runs/{$id}")->assertOk()->assertJsonPath('data.counts.succeeded', 2);
        $this->postJson("/api/accounting/closing-runs/{$id}/retry")->assertStatus(409);
        $this->postJson("/api/accounting/closing-runs/{$id}/cancel")->assertStatus(409);
        $this->getJson('/api/accounting/tenant-a/closing-runs')->assertNotFound();
    }

    public function test_api_requires_permission_and_access_to_every_tenant(): void
    {
        $this->useColumnTenancy();
        Queue::fake();
        Gate::define('elgibor.tenant-access', fn ($user, string $tenant) => $tenant !== 'tenant-c');

        $this->postJson('/api/accounting/closing-runs', ['period' => '2026-01', 'tenants' => ['tenant-a', 'tenant-c']])->assertForbidden();
        $this->postJson('/api/accounting/closing-runs', ['period' => '2026-01'])->assertForbidden(); // every tenant includes tenant-c
        $this->assertSame(0, ClosingRun::query()->count());

        $this->grantAllAbilities = false;
        $this->getJson('/api/accounting/closing-runs')->assertForbidden();
        $this->postJson('/api/accounting/closing-runs', ['period' => '2026-01', 'tenants' => ['tenant-a']])->assertForbidden();
        Gate::define('Accounting.ClosingRuns.Create', fn () => true);
        $this->postJson('/api/accounting/closing-runs', ['period' => '2026-01', 'tenants' => ['tenant-a']])->assertCreated();
    }

    public function test_cli_close_run_and_retry_failed(): void
    {
        $this->useColumnTenancy();
        $this->postUnbalancedJournal('tenant-c');

        $this->artisan('accounting:close-run', ['--period' => '2026-01', '--sync' => true])
            ->expectsOutputToContain('tenant-c')
            ->assertFailed();
        $this->assertTrue($this->periodClosed('tenant-a'));

        $this->artisan('accounting:close-run', ['--period' => '2026-01', '--retry-failed' => true, '--tenants' => 'tenant-c', '--sync' => true])->assertFailed();
        $this->assertSame(2, ClosingRunItem::query()->where('tenant_key', 'tenant-c')->value('attempts'));

        $this->artisan('accounting:close-run', ['--period' => '2026-02', '--tenants' => 'tenant-a,tenant-b', '--sync' => true])->assertSuccessful();
        $this->artisan('accounting:close-run', ['--period' => '2026-03', '--retry-failed' => true])->assertFailed();
        $this->artisan('accounting:close-run', ['--period' => 'bad'])->assertFailed();
    }

    public function test_api_index_and_show_hide_runs_with_tenants_the_user_may_not_access(): void
    {
        $this->useColumnTenancy();
        Queue::fake();
        $visible = $this->runs()->create('2026-01', ['tenant-a', 'tenant-b']);
        $mixed = $this->runs()->create('2026-02', ['tenant-a', 'tenant-c']);
        Gate::define('elgibor.tenant-access', fn ($user, string $tenant) => $tenant !== 'tenant-c');

        $ids = collect($this->getJson('/api/accounting/closing-runs')->assertOk()->json('data.data'))->pluck('id')->all();
        $this->assertSame([$visible->id], $ids);
        $this->getJson("/api/accounting/closing-runs/{$mixed->id}")->assertForbidden();
        $this->getJson("/api/accounting/closing-runs/{$visible->id}")->assertOk()->assertJsonPath('data.items.1.tenant_key', 'tenant-b');

        // Closed by default: no tenant access at all = nothing listed.
        Gate::define('elgibor.tenant-access', fn () => false);
        $this->assertSame([], $this->getJson('/api/accounting/closing-runs')->assertOk()->json('data.data'));
    }

    public function test_a_stale_worker_cannot_overwrite_the_result_of_a_retry_and_doctor_flags_stuck_items(): void
    {
        $this->useColumnTenancy();
        Queue::fake();
        $run = $this->runs()->start($this->runs()->create('2026-01', ['tenant-a']));
        $itemId = (string) $run->items()->value('id');
        $default = app(TenantRunner::class);

        // Worker 1 "hangs": meanwhile its item turns stale, is retried and re-claimed by worker 2 (still running).
        app()->instance(TenantRunner::class, new class($default, $itemId, $run) implements TenantRunner
        {
            public function __construct(private TenantRunner $inner, private string $itemId, private ClosingRun $run) {}

            public function keys(): array
            {
                return $this->inner->keys();
            }

            public function run(string $tenantKey, Closure $callback): mixed
            {
                ClosingRunItem::query()->whereKey($this->itemId)->update(['started_at' => now()->subHours(3)]);
                app(ClosingRunService::class)->retryFailed($this->run);
                ClosingRunItem::query()->whereKey($this->itemId)->update(['status' => 'running', 'attempts' => 2, 'started_at' => now()->subHours(3)]);

                return $this->inner->run($tenantKey, $callback);
            }
        });
        $this->runs()->process($itemId);

        $item = ClosingRunItem::query()->find($itemId);
        $this->assertSame([ClosingRunItem::RUNNING, 2], [$item->status, $item->attempts], 'worker 1 result discarded');
        $this->assertSame(ClosingRun::RUNNING, $run->fresh()->status, 'period still held by the run');

        // Worker 2 died too: the doctor warns, retryFailed takes the stuck item back.
        $finding = app(TenantResolver::class)->runAs('tenant-a', fn () => collect(app(DoctorService::class)->run())->firstWhere('code', 'closing_runs'));
        $this->assertSame('warning', $finding['severity']);
        $this->assertSame('running', $finding['details']['failed'][0]['status']);

        app()->instance(TenantRunner::class, $default);
        $run = $this->runs()->retryFailed($run, null, true);
        $this->assertSame(ClosingRun::COMPLETED, $run->status);
        $this->assertSame([ClosingRunItem::SKIPPED, 3], [$run->items()->value('status'), $run->items()->value('attempts')], 'month was closed by worker 1');
    }

    public function test_without_stancl_run_tables_use_the_default_connection_unless_configured(): void
    {
        config(['tenancy.database.central_connection' => null, 'accounting.closing_runs.connection' => null]);
        $this->assertNull(ClosingRun::connectionName());
        $this->registerTenant('t1');
        app()->instance(TenantRunner::class, new class implements TenantRunner
        {
            public function keys(): array
            {
                return ['t1'];
            }

            public function run(string $tenantKey, Closure $callback): mixed
            {
                return $callback();
            }
        });
        $this->migrateAccounting();
        $this->seedLedgerAccounts();

        $run = $this->runs()->start($this->runs()->create('2026-01'), true);
        $this->assertSame(['t1'], $run->items()->pluck('tenant_key')->all(), 'every tenant of TenantRunner::keys()');
        $this->assertSame(1, DB::connection('testbench')->table('acc_closing_runs')->count());

        // ACCOUNTING_CLOSING_RUNS_CONNECTION: tables are created and written there instead.
        Config::set('database.connections.runs', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
        config(['accounting.closing_runs.connection' => 'runs']);
        $this->migrateAccounting('runs');
        $this->assertSame('runs', ClosingRun::connectionName());
        $this->runs()->create('2026-02', ['t1']);
        $this->assertSame(1, DB::connection('runs')->table('acc_closing_runs')->count());
        $this->assertSame(1, DB::connection('testbench')->table('acc_closing_runs')->count());
    }

    public function test_tenant_database_connection_failure_is_stored_as_a_readable_message(): void
    {
        config(['accounting.default_language' => 'en']);
        $this->seedLedgerAccounts();
        app()->instance(TenantRunner::class, new class implements TenantRunner
        {
            public function keys(): array
            {
                return ['down', 'broken'];
            }

            public function run(string $tenantKey, Closure $callback): mixed
            {
                throw $tenantKey === 'down'
                    ? new \Illuminate\Database\QueryException('tenant', 'select 1', [], new \PDOException('SQLSTATE[08006] [7] connection to server at "10.0.0.9" failed'))
                    : new \RuntimeException('boom');
            }
        });

        $run = $this->runs()->start($this->runs()->create('2026-01'), true);
        $errors = $run->items()->pluck('last_error', 'tenant_key');

        $this->assertStringStartsWith('Tenant down is unavailable:', $errors['down']);
        $this->assertStringContainsString('(QueryException)', $errors['down']);
        $this->assertStringNotContainsString('10.0.0.9', $errors['down'], 'driver detail stays in the log');
        $this->assertSame('Unexpected error (RuntimeException). See the application log.', $errors['broken']);
    }
}
