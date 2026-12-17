<?php

use Everblock\Tools\Entity\Block;
use Everblock\Tools\Revision\BlockSnapshot;
use PHPUnit\Framework\TestCase;

final class BlockSnapshotTest extends TestCase
{
    public function testEncodeIsStableWhateverKeyOrder(): void
    {
        $a = ['name' => 'x', 'content' => ['1' => 'a', '2' => 'b'], 'active' => true];
        $b = ['active' => true, 'content' => ['2' => 'b', '1' => 'a'], 'name' => 'x'];

        $this->assertSame(BlockSnapshot::encode($a), BlockSnapshot::encode($b));
    }

    public function testSnapshotRoundTripKeepsEmojiAndLargeHtml(): void
    {
        $block = new Block();
        $block->id = 12;
        $block->id_everblock = 12;
        $block->name = 'Bloc 🌳';
        $block->content = [1 => '<p>🌳</p>' . str_repeat('x', 1048576)];

        $snapshot = BlockSnapshot::fromBlock($block);
        $decoded = BlockSnapshot::decode(BlockSnapshot::encode($snapshot), BlockSnapshot::DATA_VERSION);

        $this->assertSame(BlockSnapshot::encode($snapshot), BlockSnapshot::encode($decoded));
        $this->assertSame($block->content[1], $decoded['content']['1']);
        $this->assertSame('Bloc 🌳', $decoded['name']);
        $this->assertArrayNotHasKey('id', $snapshot);
        $this->assertArrayNotHasKey('id_everblock', $snapshot);
        $this->assertSame(['1'], array_map('strval', array_keys($snapshot['content'])));
    }

    public function testApplyToKeepsLanguagesMissingFromSnapshot(): void
    {
        $target = new Block();
        $target->content = [1 => 'current fr', 2 => 'current en'];
        $target->custom_code = [1 => 'cc fr', 2 => 'cc en'];

        $snapshot = ['name' => 'Old', 'content' => ['1' => 'old fr'], 'custom_code' => ['1' => 'old cc']];
        $result = BlockSnapshot::applyTo($snapshot, $target);

        $this->assertSame($target, $result);
        $this->assertSame('Old', $result->name);
        $this->assertSame('old fr', $result->content[1]);
        $this->assertSame('current en', $result->content[2]);
        $this->assertSame('old cc', $result->custom_code[1]);
        $this->assertSame('cc en', $result->custom_code[2]);
    }

    public function testApplyToNeverCopiesShopOrIdentifiers(): void
    {
        $target = new Block();
        $target->id = 5;
        $target->id_everblock = 5;
        $target->id_shop = 2;

        BlockSnapshot::applyTo(['id_shop' => 9, 'id' => 99, 'id_everblock' => 99, 'name' => 'N'], $target);

        $this->assertSame(2, $target->id_shop);
        $this->assertSame(5, $target->id);
        $this->assertSame(5, $target->id_everblock);
        $this->assertSame('N', $target->name);
    }

    public function testApplyToSkipsIncompatibleValuesAndCoercesScalars(): void
    {
        $target = new Block();
        $target->name = 'keep';
        $target->position = 4;
        $target->active = false;
        $target->categories = 'keep cats';

        BlockSnapshot::applyTo([
            'name' => null,
            'position' => [1],
            'device' => '2',
            'delay' => 'abc',
            'timeout' => true,
            'active' => '1',
            'modal' => 'yes',
            'categories' => null,
            'groups' => 12,
            'css_class' => ['x'],
            'content' => 'not an array',
        ], $target);

        $this->assertSame('keep', $target->name);
        $this->assertSame(4, $target->position);
        $this->assertSame(2, $target->device);
        $this->assertSame(0, $target->delay);
        $this->assertSame(1, $target->timeout);
        $this->assertTrue($target->active);
        $this->assertFalse($target->modal);
        $this->assertNull($target->categories);
        $this->assertSame('12', $target->groups);
        $this->assertNull($target->css_class);
        $this->assertSame([], $target->content);
    }

    public function testSummarizeListsChangedFields(): void
    {
        $before = BlockSnapshot::fromBlock(new Block());
        $block = new Block();
        $block->content = [1 => 'changed'];
        $block->date_end = '2027-01-01 00:00:00';
        $after = BlockSnapshot::fromBlock($block);

        $summary = BlockSnapshot::summarize($before, $after);

        $this->assertStringContainsString('content (1)', $summary);
        $this->assertStringContainsString('dates', $summary);
        $this->assertStringEndsWith('changed', $summary);
        $this->assertLessThanOrEqual(255, strlen($summary));
        $this->assertSame('created', BlockSnapshot::summarize(null, $after));
    }
}
