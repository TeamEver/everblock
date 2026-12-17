<?php

use PHPUnit\Framework\TestCase;

final class FormSchemaTest extends TestCase
{
    private const SETTINGS = [
        'EVERBLOCK_FORM_STORE' => '0',
        'EVERBLOCK_FORM_RETENTION_DAYS' => '90',
        'EVERBLOCK_FORM_HONEYPOT' => '1',
        'EVERBLOCK_FORM_MIN_DELAY' => '0',
        'EVERBLOCK_FORM_MIN_DELAY_SECONDS' => '3',
        'EVERBLOCK_FORM_RATE_LIMIT' => '0',
        'EVERBLOCK_FORM_RATE_LIMIT_MAX' => '5',
        'EVERBLOCK_FORM_RATE_LIMIT_WINDOW' => '600',
    ];

    protected function setUp(): void
    {
        everblock_test_reset();
    }

    public function testSubmissionAndThrottleTablesExistInUtf8mb4(): void
    {
        $connection = everblock_test_connection();

        $row = $connection->fetchAssociative('SHOW CREATE TABLE `ps_everblock_form_submission`');
        $ddl = (string) end($row);
        $this->assertStringContainsString('utf8mb4', $ddl);
        foreach (['id_everblock_form_submission', 'form_name', 'id_shop', 'id_lang', 'page_url', 'data', 'consent', 'mail_sent', 'date_add'] as $column) {
            $this->assertStringContainsString('`' . $column . '`', $ddl, $column);
        }
        $this->assertStringContainsString('(`id_shop`,`form_name`,`date_add`)', $ddl);
        $this->assertMatchesRegularExpression('/KEY `[a-z_]+` \(`date_add`\)/', $ddl);

        $row = $connection->fetchAssociative('SHOW CREATE TABLE `ps_everblock_form_throttle`');
        $ddl = (string) end($row);
        $this->assertStringContainsString('utf8mb4', $ddl);
        foreach (['ip_hash', 'hits', 'window_start'] as $column) {
            $this->assertStringContainsString('`' . $column . '`', $ddl, $column);
        }
        $this->assertStringContainsString('PRIMARY KEY (`ip_hash`)', $ddl);
        $this->assertStringContainsString('char(64)', $ddl);
    }

    public function testUpgradeCreatesTablesAndKeepsExistingSettings(): void
    {
        $connection = everblock_test_connection();
        $connection->executeStatement('DROP TABLE `ps_everblock_form_submission`');
        $connection->executeStatement('DROP TABLE `ps_everblock_form_throttle`');
        Configuration::updateValue('EVERBLOCK_FORM_RETENTION_DAYS', 30);

        $module = new class () {
            public array $calls = [];

            public function installFormsTab(): bool
            {
                $this->calls[] = 'tab';

                return true;
            }

            public function registerHook($hook): bool
            {
                $this->calls[] = 'hook:' . $hook;

                return true;
            }
        };

        require_once dirname(__DIR__, 2) . '/upgrade/upgrade-9.2.0.php';
        $this->assertTrue(upgrade_module_9_2_0($module));
        // Rejouable sans erreur.
        $this->assertTrue(upgrade_module_9_2_0($module));

        foreach (['ps_everblock_form_submission', 'ps_everblock_form_throttle'] as $table) {
            $this->assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$table]), $table);
        }
        foreach (self::SETTINGS as $key => $expected) {
            $this->assertSame($key === 'EVERBLOCK_FORM_RETENTION_DAYS' ? '30' : $expected, (string) Configuration::get($key), $key);
        }
        $this->assertSame(
            ['tab', 'hook:registerGDPRConsent', 'hook:actionDeleteGDPRCustomer', 'hook:actionExportGDPRData'],
            array_slice($module->calls, 0, 4)
        );
    }
}
