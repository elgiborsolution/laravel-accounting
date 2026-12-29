<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Support\LedgerDatabaseGuards;
use ESolution\LaravelAccounting\Tests\TestCase;

/** Guard install is idempotent and reversible. No RefreshDatabase: DDL commits implicitly on MySQL. */
class LedgerGuardsInstallTest extends TestCase
{
    public function test_install_is_idempotent_and_uninstall_removes_the_guards(): void
    {
        if (self::databaseDriver() === 'sqlite') {
            $this->markTestSkipped('Database guards exist on MySQL/PostgreSQL only.');
        }

        $this->migrateAccounting();
        $guards = app(LedgerDatabaseGuards::class);
        $this->assertTrue($guards->installed());

        $guards->install();
        $this->assertTrue($guards->installed());

        $guards->uninstall();
        $this->assertFalse($guards->installed());

        $guards->install();
        $this->assertTrue($guards->installed());
    }
}
