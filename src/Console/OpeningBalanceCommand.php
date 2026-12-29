<?php

namespace ESolution\LaravelAccounting\Console;

use ESolution\LaravelAccounting\Console\Concerns\RunsForTenant;
use ESolution\LaravelAccounting\Exceptions\AccountingException;
use ESolution\LaravelAccounting\Services\OpeningBalanceService;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class OpeningBalanceCommand extends Command
{
    use RunsForTenant;

    protected $signature = 'accounting:opening-balance
        {file : CSV with columns account_code, debit, credit (optional description, project_id, cost_center_id, counterparty_type, counterparty_id)}
        {--date= : Cut-over date (YYYY-MM-DD)}
        {--entity= : Entity (legal entity / PT) id}
        {--branch= : Branch id}
        {--replace : Reverse a different opening balance already posted for this entity/branch/date and post this one}
        {--dry-run : Validate only, write nothing}
        {--tenant= : Tenant id to run in (stancl/tenancy or column tenancy)}';

    protected $description = 'Post opening balances (saldo awal) from a CSV as one OPENING_BALANCE journal (idempotent).';

    public function handle(OpeningBalanceService $openingBalances): int
    {
        return $this->forTenant($this->option('tenant'), function () use ($openingBalances) {
            try {
                $result = $openingBalances->import(OpeningBalanceService::linesFromCsv((string) $this->argument('file')), (string) $this->option('date'), [
                    'entity_id' => $this->option('entity'),
                    'branch_id' => $this->option('branch'),
                    'replace' => (bool) $this->option('replace'),
                    'dry_run' => (bool) $this->option('dry-run'),
                ]);
            } catch (ValidationException $e) {
                foreach ($e->errors() as $messages) {
                    foreach ($messages as $message) {
                        $this->error($message);
                    }
                }

                return self::FAILURE;
            } catch (AccountingException|InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->info(Trans::get('integration.opening_balance.result.'.$result['status'], [
                'journal' => $result['journal']?->journal_no ?? '-',
                'debit' => $result['total_debit'], 'credit' => $result['total_credit'],
                'difference' => $result['difference'], 'lines' => $result['lines'],
            ]));

            return self::SUCCESS;
        });
    }
}
