<?php

use Everblock\Tools\Entity\Block;
use Everblock\Tools\Mcp\EverblockMcpTools;
use Everblock\Tools\Repository\BlockRepository;
use Everblock\Tools\Repository\RepositoryProvider;
use Everblock\Tools\Revision\RevisionContext;
use Everblock\Tools\Revision\RevisionRecorder;
use Everblock\Tools\Revision\RevisionRepository;
use PrestaShop\Module\PsMcpServer\Server\Exceptions\PsMcpToolCallException;
use PHPUnit\Framework\TestCase;

final class McpBlockSaveHookTest extends TestCase
{
    private BlockRepository $blocks;
    private int $blockId;

    protected function setUp(): void
    {
        everblock_test_reset();
        RevisionContext::reset();
        RevisionRecorder::$enabled = true;
        \Configuration::updateValue('PS_SHOP_DEFAULT', '1');
        $connection = everblock_test_connection();
        $connection->executeStatement('TRUNCATE TABLE ps_hook');
        $connection->executeStatement('INSERT INTO ps_hook (id_hook, name, title) VALUES (3, \'displayHome\', \'Home\')');
        $this->blocks = new BlockRepository(
            $connection,
            'ps_',
            new RevisionRecorder(new RevisionRepository($connection, 'ps_'), static fn (string $key): string => '')
        );
        RepositoryProvider::override('everblock.repository.block', $this->blocks);

        $block = new Block();
        $block->name = 'Live block';
        $block->id_hook = 3;
        $block->id_shop = 1;
        $block->active = true;
        $block->content = [1 => '<p>live</p>'];
        $block->custom_code = [1 => ''];
        $this->blockId = $this->blocks->save($block, [['id_lang' => 1]]);
    }

    protected function tearDown(): void
    {
        everblock_test_connection()->executeStatement('TRUNCATE TABLE ps_hook');
        RepositoryProvider::reset();
        RevisionContext::reset();
    }

    public function testEmptyHookOnUpdateKeepsCurrentHook(): void
    {
        $data = (new EverblockMcpTools())->checkBlockSave($this->blockId, null, '');

        $this->assertSame(3, (int) $data['id_hook']);
    }

    public function testNoneHookOnUpdateMakesBlockReusable(): void
    {
        $data = (new EverblockMcpTools())->checkBlockSave($this->blockId, null, 'none');

        $this->assertSame(0, (int) $data['id_hook']);
    }

    public function testEmptyHookOnCreateIsRejected(): void
    {
        $this->expectException(PsMcpToolCallException::class);

        (new EverblockMcpTools())->checkBlockSave(null, 'New block', '', ['1' => '<p>x</p>']);
    }
}
