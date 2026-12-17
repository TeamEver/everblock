<?php

use PHPUnit\Framework\TestCase;

final class SchemaTest extends TestCase
{
    protected function setUp(): void
    {
        everblock_test_reset();
    }

    public function testRevisionTableExistsWithUtf8mb4(): void
    {
        $row = everblock_test_connection()->fetchAssociative('SHOW CREATE TABLE `ps_everblock_revision`');
        $ddl = (string) end($row);

        $this->assertStringContainsString('utf8mb4', $ddl);
        foreach (['entity_type', 'entity_id', 'id_shop', 'status', 'source', 'id_employee', 'employee_name', 'summary', 'data', 'data_version', 'date_add'] as $column) {
            $this->assertStringContainsString('`' . $column . '`', $ddl, $column);
        }
        $this->assertStringContainsString('(`entity_type`,`entity_id`,`id_shop`,`date_add`)', $ddl);
        $this->assertStringContainsString('(`status`)', $ddl);
    }

    public function testUpgradeCreatesTableAndKeepsExistingSettings(): void
    {
        $connection = everblock_test_connection();
        $connection->executeStatement('DROP TABLE `ps_everblock_revision`');
        Configuration::updateValue('EVERBLOCK_REVISION_LIMIT', 7);
        Configuration::deleteByName('EVERBLOCK_REVISION_DELETED_DAYS');

        require_once dirname(__DIR__, 2) . '/upgrade/upgrade-9.1.0.php';
        $this->assertTrue(upgrade_module_9_1_0(null));
        // Rejouable sans erreur.
        $this->assertTrue(upgrade_module_9_1_0(null));

        $this->assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = \'ps_everblock_revision\''));
        $this->assertSame('7', (string) Configuration::get('EVERBLOCK_REVISION_LIMIT'));
        $this->assertSame('30', (string) Configuration::get('EVERBLOCK_REVISION_DELETED_DAYS'));
    }
}
