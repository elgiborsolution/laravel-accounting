<?php

namespace ESolution\LaravelAccounting\Console;

use ESolution\LaravelAccounting\Console\Concerns\RunsForTenant;
use ESolution\LaravelAccounting\Exceptions\AccountingException;
use ESolution\LaravelAccounting\Services\FxRevaluationService;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class FxRevalueCommand extends Command
{
    use RunsForTenant;

    protected $signature = 'accounting:fx-revalue
        {--period= : Month to revalue (YYYY-MM)}
        {--entity= : Entity (legal entity / PT) id; default every entity with foreign-currency balances}
        {--branch= : Branch id (branch dimension on); default every branch}
        {--source= : Rate source (bi_jisdor, bi_kurs_transaksi, kmk_pajak, bank, manual); default accounting.fx.revaluation_source}
        {--dry-run : Compute and show, post nothing}
        {--redo : Reverse a revaluation posted with other figures and post it again}
        {--tenant= : Tenant id to run in (stancl/tenancy or column tenancy)}';

    protected $description = 'Unrealised FX revaluation of monetary accounts at month end (PSAK 221), reversed on the first day of the next month (idempotent).';

    public function handle(FxRevaluationService $fx): int
    {
        return $this->forTenant($this->option('tenant'), function () use ($fx) {
            $options = ['dry_run' => (bool) $this->option('dry-run'), 'redo' => (bool) $this->option('redo')]
                + ($this->option('source') !== null ? ['source' => $this->option('source')] : [])
                + ($this->option('entity') !== null ? ['entity_id' => $this->option('entity')] : [])
                + ($this->option('branch') !== null ? ['branch_id' => $this->option('branch')] : []);

            try {
                $results = $fx->revalue((string) $this->option('period'), $options);
            } catch (ValidationException $e) {
                foreach ($e->errors() as $messages) {
                    foreach ($messages as $message) {
                        $this->error($message);
                    }
                }

                return self::FAILURE;
            } catch (AccountingException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            if ($results === []) {
                $this->info(Trans::get('fx.command.none'));
            }
            foreach ($results as $result) {
                $this->table(['account_code', 'currency_code', 'foreign_balance', 'booked', 'rate', 'revalued', 'difference'],
                    array_map(fn (array $line) => array_intersect_key($line, array_flip(['account_code', 'currency_code', 'foreign_balance', 'booked', 'rate', 'revalued', 'difference'])), $result['lines']));
                foreach ($result['residuals'] as $residual) {
                    $this->warn(Trans::get('fx.command.residual', $residual));
                }
                $this->info(Trans::get('fx.command.'.$result['status'], [
                    'entity' => trim(($result['entity_id'] ?? '-').' / '.($result['branch_id'] ?? '-'), ' /'), 'period' => $result['period'], 'net' => $result['net'],
                    'journal' => $result['journal']->journal_no ?? '-', 'reversal' => $result['reversal']->journal_no ?? '-',
                ]));
            }

            return self::SUCCESS;
        });
    }
}
