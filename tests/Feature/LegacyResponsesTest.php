<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Exceptions\PeriodLockedException;
use ESolution\LaravelAccounting\Services\ClosingService;
use ESolution\LaravelAccounting\Tests\Support\SeedsLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Auth\AuthManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * Golden responses of every endpoint, recorded from 3.3.1 (before the envelope existed).
 * With the envelope off the package must answer byte-identically (status + raw body).
 * Re-record only on purpose: RECORD_LEGACY=1 vendor/bin/phpunit --filter LegacyResponsesTest
 */
class LegacyResponsesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsLedger;

    public const FIXTURE = __DIR__.'/../Fixtures/legacy/responses.json';

    protected function setUp(): void
    {
        parent::setUp();

        $n = 0;
        Str::createUuidsUsing(function () use (&$n) {
            return Uuid::fromString(sprintf('00000000-0000-4000-8000-%012d', ++$n));
        });
        Carbon::setTestNow('2026-12-01 10:00:00');
        config(['app.debug' => false]);
        // The 3.x contract is English: ACCOUNTING_LOCALE=en reproduces it; the 5.0 default (id) is Indonesian.
        config(['accounting.locale' => 'en']);

        // Tenant access: user 1 may use tenant-a, nobody else (3.x gate gets the model, 4.x gate the key).
        Gate::define('accounting-tenant-access', fn ($user, $tenant) => (int) $user->id === 1 && $tenant->getKey() === 'tenant-a');
        Gate::define('elgibor.tenant-access', fn ($user, string $tenant) => (int) $user->id === 1 && $tenant === 'tenant-a');
    }

    protected function tearDown(): void
    {
        Str::createUuidsNormally();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_off_mode_answers_byte_identically_to_the_legacy_release(): void
    {
        $actual = $this->scenario();

        if (env('RECORD_LEGACY')) {
            // The fixture is the 3.x contract: never overwrite it in CI, and never let a recording run pass.
            $this->assertEmpty(env('CI'), 'RECORD_LEGACY must not be set in CI');
            @mkdir(dirname(self::FIXTURE), 0777, true);
            file_put_contents(self::FIXTURE, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
            $this->markTestIncomplete('Recorded '.self::FIXTURE.'; review the diff, then rerun without RECORD_LEGACY.');
        }

        $expected = json_decode(file_get_contents(self::FIXTURE), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(array_keys($expected), array_keys($actual), 'same cases');
        foreach ($expected as $case => $response) {
            // The 404 text of a missing model comes from the framework's handler, not the package: Laravel 13.50
            // answers "Not Found" instead of naming the model class. Compare that message up to the framework.
            [$response, $actual[$case]] = array_map(self::frameworkNotFound(...), [$response, $actual[$case]]);
            // Recorded on SQLite; MySQL/PostgreSQL order some columns differently (e.g. parent_id ->after()):
            // there the decoded bodies must be equal up to key order.
            self::databaseDriver() === 'sqlite'
                ? $this->assertSame($response, $actual[$case], "legacy response changed: {$case}")
                : $this->assertSame(self::sorted($response), self::sorted($actual[$case]), "legacy response changed: {$case}");
        }
    }

    private static function frameworkNotFound(array $response): array
    {
        if (($response['status'] ?? null) === 404 && is_string($response['body'] ?? null)) {
            $response['body'] = preg_replace('/"message": "No query results for model \[[^\]]+\][^"]*"/', '"message": "Not Found"', $response['body']);
        }

        return $response;
    }

    private static function sorted(array $response): array
    {
        $sort = function ($value) use (&$sort) {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map($sort, $value);
        };

        return ['status' => $response['status'], 'body' => $sort(json_decode($response['body'], true) ?? $response['body'])];
    }

    /**
     * Same scenario with ELGIBOR_RESPONSE_ENVELOPE on: every response is the legacy one converted by the
     * design's mechanical rule (old {status, message, data} -> same + errors: null, paginator -> data + meta,
     * error -> message [+ code]).
     */
    public function test_on_mode_converts_every_legacy_response_by_the_mechanical_rule(): void
    {
        config(['elgibor.responses.envelope' => true]);
        $legacy = json_decode(file_get_contents(self::FIXTURE), true, flags: JSON_THROW_ON_ERROR);

        $actual = $this->scenario();
        $this->assertSame(array_keys($legacy), array_keys($actual), 'same cases');
        foreach ($actual as $case => $response) {
            $this->assertSame($legacy[$case]['status'], $response['status'], "status unchanged: {$case}");
            self::databaseDriver() === 'sqlite'
                ? $this->assertSame(self::envelopeOf($legacy[$case]), json_decode($response['body'], true), "envelope: {$case}")
                : $this->assertSame(self::sorted(['status' => 0, 'body' => json_encode(self::envelopeOf($legacy[$case]))]), self::sorted(['status' => 0, 'body' => $response['body']]), "envelope: {$case}");
        }
    }

    public function test_on_mode_keeps_legacy_bodies_on_host_routes(): void
    {
        config(['elgibor.responses.envelope' => true]);
        // A host route (not registered by the package) that uses the legacy middleware keeps the 3.x body.
        Route::middleware('accounting.api.exceptions')->get('/api/accounting/_host/locked', fn () => throw new PeriodLockedException);

        $this->getJson('/api/accounting/_host/locked')->assertStatus(409)->assertExactJson([
            'status' => 409, 'message' => 'Accounting period is closed and locked for modifications.',
            'code' => 'ACCOUNTING_PERIOD_LOCKED', 'errors' => null, 'data' => null,
        ]);
    }

    /** @param  array{status: int, body: string}  $legacy */
    private static function envelopeOf(array $legacy): array
    {
        $status = $legacy['status'];
        $old = json_decode($legacy['body'], true);
        $reason = Response::$statusTexts[$status];

        if ($status < 300) {
            return isset($old['current_page'], $old['total'])
                ? ['status' => 200, 'message' => 'OK', 'data' => $old['data'], 'errors' => null,
                    'meta' => ['current_page' => $old['current_page'], 'per_page' => $old['per_page'], 'total' => $old['total'], 'last_page' => $old['last_page']]]
                : ['status' => $old['status'], 'message' => $old['message'], 'data' => $old['data'], 'errors' => null];
        }

        if (isset($old['code'])) { // domain AccountingException
            return ['status' => $status, 'message' => $old['message'], 'data' => null, 'errors' => null, 'code' => $old['code']];
        }

        $message = match (true) {
            $status === 401 => 'Unauthenticated.',
            $status >= 500 => 'Server error.',
            $status === 404 && ($old['message'] === '' || str_starts_with($old['message'], 'No query results')) => 'Not found.', // never names the model
            default => $old['message'] ?? $reason,
        };

        return ['status' => $status, 'message' => $message, 'data' => null, 'errors' => $old['errors'] ?? null];
    }

    /**
     * Calls every endpoint (plain and a tenant route; success and error shapes) in a fixed order with
     * fixed ids and clock.
     *
     * @return array<string, array{status: int, body: string}>
     */
    protected function scenario(): array
    {
        $out = [];
        $rec = function (string $case, TestResponse $r) use (&$out): TestResponse {
            $out[$case] = ['status' => $r->getStatusCode(), 'body' => (string) $r->getContent()];

            return $r;
        };
        $p = '/api/accounting';

        $this->seedLedgerAccounts();
        $this->registerTenant('tenant-a');
        $acc = fn (string $key) => $this->acc[$key]->id;
        $journal = fn (string $date, string $debit, string $credit, string $amount, array $extra = []) => $extra + [
            'trx_date' => $date, 'reference_no' => 'REF-'.$date, 'description' => 'Golden',
            'details' => [
                ['account_id' => $acc($debit), 'type' => 'D', 'amount' => $amount],
                ['account_id' => $acc($credit), 'type' => 'K', 'amount' => $amount],
            ],
        ];

        // Middleware errors
        $this->app->make(AuthManager::class)->forgetGuards();
        $rec('unauthenticated_401', $this->getJson("{$p}/accounts"));
        $this->actingAs($this->makeUser(1), 'api');
        $this->grantAllAbilities = false;
        $rec('permission_403', $this->getJson("{$p}/accounts"));
        $this->grantAllAbilities = true;

        // Categories
        $rec('categories_index_200', $this->getJson("{$p}/categories"));
        $rec('categories_tree_200', $this->getJson("{$p}/categories?with=children,accounts&root_only=1"));
        $category = $rec('categories_store_201', $this->postJson("{$p}/categories", [
            'type' => 'asset', 'category_code' => 'GOLDEN', 'category_name' => 'Golden', 'sequence_no' => 99,
        ]))->json('data.id');
        $rec('categories_store_422', $this->postJson("{$p}/categories", ['type' => 'nope']));
        $rec('categories_show_200', $this->getJson("{$p}/categories/{$category}"));
        $rec('categories_show_404', $this->getJson("{$p}/categories/00000000-0000-4000-8000-999999999999"));
        $rec('categories_update_200', $this->putJson("{$p}/categories/{$category}", ['category_name' => 'Golden 2']));
        $rec('categories_toggle_200', $this->patchJson("{$p}/categories/{$category}/toggle-status"));

        // Accounts
        $rec('accounts_index_200', $this->getJson("{$p}/accounts"));
        $account = $rec('accounts_store_201', $this->postJson("{$p}/accounts", [
            'category_id' => $category, 'code' => '1999', 'name' => 'Golden account', 'is_postable' => true, 'status' => true,
        ]))->json('data.id');
        $rec('accounts_store_422', $this->postJson("{$p}/accounts", ['code' => '1001']));
        $rec('categories_destroy_422', $this->deleteJson("{$p}/categories/{$category}"));
        $rec('accounts_update_200', $this->patchJson("{$p}/accounts/{$account}", ['name' => 'Golden account 2']));
        $rec('accounts_toggle_200', $this->patchJson("{$p}/accounts/{$account}/toggle-status"));
        $rec('accounts_show_404', $this->getJson("{$p}/accounts/00000000-0000-4000-8000-999999999999"));
        $rec('accounts_destroy_200', $this->deleteJson("{$p}/accounts/{$account}"));
        $rec('categories_destroy_200', $this->deleteJson("{$p}/categories/{$category}"));

        // Services
        $service = $rec('services_store_201', $this->postJson("{$p}/services", [
            'service_code' => 'GOLDEN_SALE', 'service_name' => 'Golden sale', 'module_name' => 'GOLDEN',
            'mappings' => [['mapping_key' => 'cash_d', 'mapping_name' => 'Cash', 'position' => 'D', 'account_id' => $acc('cash')]],
        ]))->json('data.id');
        $rec('services_store_422', $this->postJson("{$p}/services", ['service_code' => 'GOLDEN_SALE']));
        $rec('services_index_200', $this->getJson("{$p}/services"));
        $rec('services_show_200', $this->getJson("{$p}/services/{$service}"));
        $rec('services_update_200', $this->putJson("{$p}/services/{$service}", ['service_name' => 'Golden sale 2']));
        $rec('services_toggle_200', $this->patchJson("{$p}/services/{$service}/toggle-status"));
        $rec('services_destroy_200', $this->deleteJson("{$p}/services/{$service}"));
        $rec('services_show_404', $this->getJson("{$p}/services/{$service}"));

        // Journals
        $first = $rec('journals_store_201', $this->postJson("{$p}/journals", $journal('2025-03-01', 'cash', 'capital', '1000.00')))->json('data.id');
        $this->postJson("{$p}/journals", $journal('2025-06-01', 'cash', 'revenue', '300.10'))->assertCreated();
        $this->postJson("{$p}/journals", $journal('2025-06-02', 'expense', 'cash', '100.05'))->assertCreated();
        $rec('journals_store_422_validation', $this->postJson("{$p}/journals", ['details' => []]));
        $unbalanced = $journal('2025-06-03', 'cash', 'revenue', '10.00');
        $unbalanced['details'][1]['amount'] = '9.99';
        $rec('journals_store_422_unbalanced', $this->postJson("{$p}/journals", $unbalanced));
        $rec('journals_index_200', $this->getJson("{$p}/journals?per_page=2"));
        $rec('journals_show_200', $this->getJson("{$p}/journals/{$first}"));
        $rec('journals_show_404', $this->getJson("{$p}/journals/00000000-0000-4000-8000-999999999999"));
        $rec('journals_reverse_422_validation', $this->postJson("{$p}/journals/{$first}/reverse", []));
        $rec('journals_reverse_201', $this->postJson("{$p}/journals/{$first}/reverse", ['reason' => 'Golden reversal']));
        $rec('journals_reverse_409_already', $this->postJson("{$p}/journals/{$first}/reverse", ['reason' => 'again']));

        // Accounts with ledger history
        $rec('accounts_index_with_balance_200', $this->getJson("{$p}/accounts?with=category,tree_category,balance&year=2025&month=6"));
        $rec('accounts_show_200', $this->getJson("{$p}/accounts/{$acc('cash')}?year=2025&month=6"));
        $rec('accounts_destroy_deactivated_200', $this->deleteJson("{$p}/accounts/{$acc('expense')}"));

        // Reports
        $rec('reports_general_ledger_200', $this->getJson("{$p}/reports/general-ledger?account_id={$acc('cash')}&start_date=2025-01-01&end_date=2025-12-31"));
        $rec('reports_general_ledger_422', $this->getJson("{$p}/reports/general-ledger"));
        $rec('reports_trial_balance_200', $this->getJson("{$p}/reports/trial-balance?year=2025&month=6"));
        $rec('reports_profit_loss_200', $this->getJson("{$p}/reports/profit-loss?start_date=2025-01-01&end_date=2025-12-31"));
        $rec('reports_balance_sheet_200', $this->getJson("{$p}/reports/balance-sheet?year=2025&month=12"));
        $rec('reports_cash_flow_200', $this->getJson("{$p}/reports/cash-flow?year=2025&month=6"));

        // Fiscal year
        $rec('periods_close_year_422_invalid', $this->postJson("{$p}/periods/abc/close-year"));
        $rec('periods_close_year_409_not_closable', $this->postJson("{$p}/periods/2025/close-year"));
        for ($m = 1; $m <= 12; $m++) {
            app(ClosingService::class)->closeMonth(2025, $m);
        }
        $rec('periods_close_year_201', $this->postJson("{$p}/periods/2025/close-year"));
        $rec('periods_close_year_409_closed', $this->postJson("{$p}/periods/2025/close-year"));
        $rec('periods_reopen_year_200', $this->postJson("{$p}/periods/2025/reopen-year"));
        $rec('periods_reopen_year_409_not_closed', $this->postJson("{$p}/periods/2025/reopen-year"));
        $rec('journals_store_422_period_locked', $this->postJson("{$p}/journals", $journal('2025-07-01', 'cash', 'revenue', '5.00')));

        // Tenant routes ({tenantId}/ duplicates and the X-Tenant header)
        $rec('tenant_route_200', $this->getJson("{$p}/tenant-a/services"));
        $rec('tenant_header_200', $this->getJson("{$p}/services", ['X-Tenant' => 'tenant-a']));
        $rec('tenant_route_404_unknown', $this->getJson("{$p}/no-such-tenant/services"));
        $this->actingAs($this->makeUser(2), 'api');
        $rec('tenant_route_403_denied', $this->getJson("{$p}/tenant-a/services"));
        $this->actingAs($this->makeUser(1), 'api');

        // Server error from the database (package responder: own body in off mode)
        // Rename, not drop: MySQL/PostgreSQL refuse to drop a table other tables reference.
        Schema::rename('acc_services', 'acc_services_gone');
        $rec('database_error_500', $this->getJson("{$p}/services/00000000-0000-4000-8000-999999999999"));

        return $out;
    }
}
