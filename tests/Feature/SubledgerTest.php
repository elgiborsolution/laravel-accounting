<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Exceptions\SubledgerStateException;
use ESolution\LaravelAccounting\Facades\Accounting;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\Subledger\OpenItem;
use ESolution\LaravelAccounting\Models\Subledger\OpenItemAllocation;
use ESolution\LaravelAccounting\Services\DoctorService;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** 5.1 G5b: AR/AP open items, allocations, reversals, aging, Kartu Piutang/Utang, backfill, doctor, API. */
class SubledgerTest extends TestCase
{
    use RefreshDatabase;

    private function install(): void
    {
        (new AccountingSeeder)->withOptions(['industry' => 'dagang', 'entity' => 'pt', 'tier' => 'sak_ep', 'locale' => 'id'])->run();
    }

    private function role(string $role): string
    {
        return Accounting::roles()->resolveOrFail($role);
    }

    /** Sale on credit: Dr piutang_usaha (customer) / Cr pendapatan_penjualan. */
    private function invoice(string $date, string $amount, string $customer, ?string $ref): JournalEntry
    {
        return Accounting::journal()->journalManual([
            'trx_date' => $date, 'reference_no' => $ref,
            'details' => [
                ['account_id' => $this->role('piutang_usaha'), 'type' => 'D', 'amount' => $amount, 'counterparty_type' => 'customer', 'counterparty_id' => $customer],
                ['account_id' => $this->role('pendapatan_penjualan'), 'type' => 'K', 'amount' => $amount],
            ],
        ]);
    }

    /** Customer payment: Dr bank / Cr piutang_usaha. */
    private function payment(string $date, string $amount, string $customer, ?string $ref): JournalEntry
    {
        return Accounting::journal()->journalManual([
            'trx_date' => $date, 'reference_no' => $ref,
            'details' => [
                ['account_id' => $this->role('bank'), 'type' => 'D', 'amount' => $amount],
                ['account_id' => $this->role('piutang_usaha'), 'type' => 'K', 'amount' => $amount, 'counterparty_type' => 'customer', 'counterparty_id' => $customer],
            ],
        ]);
    }

    private function item(JournalEntry $journal): OpenItem
    {
        return OpenItem::query()->where('journal_entry_id', $journal->id)->firstOrFail();
    }

    public function test_posting_creates_open_items_and_settles_by_document_reference(): void
    {
        $this->install();
        $invoice = $this->invoice('2026-01-10', '1000000', 'C1', 'INV-001');
        $item = $this->item($invoice);
        $this->assertSame(['receivable', 'piutang_usaha', 'D', '1000000.00', '1000000.00', '2026-02-09'], [$item->kind, $item->role_key, $item->side, $item->amount, $item->open_amount, $item->due_date->toDateString()]);
        $this->assertTrue($item->isCharge());

        // Partial payment with the invoice number: allocated automatically.
        $payment = $this->payment('2026-02-20', '400000', 'C1', 'INV-001');
        $this->assertSame('600000.00', $item->fresh()->open_amount);
        $this->assertSame('0.00', $this->item($payment)->open_amount);
        $allocation = OpenItemAllocation::query()->sole();
        $this->assertSame(['reference', '2026-02-20', '400000.00'], [$allocation->method, $allocation->effective_date->toDateString(), $allocation->amount]);

        // Different customer, same reference: not matched.
        $this->payment('2026-02-21', '100', 'C2', 'INV-001');
        $this->assertSame('600000.00', $item->fresh()->open_amount);

        // Drafts create nothing until posted.
        $draft = Accounting::journal()->journalManual(['post' => false, 'trx_date' => '2026-02-22', 'details' => [
            ['account_id' => $this->role('piutang_usaha'), 'type' => 'D', 'amount' => 5, 'counterparty_id' => 'C1'],
            ['account_id' => $this->role('pendapatan_penjualan'), 'type' => 'K', 'amount' => 5],
        ]]);
        $this->assertSame(0, OpenItem::query()->where('journal_entry_id', $draft->id)->count());
        Accounting::journal()->post($draft->id);
        $this->assertSame(1, OpenItem::query()->where('journal_entry_id', $draft->id)->count());
    }

    public function test_aging_buckets_as_of_dates_and_unapplied_credits(): void
    {
        $this->install();
        $a = $this->invoice('2026-01-01', '100', 'C1', 'A');   // due 2026-01-31
        $this->invoice('2026-02-15', '200', 'C1', 'B');        // due 2026-03-17
        $this->invoice('2025-10-01', '300', 'C2', 'C');        // due 2025-10-31
        $this->payment('2026-03-05', '100', 'C1', 'A');        // settles A on 03-05
        $this->payment('2026-03-06', '50', 'C2', 'PAY-X');     // unapplied for C2

        $aging = Accounting::subledger()->aging('receivable', '2026-03-10');
        $this->assertSame(['not_due', 'd1_30', 'd31_60', 'd61_90', 'over_90'], array_column($aging['buckets'], 'key'));
        $this->assertSame(['Belum Jatuh Tempo', '1-30 hari', '31-60 hari', '61-90 hari', '> 90 hari'], array_column($aging['buckets'], 'label'));
        $this->assertSame('Umur Piutang', $aging['title']);
        [$c1, $c2] = $aging['rows'];
        $this->assertSame(['C1', '200.00', '0.00', '200.00'], [$c1['counterparty_id'], $c1['not_due'], $c1['unapplied'], $c1['total']]);
        $this->assertSame(['C2', '300.00', '50.00', '250.00'], [$c2['counterparty_id'], $c2['over_90'], $c2['unapplied'], $c2['total']]);
        $this->assertSame('450.00', $aging['totals']['total']);

        // As of 2026-03-01 A was still open (31-60 days? due 01-31 -> 29 days overdue) and the payments did not exist.
        $earlier = Accounting::subledger()->aging('receivable', '2026-03-01', ['counterparty_id' => 'C1'], null, true);
        $this->assertSame(['100.00', '200.00', '300.00'], [$earlier['rows'][0]['d1_30'], $earlier['rows'][0]['not_due'], $earlier['totals']['total']]);
        $this->assertSame([29, 'd1_30'], [$earlier['items'][0]['days_overdue'], $earlier['items'][0]['bucket']]);
        $this->assertSame($a->id, $earlier['items'][0]['journal_entry_id']);

        // A settlement counts from its own date (half-open bounds, SQLite stores a time part).
        $this->assertSame('200.00', Accounting::subledger()->aging('receivable', '2026-03-05', ['counterparty_id' => 'C1'])['totals']['total']);
        $this->assertSame('300.00', Accounting::subledger()->aging('receivable', '2026-03-04', ['counterparty_id' => 'C1'])['totals']['total']);

        // Custom buckets; invalid buckets are a validation error.
        $custom = Accounting::subledger()->aging('receivable', '2026-03-10', [], [60]);
        $this->assertSame(['not_due', 'd1_60', 'over_60'], array_column($custom['buckets'], 'key'));
        $this->expectException(ValidationException::class);
        Accounting::subledger()->aging('receivable', '2026-03-10', [], [60, 30]);
    }

    public function test_reversals_reopen_settled_items(): void
    {
        $this->install();
        $invoice = $this->invoice('2026-01-10', '500', 'C1', 'INV-9');
        $payment = $this->payment('2026-01-20', '500', 'C1', 'INV-9');
        $this->assertSame('0.00', $this->item($invoice)->open_amount);

        // Bounced payment: reversing it reopens the invoice; payment and its mirror settle each other.
        Accounting::journal()->reverse($payment->id, 'giro tolak', '2026-01-25');
        $this->assertSame('500.00', $this->item($invoice)->open_amount);
        $this->assertSame('0.00', $this->item($payment)->open_amount);
        $released = OpenItemAllocation::query()->where('method', 'reference')->sole();
        $this->assertSame('2026-01-25', $released->released_on->toDateString());
        $this->assertSame(1, OpenItemAllocation::query()->where('method', 'reversal')->count());

        // Aging before the reversal still shows the invoice settled; after, open.
        $this->assertSame([], Accounting::subledger()->aging('receivable', '2026-01-22')['rows']);
        $this->assertSame('500.00', Accounting::subledger()->aging('receivable', '2026-01-26')['totals']['total']);

        // Reversing the invoice leaves nothing open.
        Accounting::journal()->reverse($invoice->id, 'batal', '2026-01-26');
        $this->assertSame('0.00', Accounting::subledger()->aging('receivable', '2026-01-31')['totals']['total']);
        $this->assertSame([], Accounting::subledger()->controlDifferences());
    }

    public function test_manual_allocation_is_partial_many_to_many_and_releasable(): void
    {
        $this->install();
        $i1 = $this->item($this->invoice('2026-01-01', '300', 'C1', 'I1'));
        $i2 = $this->item($this->invoice('2026-01-02', '200', 'C1', 'I2'));
        $p1 = $this->item($this->payment('2026-01-05', '350', 'C1', null));
        $other = $this->item($this->payment('2026-01-05', '10', 'C2', null));

        $service = Accounting::openItems();
        $service->allocate($i1->id, $p1->id);                    // 300 (smaller open)
        $a2 = $service->allocate($i2->id, $p1->id, '50');
        $this->assertSame(['0.00', '150.00', '0.00'], [$i1->fresh()->open_amount, $i2->fresh()->open_amount, $p1->fresh()->open_amount]);

        try {
            $service->allocate($i2->id, $other->id);
            $this->fail('Allocated across counterparties.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('credit_item_id', $e->errors());
        }
        try {
            $service->allocate($i1->id, $p1->id);
            $this->fail('Allocated a settled item.');
        } catch (SubledgerStateException) {
            $this->addToAssertionCount(1);
        }

        $service->release($a2->id, '2026-01-06');
        $this->assertSame(['200.00', '50.00'], [$i2->fresh()->open_amount, $p1->fresh()->open_amount]);
        $this->expectException(SubledgerStateException::class);
        $service->release($a2->id);
    }

    public function test_describe_sets_due_date_and_reference_then_settles(): void
    {
        $this->install();
        $invoice = $this->invoice('2026-01-10', '700', 'C1', null);
        $payment = $this->payment('2026-01-12', '700', 'C1', 'SO-77');
        $this->assertSame('700.00', $this->item($invoice)->open_amount);

        $items = Accounting::openItems()->describe($invoice->id, ['due_date' => '2026-01-24', 'document_ref' => 'SO-77']);
        $this->assertSame(['2026-01-24', 'SO-77', '0.00'], [$items[0]->due_date->toDateString(), $items[0]->document_ref, $items[0]->open_amount]);
        $this->assertSame('0.00', $this->item($payment)->open_amount);

        $this->expectException(ValidationException::class);
        Accounting::openItems()->describe($invoice->id, ['due_date' => '2026-02-30']);
    }

    public function test_statement_of_account_and_payables(): void
    {
        $this->install();
        $this->invoice('2025-12-20', '100', 'C1', 'OLD');
        $this->invoice('2026-01-10', '250', 'C1', 'INV-1');
        $this->payment('2026-01-15', '80', 'C1', 'INV-1');

        $card = Accounting::subledger()->statementOfAccount('receivable', 'C1', '2026-01-01', '2026-01-31');
        $this->assertSame(['Kartu Piutang', '100.00'], [$card['title'], $card['opening_balance']]);
        $this->assertSame(['INV-1', '250.00', '0.00', '350.00', '2026-02-09'], [$card['rows'][0]['document_ref'], $card['rows'][0]['debit'], $card['rows'][0]['credit'], $card['rows'][0]['balance'], $card['rows'][0]['due_date']]);
        $this->assertSame(['80.00', '270.00', null], [$card['rows'][1]['credit'], $card['rows'][1]['balance'], $card['rows'][1]['due_date']]);
        $this->assertSame(['250.00', '80.00', '270.00'], array_values($card['totals']));

        // Purchase on credit and part payment: payable balance is credit - debit.
        $bill = Accounting::journal()->journalManual(['trx_date' => '2026-01-05', 'reference_no' => 'BILL-1', 'details' => [
            ['account_id' => $this->role('persediaan'), 'type' => 'D', 'amount' => 900],
            ['account_id' => $this->role('utang_usaha'), 'type' => 'K', 'amount' => 900, 'counterparty_type' => 'supplier', 'counterparty_id' => 'S1'],
        ]]);
        Accounting::journal()->journalManual(['trx_date' => '2026-01-20', 'reference_no' => 'BILL-1', 'details' => [
            ['account_id' => $this->role('utang_usaha'), 'type' => 'D', 'amount' => 400, 'counterparty_type' => 'supplier', 'counterparty_id' => 'S1'],
            ['account_id' => $this->role('bank'), 'type' => 'K', 'amount' => 400],
        ]]);
        $this->assertTrue($this->item($bill)->isCharge());
        $aging = Accounting::subledger()->aging('payable', '2026-03-10');
        $this->assertSame(['Umur Utang', 'S1', '500.00', '500.00'], [$aging['title'], $aging['rows'][0]['counterparty_id'], $aging['rows'][0]['d31_60'], $aging['totals']['total']]);
        $this->assertSame('500.00', Accounting::subledger()->statementOfAccount('payable', 'S1', '2026-01-01', '2026-01-31')['totals']['closing_balance']);
    }

    public function test_backfill_creates_missing_items_and_doctor_warns_until_then(): void
    {
        $this->install();
        $invoice = $this->invoice('2026-01-10', '600', 'C1', 'INV-5');
        $this->payment('2026-01-11', '600', 'C1', 'INV-5');
        $this->invoice('2026-01-12', '40', 'C9', 'LONE');
        $paid = $this->payment('2026-01-13', '40', 'C1', 'INV-5');
        Accounting::journal()->reverse($paid->id, 'salah input', '2026-01-14');
        // Simulate a ledger posted before 5.1: no open items at all.
        DB::table('acc_open_item_allocations')->delete();
        DB::table('acc_open_items')->delete();

        $doctor = collect(app(DoctorService::class)->run())->firstWhere('code', 'subledger_control');
        $this->assertSame('warning', $doctor['severity']);
        $this->assertFalse(DoctorService::hasErrors([$doctor]));

        $dry = Accounting::openItems()->backfill(null, null, true);
        $this->assertSame([true, 5], [$dry['dry_run'], $dry['items_created']]);
        $this->assertSame(0, OpenItem::query()->count());

        $this->artisan('accounting:open-items:backfill')->assertSuccessful();
        $this->assertSame(5, OpenItem::query()->count());
        $this->assertSame('0.00', $this->item($invoice)->open_amount);
        // A pre-5.1 invoice reversed after the upgrade: its mirror waits open until backfill creates the original.
        $pre = $this->invoice('2026-01-15', '70', 'C3', 'PRE');
        DB::table('acc_open_items')->where('journal_entry_id', $pre->id)->delete();
        $mirror = Accounting::journal()->reverse($pre->id, 'batal', '2026-01-16');
        $this->assertSame('70.00', $this->item($mirror)->open_amount);

        $report = Accounting::openItems()->backfill();
        $this->assertSame([1, 1, 'LONE'], [$report['items_created'], $report['unmatched_count'], $report['unmatched'][0]['document_ref']]);
        $this->assertSame(['0.00', '0.00'], [$this->item($pre)->open_amount, $this->item($mirror)->open_amount]);
        $this->assertSame('ok', collect(app(DoctorService::class)->run())->firstWhere('code', 'subledger_control')['severity']);
    }

    public function test_api_reports_allocations_and_permissions(): void
    {
        $this->install();
        $invoice = $this->invoice('2026-01-10', '1234567.89', 'C1', 'INV-1');
        $payment = $this->payment('2026-01-12', '1000', 'C1', 'PAY-1');

        $this->getJson('/api/accounting/receivables/aging?as_of=2026-03-15&buckets=30,60')
            ->assertOk()->assertJsonPath('data.rows.0.d31_60', '1234567.89')->assertJsonPath('data.totals.unapplied', '1000.00');
        $csv = $this->get('/api/accounting/receivables/aging?as_of=2026-03-15&format=csv');
        $csv->assertOk();
        $this->assertStringContainsString('Belum Jatuh Tempo', $csv->streamedContent());
        $this->getJson('/api/accounting/receivables/statement?counterparty_id=C1&from=2026-01-01&to=2026-01-31')
            ->assertOk()->assertJsonPath('data.totals.closing_balance', '1233567.89');
        $this->getJson('/api/accounting/receivables/open-items')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/accounting/payables/open-items')->assertOk()->assertJsonCount(0, 'data');

        $alloc = $this->postJson('/api/accounting/open-items/allocations', ['debit_item_id' => $this->item($invoice)->id, 'credit_item_id' => $this->item($payment)->id])
            ->assertCreated()->assertJsonPath('data.amount', '1000.00')->json('data.id');
        $this->postJson("/api/accounting/open-items/allocations/{$alloc}/release")->assertOk();
        $this->postJson("/api/accounting/open-items/allocations/{$alloc}/release")->assertStatus(409)->assertJsonPath('code', 'ACCOUNTING_SUBLEDGER_STATE');
        $this->patchJson('/api/accounting/open-items/'.$this->item($invoice)->id, ['due_date' => '2026-12-31'])->assertOk()->assertJsonPath('data.due_date', fn ($d) => str_starts_with($d, '2026-12-31'));
        $this->patchJson('/api/accounting/open-items/not-a-uuid', ['due_date' => '2026-12-31'])->assertNotFound();

        $this->grantAllAbilities = false;
        $granted = [];
        Gate::before(function ($user, string $ability) use (&$granted) {
            return str_starts_with($ability, 'Accounting.') ? in_array($ability, $granted, true) : null;
        });
        $this->getJson('/api/accounting/receivables/aging')->assertForbidden();
        $granted = ['Accounting.Receivables.View'];
        $this->getJson('/api/accounting/receivables/aging')->assertOk();
        $this->getJson('/api/accounting/payables/aging')->assertForbidden();
        $this->get('/api/accounting/receivables/aging?format=csv')->assertForbidden();
        $this->postJson('/api/accounting/open-items/allocations', [])->assertForbidden();
    }

    public function test_open_items_are_per_tenant_in_column_mode(): void
    {
        config(['accounting.tenancy.mode' => 'column']);
        $as = fn (string $tenant, \Closure $callback) => app(TenantResolver::class)->runAs($tenant, $callback);
        foreach (['t1', 't2'] as $tenant) {
            $as($tenant, fn () => $this->install());
        }
        $as('t1', fn () => $this->invoice('2026-01-10', '100', 'C1', 'X'));
        $as('t2', fn () => $this->payment('2026-01-11', '100', 'C1', 'X'));

        $this->assertSame(['t1', 't2'], DB::table('acc_open_items')->orderBy('tenant_id')->pluck('tenant_id')->all());
        $this->assertSame(0, DB::table('acc_open_item_allocations')->count(), 'no cross-tenant settlement');
        $this->assertSame('100.00', $as('t1', fn () => Accounting::subledger()->aging('receivable', '2026-01-31')['totals']['total']));
        $this->assertSame('-100.00', $as('t2', fn () => Accounting::subledger()->aging('receivable', '2026-01-31')['totals']['total']));
    }

    public function test_table_readiness_is_cached_per_database_not_per_connection_name(): void
    {
        // stancl reuses one connection name for every tenant database: tenant A migrated, tenant B not yet.
        [$a, $b] = [tempnam(sys_get_temp_dir(), 'tenA'), tempnam(sys_get_temp_dir(), 'tenB')];
        $connect = function (string $file) {
            config(['database.connections.tenant_db' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '']]);
            DB::purge('tenant_db');
        };
        $this->app->instance(\ESolution\LaravelAccounting\Support\AccountingConnectionResolver::class, new class extends \ESolution\LaravelAccounting\Support\AccountingConnectionResolver
        {
            public function resolveTransactionDataConnection(?string $explicitConnection = null): ?string
            {
                return 'tenant_db';
            }
        });
        $connect($a);
        DB::connection('tenant_db')->getSchemaBuilder()->create('acc_open_items', fn ($table) => $table->uuid('id'));
        $this->assertTrue(Accounting::openItems()->ready());
        $connect($b);
        $this->assertFalse(Accounting::openItems()->ready());
        $connect($a);
        $this->assertTrue(Accounting::openItems()->ready());
    }

    public function test_aging_binds_a_constant_number_of_parameters_whatever_the_item_count(): void
    {
        $this->install();
        foreach (range(1, 30) as $i) {
            $this->invoice('2026-01-10', '10', 'C'.($i % 3), 'INV-'.$i);
            $this->payment('2026-01-11', '4', 'C'.($i % 3), 'INV-'.$i);
        }
        $bindings = [];
        DB::listen(function ($query) use (&$bindings) {
            $bindings[] = count($query->bindings);
        });
        $aging = Accounting::subledger()->aging('receivable', '2026-01-10');   // payments after the date: recomputed items
        $this->assertSame('300.00', $aging['totals']['total']);
        $this->assertSame('180.00', Accounting::subledger()->aging('receivable', '2026-01-31')['totals']['total']);
        // No id lists (PostgreSQL caps a statement at 65,535 binds): allocation totals come from joined subqueries.
        $this->assertLessThan(20, max($bindings));
    }

    public function test_allocations_and_releases_never_change_a_closed_month(): void
    {
        $this->install();
        $invoice = $this->item($this->invoice('2026-01-10', '100', 'C1', null));
        $payment = $this->item($this->payment('2026-01-20', '100', 'C1', null));
        Accounting::closing()->closeMonth(2026, 1);

        $allocation = Accounting::openItems()->allocate($invoice->id, $payment->id);
        $this->assertSame('2026-02-01', $allocation->effective_date->toDateString());
        // January stays as reported at close: both items still open on the 31st.
        $this->assertSame('100.00', Accounting::subledger()->aging('receivable', '2026-01-31')['totals']['unapplied']);
        $this->assertSame('0.00', Accounting::subledger()->aging('receivable', '2026-02-01')['totals']['unapplied']);

        $released = Accounting::openItems()->release($allocation->id, '2026-01-25');
        $this->assertSame('2026-02-01', $released->released_on->toDateString());
    }

    public function test_open_items_carry_line_currency(): void
    {
        $this->install();
        $journal = Accounting::journal()->journalManual(['trx_date' => '2026-01-10', 'details' => [
            ['account_id' => $this->role('piutang_usaha'), 'type' => 'D', 'amount' => '1600000', 'counterparty_id' => 'C1', 'currency_code' => 'USD', 'exchange_rate' => '16000', 'amount_foreign' => '100'],
            ['account_id' => $this->role('pendapatan_penjualan'), 'type' => 'K', 'amount' => '1600000'],
        ]]);
        $item = $this->item($journal);
        $this->assertSame(['USD', '100.00'], [$item->currency_code, $item->amount_foreign]);
    }

    public function test_backfill_over_a_closed_period_keeps_real_settlement_dates(): void
    {
        $this->install();
        $this->invoice('2026-01-10', '500', 'C1', 'INV-B');
        $this->payment('2026-01-20', '500', 'C1', 'INV-B');
        $this->invoice('2026-01-25', '80', 'C2', 'INV-C');
        Accounting::closing()->closeMonth(2026, 1);
        // Upgrade with January already closed: no open items yet.
        DB::table('acc_open_item_allocations')->delete();
        DB::table('acc_open_items')->delete();

        Accounting::openItems()->backfill();

        // The January payment settled in January: closed-month aging shows only the unpaid invoice.
        $this->assertSame('2026-01-20', OpenItemAllocation::query()->sole()->effective_date->toDateString());
        $aging = Accounting::subledger()->aging('receivable', '2026-01-31');
        $this->assertSame(['80.00', '0.00'], [$aging['totals']['total'], $aging['totals']['unapplied']]);
    }
}
