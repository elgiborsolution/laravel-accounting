<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Exceptions\OpeningBalanceConflictException;
use ESolution\LaravelAccounting\Models\Account;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Services\ClosingService;
use ESolution\LaravelAccounting\Services\OpeningBalanceService;
use ESolution\LaravelAccounting\Support\LedgerDatabaseGuards;
use ESolution\LaravelAccounting\Testing\InteractsWithLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\AssertionFailedError;

/** Opening balances (saldo awal, 5.0 G4 / gap S5): CLI + HTTP, idempotent, replace, closed period, line errors. */
class OpeningBalanceTest extends TestCase
{
    use InteractsWithLedger;
    use RefreshDatabase;

    private array $code = [];

    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->installLedger();
        foreach (['kas', 'bank', 'piutang_usaha', 'utang_usaha', 'modal_disetor', 'saldo_laba', 'ekuitas_saldo_awal'] as $role) {
            $this->code[$role] = $this->ledgerAccount($role)->code;
        }
    }

    protected function tearDown(): void
    {
        array_map('unlink', array_filter($this->files, 'is_file'));

        parent::tearDown();
    }

    /** CSV with a header; rows [code, debit, credit, project_id?]. */
    private function csv(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ob').'.csv';
        $this->files[] = $path;
        $lines = ['account_code,debit,credit,project_id'];
        foreach ($rows as $row) {
            $lines[] = implode(',', array_pad($row, 4, ''));
        }
        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    }

    private function balanced(): string
    {
        return $this->csv([
            [$this->code['kas'], '5000000', ''],
            [$this->code['bank'], '20000000.50', '', 'PRJ-1'],
            [$this->code['piutang_usaha'], '0', '0'],          // zero row: skipped
            [$this->code['utang_usaha'], '', '7500000'],
            [$this->code['modal_disetor'], '', '17500000.50'],
        ]);
    }

    private function openingJournals()
    {
        // Reversals of replaced opening balances excluded.
        return JournalEntry::query()->where('source_type', OpeningBalanceService::SOURCE_TYPE)->where('is_reversal', false)->orderBy('journal_no')->get();
    }

    public function test_balanced_file_posts_one_opening_journal(): void
    {
        $this->artisan('accounting:opening-balance', ['file' => $this->balanced(), '--date' => '2026-01-01'])
            ->expectsOutputToContain('Saldo awal diposting')
            ->assertSuccessful();

        $journal = $this->openingJournals()->sole();
        $this->assertSame(JournalStatus::POSTED, $journal->status);
        $this->assertSame('2026-01-01', $journal->trx_date->toDateString());
        $this->assertSame(4, JournalEntryDetail::query()->where('journal_entry_id', $journal->id)->count());
        $this->assertSame('PRJ-1', JournalEntryDetail::query()->where('journal_entry_id', $journal->id)->whereNotNull('project_id')->value('project_id'));
        $this->assertAccountBalance('bank', '20000000.50');
        $this->assertAccountBalance('modal_disetor', '-17500000.50');
        $this->assertLedgerBalanced();
    }

    public function test_same_file_again_is_a_no_op(): void
    {
        $file = $this->balanced();
        $this->artisan('accounting:opening-balance', ['file' => $file, '--date' => '2026-01-01'])->assertSuccessful();
        $this->artisan('accounting:opening-balance', ['file' => $file, '--date' => '2026-01-01'])
            ->expectsOutputToContain('tidak ada perubahan')
            ->assertSuccessful();

        $this->assertCount(1, $this->openingJournals());
        $this->assertAccountBalance('kas', '5000000');
    }

    public function test_different_file_conflicts_unless_replace(): void
    {
        $this->artisan('accounting:opening-balance', ['file' => $this->balanced(), '--date' => '2026-01-01'])->assertSuccessful();
        $changed = $this->csv([[$this->code['kas'], '1000000', ''], [$this->code['modal_disetor'], '', '1000000']]);

        $this->artisan('accounting:opening-balance', ['file' => $changed, '--date' => '2026-01-01'])
            ->expectsOutputToContain('--replace')
            ->assertFailed();
        $this->assertCount(1, $this->openingJournals());

        $this->artisan('accounting:opening-balance', ['file' => $changed, '--date' => '2026-01-01', '--replace' => true])->assertSuccessful();

        $journals = $this->openingJournals();
        $this->assertCount(2, $journals);
        $this->assertSame(1, $journals->where('status', JournalStatus::POSTED)->count());
        $this->assertSame(1, $journals->where('status', JournalStatus::REVERSED)->count());
        $this->assertAccountBalance('kas', '1000000');
        $this->assertAccountBalance('bank', '0');
        $this->assertLedgerBalanced();

        // The original file again (replace): a new journal, not the reversed one.
        $this->artisan('accounting:opening-balance', ['file' => $this->balanced(), '--date' => '2026-01-01', '--replace' => true])->assertSuccessful();
        $this->assertAccountBalance('kas', '5000000');
        $this->assertAccountBalance('bank', '20000000.50');
        $this->assertSame(1, $this->openingJournals()->where('status', JournalStatus::POSTED)->count());
    }

    public function test_scopes_are_separate_per_entity_and_branch(): void
    {
        $file = $this->balanced();
        $this->artisan('accounting:opening-balance', ['file' => $file, '--date' => '2026-01-01', '--entity' => 'PT-A'])->assertSuccessful();
        $this->artisan('accounting:opening-balance', ['file' => $file, '--date' => '2026-01-01', '--entity' => 'PT-B', '--branch' => 'JKT'])->assertSuccessful();

        $this->assertSame(['PT-A', 'PT-B'], $this->openingJournals()->pluck('entity_id')->sort()->values()->all());
    }

    public function test_unbalanced_is_refused_by_default(): void
    {
        $file = $this->csv([[$this->code['kas'], '1000000', ''], [$this->code['modal_disetor'], '', '900000']]);

        $this->artisan('accounting:opening-balance', ['file' => $file, '--date' => '2026-01-01'])
            ->expectsOutputToContain('tidak seimbang (selisih 100000.00)')
            ->assertFailed();
        $this->assertCount(0, $this->openingJournals());
    }

    public function test_unbalanced_difference_goes_to_the_configured_role(): void
    {
        config(['accounting.opening_balance.difference_role' => 'ekuitas_saldo_awal']);
        $file = $this->csv([[$this->code['kas'], '1000000', ''], [$this->code['modal_disetor'], '', '900000']]);

        $this->artisan('accounting:opening-balance', ['file' => $file, '--date' => '2026-01-01'])->assertSuccessful();

        $this->assertAccountBalance('ekuitas_saldo_awal', '-100000');
        $this->assertLedgerBalanced();
    }

    public function test_difference_line_text_is_not_part_of_the_content(): void
    {
        config(['accounting.opening_balance.difference_role' => 'ekuitas_saldo_awal']);
        $file = $this->csv([[$this->code['kas'], '1000000', ''], [$this->code['modal_disetor'], '', '900000']]);
        $this->artisan('accounting:opening-balance', ['file' => $file, '--date' => '2026-01-01'])->assertSuccessful();

        // Same file under another locale: the translated difference description differs, the content does not.
        app()->setLocale('en');
        config(['accounting.locale' => 'en']);
        $result = app(OpeningBalanceService::class)->import(OpeningBalanceService::linesFromCsv($file), '2026-01-01');
        $this->assertSame('unchanged', $result['status']);
        $this->assertCount(1, $this->openingJournals());
    }

    public function test_thousands_separators_impossible_dates_and_semicolons_are_refused(): void
    {
        // "150.000" is Indonesian for 150,000: never read it as 150.00.
        $file = $this->csv([[$this->code['kas'], '150.000', ''], [$this->code['modal_disetor'], '', '150.000']]);
        try {
            app(OpeningBalanceService::class)->import(OpeningBalanceService::linesFromCsv($file), '2026-01-01');
            $this->fail('Thousands separator accepted.');
        } catch (ValidationException $e) {
            $this->assertSame(['lines.2', 'lines.3'], array_keys($e->errors()));
            $this->assertStringContainsString('pemisah ribuan', $e->errors()['lines.2'][0]);
        }

        $this->artisan('accounting:opening-balance', ['file' => $this->balanced(), '--date' => '2026-02-30'])->assertFailed();

        $semicolon = $this->csv([]);
        file_put_contents($semicolon, "account_code;debit;credit\n{$this->code['kas']};100;\n");
        $this->artisan('accounting:opening-balance', ['file' => $semicolon, '--date' => '2026-01-01'])
            ->expectsOutputToContain('titik koma')
            ->assertFailed();
        $this->assertCount(0, $this->openingJournals());
    }

    public function test_closed_period_is_refused(): void
    {
        app(ClosingService::class)->closeMonth(2026, 1);

        $this->artisan('accounting:opening-balance', ['file' => $this->balanced(), '--date' => '2026-01-01'])
            ->expectsOutputToContain('sudah ditutup')
            ->assertFailed();
        $this->assertCount(0, $this->openingJournals());
    }

    public function test_errors_name_the_file_line(): void
    {
        $file = $this->csv([
            [$this->code['kas'], '1000', ''],          // line 2: ok
            ['9-9999', '10', ''],                       // line 3: unknown
            [$this->code['kas'], 'abc', ''],            // line 4: not a number
            [$this->code['kas'], '10', '10'],           // line 5: both sides
            ['', '10', ''],                             // line 6: no code
        ]);
        $header = Account::query()->where('is_postable', false)->value('code');

        try {
            app(OpeningBalanceService::class)->import(OpeningBalanceService::linesFromCsv($file), '2026-01-01');
            $this->fail('Invalid file accepted.');
        } catch (ValidationException $e) {
            $errors = $e->errors();
            $this->assertSame(['lines.3', 'lines.4', 'lines.5', 'lines.6'], array_keys($errors));
            $this->assertStringContainsString('Baris 3: akun 9-9999 tidak ditemukan', $errors['lines.3'][0]);
            $this->assertStringStartsWith('Baris 4:', $errors['lines.4'][0]);
        }

        $this->assertNotNull($header);

        try {
            app(OpeningBalanceService::class)->import([['line' => 7, 'account_code' => $header, 'debit' => '1', 'credit' => '']], '2026-01-01');
            $this->fail('Header account accepted.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Baris 7', $e->errors()['lines.7'][0]);
        }

        $this->assertCount(0, $this->openingJournals());
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->artisan('accounting:opening-balance', ['file' => $this->balanced(), '--date' => '2026-01-01', '--dry-run' => true])
            ->expectsOutputToContain('Uji coba')
            ->assertSuccessful();

        $this->assertSame(0, JournalEntry::query()->count());
    }

    public function test_http_endpoint_with_json_lines_and_csv_upload(): void
    {
        $body = ['date' => '2026-01-01', 'lines' => [
            ['account_code' => $this->code['kas'], 'debit' => '2500000', 'credit' => null],
            ['account_code' => $this->code['modal_disetor'], 'debit' => null, 'credit' => '2500000'],
        ]];

        $this->postJson('/api/accounting/opening-balances', $body)->assertCreated()->assertJsonPath('data.status', 'created');
        $this->postJson('/api/accounting/opening-balances', $body)->assertOk()->assertJsonPath('data.status', 'unchanged');

        $changed = $body;
        $changed['lines'][0]['debit'] = '3000000';
        $changed['lines'][1]['credit'] = '3000000';
        $this->postJson('/api/accounting/opening-balances', $changed)->assertStatus(409)->assertJsonPath('code', 'ACCOUNTING_OPENING_BALANCE_CONFLICT');
        $this->postJson('/api/accounting/opening-balances', $changed + ['replace' => true])->assertCreated()->assertJsonPath('data.status', 'replaced');
        $this->assertAccountBalance('kas', '3000000');

        $bad = $body;
        $bad['lines'][1]['account_code'] = 'NOPE';
        $this->postJson('/api/accounting/opening-balances', $bad + ['date' => '2026-02-01'])->assertStatus(422)->assertJsonValidationErrors(['lines.2']);

        $upload = UploadedFile::fake()->createWithContent('saldo.csv', file_get_contents($this->balanced()));
        $this->post('/api/accounting/opening-balances', ['date' => '2026-02-01', 'branch_id' => 'SBY', 'file' => $upload], ['Accept' => 'application/json'])
            ->assertCreated();
        $this->assertTrue(JournalEntry::query()->where('source_type', OpeningBalanceService::SOURCE_TYPE)->where('branch_id', 'SBY')->exists());
    }

    public function test_http_endpoint_requires_its_permission(): void
    {
        $this->grantAllAbilities = false;

        $this->postJson('/api/accounting/opening-balances', ['date' => '2026-01-01', 'lines' => [['account_code' => 'x', 'debit' => 1]]])->assertForbidden();
        $this->assertSame('Accounting.OpeningBalances.Create', config('accounting.permissions.opening_balances.create'));
    }

    public function test_ledger_assertions_fail_on_a_wrong_ledger(): void
    {
        $this->artisan('accounting:opening-balance', ['file' => $this->balanced(), '--date' => '2026-01-01'])->assertSuccessful();

        try {
            $this->assertAccountBalance('kas', '5000001');
            $this->fail('Wrong balance accepted.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('expected 5000001', $e->getMessage());
        }

        app(LedgerDatabaseGuards::class)->uninstall();
        $journal = $this->openingJournals()->sole();
        DB::table('acc_journal_entry_details')->insert(['id' => (string) Str::uuid(), 'tenant_id' => '', 'journal_entry_id' => $journal->id, 'account_id' => $this->ledgerAccount('kas')->id, 'debit' => 1, 'credit' => 0]);

        $this->expectException(AssertionFailedError::class);
        $this->assertLedgerBalanced();
    }

    public function test_conflict_exception_is_typed(): void
    {
        $service = app(OpeningBalanceService::class);
        $service->import([['account_code' => $this->code['kas'], 'debit' => '1'], ['account_code' => $this->code['modal_disetor'], 'credit' => '1']], '2026-01-01');

        $this->expectException(OpeningBalanceConflictException::class);
        $service->import([['account_code' => $this->code['kas'], 'debit' => '2'], ['account_code' => $this->code['modal_disetor'], 'credit' => '2']], '2026-01-01');
    }
}
