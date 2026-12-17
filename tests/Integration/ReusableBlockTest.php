<?php

use Everblock\Tools\Entity\Block;
use Everblock\Tools\Repository\BlockRepository;
use Everblock\Tools\Revision\ReusableBlockAuditor;
use Everblock\Tools\Revision\RevisionContext;
use Everblock\Tools\Revision\RevisionRecorder;
use Everblock\Tools\Revision\RevisionRepository;
use PHPUnit\Framework\TestCase;

final class ReusableBlockTest extends TestCase
{
    private const LANGUAGES = [['id_lang' => 1], ['id_lang' => 2]];

    private RevisionRepository $revisions;
    private BlockRepository $blocks;
    private ReusableBlockAuditor $auditor;

    protected function setUp(): void
    {
        everblock_test_reset();
        RevisionContext::reset();
        RevisionRecorder::$enabled = true;
        $connection = everblock_test_connection();
        foreach (['hook', 'cms_lang', 'product_lang', 'category_lang'] as $table) {
            $connection->executeStatement('TRUNCATE TABLE `ps_' . $table . '`');
        }
        $connection->executeStatement("INSERT INTO ps_hook (id_hook, name, title) VALUES (3, 'displayHome', 'Home')");
        $this->revisions = new RevisionRepository($connection, 'ps_');
        $this->blocks = new BlockRepository(
            $connection,
            'ps_',
            new RevisionRecorder($this->revisions, static fn (string $key): string => '')
        );
        $this->auditor = new ReusableBlockAuditor($connection, 'ps_', $this->blocks);
    }

    protected function tearDown(): void
    {
        RevisionContext::reset();
    }

    private function createBlock(string $name, int $hook, bool $active, string $fr = '<p>x</p>', int $shop = 1): int
    {
        $block = new Block();
        $block->name = $name;
        $block->id_hook = $hook;
        $block->id_shop = $shop;
        $block->active = $active;
        $block->content = [1 => $fr, 2 => 'en'];
        $block->custom_code = [1 => '', 2 => ''];

        return $this->blocks->save($block, self::LANGUAGES);
    }

    public function testListExposesNullHookNameAndReusableFlagForHookZero(): void
    {
        $reusable = $this->createBlock('Reusable', 0, true);
        $hooked = $this->createBlock('Hooked', 3, true);

        $rows = [];
        foreach ($this->blocks->list(1, 1) as $row) {
            $rows[(int) $row['id_everblock']] = $row;
        }

        $this->assertNull($rows[$reusable]['hook_name']);
        $this->assertSame(1, (int) $rows[$reusable]['reusable']);
        $this->assertSame('Home', $rows[$hooked]['hook_name']);
        $this->assertSame(0, (int) $rows[$hooked]['reusable']);
    }

    public function testListReusableFilterKeepsOnlyHookZeroBlocks(): void
    {
        $reusable = $this->createBlock('Reusable', 0, true);
        $this->createBlock('Hooked', 3, true);

        $this->assertSame([$reusable], array_map(
            static fn (array $row): int => (int) $row['id_everblock'],
            $this->blocks->list(1, 1, ['reusable' => true])
        ));
        $this->assertCount(1, $this->blocks->list(1, 1, ['reusable' => false]));
        $this->assertCount(2, $this->blocks->list(1, 1));
    }

    public function testHookQueryFiltersOnIdHook(): void
    {
        $reusable = $this->createBlock('Reusable', 0, true);
        $hooked = $this->createBlock('Hooked', 3, true);

        $query = new ReflectionMethod(Block::class, 'findActiveForHookLegacy');
        $query->setAccessible(true);

        $forHook = array_map(static fn (array $row): int => (int) $row['id_everblock'], $query->invoke(null, 3, 1, 1));
        $this->assertSame([$hooked], $forHook);
        $this->assertNotContains($reusable, $forHook);

        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Entity/Block.php');
        $this->assertMatchesRegularExpression('/WHERE b\.id_hook = \' \. \(int\) \$idHook/', $source);
    }

    public function testAuditorFindsInactiveBlockReferencedInCmsContent(): void
    {
        $inactive = $this->createBlock('Promo banner', 3, false);
        everblock_test_connection()->executeStatement(
            "INSERT INTO ps_cms_lang (id_cms, id_lang, id_shop, content) VALUES (7, 1, 1, ?)",
            ['<p>Intro [everblock ' . $inactive . '] fin</p>']
        );

        $found = $this->auditor->findInactiveReferencedBlocks(1);

        $this->assertCount(1, $found);
        $this->assertSame($inactive, $found[0]['id']);
        $this->assertSame('Promo banner', $found[0]['name']);
        $this->assertSame(['cms_lang'], $found[0]['references']);
    }

    public function testAuditorSearchesEveryContentSource(): void
    {
        $a = $this->createBlock('A', 3, false);
        $b = $this->createBlock('B', 3, false, '<p>nested [everblock 9999]</p>');
        $c = $this->createBlock('C', 3, false);
        $connection = everblock_test_connection();
        $connection->executeStatement("INSERT INTO ps_product_lang (id_product, id_lang, id_shop, description, description_short) VALUES (1, 1, 1, ?, ?)", ['[everblock ' . $a . ']', '']);
        $connection->executeStatement("INSERT INTO ps_category_lang (id_category, id_lang, id_shop, description) VALUES (2, 1, 1, ?)", ['[EVERBLOCK  ' . $b . ']']);
        $connection->executeStatement('INSERT INTO ps_everblock_shortcode (id_everblock_shortcode, id_shop) VALUES (1, 1)');
        $connection->executeStatement('INSERT INTO ps_everblock_page (id_everblock_page, id_shop) VALUES (1, 1)');
        $connection->executeStatement("INSERT INTO ps_everblock_shortcode_lang (id_everblock_shortcode, id_lang, content) VALUES (1, 1, ?)", ['[everblock ' . $c . ']']);
        $connection->executeStatement("INSERT INTO ps_everblock_page_lang (id_everblock_page, id_lang, content) VALUES (1, 1, ?)", ['[everblock ' . $c . ']']);

        $found = [];
        foreach ($this->auditor->findInactiveReferencedBlocks(1) as $row) {
            $found[$row['id']] = $row['references'];
        }

        $this->assertSame(['product_lang'], $found[$a]);
        $this->assertSame(['category_lang'], $found[$b]);
        $this->assertSame(['everblock_shortcode_lang', 'everblock_page_lang'], $found[$c]);
    }

    public function testAuditorIgnoresActiveBlocksAndOtherShops(): void
    {
        $active = $this->createBlock('Active', 3, true);
        $otherShop = $this->createBlock('Other shop', 3, false, '<p>x</p>', 2);
        everblock_test_connection()->executeStatement(
            "INSERT INTO ps_cms_lang (id_cms, id_lang, id_shop, content) VALUES (7, 1, 1, ?)",
            ['[everblock ' . $active . '] [everblock ' . $otherShop . '] [everblock 424242]']
        );

        everblock_test_connection()->executeStatement(
            'INSERT INTO ps_cms_lang (id_cms, id_lang, id_shop, content) VALUES (7, 1, 2, ?)',
            ['[everblock ' . $otherShop . ']']
        );

        $this->assertSame([], $this->auditor->findInactiveReferencedBlocks(1));
        $this->assertSame([$otherShop], array_column($this->auditor->findInactiveReferencedBlocks(2), 'id'));
    }

    public function testAuditorIgnoresReferencesFromOtherShops(): void
    {
        $inactive = $this->createBlock('Promo', 3, false);
        everblock_test_connection()->executeStatement(
            'INSERT INTO ps_cms_lang (id_cms, id_lang, id_shop, content) VALUES (7, 1, 2, ?)',
            ['[everblock ' . $inactive . ']']
        );

        $this->assertSame([], $this->auditor->findInactiveReferencedBlocks(1));
    }

    public function testAuditorNeedleIsNotInterpretedAsPattern(): void
    {
        $inactive = $this->createBlock('A', 3, false);
        everblock_test_connection()->executeStatement(
            "INSERT INTO ps_cms_lang (id_cms, id_lang, id_shop, content) VALUES (7, 1, 1, ?)",
            ['[everblockX' . $inactive . '] [everblock ' . $inactive . ' ]']
        );

        $this->assertSame([], $this->auditor->findInactiveReferencedBlocks(1));
    }

    public function testConvertMakesBlockReusableAndActiveWithRevision(): void
    {
        $id = $this->createBlock('Promo', 3, false);
        $before = count($this->revisions->listFor('block', $id, 1));

        $this->auditor->convert($id, 1);

        $block = $this->blocks->find($id, 1);
        $this->assertSame(0, (int) $block->id_hook);
        $this->assertTrue((bool) $block->active);
        $this->assertSame('<p>x</p>', $block->content[1]);

        $revisions = $this->revisions->listFor('block', $id, 1);
        $this->assertCount($before + 1, $revisions);
        $this->assertSame('bo', $revisions[0]['source']);
    }

    public function testConvertUnknownBlockThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->auditor->convert(99999, 1);
    }
}
