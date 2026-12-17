<?php

use Everblock\Tools\Entity\Block;
use Everblock\Tools\Repository\BlockRepository;
use Everblock\Tools\Revision\BlockSnapshot;
use Everblock\Tools\Revision\RevisionContext;
use Everblock\Tools\Revision\RevisionRecorder;
use Everblock\Tools\Revision\RevisionRepository;
use Everblock\Tools\Revision\RevisionRestorer;
use PHPUnit\Framework\TestCase;

final class BlockRevisionRecordingTest extends TestCase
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
        $this->blocks = $this->repositoryWithSettings(static fn (string $key): string => '');
    }

    protected function tearDown(): void
    {
        RevisionContext::reset();
        RevisionRecorder::$enabled = true;
    }

    private function repositoryWithSettings(callable $settings): BlockRepository
    {
        return new BlockRepository(
            everblock_test_connection(),
            'ps_',
            new RevisionRecorder($this->revisions, $settings)
        );
    }

    private function newBlock(string $content = '<p>hello</p>', int $shop = 1): Block
    {
        $block = new Block();
        $block->name = 'Block A';
        $block->id_hook = 3;
        $block->id_shop = $shop;
        $block->active = true;
        $block->content = [1 => $content];
        $block->custom_code = [1 => ''];

        return $block;
    }

    private function saveNew(string $content = '<p>hello</p>'): int
    {
        return $this->blocks->save($this->newBlock($content), self::LANGUAGES);
    }

    private function revisionCount(int $blockId, string $status, int $shop = 1): int
    {
        return (int) everblock_test_connection()->fetchOne(
            'SELECT COUNT(*) FROM ps_everblock_revision WHERE entity_type = \'block\' AND entity_id = ? AND id_shop = ? AND status = ?',
            [$blockId, $shop, $status]
        );
    }

    public function testSaveCreatesPublishedRevisionWithContextSourceAndEmployee(): void
    {
        $id = RevisionContext::run('mcp', fn (): int => $this->saveNew(), 7);

        $row = $this->revisions->latest('block', $id, 1, 'published');
        $this->assertNotNull($row);
        $this->assertSame('mcp', $row['source']);
        $this->assertSame(7, (int) $row['id_employee']);
        $this->assertSame('created', $row['summary']);
        $data = BlockSnapshot::decode($row['data'], (int) $row['data_version']);
        $this->assertSame('Block A', $data['name']);
        $this->assertSame('<p>hello</p>', $data['content']['1']);
        $this->assertSame('bo', RevisionContext::source());
    }

    public function testDefaultSourceIsBackOfficeAndEmployeeComesFromPrestaShopContext(): void
    {
        $context = \Context::getContext();
        $context->employee = (object) ['id' => 4, 'firstname' => 'Jane', 'lastname' => 'Doe'];
        try {
            $id = $this->saveNew();
        } finally {
            $context->employee = null;
        }

        $row = $this->revisions->latest('block', $id, 1, 'published');
        $this->assertSame('bo', $row['source']);
        $this->assertSame(4, (int) $row['id_employee']);
        $this->assertSame('Jane Doe', $row['employee_name']);
    }

    public function testRunRestoresPreviousContextEvenOnException(): void
    {
        RevisionContext::set('cli', 2);
        try {
            RevisionContext::run('import', static function (): void {
                throw new \RuntimeException('boom');
            }, 9);
            $this->fail('exception expected');
        } catch (\RuntimeException $exception) {
            $this->assertSame('boom', $exception->getMessage());
        }

        $this->assertSame('cli', RevisionContext::source());
        $this->assertSame(2, RevisionContext::employeeId());
    }

    public function testUnchangedSaveCreatesNoRevision(): void
    {
        $id = $this->saveNew();
        $block = $this->blocks->find($id, 1);

        $this->blocks->save($block, self::LANGUAGES);

        $this->assertSame(1, $this->revisionCount($id, 'published'));
    }

    public function testChangedSaveCreatesRevisionWithSummary(): void
    {
        $id = $this->saveNew();
        $block = $this->blocks->find($id, 1);
        $block->content[1] = '<p>changed</p>';

        $this->blocks->save($block, self::LANGUAGES);

        $this->assertSame(2, $this->revisionCount($id, 'published'));
        $this->assertSame('content (1) changed', $this->revisions->latest('block', $id, 1, 'published')['summary']);
    }

    public function testSetActiveCreatesRevision(): void
    {
        $id = $this->saveNew();

        $this->assertTrue($this->blocks->setActive($id, 1, false));

        $latest = $this->revisions->latest('block', $id, 1, 'published');
        $this->assertSame(2, $this->revisionCount($id, 'published'));
        $this->assertSame('active changed', $latest['summary']);
        $this->assertFalse(BlockSnapshot::decode($latest['data'], 1)['active']);
    }

    public function testDuplicateCreatesFirstRevisionOfNewBlock(): void
    {
        $id = $this->saveNew();

        $copyId = $this->blocks->duplicate($id, 1, self::LANGUAGES);

        $this->assertGreaterThan($id, $copyId);
        $this->assertSame(1, $this->revisionCount($copyId, 'published'));
        $this->assertSame('created', $this->revisions->latest('block', $copyId, 1, 'published')['summary']);
        $this->assertSame(1, $this->revisionCount($id, 'published'));
    }

    public function testDeleteRecordsDeletedRevisionWithPreviousState(): void
    {
        $id = $this->saveNew('<p>last words</p>');

        $this->assertTrue($this->blocks->delete($id, 1));

        $row = $this->revisions->latest('block', $id, 1, 'deleted');
        $this->assertNotNull($row);
        $this->assertSame('<p>last words</p>', BlockSnapshot::decode($row['data'], 1)['content']['1']);
        $this->assertSame('deleted', $row['summary']);
        $this->assertNull($this->blocks->find($id, 1));
    }

    public function testSaveRecordsOneRevisionPerShopRow(): void
    {
        $id = $this->saveNew();
        everblock_test_connection()->executeStatement(
            'INSERT INTO ps_everblock (id_everblock, name, id_hook, id_shop, active) VALUES (?, \'Block A\', 3, 2, 1)',
            [$id]
        );
        $block = $this->blocks->find($id, 1);
        $block->content[1] = '<p>shared lang</p>';

        $this->blocks->save($block, self::LANGUAGES);

        $this->assertSame(2, $this->revisionCount($id, 'published', 1));
        // La ligne boutique 2, inseree sans version, recoit d'abord sa version de reference (upgrade).
        $this->assertSame(2, $this->revisionCount($id, 'published', 2));
        $this->assertSame([1, 2], $this->blocks->shopIdsFor($id));
        $this->assertSame('<p>shared lang</p>', BlockSnapshot::decode($this->revisions->latest('block', $id, 2, 'published')['data'], 1)['content']['1']);
    }

    public function testRecorderFailureRollsBackBlockWrite(): void
    {
        $id = $this->saveNew();
        $failing = $this->repositoryWithSettings(static function (string $key): string {
            throw new \RuntimeException('settings unavailable');
        });
        $block = $failing->find($id, 1);
        $block->name = 'Renamed';
        $block->content[1] = '<p>never stored</p>';

        try {
            $failing->save($block, self::LANGUAGES);
            $this->fail('exception expected');
        } catch (\RuntimeException $exception) {
            $this->assertSame('settings unavailable', $exception->getMessage());
        }

        $stored = $this->blocks->find($id, 1);
        $this->assertSame('Block A', $stored->name);
        $this->assertSame('<p>hello</p>', $stored->content[1]);
        $this->assertSame(1, $this->revisionCount($id, 'published'));
    }

    public function testPurgeAppliesConfiguredLimit(): void
    {
        $repository = $this->repositoryWithSettings(static fn (string $key): string => $key === 'EVERBLOCK_REVISION_LIMIT' ? '3' : '');
        $id = $repository->save($this->newBlock('v0'), self::LANGUAGES);
        for ($i = 1; $i <= 5; ++$i) {
            $block = $repository->find($id, 1);
            $block->content[1] = 'v' . $i;
            $repository->save($block, self::LANGUAGES);
        }

        $this->assertSame(3, $this->revisionCount($id, 'published'));
        $this->assertSame('v5', BlockSnapshot::decode($this->revisions->latest('block', $id, 1, 'published')['data'], 1)['content']['1']);
    }

    public function testEmptySettingMeansFifty(): void
    {
        $id = $this->saveNew('v0');
        for ($i = 1; $i <= 52; ++$i) {
            $block = $this->blocks->find($id, 1);
            $block->content[1] = 'v' . $i;
            $this->blocks->save($block, self::LANGUAGES);
        }

        $this->assertSame(50, $this->revisionCount($id, 'published'));
    }

    public function testZeroLimitMeansUnlimited(): void
    {
        $repository = $this->repositoryWithSettings(static fn (string $key): string => '0');
        $id = $repository->save($this->newBlock('v0'), self::LANGUAGES);
        for ($i = 1; $i <= 3; ++$i) {
            $block = $repository->find($id, 1);
            $block->content[1] = 'v' . $i;
            $repository->save($block, self::LANGUAGES);
        }

        $this->assertSame(4, $this->revisionCount($id, 'published'));
    }

    public function testDisabledRecorderWritesNothing(): void
    {
        RevisionRecorder::$enabled = false;

        $id = $this->saveNew();

        $this->assertSame(0, $this->revisionCount($id, 'published'));
        $this->assertNotNull($this->blocks->find($id, 1));
    }

    public function testLargeEmojiSnapshotRoundTripsThroughDatabase(): void
    {
        // ps_everblock_lang.content est un TEXT (64 Ko) : 1 Mo est refuse par MySQL en mode strict,
        // on garde donc le plus gros contenu qui tient dans la colonne.
        $content = '<p>🌳</p>' . str_repeat('x', 60000);
        $id = $this->saveNew($content);

        $stored = (string) everblock_test_connection()->fetchOne('SELECT content FROM ps_everblock_lang WHERE id_everblock = ? AND id_lang = 1', [$id]);
        $row = $this->revisions->latest('block', $id, 1, 'published');
        $decoded = BlockSnapshot::decode($row['data'], (int) $row['data_version']);

        $this->assertSame($content, $stored);
        $this->assertSame($stored, $decoded['content']['1']);
    }

    /**
     * Bloc ecrit avant 9.1.0 : lignes inserees directement, sans aucune version.
     */
    private function insertLegacyBlock(string $content = '<p>old</p>'): int
    {
        $connection = everblock_test_connection();
        $connection->executeStatement('INSERT INTO ps_everblock (name, id_hook, id_shop, active) VALUES (\'Legacy\', 3, 1, 1)');
        $id = (int) $connection->lastInsertId();
        $connection->executeStatement('INSERT INTO ps_everblock_lang (id_everblock, id_lang, content, custom_code) VALUES (?, 1, ?, \'\')', [$id, $content]);

        return $id;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function publishedOldestFirst(int $id): array
    {
        return everblock_test_connection()->fetchAllAssociative(
            'SELECT * FROM ps_everblock_revision WHERE entity_type = \'block\' AND entity_id = ? AND id_shop = 1 AND status = \'published\' ORDER BY id_everblock_revision ASC',
            [$id]
        );
    }

    public function testFirstSaveOfLegacyBlockRecordsUpgradeBaselineThatCanBeRestored(): void
    {
        $id = $this->insertLegacyBlock('<p>old</p>');
        $block = $this->blocks->find($id, 1);
        $block->content[1] = '<p>new</p>';

        RevisionContext::run('bo', fn () => $this->blocks->save($block, self::LANGUAGES), 7);

        $rows = $this->publishedOldestFirst($id);
        $this->assertNull($rows[0]['id_employee']);
        $this->assertSame(7, (int) $rows[1]['id_employee']);
        $this->assertCount(2, $rows);
        $this->assertSame('upgrade', $rows[0]['source']);
        $this->assertSame('baseline', $rows[0]['summary']);
        $this->assertSame('<p>old</p>', BlockSnapshot::decode($rows[0]['data'], (int) $rows[0]['data_version'])['content']['1']);
        $this->assertSame('bo', $rows[1]['source']);
        $this->assertSame('content (1) changed', $rows[1]['summary']);
        $this->assertSame('<p>new</p>', BlockSnapshot::decode($rows[1]['data'], (int) $rows[1]['data_version'])['content']['1']);

        $restorer = new RevisionRestorer($this->blocks, $this->revisions, static fn (): array => self::LANGUAGES, null, static function (int $hookId): void {
        });
        $restorer->restore((int) $rows[0]['id_everblock_revision'], 1);
        $this->assertSame('<p>old</p>', $this->blocks->find($id, 1)->content[1]);
    }

    public function testBaselineIsRecordedOnlyOnce(): void
    {
        $id = $this->insertLegacyBlock();
        for ($i = 1; $i <= 2; ++$i) {
            $block = $this->blocks->find($id, 1);
            $block->content[1] = 'v' . $i;
            $this->blocks->save($block, self::LANGUAGES);
        }

        $this->assertSame(3, $this->revisionCount($id, 'published'));
        $this->assertSame(1, (int) everblock_test_connection()->fetchOne('SELECT COUNT(*) FROM ps_everblock_revision WHERE entity_id = ? AND source = \'upgrade\'', [$id]));
    }

    public function testBaselineCoversEveryShopRowOfLegacyBlock(): void
    {
        $id = $this->insertLegacyBlock('<p>old</p>');
        everblock_test_connection()->executeStatement(
            'INSERT INTO ps_everblock (id_everblock, name, id_hook, id_shop, active) VALUES (?, \'Legacy\', 3, 2, 1)',
            [$id]
        );
        $block = $this->blocks->find($id, 1);
        $block->content[1] = '<p>new</p>';

        $this->blocks->save($block, self::LANGUAGES);

        $baseline = everblock_test_connection()->fetchAssociative('SELECT * FROM ps_everblock_revision WHERE entity_id = ? AND id_shop = 2 AND source = \'upgrade\'', [$id]);
        $this->assertNotFalse($baseline);
        $this->assertSame('<p>old</p>', BlockSnapshot::decode($baseline['data'], (int) $baseline['data_version'])['content']['1']);
    }

    public function testSetActiveOnLegacyBlockRecordsUpgradeBaselineFirst(): void
    {
        $id = $this->insertLegacyBlock();

        $this->assertTrue($this->blocks->setActive($id, 1, false));

        $rows = $this->publishedOldestFirst($id);
        $this->assertCount(2, $rows);
        $this->assertSame('upgrade', $rows[0]['source']);
        $this->assertTrue(BlockSnapshot::decode($rows[0]['data'], (int) $rows[0]['data_version'])['active']);
        $this->assertSame('active changed', $rows[1]['summary']);
        $this->assertFalse(BlockSnapshot::decode($rows[1]['data'], (int) $rows[1]['data_version'])['active']);

        $restorer = new RevisionRestorer($this->blocks, $this->revisions, static fn (): array => self::LANGUAGES, null, static function (int $hookId): void {
        });
        $restorer->restore((int) $rows[0]['id_everblock_revision'], 1);
        $this->assertTrue((bool) $this->blocks->find($id, 1)->active);
    }

    public function testMissingRevisionTableDoesNotBlockBlockWrites(): void
    {
        $connection = everblock_test_connection();
        $connection->executeStatement('DROP TABLE ps_everblock_revision');
        try {
            $id = $this->saveNew('<p>first</p>');
            $block = $this->blocks->find($id, 1);
            $block->content[1] = '<p>second</p>';
            $this->blocks->save($block, self::LANGUAGES);
            $this->assertTrue($this->blocks->setActive($id, 1, false));
            $this->assertTrue($this->blocks->delete($id, 1));

            $this->assertGreaterThan(0, $id);
            $this->assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM ps_everblock WHERE id_everblock = ?', [$id]));
        } finally {
            $connection->executeStatement(everblock_revision_table_sql());
        }
    }

    public function testMissingRevisionTableKeepsSavedContent(): void
    {
        $connection = everblock_test_connection();
        $connection->executeStatement('DROP TABLE ps_everblock_revision');
        try {
            $id = $this->saveNew('<p>stored anyway</p>');

            $this->assertSame('<p>stored anyway</p>', $this->blocks->find($id, 1)->content[1]);
        } finally {
            $connection->executeStatement(everblock_revision_table_sql());
        }
    }
}
