<?php

use Everblock\Tools\Service\EverblockTools;
use PHPUnit\Framework\TestCase;

final class FormStorageMaintenanceTest extends TestCase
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

    private function tableExists(string $table): bool
    {
        return 1 === (int) everblock_test_connection()->fetchOne(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            [$table]
        );
    }

    public function testEnsureFormStorageCreatesTablesAndMissingDefaultsOnly(): void
    {
        $connection = everblock_test_connection();
        $connection->executeStatement('DROP TABLE ps_everblock_form_submission');
        $connection->executeStatement('DROP TABLE ps_everblock_form_throttle');
        foreach (array_keys(self::SETTINGS) as $key) {
            Configuration::deleteByName($key);
        }
        Configuration::updateValue('EVERBLOCK_FORM_RETENTION_DAYS', 15);

        $this->assertTrue(EverblockTools::ensureFormStorage());
        $this->assertTrue(EverblockTools::ensureFormStorage());

        $this->assertTrue($this->tableExists('ps_everblock_form_submission'));
        $this->assertTrue($this->tableExists('ps_everblock_form_throttle'));
        foreach (self::SETTINGS as $key => $default) {
            $expected = $key === 'EVERBLOCK_FORM_RETENTION_DAYS' ? '15' : $default;
            $this->assertSame($expected, (string) Configuration::get($key), $key);
        }
    }

    public function testPurgeFormSubmissionsHonoursRetentionAndCleansThrottle(): void
    {
        $connection = everblock_test_connection();
        $now = time();
        $insert = static function (string $date) use ($connection): void {
            $connection->insert('ps_everblock_form_submission', [
                'id_shop' => 1, 'id_lang' => 1, 'form_name' => 'contact', 'page_url' => '',
                'data' => '[]', 'consent' => null, 'mail_sent' => 1, 'date_add' => $date,
            ]);
        };
        $insert(date('Y-m-d H:i:s', $now - 100 * 86400));
        $insert(date('Y-m-d H:i:s', $now - 10 * 86400));
        $connection->insert('ps_everblock_form_throttle', ['ip_hash' => str_repeat('a', 64), 'hits' => 1, 'window_start' => $now - 86400]);
        Configuration::updateValue('EVERBLOCK_FORM_RETENTION_DAYS', 90);
        Configuration::updateValue('EVERBLOCK_FORM_RATE_LIMIT_WINDOW', 600);

        $this->assertSame(['submissions' => 1, 'throttle' => 1], EverblockTools::purgeFormSubmissions(everblock_test_connection(), 'ps_'));
        $this->assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM ps_everblock_form_submission'));

        // 0 = keep forever: nothing removed.
        $insert(date('Y-m-d H:i:s', $now - 500 * 86400));
        Configuration::updateValue('EVERBLOCK_FORM_RETENTION_DAYS', 0);
        $this->assertSame(['submissions' => 0, 'throttle' => 0], EverblockTools::purgeFormSubmissions(everblock_test_connection(), 'ps_'));
        $this->assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM ps_everblock_form_submission'));
    }

    public function testPurgeBeforeUpgradeCreatesTablesInsteadOfThrowing(): void
    {
        $connection = everblock_test_connection();
        $connection->executeStatement('DROP TABLE ps_everblock_form_submission');
        $connection->executeStatement('DROP TABLE ps_everblock_form_throttle');
        Configuration::deleteByName('EVERBLOCK_FORM_RETENTION_DAYS');

        $this->assertSame(['submissions' => 0, 'throttle' => 0], EverblockTools::purgeFormSubmissions(everblock_test_connection(), 'ps_'));
        $this->assertTrue($this->tableExists('ps_everblock_form_submission'));
    }

    public function testMissingOrEmptyRetentionFallsBackToDefault(): void
    {
        $connection = everblock_test_connection();
        $connection->insert('ps_everblock_form_submission', [
            'id_shop' => 1, 'id_lang' => 1, 'form_name' => 'contact', 'page_url' => '',
            'data' => '[]', 'consent' => null, 'mail_sent' => 1, 'date_add' => date('Y-m-d H:i:s', time() - 100 * 86400),
        ]);
        Configuration::updateValue('EVERBLOCK_FORM_RETENTION_DAYS', '');

        $this->assertSame(1, EverblockTools::purgeFormSubmissions(everblock_test_connection(), 'ps_')['submissions']);
    }

    public function testPurgeActionIsExposedToCronAndConsole(): void
    {
        // The Everblock module class cannot be loaded without PrestaShop: check the declarations in source.
        $module = (string) file_get_contents(dirname(__DIR__, 2) . '/everblock.php');
        $this->assertMatchesRegularExpression('/\$allowedActions\s*=\s*\[[^\]]*\'purgeFormSubmissions\'/s', $module);
        $command = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Command/ExecuteAction.php');
        $this->assertStringContainsString("'purgeFormSubmissions' => [", $command);
        $this->assertStringContainsString("\$action === 'purgeFormSubmissions'", $command);
    }
}
