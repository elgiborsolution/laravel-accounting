<?php

namespace ESolution\LaravelAccounting\Console;

use ESolution\LaravelAccounting\Console\Concerns\RunsForTenant;
use ESolution\LaravelAccounting\Exceptions\AccountingException;
use ESolution\LaravelAccounting\Services\Subledger\OpenItemService;
use ESolution\LaravelAccounting\Support\Trans;
use Illuminate\Console\Command;

/** AR/AP open items for posted lines without one (ledgers from before 5.1); settles by document reference. */
class BackfillOpenItemsCommand extends Command
{
    use RunsForTenant;

    protected $signature = 'accounting:open-items:backfill
        {--from= : First journal date (YYYY-MM-DD)}
        {--to= : Last journal date (YYYY-MM-DD)}
        {--dry-run : Report only, write nothing}
        {--json : Print the report as JSON}
        {--summary : Print the summary line only (no unmatched table)}
        {--tenant= : Tenant id to run in (stancl/tenancy or column tenancy)}';

    protected $description = 'Create AR/AP open items for posted receivable/payable lines and match them by document reference.';

    public function handle(OpenItemService $openItems): int
    {
        return $this->forTenant($this->option('tenant'), function () use ($openItems) {
            try {
                $report = $openItems->backfill($this->option('from') ?: null, $this->option('to') ?: null, (bool) $this->option('dry-run'));
            } catch (AccountingException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            if ($this->option('json')) {
                $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

                return self::SUCCESS;
            }

            $this->info(Trans::get('subledger.backfill.summary', [
                'journals' => $report['journals'], 'items' => $report['items_created'], 'allocations' => $report['allocations_created'],
                'unmatched' => $report['unmatched_count'],
            ]).($report['dry_run'] ? ' '.Trans::get('subledger.backfill.dry_run') : ''));
            if ($report['unmatched'] !== [] && ! $this->option('summary')) {
                $this->table(['id', 'kind', 'counterparty_id', 'document_ref', 'trx_date', 'side', 'open_amount'], array_map(
                    fn ($row) => array_intersect_key($row, array_flip(['id', 'kind', 'counterparty_id', 'document_ref', 'trx_date', 'side', 'open_amount'])),
                    $report['unmatched']
                ));
            }

            return self::SUCCESS;
        });
    }
}
