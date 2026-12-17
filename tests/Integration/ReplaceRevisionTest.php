<?php

use Everblock\Tools\Entity\Block;
use Everblock\Tools\Mcp\EverblockContentMcpTools;
use Everblock\Tools\Repository\BlockRepository;
use Everblock\Tools\Repository\RepositoryProvider;
use Everblock\Tools\Revision\BlockSnapshot;
use Everblock\Tools\Revision\RevisionContext;
use Everblock\Tools\Revision\RevisionRecorder;
use Everblock\Tools\Revision\RevisionRepository;
use Everblock\Tools\Service\EverblockTools;
use PHPUnit\Framework\TestCase;

final class ReplaceRevisionTest extends TestCase
{
    private const LANGUAGES = [['id_lang' => 1]];

    private RevisionRepository $revisions;
    private BlockRepository $blocks;

    protected function setUp(): void
    {
        everblock_test_reset();
        RevisionContext::reset();
        RevisionRecorder::$enabled = true;
        \Configuration::updateValue('PS_SHOP_DEFAULT', '1');
        $this->revisions = new RevisionRepository(everblock_test_connection(), 'ps_');
        $this->blocks = new BlockRepository(
            everblock_test_connection(),
            'ps_',
            new RevisionRecorder($this->revisions, static fn (string $key): string => '')
        );
        RepositoryProvider::override('everblock.repository.block', $this->blocks);
    }

    protected function tearDown(): void
    {
        RepositoryProvider::reset();
        RevisionContext::reset();
    }

    private function saveBlock(string $content, string $customCode = ''): int
    {
        $block = new Block();
        $block->name = 'Block';
        $block->id_hook = 3;
        $block->id_shop = 1;
        $block->active = true;
        $block->content = [1 => $content];
        $block->custom_code = [1 => $customCode];

        return $this->blocks->save($block, self::LANGUAGES);
    }

    /**
     * @return array<int, array<string, mixed>> versions publiees, de la plus ancienne a la plus recente
     */
    private function published(int $id): array
    {
        return everblock_test_connection()->fetchAllAssociative(
            'SELECT * FROM ps_everblock_revision WHERE entity_type = \'block\' AND entity_id = ? AND id_shop = 1 AND status = \'published\' ORDER BY id_everblock_revision ASC',
            [$id]
        );
    }

    private function contentOf(array $revision): string
    {
        return BlockSnapshot::decode((string) $revision['data'], (int) $revision['data_version'])['content']['1'];
    }

    public function testMigrateUrlsRecordsBeforeAndAfterRevisions(): void
    {
        $id = $this->saveBlock('<a href="http://old/x">x</a>');
        $other = $this->saveBlock('<p>untouched</p>');
        // Etat "avant" different de la derniere version : une modification hors historique.
        everblock_test_connection()->update('ps_everblock_lang', ['content' => '<a href="http://old/y">y</a>'], ['id_everblock' => $id]);

        $result = EverblockTools::migrateUrls('http://old', 'https://new', 1);

        $this->assertSame([], $result['postErrors']);
        $versions = $this->published($id);
        $this->assertCount(3, $versions); // creation, avant, apres
        $this->assertSame('replace', $versions[1]['source']);
        $this->assertSame('replace', $versions[2]['source']);
        $this->assertStringContainsString('http://old/y', $this->contentOf($versions[1]));
        $this->assertStringContainsString('https://new/y', $this->contentOf($versions[2]));
        $this->assertCount(1, $this->published($other));
    }

    public function testMigrateUrlsAddsSingleVersionWhenStateWasAlreadyRecorded(): void
    {
        $id = $this->saveBlock('<a href="http://old/x">x</a>');

        EverblockTools::migrateUrls('http://old', 'https://new', 1);

        $versions = $this->published($id);
        $this->assertCount(2, $versions);
        $this->assertSame('replace', $versions[1]['source']);
        $this->assertStringContainsString('https://new/x', $this->contentOf($versions[1]));
    }

    public function testMigrateUrlsNeverRewritesRevisionHistory(): void
    {
        $id = $this->saveBlock('<a href="http://old/x">x</a>');

        EverblockTools::migrateUrls('http://old', 'https://new', 1);

        $this->assertStringContainsString('http://old/x', $this->contentOf($this->published($id)[0]));
    }

    public function testRecordBlocksMatchingEscapesLikeWildcards(): void
    {
        $percent = $this->saveBlock('<p>100% sure</p>');
        $this->saveBlock('<p>100 sure</p>');
        $underscore = $this->saveBlock('', 'a_b');
        $this->saveBlock('', 'axb');
        $recorder = $this->blocks->revisionRecorder();
        everblock_test_connection()->executeStatement('UPDATE ps_everblock_lang SET content = CONCAT(content, " ")');

        $this->assertSame([$percent], $recorder->recordBlocksMatching('100%', 1, 'replace'));
        $this->assertSame([$underscore], $recorder->recordBlocksMatching('a_b', 1, 'replace'));
        $this->assertSame([], $recorder->recordBlocksMatching('', 1, 'replace'));
    }

    public function testRecordBlocksMatchingRejectsUnknownSource(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->blocks->revisionRecorder()->recordBlocksMatching('x', 1, 'nope');
    }

    public function testContentReplaceRecordsRevisionsUnlessDryRun(): void
    {
        $id = $this->saveBlock('<p>old text</p>');
        $tools = new EverblockContentMcpTools();

        $dry = $tools->contentReplace('old text', 'new text', ['blocks'], true, true);
        $this->assertTrue($dry['dryRun']);
        $this->assertCount(1, $this->published($id));
        $this->assertStringContainsString('old text', $this->contentOf($this->published($id)[0]));

        $result = $tools->contentReplace('old text', 'new text', ['blocks'], true, false);

        $this->assertFalse($result['dryRun']);
        $versions = $this->published($id);
        $this->assertCount(2, $versions);
        $this->assertSame('replace', $versions[1]['source']);
        $this->assertStringContainsString('new text', $this->contentOf($versions[1]));
    }

    public function testContentReplaceRecordsBeforeStateWhenItDiffersFromHistory(): void
    {
        $id = $this->saveBlock('<p>old text</p>');
        everblock_test_connection()->update('ps_everblock_lang', ['content' => '<p>old text again</p>'], ['id_everblock' => $id]);

        (new EverblockContentMcpTools())->contentReplace('old text', 'new text', ['blocks'], true, false);

        $this->assertCount(3, $this->published($id));
    }

    public function testMigrateUrlsRecordsBlockMatchedOnlyThroughSettingColumn(): void
    {
        $id = $this->saveBlock('<p>nothing</p>');
        everblock_test_connection()->update('ps_everblock', ['background' => 'url(http://old/bg.png)'], ['id_everblock' => $id]);

        EverblockTools::migrateUrls('http://old', 'https://new', 1);

        $versions = $this->published($id);
        $this->assertCount(3, $versions);
        $this->assertSame('replace', $versions[2]['source']);
        $this->assertStringContainsString('https://new/bg.png', BlockSnapshot::decode((string) $versions[2]['data'], (int) $versions[2]['data_version'])['background']);
    }

    public function testMigrateUrlsRecordsBlockExistingOnlyInAnotherShop(): void
    {
        $id = $this->saveBlock('<a href="http://old/x">x</a>');
        everblock_test_connection()->executeStatement('UPDATE ps_everblock SET id_shop = 2 WHERE id_everblock = ' . $id);

        EverblockTools::migrateUrls('http://old', 'https://new', 1);

        $rows = everblock_test_connection()->fetchAllAssociative('SELECT * FROM ps_everblock_revision WHERE entity_id = ? AND id_shop = 2 AND status = \'published\' ORDER BY id_everblock_revision', [$id]);
        $this->assertNotEmpty($rows);
        $this->assertSame('replace', end($rows)['source']);
        $this->assertStringContainsString('https://new/x', BlockSnapshot::decode((string) end($rows)['data'], (int) end($rows)['data_version'])['content']['1']);
    }
}
