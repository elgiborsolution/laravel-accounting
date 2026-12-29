<?php

namespace ESolution\LaravelAccounting\Testing;

use ESolution\LaravelAccounting\Contracts\AccountRoleResolver;
use ESolution\LaravelAccounting\Database\Seeders\TaxCodeSeeder;
use ESolution\LaravelAccounting\Enums\AccountingServiceCode;
use ESolution\LaravelAccounting\Enums\JournalStatus;
use ESolution\LaravelAccounting\Exceptions\TaxCodeNotFoundException;
use ESolution\LaravelAccounting\Models\TaxCode;
use ESolution\LaravelAccounting\Repositories\ServiceRepository;
use ESolution\LaravelAccounting\Services\AccountingService;
use ESolution\LaravelAccounting\Services\AccountRoleService;
use ESolution\LaravelAccounting\Services\JournalService;
use ESolution\LaravelAccounting\Services\TaxService;
use ESolution\LaravelAccounting\Support\Coa\CoaTemplate;
use ESolution\LaravelAccounting\Support\Money;
use ESolution\LaravelAccounting\Support\ServiceCatalog;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Assert as PHPUnit;

/**
 * Accounting::fake(): journals are recorded in memory (no database) while the posting rules still apply
 * (see JournalServiceFake). Account roles resolve to the template's account codes; tax codes come from the
 * package seed data, so Accounting::tax() and Accounting::taxPosting() work unchanged.
 *
 *   $ledger = Accounting::fake();
 *   (new IssueInvoice)($invoice);
 *   Accounting::assertJournalPosted('SALES_CREDIT', fn (RecordedJournal $j) => $j->amount('sales_credit_ar_d') === '1110000.00');
 */
class AccountingFake extends AccountingService
{
    public readonly JournalServiceFake $journals;

    public function __construct(array $template = [])
    {
        parent::__construct(app(ServiceCatalog::class), app(ServiceRepository::class));

        $coa = CoaTemplate::make($template);
        $resolver = new class($coa) implements AccountRoleResolver
        {
            public function __construct(private CoaTemplate $coa) {}

            public function resolve(string $role, array $context = [], bool $overridesOnly = false): ?string
            {
                return $overridesOnly ? null : ($this->coa->roles()[$role]['account'] ?? null);
            }
        };
        $this->journals = new JournalServiceFake($coa, $resolver);

        app()->instance(AccountRoleResolver::class, $resolver);
        app()->instance(AccountRoleService::class, new AccountRoleService($resolver));
        app()->instance(JournalService::class, $this->journals);
        app()->instance(TaxService::class, new class extends TaxService
        {
            public function code(string $code, mixed $date = null): TaxCode
            {
                $day = Carbon::parse($date ?? now())->toDateString();
                $rows = array_filter(TaxCodeSeeder::rows(), fn ($r) => $r['code'] === $code && $r['effective_from'] <= $day && ($r['effective_to'] === null || $r['effective_to'] >= $day));
                usort($rows, fn ($a, $b) => strcmp($b['effective_from'], $a['effective_from']));

                return isset($rows[0]) ? (new TaxCode)->forceFill(['id' => $code.'@'.$rows[0]['effective_from']] + $rows[0]) : throw new TaxCodeNotFoundException($code, $day);
            }
        });
    }

    /** Register an app-defined service: lines of [mapping_key, D|K, role, is_dynamic, is_required]. */
    public function withService(string $code, array $lines): static
    {
        $this->journals->withService($code, $lines);

        return $this;
    }

    /** @return list<RecordedJournal> recorded journals (reversals included), optionally of one service */
    public function recorded(string|AccountingServiceCode|null $service = null): array
    {
        $service = $service instanceof AccountingServiceCode ? $service->value : $service;

        return array_values(array_filter($this->journals->recorded, fn (RecordedJournal $j) => $service === null || $j->service === $service));
    }

    public function assertJournalPosted(string|AccountingServiceCode $service, ?callable $filter = null): void
    {
        $code = $service instanceof AccountingServiceCode ? $service->value : $service;
        PHPUnit::assertNotEmpty($this->matching($code, $filter), "No posted {$code} journal matched. Recorded: ".$this->describe());
    }

    public function assertJournalNotPosted(string|AccountingServiceCode $service, ?callable $filter = null): void
    {
        $code = $service instanceof AccountingServiceCode ? $service->value : $service;
        PHPUnit::assertEmpty($this->matching($code, $filter), "A posted {$code} journal matched unexpectedly.");
    }

    public function assertNothingPosted(): void
    {
        PHPUnit::assertSame([], $this->recorded(), 'Journals were recorded: '.$this->describe());
    }

    /** At least one journal was recorded and every recorded journal balances (debit = credit > 0). */
    public function assertBalanced(): void
    {
        PHPUnit::assertNotEmpty($this->journals->recorded, 'No journal was recorded.');
        foreach ($this->journals->recorded as $journal) {
            PHPUnit::assertTrue($journal->isBalanced(), "Journal {$journal->journalNo} ({$journal->service}) is not balanced: debit {$journal->totalDebit()}, credit {$journal->totalCredit()}.");
        }
    }

    /**
     * A recorded tax line has every given field (amounts compared as money), e.g.
     * assertTaxLine(['tax_code' => 'PPN_UMUM', 'direction' => 'output', 'amount' => '110000'], 'TAX_SALES_PPN').
     */
    public function assertTaxLine(array $expected, string|AccountingServiceCode|null $service = null): void
    {
        $lines = [];
        foreach ($this->recorded($service) as $journal) {
            array_push($lines, ...$journal->taxLines());
        }
        foreach ($lines as $line) {
            $match = true;
            foreach ($expected as $field => $value) {
                $actual = $line[$field] ?? null;
                $match = $match && (is_numeric($value) && is_numeric($actual) ? Money::cmp(Money::of($actual), Money::of($value)) === 0 : $actual === $value);
            }
            if ($match) {
                PHPUnit::assertNotEmpty($line);

                return;
            }
        }

        PHPUnit::fail('No recorded tax line matched '.json_encode($expected).'. Tax lines: '.json_encode($lines));
    }

    /** @return list<RecordedJournal> */
    protected function matching(string $service, ?callable $filter): array
    {
        return array_values(array_filter($this->recorded($service), fn (RecordedJournal $j) => $j->reversalOf === null
            && $j->status !== JournalStatus::DRAFT->value
            && ($filter === null || $filter($j))));
    }

    protected function describe(): string
    {
        return json_encode(array_map(fn (RecordedJournal $j) => $j->journalNo.' '.$j->service.' '.$j->status, $this->recorded())) ?: '[]';
    }
}
