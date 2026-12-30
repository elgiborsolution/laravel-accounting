<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use ESolution\LaravelAccounting\Enums\AccountType;
use ESolution\LaravelAccounting\Support\Coa\CoaTemplate;
use ESolution\LaravelAccounting\Tests\TestCase;

class CoaTemplateTest extends TestCase
{
    /** Banned in Indonesian user-visible strings (brief decision 3); tax-law words only in lang/id/fiscal.php. */
    private const BANNED = '/Hutang|Kewajiban|Harga Pokok|Laba Ditahan|Aktiva|Dibayar Dimuka/u';

    public static function templates(): array
    {
        $cases = [];
        foreach (CoaTemplate::INDUSTRIES as $industry) {
            foreach (CoaTemplate::ENTITIES as $entity) {
                foreach (CoaTemplate::TIERS as $tier) {
                    $cases["{$industry}.{$entity}.{$tier}"] = [$industry, $entity, $tier];
                }
            }
        }

        return $cases;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('templates')]
    public function test_template_integrity(string $industry, string $entity, string $tier): void
    {
        foreach (['id', 'en'] as $locale) {
            $template = new CoaTemplate($industry, $entity, $tier, $locale);
            $accounts = $template->accounts();

            $names = array_column($accounts, 'name');
            $this->assertSame(count($names), count(array_unique($names)), "duplicate account names in {$template->id()} ({$locale})");
            $this->assertNotEmpty($accounts);

            foreach ($accounts as $code => $account) {
                $this->assertStringNotContainsString('accounting::', $account['name'], "untranslated {$account['key']} ({$locale})");
                $type = AccountType::tryFrom((string) $account['attributes']['account_type']);
                $this->assertNotNull($type, "{$code} has no account_type");
                $this->assertContains($account['attributes']['normal_balance'], ['debit', 'credit'], "{$code} has no normal balance");
                $expected = $type->normalBalance()->value;
                if ($account['attributes']['is_contra']) {
                    $expected = $expected === 'debit' ? 'credit' : 'debit';
                }
                $this->assertSame($expected, $account['attributes']['normal_balance'], "{$code} normal balance vs type");
                $this->assertNotNull($account['attributes']['cash_flow_tag'], "{$code} has no cash_flow_tag");

                if ($account['is_postable'] && in_array($type->element(), ['asset', 'liability'], true)) {
                    $this->assertContains($account['attributes']['current_class'], ['lancar', 'tidak_lancar'], "{$code} has no current class");
                }
                if ($account['parent'] !== null) {
                    $parent = $accounts[$account['parent']];
                    $this->assertFalse($parent['is_postable'], "{$code} parent must be a header");
                    $this->assertSame($type->element(), AccountType::from($parent['attributes']['account_type'])->element());
                }
                if ($type->element() === 'expense') {
                    $this->assertNotNull($account['attributes']['expense_function'], "{$code} has no expense function");
                    $this->assertNotNull($account['attributes']['expense_nature'], "{$code} has no expense nature");
                }
                if ($type->isProfitOrLoss()) {
                    $this->assertNotNull($account['attributes']['fiscal_treatment'], "{$code} has no fiscal treatment");
                    $this->assertNotNull($account['attributes']['psak118_category'], "{$code} has no PSAK 118 category");
                }
            }

            foreach ($template->roles() as $role => $definition) {
                $account = $accounts[$definition['account']] ?? null;
                $this->assertNotNull($account, "role {$role} maps to a missing account in {$template->id()}");
                $this->assertTrue($account['is_postable'], "role {$role} maps to a header in {$template->id()}");
                $this->assertSame($definition['type'], AccountType::from($account['attributes']['account_type'])->element(), "role {$role} type");
                $this->assertStringNotContainsString('accounting::', $template->roleLabel($role));
            }

            foreach (CoaTemplate::data('roles') as $role => $definition) {
                if ($definition['required'] ?? false) {
                    $this->assertArrayHasKey($role, $template->roles(), "required role {$role} missing in {$template->id()}");
                }
            }

            foreach ($template->services() as $code => $service) {
                $this->assertStringNotContainsString('accounting::', $service['name']);
                foreach ($service['lines'] as $line) {
                    $this->assertArrayHasKey($line['role'], $template->roles(), "{$code} line {$line['mapping_key']}");
                }
            }
            $this->assertArrayHasKey('STOCK_TRANSFER', $template->services());
            $this->assertArrayNotHasKey('MONTH_END_CLOSING', $template->services());
            $this->assertArrayHasKey('PURCHASE_CREDIT_VAT', $template->services());

            if ($locale === 'id') {
                foreach ([...$names, ...array_column($template->categories(), 'name'), ...array_column($template->services(), 'name')] as $name) {
                    $this->assertDoesNotMatchRegularExpression(self::BANNED, $name);
                    if ($entity !== 'ud') {
                        $this->assertStringNotContainsString('Modal Pemilik', $name);
                    }
                    $this->assertStringNotContainsString('PPN 11%', $name);
                }
            }
        }
    }

    public function test_tier_and_entity_differences(): void
    {
        $emkm = new CoaTemplate('dagang', 'pt', 'sak_emkm');
        $ep = new CoaTemplate('dagang', 'pt', 'sak_ep');
        $indonesia = new CoaTemplate('dagang', 'pt', 'sak_indonesia');

        $this->assertNull($emkm->account('1209'), 'no deferred tax for SAK EMKM');
        $this->assertNull($emkm->account('3106'), 'no OCI for SAK EMKM');
        $this->assertNotNull($ep->account('1209'));
        $this->assertNull($ep->account('1203'), 'right-of-use assets are SAK Indonesia only');
        $this->assertNotNull($indonesia->account('1203'));
        $this->assertArrayNotHasKey('ASSET_REVALUATION', $emkm->services());

        $this->assertSame('modal_saham', $ep->account('3101')['key']);
        $this->assertSame('modal_pemilik', (new CoaTemplate('dagang', 'ud', 'sak_emkm'))->account('3101')['key']);
        $this->assertSame('simpanan_pokok', (new CoaTemplate('jasa', 'koperasi', 'sak_ep'))->account('3101')['key']);
        $this->assertSame('3104', (new CoaTemplate('jasa', 'koperasi', 'sak_ep'))->roles()['saldo_laba']['account']);

        $this->assertSame('110701', $ep->roles()['ppn_masukan']['account']);
        $this->assertSame('lancar', $ep->account('110701')['attributes']['current_class'], 'PPN Masukan is a current asset');
        $this->assertSame('revenue', $ep->account('4103')['attributes']['account_type'], 'sales returns are contra revenue');
        $this->assertTrue($ep->account('4103')['attributes']['is_contra']);
        $this->assertSame('cash', $ep->account('110101')['attributes']['cash_flow_tag']);
        $this->assertNotSame($ep->roles()['kas']['account'], $ep->roles()['bank']['account'], 'cash and bank are separate accounts');
        $this->assertSame('5102', (new CoaTemplate('jasa', 'pt', 'sak_ep'))->roles()['beban_pokok_penjualan']['account']);
        $this->assertSame('110407', (new CoaTemplate('manufaktur', 'pt', 'sak_ep'))->roles()['persediaan']['account']);
    }

    public function test_indonesian_language_files_avoid_banned_terms(): void
    {
        $files = array_merge(
            glob(__DIR__.'/../../lang/id/*.php'),
            glob(__DIR__.'/../../database/seeders/data/id/*.php'),
        );

        foreach ($files as $file) {
            if (basename($file) === 'fiscal.php') {
                continue; // fiscal-label allow-list (tax-law wording)
            }
            $strings = require $file;
            array_walk_recursive($strings, function ($value) use ($file) {
                if (is_string($value)) {
                    $this->assertDoesNotMatchRegularExpression(self::BANNED, $value, basename(dirname($file)).'/'.basename($file));
                }
            });
        }

        $id = require __DIR__.'/../../lang/id/coa.php';
        $en = require __DIR__.'/../../lang/en/coa.php';
        $this->assertSame(array_keys($id['accounts']), array_keys($en['accounts']));
        $files = array_map(fn ($path) => basename($path, '.php'), glob(__DIR__.'/../../lang/id/*.php'));
        $this->assertSame($files, array_map(fn ($path) => basename($path, '.php'), glob(__DIR__.'/../../lang/en/*.php')));
        foreach (array_diff($files, ['coa']) as $file) {
            $this->assertSame(
                $this->keys(require __DIR__."/../../lang/id/{$file}.php"),
                $this->keys(require __DIR__."/../../lang/en/{$file}.php"),
                "lang/id/{$file}.php and lang/en/{$file}.php keys differ"
            );
        }
    }

    public function test_invalid_template_option_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CoaTemplate('perbankan');
    }

    private function keys(array $data, string $prefix = ''): array
    {
        $keys = [];
        foreach ($data as $key => $value) {
            $keys[] = $prefix.$key;
            if (is_array($value)) {
                $keys = array_merge($keys, $this->keys($value, $prefix.$key.'.'));
            }
        }
        sort($keys);

        return $keys;
    }
}
