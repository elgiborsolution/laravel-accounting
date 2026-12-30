<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Contracts\LegacyJournalSource;
use ESolution\LaravelAccounting\Models\FiscalPeriod;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Models\JournalEntryDetail;
use ESolution\LaravelAccounting\Services\LegacyImportService;
use ESolution\LaravelAccounting\Support\Legacy\CsvLegacyJournalSource;
use ESolution\LaravelAccounting\Support\Legacy\LegacyJournal;
use ESolution\LaravelAccounting\Support\Legacy\QueryLegacyJournalSource;
use ESolution\LaravelAccounting\Testing\InteractsWithLedger;
use ESolution\LaravelAccounting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Legacy ledger adoption (5.0 G4 / gap I2): accounting:import-legacy with CSV and query sources. */
class LegacyImportTest extends TestCase
{
    use InteractsWithLedger;
    use RefreshDatabase;

    private const JOURNALS = __DIR__.'/../Fixtures/legacy/journals.csv';

    private const MAP = __DIR__.'/../Fixtures/legacy/map.csv';

    protected function setUp(): void
    {
        parent::setUp();

        $this->installLedger(['industry' => 'dagang', 'entity' => 'pt', 'tier' => 'sak_ep']);
    }

    private function imported()
    {
        return JournalEntry::query()->where('source_type', LegacyImportService::SOURCE_TYPE)->orderBy('reference_no')->get();
    }

    private function import(array $options = []): array
    {
        $code = Artisan::call('accounting:import-legacy', $options + ['source' => self::JOURNALS, '--map' => self::MAP, '--source-name' => 'kasir-lama', '--json' => true]);
        $report = json_decode(Artisan::output(), true);
        $report['exit'] = $code;

        return $report;
    }

    public function test_imports_balanced_mapped_journals_and_reports_the_rest(): void
    {
        $report = $this->import();

        $this->assertSame(1, $report['exit'], 'Unbalanced/unmapped legacy journals make the run fail.');
        $this->assertSame(4, $report['imported']);
        $this->assertSame(['JU-0003'], array_column($report['unbalanced'], 'legacy_id'));
        $this->assertSame('50000.00', $report['unbalanced'][0]['difference']);
        $this->assertSame([['legacy_id' => 'JU-0004', 'date' => '2026-02-03', 'codes' => ['9-9999']]], $report['unmapped']);

        $this->assertSame(['JU-0001', 'JU-0002', 'JU-0005', 'JU-0006'], $this->imported()->pluck('reference_no')->all());
        $sale = $this->imported()->firstWhere('reference_no', 'JU-0002');
        $this->assertSame(['1', '10'], [$sale->entity_id, $sale->branch_id]);
        $this->assertSame('PRJ-7', JournalEntryDetail::query()->where('journal_entry_id', $sale->id)->value('project_id'));
        // A line with both sides is netted: bank +800,000, utang usaha 800,000.
        $this->assertAccountBalance('utang_usaha', '-800000');
        $this->assertAccountBalance('kas', '61100000');
        $this->assertLedgerBalanced();
    }

    public function test_verification_report_shows_period_differences(): void
    {
        $report = $this->import();
        $periods = collect($report['verification'])->keyBy('period');

        $this->assertFalse($periods['2026-01']['ok']);
        $this->assertEqualsCanonicalizing(['110101', '6299'], array_column($periods['2026-01']['differences'], 'account_code'));
        $this->assertFalse($periods['2026-02']['ok']);
        $this->assertSame([['account_code' => '110101', 'legacy' => '-250000.00', 'package' => '0.00', 'difference' => '-250000.00']], $periods['2026-02']['differences']);

        // Only clean legacy journals in the range: everything matches, exit 0.
        $clean = $this->import(['--from' => '2026-02-10']);
        $this->assertSame(0, $clean['exit']);
        $this->assertTrue(collect($clean['verification'])->every('ok'));
        $this->assertSame(2, $clean['existing']);
    }

    public function test_dry_run_writes_nothing(): void
    {
        $report = $this->import(['--dry-run' => true]);

        $this->assertTrue($report['dry_run']);
        $this->assertSame(4, $report['imported']);
        $this->assertSame(0, JournalEntry::query()->count());
        $this->assertSame(0, FiscalPeriod::query()->count());
    }

    public function test_resume_skips_what_is_already_imported(): void
    {
        $first = $this->import(['--to' => '2026-01-31']);
        $this->assertSame(2, $first['imported']);
        $this->assertSame(['legacy_id' => 'JU-0002', 'date' => '2026-01-10'], $first['last']);

        $second = $this->import();
        $this->assertSame(2, $second['existing']);
        $this->assertSame(2, $second['imported']);

        $third = $this->import();
        $this->assertSame(4, $third['existing']);
        $this->assertSame(0, $third['imported']);
        $this->assertCount(4, $this->imported());
    }

    public function test_csv_source_name_is_required_and_a_renamed_source_is_not_imported_twice(): void
    {
        $this->assertSame(1, Artisan::call('accounting:import-legacy', ['source' => self::JOURNALS, '--map' => self::MAP]));
        $this->assertStringContainsString('--source-name', Artisan::output());
        $this->assertSame(0, JournalEntry::query()->count());

        $this->import();
        $this->assertCount(4, $this->imported());

        // Same ledger under another name (e.g. a renamed export): refused, reported, verification fails.
        $renamed = $this->import(['--source-name' => 'kasir-lama-v2']);
        $this->assertSame(1, $renamed['exit']);
        $this->assertSame(0, $renamed['imported']);
        $this->assertSame(['JU-0001', 'JU-0002', 'JU-0005', 'JU-0006'], array_column($renamed['duplicates'], 'legacy_id'));
        $this->assertSame('kasir-lama', $renamed['duplicates'][0]['source']);
        $this->assertCount(4, $this->imported());
        $periods = collect($renamed['verification'])->keyBy('period');
        $this->assertFalse($periods['2026-02']['ok']);
        $this->assertContains('JU-0005', array_column($periods['2026-02']['problems'], 'legacy_id'));

        // --force posts them, still reported as duplicates.
        $forced = $this->import(['--source-name' => 'kasir-lama-v2', '--force' => true, '--from' => '2026-02-10']);
        $this->assertSame(2, $forced['imported']);
        $this->assertSame(1, $forced['exit']);
        $this->assertTrue(collect($forced['duplicates'])->every('posted'));
        $this->assertCount(6, $this->imported());
    }

    public function test_invalid_amount_and_impossible_date_fail(): void
    {
        // Any source: a journal with an unreadable amount is failed and fails its period's verification.
        $source = new class implements LegacyJournalSource
        {
            public function name(): string
            {
                return 'mem';
            }

            public function journals(?string $from = null, ?string $to = null): iterable
            {
                yield new LegacyJournal('X-1', '2026-03-01', null, [['account_code' => '1-1100', 'debit' => 'abc', 'credit' => '0'], ['account_code' => '3-1000', 'debit' => '0', 'credit' => '100']]);
            }
        };
        $report = app(LegacyImportService::class)->import($source, app(LegacyImportService::class)->loadMap(self::MAP));
        $this->assertSame(['X-1'], array_column($report['failed'], 'legacy_id'));
        $period = collect($report['verification'])->firstWhere('period', '2026-03');
        $this->assertFalse($period['ok'], 'A journal with an invalid amount must fail its period.');
        $this->assertSame('X-1', $period['problems'][0]['legacy_id']);

        // CSV: the opening-balance amount rules, with the file line. "150.000" is never read as 150.
        $file = tempnam(sys_get_temp_dir(), 'legacy').'.csv';
        foreach (['150.000', '1.500.000,00', '-100', 'abc'] as $bad) {
            file_put_contents($file, "legacy_id,date,account_code,debit,credit\nX-3,2026-03-02,1-1100,100,0\nX-3,2026-03-02,3-1000,0,{$bad}\n");
            $this->assertSame(1, Artisan::call('accounting:import-legacy', ['source' => $file, '--source-name' => 'kasir-lama', '--map' => self::MAP]));
            $this->assertStringContainsString('Baris 3', Artisan::output(), $bad);
        }

        file_put_contents($file, "legacy_id,date,account_code,debit,credit\nX-2,2026-02-30,1-1100,100,0\nX-2,2026-02-30,3-1000,0,100\n");
        $this->assertSame(1, $this->import(['source' => $file])['exit']);
        $this->assertSame(0, JournalEntry::query()->count());
        unlink($file);
    }

    public function test_map_errors_name_the_line(): void
    {
        $map = tempnam(sys_get_temp_dir(), 'map').'.csv';
        file_put_contents($map, "legacy_code,account_code\n1-1100,110101\n1-1200,NOPE\n1-1100,110103\n");

        try {
            app(LegacyImportService::class)->loadMap($map);
            $this->fail('Invalid map accepted.');
        } catch (ValidationException $e) {
            $this->assertSame(['map.3', 'map.4'], array_keys($e->errors()));
            $this->assertStringContainsString('Baris 3: akun NOPE tidak ditemukan', $e->errors()['map.3'][0]);
        } finally {
            unlink($map);
        }

        $this->artisan('accounting:import-legacy', ['source' => self::JOURNALS])->assertFailed();
        $this->assertSame(0, JournalEntry::query()->count());
    }

    public function test_query_source_reads_a_financia_shaped_ledger(): void
    {
        Schema::create('es_journals', function ($t) {
            $t->string('id', 50)->primary();
            $t->date('trx_date');
            $t->string('description')->nullable();
            $t->integer('perusahaan_id');
            $t->integer('cabang_id');
            $t->softDeletes();
        });
        Schema::create('es_journal_details', function ($t) {
            $t->increments('id');
            $t->string('journals_id', 50);
            $t->string('gl_account_code', 150);
            $t->string('description')->nullable();
            $t->decimal('total_debit', 30, 6);
            $t->decimal('total_kredit', 30, 6);
            $t->string('project_id')->nullable();
            $t->softDeletes();
        });
        foreach ((new CsvLegacyJournalSource(self::JOURNALS, 'fixture'))->journals() as $journal) {
            DB::table('es_journals')->insert(['id' => $journal->id, 'trx_date' => $journal->date, 'description' => $journal->description, 'perusahaan_id' => 1, 'cabang_id' => 10]);
            foreach ($journal->lines as $line) {
                DB::table('es_journal_details')->insert(['journals_id' => $journal->id, 'gl_account_code' => $line['account_code'], 'total_debit' => $line['debit'], 'total_kredit' => $line['credit'], 'project_id' => $line['project_id']]);
            }
        }
        // Soft-deleted legacy rows are not part of the ledger.
        DB::table('es_journals')->where('id', 'JU-0004')->update(['deleted_at' => now()]);

        config(['accounting.legacy_sources.financia' => [
            'journals' => ['table' => 'es_journals', 'id' => 'id', 'date' => 'trx_date', 'description' => 'description', 'entity_id' => 'perusahaan_id', 'branch_id' => 'cabang_id', 'soft_delete' => 'deleted_at'],
            'lines' => ['table' => 'es_journal_details', 'journal_id' => 'journals_id', 'account_code' => 'gl_account_code', 'debit' => 'total_debit', 'credit' => 'total_kredit', 'project_id' => 'project_id', 'soft_delete' => 'deleted_at'],
        ]]);

        $source = new QueryLegacyJournalSource('financia', config('accounting.legacy_sources.financia'), 2);
        $this->assertSame(['JU-0001', 'JU-0002', 'JU-0003', 'JU-0005', 'JU-0006'], collect($source->journals())->pluck('id')->all());

        $this->assertSame(1, Artisan::call('accounting:import-legacy', ['source' => 'financia', '--map' => self::MAP]));
        $this->assertSame(['JU-0001', 'JU-0002', 'JU-0005', 'JU-0006'], $this->imported()->pluck('reference_no')->all());
        $this->assertSame('financia', $this->imported()->first()->source_id);
        $this->assertAccountBalance('kas', '61100000');
    }

    public function test_unknown_source_is_refused(): void
    {
        $this->artisan('accounting:import-legacy', ['source' => 'nope', '--map' => self::MAP])->assertFailed();
    }
}
