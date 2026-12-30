<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Exceptions\AccountingConfigurationException;
use ESolution\LaravelAccounting\Exceptions\InvalidJournalLineException;
use ESolution\LaravelAccounting\Models\AccountRole;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\Service;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Models\ServiceAccount;
use ESolution\LaravelAccounting\Services\AccountRoleService;
use ESolution\LaravelAccounting\Services\ClosingService;
use ESolution\LaravelAccounting\Services\JournalService;
use ESolution\LaravelAccounting\Support\Trans;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

/** Account roles: override precedence, journalByMapping through roles, assignment, year close into saldo_laba. */
class AccountRolesTest extends TestCase
{
    use RefreshDatabase;

    private AccountRoleService $roles;

    protected function setUp(): void
    {
        parent::setUp();

        (new AccountingSeeder)->withOptions(['industry' => 'jasa', 'entity' => 'pt', 'tier' => 'sak_ep'])->run();
        $this->roles = app(AccountRoleService::class);
    }

    private function id(string $code): string
    {
        return (string) Account::where('code', $code)->value('id');
    }

    private function sale(array $extra = []): string
    {
        $journal = app(JournalService::class)->journalByMapping([
            'service_code' => 'SALES_CASH',
            'trx_date' => '2026-03-01',
            'items' => [
                ['mapping_key' => 'sales_cash_cash_d', 'amount' => 100, 'account_id' => $this->id('110101')],
                ['mapping_key' => 'sales_cash_sales_k', 'amount' => 100],
                ['mapping_key' => 'sales_cash_cogs_d', 'amount' => 0],
                ['mapping_key' => 'sales_cash_inventory_k', 'amount' => 0],
            ],
        ] + $extra);

        return (string) JournalEntryDetail::where('journal_entry_id', $journal->id)->where('credit', '>', 0)->value('account_id'); // revenue line
    }

    public function test_override_precedence_product_counterparty_branch_entity_default(): void
    {
        $default = $this->roles->resolve('pendapatan_penjualan');
        $this->roles->assign('pendapatan_penjualan', $this->id('4102'), 'entity', 'E1');
        $this->roles->assign('pendapatan_penjualan', $this->id('7105'), 'branch', 'B1');
        $this->roles->assign('pendapatan_penjualan', $this->id('7104'), 'product', 'P1');

        $this->assertSame($default, $this->roles->resolve('pendapatan_penjualan', ['entity_id' => 'E2']));
        $this->assertSame($this->id('4102'), $this->roles->resolve('pendapatan_penjualan', ['entity_id' => 'E1']));
        $this->assertSame($this->id('7105'), $this->roles->resolve('pendapatan_penjualan', ['entity_id' => 'E1', 'branch_id' => 'B1']));
        $this->assertSame($this->id('7104'), $this->roles->resolve('pendapatan_penjualan', ['entity_id' => 'E1', 'branch_id' => 'B1', 'product_id' => 'P1']));
    }

    public function test_journal_by_mapping_resolves_role_overrides_and_keeps_line_accounts(): void
    {
        $default = $this->roles->resolve('pendapatan_penjualan');
        $this->assertSame($default, $this->sale());

        $this->roles->assign('pendapatan_penjualan', $this->id('4102'), 'branch', 'B1');
        $this->assertSame($this->id('4102'), $this->sale(['branch_id' => 'B1']));
        $this->assertSame($default, $this->sale(['branch_id' => 'B2']));
    }

    public function test_changing_the_default_moves_lines_still_on_the_previous_default(): void
    {
        $custom = ServiceAccount::where('mapping_key', 'sales_cash_vat_sales_k')->first();
        $custom->update(['account_id' => $this->id('7105')]); // app's explicit choice: kept

        $this->roles->assign('pendapatan_penjualan', $this->id('4102'));

        $this->assertSame($this->id('4102'), ServiceAccount::where('mapping_key', 'sales_cash_sales_k')->value('account_id'));
        $this->assertSame($this->id('7105'), $custom->fresh()->account_id);
    }

    public function test_assign_rejects_wrong_element_header_and_unknown_role(): void
    {
        foreach ([['kas', $this->id('210101')], ['kas', $this->id('1101')], ['no_such_role', $this->id('110101')]] as [$role, $account]) {
            try {
                $this->roles->assign($role, $account);
                $this->fail("{$role} -> {$account} accepted");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_http_roles_listing_and_update(): void
    {
        $this->getJson('/api/accounting/account-roles')
            ->assertOk()
            ->assertJsonPath('data.missing_required', [])
            ->assertJsonFragment(['role' => 'saldo_laba', 'label' => 'Saldo Laba']);

        $this->putJson('/api/accounting/account-roles/kas', ['account_id' => $this->id('110102'), 'scope_type' => 'branch', 'scope_id' => 'B9'])
            ->assertOk()->assertJsonPath('data.account_id', $this->id('110102'));
        $this->putJson('/api/accounting/account-roles/kas', ['account_id' => $this->id('4102')])->assertStatus(422);
    }

    public function test_year_close_uses_saldo_laba_role_and_optional_income_summary(): void
    {
        config()->set('accounting.closing.use_income_summary', true);
        $post = fn (string $d, string $c, int $amount, string $date) => app(JournalService::class)->journalManual(['trx_date' => $date, 'details' => [
            ['account_id' => $this->id($d), 'type' => 'D', 'amount' => $amount],
            ['account_id' => $this->id($c), 'type' => 'K', 'amount' => $amount],
        ]]);
        $post('110103', '3101', 1000, '2025-01-05');
        $post('110103', '4102', 300, '2025-06-01');
        $post('6204', '110103', 100, '2025-06-02');

        $closing = app(ClosingService::class);
        for ($m = 1; $m <= 12; $m++) {
            $closing->closeMonth(2025, $m);
        }
        $lines = JournalEntryDetail::where('journal_entry_id', $closing->closeYear(2025)->journal_entry_id)->get();

        $saldoLaba = $this->roles->resolve('saldo_laba');
        $this->assertSame('200.00', (string) $lines->firstWhere('account_id', $saldoLaba)->credit);
        $summary = $lines->where('account_id', $this->roles->resolve('ikhtisar_laba_rugi'));
        $this->assertCount(2, $summary);
        $this->assertSame(0, bccomp((string) $summary->sum('debit'), (string) $summary->sum('credit'), 2));
    }

    public function test_scoped_override_does_not_replace_an_explicit_line_account(): void
    {
        ServiceAccount::where('mapping_key', 'sales_cash_sales_k')->update(['account_id' => $this->id('7105')]);
        $this->roles->assign('pendapatan_penjualan', $this->id('4102'), 'branch', 'B1');

        $this->assertSame($this->id('7105'), $this->sale(['branch_id' => 'B1']));
    }

    public function test_services_api_can_clear_role_key_and_only_updates_its_own_mappings(): void
    {
        $service = Service::where('service_code', 'SALES_CASH')->first();
        $mappings = ServiceAccount::where('service_id', $service->id)->get();
        $payload = fn (array $lines) => ['mappings' => $lines];
        $line = fn (ServiceAccount $m, array $extra = []) => ['id' => $m->id, 'mapping_key' => $m->mapping_key, 'mapping_name' => $m->mapping_name, 'position' => $m->position, 'account_id' => $m->account_id] + $extra;

        $foreign = ServiceAccount::where('mapping_key', 'sales_credit_sales_k')->first();
        $this->putJson("/api/accounting/services/{$service->id}", $payload([$line($foreign, ['mapping_name' => 'hijacked'])]))->assertNotFound();
        $this->assertNotSame('hijacked', $foreign->fresh()->mapping_name);
        $this->assertSame($mappings->count(), ServiceAccount::where('service_id', $service->id)->count());

        $lines = $mappings->map(fn (ServiceAccount $m) => $line($m, $m->mapping_key === 'sales_cash_sales_k' ? ['role_key' => null] : []))->all();
        $this->putJson("/api/accounting/services/{$service->id}", $payload($lines))->assertOk();
        $this->assertNull(ServiceAccount::where('mapping_key', 'sales_cash_sales_k')->value('role_key'));
        $this->putJson("/api/accounting/services/{$service->id}", $payload([$line($mappings->first(), ['role_key' => 'no_such_role'])]))->assertStatus(422);
    }

    public function test_unmapped_role_on_a_fixed_mapping_line_names_the_role(): void
    {
        AccountRole::where('role_key', 'pendapatan_penjualan')->delete();
        ServiceAccount::where('mapping_key', 'sales_cash_sales_k')->update(['account_id' => null]);

        try {
            $this->sale();
            $this->fail('expected InvalidJournalLineException');
        } catch (InvalidJournalLineException $e) {
            $this->assertSame(Trans::get('messages.journal.mapping_role_unmapped', ['role' => 'pendapatan_penjualan', 'key' => 'sales_cash_sales_k']), $e->getMessage());
        }
    }

    public function test_required_role_cannot_be_unmapped(): void
    {
        $this->putJson('/api/accounting/account-roles/saldo_laba', ['account_id' => null])->assertStatus(422);
        $this->assertNotNull($this->roles->resolve('saldo_laba'));
        // optional roles and scoped overrides can still be removed
        $this->roles->assign('saldo_laba', $this->id('3103'), 'branch', 'B1');
        $this->assertNull($this->roles->assign('saldo_laba', null, 'branch', 'B1'));
    }

    public function test_close_refuses_instead_of_closing_into_share_capital_when_saldo_laba_is_unmapped(): void
    {
        AccountRole::where('role_key', 'saldo_laba')->delete();
        $post = fn (string $d, string $c, int $amount) => app(JournalService::class)->journalManual(['trx_date' => '2025-06-01', 'details' => [
            ['account_id' => $this->id($d), 'type' => 'D', 'amount' => $amount],
            ['account_id' => $this->id($c), 'type' => 'K', 'amount' => $amount],
        ]]);
        $post('110103', '4102', 300);

        $closing = app(ClosingService::class);
        for ($m = 1; $m <= 12; $m++) {
            $closing->closeMonth(2025, $m);
        }

        try {
            $closing->closeYear(2025);
            $this->fail('closed without a saldo_laba mapping');
        } catch (AccountingConfigurationException) {
            $this->assertSame(0, JournalEntry::where('source_type', ClosingService::CLOSING_SOURCE_TYPE)->count());
        }
    }
}
