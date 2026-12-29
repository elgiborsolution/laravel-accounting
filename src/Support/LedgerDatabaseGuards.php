<?php

namespace ESolution\LaravelAccounting\Support;

use ESolution\LaravelAccounting\Enums\JournalStatus;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Database-level ledger guards on MySQL and PostgreSQL (SQLite: model guards only):
 * - CHECK on journal lines: debit >= 0, credit >= 0, exactly one side > 0;
 * - triggers refusing UPDATE/DELETE of posted or reversed journals (except marking a posted journal reversed),
 *   status changes other than draft -> posted -> reversed, INSERT/UPDATE/DELETE of posted lines, and any
 *   UPDATE/DELETE of acc_audit_logs, also for query-builder writes and other clients;
 * - acc_journal_tax_lines (when the table exists) follow their journal: no INSERT/UPDATE/DELETE once it is posted,
 *   except filling a NULL document_number / document_date (faktur / bupot numbers issued after posting).
 *
 * install() is idempotent. The MySQL journal trigger lists the journal columns: a migration that adds
 * columns to acc_journal_entries must call install() again.
 */
class LedgerDatabaseGuards
{
    public const MESSAGE = 'ACCOUNTING_JOURNAL_IMMUTABLE: posted journals and their lines cannot be changed; reverse them instead';

    /** Allowed to change when a posted journal is marked reversed. */
    protected const REVERSAL_MARK_COLUMNS = ['status', 'reversed_at', 'updated_at'];

    /** Tax line columns that may be filled once (from NULL) after posting. */
    protected const TAX_LINE_FILL_ONCE = ['document_number', 'document_date'];

    public function __construct(
        protected AccountingConnectionResolver $connections,
        protected AccountingTableResolver $tables
    ) {}

    public function supported(): bool
    {
        return in_array($this->connection()->getDriverName(), ['mysql', 'mariadb', 'pgsql'], true);
    }

    public function install(): void
    {
        if (! $this->supported()) {
            return;
        }

        $this->installCheckConstraint();

        try {
            $this->connection()->getDriverName() === 'pgsql' ? $this->installPostgresTriggers() : $this->installMysqlTriggers();
            $this->installTaxLineGuards();
            $this->installAuditLogGuards();
        } catch (QueryException $e) {
            // 1419: binary logging without SUPER / log_bin_trust_function_creators; 1142/1227: no TRIGGER privilege.
            if (in_array((int) ($e->errorInfo[1] ?? 0), [1142, 1227, 1419], true)) {
                throw new RuntimeException(Trans::get('messages.database_guard_privilege', ['error' => $e->errorInfo[2] ?? $e->getMessage()]), 0, $e);
            }

            throw $e;
        }
    }

    public function uninstall(): void
    {
        if (! $this->supported()) {
            return;
        }

        $db = $this->connection();
        [$headers, $lines] = [$this->raw('journal_entries'), $this->raw('journal_entry_details')];

        if ($db->getDriverName() === 'pgsql') {
            foreach ([$headers, $lines] as $table) {
                $db->unprepared('DROP TRIGGER IF EXISTS '.$this->wrap($table.'_guard').' ON '.$this->wrap($table));
                $db->unprepared('DROP FUNCTION IF EXISTS '.$this->wrap($table.'_guard').'()');
            }
        } else {
            foreach ($this->mysqlTriggerNames($headers, $lines) as $name) {
                $db->unprepared('DROP TRIGGER IF EXISTS '.$this->wrap($name));
            }
        }

        $taxLines = $this->raw('journal_tax_lines');
        if ($db->getDriverName() === 'pgsql') {
            if ($this->hasTaxLines()) {
                $db->unprepared('DROP TRIGGER IF EXISTS '.$this->wrap($taxLines.'_guard').' ON '.$this->wrap($taxLines));
            }
            $db->unprepared('DROP FUNCTION IF EXISTS '.$this->wrap($taxLines.'_guard').'()');
        } else {
            foreach (['bi', 'bu', 'bd'] as $suffix) {
                $db->unprepared('DROP TRIGGER IF EXISTS '.$this->wrap($taxLines.'_guard_'.$suffix));
            }
        }

        foreach ($this->auditLogConnections() as $name) {
            $conn = DB::connection($name);
            if (! in_array($conn->getDriverName(), ['mysql', 'mariadb', 'pgsql'], true) || ! Schema::connection($name)->hasTable($this->tables->table('audit_logs'))) {
                continue;
            }
            $table = $this->tables->rawTable('audit_logs', $name);
            $wrap = fn (string $identifier) => $conn->getQueryGrammar()->wrap($identifier);
            if ($conn->getDriverName() === 'pgsql') {
                $conn->unprepared('DROP TRIGGER IF EXISTS '.$wrap($table.'_guard').' ON '.$wrap($table));
                $conn->unprepared('DROP FUNCTION IF EXISTS '.$wrap($table.'_guard').'()');
            } else {
                $conn->unprepared('DROP TRIGGER IF EXISTS '.$wrap($table.'_guard_bu'));
                $conn->unprepared('DROP TRIGGER IF EXISTS '.$wrap($table.'_guard_bd'));
            }
        }

        if ($this->checkConstraintExists()) {
            $keyword = $db->getDriverName() === 'pgsql' ? 'CONSTRAINT' : 'CHECK';
            $db->statement('ALTER TABLE '.$this->wrap($lines).' DROP '.$keyword.' '.$this->wrap($this->checkName()));
        }
    }

    /** Are the triggers and the CHECK constraint present? (false on SQLite) */
    public function installed(): bool
    {
        if (! $this->supported() || ! $this->checkConstraintExists()) {
            return false;
        }

        $db = $this->connection();
        $headers = $this->raw('journal_entries');

        return $db->getDriverName() === 'pgsql'
            ? (int) $db->scalar('SELECT COUNT(*) FROM pg_trigger WHERE tgname IN (?, ?) AND NOT tgisinternal', [$headers.'_guard', $this->raw('journal_entry_details').'_guard']) === 2
            : (int) $db->scalar('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME IN ('.implode(',', array_fill(0, 5, '?')).')', $this->mysqlTriggerNames($headers, $this->raw('journal_entry_details'))) === 5;
    }

    protected function installCheckConstraint(): void
    {
        if ($this->checkConstraintExists()) {
            return;
        }

        $db = $this->connection();
        $lines = $this->tables->table('journal_entry_details');

        $violations = $db->table($lines)
            ->where(fn ($q) => $q->where('debit', '<', 0)->orWhere('credit', '<', 0)
                ->orWhere(fn ($q) => $q->where('debit', 0)->where('credit', 0))
                ->orWhere(fn ($q) => $q->where('debit', '>', 0)->where('credit', '>', 0)))
            ->count();

        if ($violations > 0) {
            throw new RuntimeException(Trans::get('messages.check_constraint_violations', ['count' => $violations]));
        }

        $db->statement('ALTER TABLE '.$this->wrap($this->raw('journal_entry_details')).' ADD CONSTRAINT '.$this->wrap($this->checkName())
            .' CHECK (debit >= 0 AND credit >= 0 AND ((debit > 0 AND credit = 0) OR (credit > 0 AND debit = 0)))');
    }

    protected function installMysqlTriggers(): void
    {
        $db = $this->connection();
        $headers = $this->raw('journal_entries');
        $lines = $this->raw('journal_entry_details');
        $ledger = $this->ledgerList();
        $fail = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MESSAGE."'";

        $unchanged = collect(Schema::connection($this->connections->resolveTransactionDataConnection())->getColumnListing($this->tables->table('journal_entries')))
            ->reject(fn (string $column) => in_array($column, self::REVERSAL_MARK_COLUMNS, true))
            ->map(fn (string $column) => 'NEW.'.$this->wrap($column).' <=> OLD.'.$this->wrap($column))
            ->implode(' AND ');

        $headerIsPosted = fn (string $row) => 'EXISTS (SELECT 1 FROM '.$this->wrap($headers).' h WHERE h.id = '.$row.'.journal_entry_id AND h.status IN ('.$ledger.'))';
        [$bu, $bd, $li, $lu, $ld] = $this->mysqlTriggerNames($headers, $lines);

        $triggers = [
            // Lifecycle: draft -> posted -> reversed only; posted/reversed rows otherwise frozen.
            $bu => "BEFORE UPDATE ON {$this->wrap($headers)} FOR EACH ROW BEGIN IF OLD.status IN ({$ledger}) AND NOT (OLD.status = 'posted' AND NEW.status = 'reversed' AND {$unchanged}) THEN {$fail}; ELSEIF OLD.status = 'draft' AND NEW.status NOT IN ('draft', 'posted') THEN {$fail}; END IF; END",
            $bd => "BEFORE DELETE ON {$this->wrap($headers)} FOR EACH ROW BEGIN IF OLD.status IN ({$ledger}) THEN {$fail}; END IF; END",
            $li => "BEFORE INSERT ON {$this->wrap($lines)} FOR EACH ROW BEGIN IF {$headerIsPosted('NEW')} THEN {$fail}; END IF; END",
            $lu => "BEFORE UPDATE ON {$this->wrap($lines)} FOR EACH ROW BEGIN IF {$headerIsPosted('OLD')} OR {$headerIsPosted('NEW')} THEN {$fail}; END IF; END",
            $ld => "BEFORE DELETE ON {$this->wrap($lines)} FOR EACH ROW BEGIN IF {$headerIsPosted('OLD')} THEN {$fail}; END IF; END",
        ];

        foreach ($triggers as $name => $body) {
            $db->unprepared('DROP TRIGGER IF EXISTS '.$this->wrap($name));
            $db->unprepared('CREATE TRIGGER '.$this->wrap($name).' '.$body);
        }
    }

    protected function installPostgresTriggers(): void
    {
        $db = $this->connection();
        $headers = $this->raw('journal_entries');
        $lines = $this->raw('journal_entry_details');
        $ledger = $this->ledgerList();
        $fail = "RAISE EXCEPTION '".self::MESSAGE."'";
        $mark = implode(' - ', array_map(fn ($c) => "'{$c}'", self::REVERSAL_MARK_COLUMNS));
        $headerIsPosted = fn (string $row) => 'EXISTS (SELECT 1 FROM '.$this->wrap($headers).' h WHERE h.id = '.$row.'.journal_entry_id AND h.status IN ('.$ledger.'))';

        $functions = [
            $headers => "BEGIN
                IF OLD.status IN ({$ledger}) AND (TG_OP = 'DELETE' OR NOT (OLD.status = 'posted' AND NEW.status = 'reversed'
                    AND (to_jsonb(NEW) - {$mark}) = (to_jsonb(OLD) - {$mark}))) THEN {$fail}; END IF;
                IF TG_OP = 'UPDATE' AND OLD.status = 'draft' AND NEW.status NOT IN ('draft', 'posted') THEN {$fail}; END IF;
                IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
                RETURN NEW;
            END",
            $lines => "BEGIN
                IF TG_OP IN ('UPDATE', 'DELETE') AND {$headerIsPosted('OLD')} THEN {$fail}; END IF;
                IF TG_OP IN ('INSERT', 'UPDATE') AND {$headerIsPosted('NEW')} THEN {$fail}; END IF;
                IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
                RETURN NEW;
            END",
        ];
        $events = [$headers => 'UPDATE OR DELETE', $lines => 'INSERT OR UPDATE OR DELETE'];

        foreach ($functions as $table => $body) {
            $name = $this->wrap($table.'_guard');
            $db->unprepared("CREATE OR REPLACE FUNCTION {$name}() RETURNS trigger LANGUAGE plpgsql AS \$guard\$ {$body} \$guard\$");
            $db->unprepared("DROP TRIGGER IF EXISTS {$name} ON {$this->wrap($table)}");
            $db->unprepared("CREATE TRIGGER {$name} BEFORE {$events[$table]} ON {$this->wrap($table)} FOR EACH ROW EXECUTE FUNCTION {$name}()");
        }
    }

    /** Tax lines of a posted journal are frozen, except filling a NULL document number/date once. */
    protected function installTaxLineGuards(): void
    {
        if (! $this->hasTaxLines()) {
            return;
        }

        $db = $this->connection();
        $headers = $this->raw('journal_entries');
        $table = $this->raw('journal_tax_lines');
        $ledger = $this->ledgerList();
        $headerIsPosted = fn (string $row) => 'EXISTS (SELECT 1 FROM '.$this->wrap($headers).' h WHERE h.id = '.$row.'.journal_entry_id AND h.status IN ('.$ledger.'))';
        $filledOnce = collect(self::TAX_LINE_FILL_ONCE)
            ->map(fn (string $column) => '(OLD.'.$this->wrap($column).' IS NULL OR NEW.'.$this->wrap($column).($db->getDriverName() === 'pgsql' ? ' IS NOT DISTINCT FROM ' : ' <=> ').'OLD.'.$this->wrap($column).')')
            ->implode(' AND ');

        if ($db->getDriverName() === 'pgsql') {
            $fail = "RAISE EXCEPTION '".self::MESSAGE."'";
            $mark = implode(' - ', array_map(fn ($c) => "'{$c}'", [...self::TAX_LINE_FILL_ONCE, 'updated_at']));
            $name = $this->wrap($table.'_guard');
            $db->unprepared("CREATE OR REPLACE FUNCTION {$name}() RETURNS trigger LANGUAGE plpgsql AS \$guard\$ BEGIN
                IF TG_OP = 'DELETE' AND {$headerIsPosted('OLD')} THEN {$fail}; END IF;
                IF TG_OP = 'INSERT' AND {$headerIsPosted('NEW')} THEN {$fail}; END IF;
                IF TG_OP = 'UPDATE' AND ({$headerIsPosted('OLD')} OR {$headerIsPosted('NEW')})
                    AND NOT ((to_jsonb(NEW) - {$mark}) = (to_jsonb(OLD) - {$mark}) AND {$filledOnce}) THEN {$fail}; END IF;
                IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
                RETURN NEW;
            END \$guard\$");
            $db->unprepared("DROP TRIGGER IF EXISTS {$name} ON {$this->wrap($table)}");
            $db->unprepared("CREATE TRIGGER {$name} BEFORE INSERT OR UPDATE OR DELETE ON {$this->wrap($table)} FOR EACH ROW EXECUTE FUNCTION {$name}()");

            return;
        }

        $fail = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::MESSAGE."'";
        $unchanged = collect(Schema::connection($this->connections->resolveTransactionDataConnection())->getColumnListing($this->tables->table('journal_tax_lines')))
            ->reject(fn (string $column) => in_array($column, [...self::TAX_LINE_FILL_ONCE, 'updated_at'], true))
            ->map(fn (string $column) => 'NEW.'.$this->wrap($column).' <=> OLD.'.$this->wrap($column))
            ->implode(' AND ');
        $triggers = [
            $table.'_guard_bi' => "BEFORE INSERT ON {$this->wrap($table)} FOR EACH ROW BEGIN IF {$headerIsPosted('NEW')} THEN {$fail}; END IF; END",
            $table.'_guard_bu' => "BEFORE UPDATE ON {$this->wrap($table)} FOR EACH ROW BEGIN IF ({$headerIsPosted('OLD')} OR {$headerIsPosted('NEW')}) AND NOT ({$unchanged} AND {$filledOnce}) THEN {$fail}; END IF; END",
            $table.'_guard_bd' => "BEFORE DELETE ON {$this->wrap($table)} FOR EACH ROW BEGIN IF {$headerIsPosted('OLD')} THEN {$fail}; END IF; END",
        ];
        foreach ($triggers as $trigger => $body) {
            $db->unprepared('DROP TRIGGER IF EXISTS '.$this->wrap($trigger));
            $db->unprepared('CREATE TRIGGER '.$this->wrap($trigger).' '.$body);
        }
    }

    protected function hasTaxLines(): bool
    {
        return Schema::connection($this->connections->resolveTransactionDataConnection())->hasTable($this->tables->table('journal_tax_lines'));
    }

    /** acc_audit_logs is append-only: refuse UPDATE/DELETE on every connection that has the table. */
    protected function installAuditLogGuards(): void
    {
        foreach ($this->auditLogConnections() as $name) {
            $db = DB::connection($name);
            if (! in_array($db->getDriverName(), ['mysql', 'mariadb', 'pgsql'], true) || ! Schema::connection($name)->hasTable($this->tables->table('audit_logs'))) {
                continue;
            }

            $table = $this->tables->rawTable('audit_logs', $name);
            $wrap = fn (string $identifier) => $db->getQueryGrammar()->wrap($identifier);
            $message = 'ACCOUNTING_AUDIT_LOG_APPEND_ONLY: audit logs cannot be changed or deleted';

            if ($db->getDriverName() === 'pgsql') {
                $function = $wrap($table.'_guard');
                $db->unprepared("CREATE OR REPLACE FUNCTION {$function}() RETURNS trigger LANGUAGE plpgsql AS \$guard\$ BEGIN RAISE EXCEPTION '{$message}'; END \$guard\$");
                $db->unprepared("DROP TRIGGER IF EXISTS {$function} ON {$wrap($table)}");
                $db->unprepared("CREATE TRIGGER {$function} BEFORE UPDATE OR DELETE ON {$wrap($table)} FOR EACH ROW EXECUTE FUNCTION {$function}()");
            } else {
                foreach (['bu' => 'UPDATE', 'bd' => 'DELETE'] as $suffix => $event) {
                    $trigger = $wrap($table.'_guard_'.$suffix);
                    $db->unprepared("DROP TRIGGER IF EXISTS {$trigger}");
                    $db->unprepared("CREATE TRIGGER {$trigger} BEFORE {$event} ON {$wrap($table)} FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'; END");
                }
            }
        }
    }

    /** Transaction connection, plus the shared master connection when audit logs of master data live there. */
    protected function auditLogConnections(): array
    {
        return array_values(array_unique(array_filter([
            $this->connections->resolveTransactionDataConnection(),
            $this->connections->resolveMasterDataConnection(),
        ])));
    }

    protected function checkConstraintExists(): bool
    {
        $db = $this->connection();

        return $db->getDriverName() === 'pgsql'
            ? (int) $db->scalar('SELECT COUNT(*) FROM pg_constraint WHERE conname = ?', [$this->checkName()]) > 0
            : (int) $db->scalar('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = ?', [$this->checkName(), 'CHECK']) > 0;
    }

    protected function mysqlTriggerNames(string $headers, string $lines): array
    {
        return [$headers.'_guard_bu', $headers.'_guard_bd', $lines.'_guard_bi', $lines.'_guard_bu', $lines.'_guard_bd'];
    }

    protected function checkName(): string
    {
        return $this->raw('journal_entry_details').'_amounts_check';
    }

    protected function ledgerList(): string
    {
        return implode(', ', array_map(fn ($s) => "'{$s}'", JournalStatus::ledgerValues()));
    }

    protected function raw(string $table): string
    {
        return $this->tables->rawTable($table, $this->connections->resolveTransactionDataConnection());
    }

    protected function wrap(string $identifier): string
    {
        // Already prefixed: wrap without adding the connection prefix again.
        return $this->connection()->getQueryGrammar()->wrap($identifier);
    }

    protected function connection(): Connection
    {
        /** @var Connection */
        return DB::connection($this->connections->resolveTransactionDataConnection());
    }
}
