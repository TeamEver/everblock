<?php

use Everblock\Tools\Entity\Block;
use Everblock\Tools\Repository\BlockRepository;
use Everblock\Tools\Repository\RepositoryProvider;
use Everblock\Tools\Revision\BlockSnapshot;
use Everblock\Tools\Revision\RevisionContext;
use Everblock\Tools\Revision\RevisionRecorder;
use Everblock\Tools\Revision\RevisionRepository;
use Everblock\Tools\Service\EverblockTools;
use PHPUnit\Framework\TestCase;

if (!defined('_PS_ROOT_DIR_')) {
    define('_PS_ROOT_DIR_', sys_get_temp_dir() . '/everblock_test_root');
}
if (!defined('_PS_MODULE_DIR_')) {
    define('_PS_MODULE_DIR_', _PS_ROOT_DIR_ . '/modules/');
}

final class ModuleBackupRevisionTest extends TestCase
{
    private const LANGUAGES = [['id_lang' => 1]];

    private RevisionRepository $revisions;
    private BlockRepository $blocks;

    protected function setUp(): void
    {
        everblock_test_reset();
        RevisionContext::reset();
        RevisionRecorder::$enabled = true;
        $this->revisions = new RevisionRepository(everblock_test_connection(), 'ps_');
        $this->blocks = new BlockRepository(
            everblock_test_connection(),
            'ps_',
            new RevisionRecorder($this->revisions, static fn (string $key): string => '')
        );
        RepositoryProvider::override('everblock.repository.block', $this->blocks);
        @unlink(EverblockTools::getBackupFilePath());
    }

    protected function tearDown(): void
    {
        @unlink(EverblockTools::getBackupFilePath());
        RepositoryProvider::reset();
        RevisionContext::reset();
    }

    private function saveBlock(string $content): int
    {
        $block = new Block();
        $block->name = 'Block';
        $block->id_hook = 3;
        $block->id_shop = 1;
        $block->active = true;
        $block->content = [1 => $content];
        $block->custom_code = [1 => ''];

        return $this->blocks->save($block, self::LANGUAGES);
    }

    private function edit(int $id, string $content): void
    {
        $block = $this->blocks->find($id, 1);
        $block->content[1] = $content;
        $this->blocks->save($block, self::LANGUAGES);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function published(int $id): array
    {
        return everblock_test_connection()->fetchAllAssociative(
            'SELECT * FROM ps_everblock_revision WHERE entity_id = ? AND id_shop = 1 AND status = \'published\' ORDER BY id_everblock_revision ASC',
            [$id]
        );
    }

    public function testBackupLeavesRevisionTableOut(): void
    {
        $this->saveBlock('<p>v1</p>');

        $this->assertTrue(EverblockTools::exportModuleTablesSQL());

        $dump = (string) file_get_contents(EverblockTools::getBackupFilePath());
        $this->assertStringContainsString('`ps_everblock`', $dump);
        $this->assertStringNotContainsString('ps_everblock_revision', $dump);
    }

    public function testRestoreKeepsHistoryAndRecordsRestoredStateAsRestoreRevision(): void
    {
        $id = $this->saveBlock('<p>v1</p>');
        $this->assertTrue(EverblockTools::exportModuleTablesSQL());
        $this->edit($id, '<p>v2</p>');

        $this->assertTrue(EverblockTools::restoreModuleTablesFromBackup());

        $this->assertSame('<p>v1</p>', $this->blocks->find($id, 1)->content[1]);
        $rows = $this->published($id);
        $this->assertCount(3, $rows);
        $this->assertSame('restore', $rows[2]['source']);
        $this->assertSame('<p>v1</p>', BlockSnapshot::decode($rows[2]['data'], (int) $rows[2]['data_version'])['content']['1']);
    }

    public function testRestoreIgnoresRevisionStatementsOfOlderBackups(): void
    {
        $id = $this->saveBlock('<p>v1</p>');
        $this->assertTrue(EverblockTools::exportModuleTablesSQL());
        // Sauvegarde ecrite par 9.1.0 avant le correctif : elle contenait la table d'historique.
        file_put_contents(
            EverblockTools::getBackupFilePath(),
            "DROP TABLE IF EXISTS `ps_everblock_revision`;\n" . file_get_contents(EverblockTools::getBackupFilePath())
        );
        $this->edit($id, '<p>v2</p>');

        $this->assertTrue(EverblockTools::restoreModuleTablesFromBackup());

        $this->assertCount(3, $this->published($id));
    }

    public function testEnsureRevisionStorageCreatesTableAndDefaults(): void
    {
        $connection = everblock_test_connection();
        $connection->executeStatement('DROP TABLE ps_everblock_revision');
        Configuration::updateValue('EVERBLOCK_REVISION_LIMIT', 12);

        $this->assertTrue(EverblockTools::ensureRevisionStorage());
        $this->assertTrue(EverblockTools::ensureRevisionStorage());

        $this->assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = \'ps_everblock_revision\''));
        $this->assertSame('12', (string) Configuration::get('EVERBLOCK_REVISION_LIMIT'));
        $this->assertSame('30', (string) Configuration::get('EVERBLOCK_REVISION_DELETED_DAYS'));
    }
}
