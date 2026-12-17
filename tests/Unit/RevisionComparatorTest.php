<?php

use Everblock\Tools\Revision\RevisionComparator;
use PHPUnit\Framework\TestCase;

final class RevisionComparatorTest extends TestCase
{
    public function testDiffLinesMarksAddedAndRemovedLines(): void
    {
        $lines = (new RevisionComparator())->diffLines("a\nb\nc", "a\nB\nc\nd");

        $this->assertSame([
            ['type' => 'same', 'text' => 'a'],
            ['type' => 'del', 'text' => 'b'],
            ['type' => 'add', 'text' => 'B'],
            ['type' => 'same', 'text' => 'c'],
            ['type' => 'add', 'text' => 'd'],
        ], $lines);
    }

    public function testDiffLinesHandlesEmptySides(): void
    {
        $comparator = new RevisionComparator();

        $this->assertSame([['type' => 'add', 'text' => 'x']], $comparator->diffLines('', 'x'));
        $this->assertSame([['type' => 'del', 'text' => 'x']], $comparator->diffLines('x', ''));
        $this->assertSame([], $comparator->diffLines('', ''));
    }

    public function testSettingsListsOnlyChangedFieldsAndIgnoresLanguages(): void
    {
        $changes = (new RevisionComparator())->settings(
            ['name' => 'A', 'active' => true, 'device' => 0, 'content' => ['1' => 'x']],
            ['name' => 'B', 'active' => true, 'device' => 0, 'content' => ['1' => 'y']]
        );

        $this->assertSame([['field' => 'name', 'before' => 'A', 'after' => 'B']], $changes);
    }

    public function testContentsCoversLanguagesOfBothSides(): void
    {
        $contents = (new RevisionComparator())->contents(
            ['content' => ['1' => 'same', '2' => 'old']],
            ['content' => ['1' => 'same', '3' => 'new']]
        );

        $byKey = [];
        foreach ($contents as $entry) {
            $byKey[$entry['field'] . ':' . $entry['lang']] = $entry['changed'];
        }
        $this->assertFalse($byKey['content:1']);
        $this->assertTrue($byKey['content:2']);
        $this->assertTrue($byKey['content:3']);
    }

    public function testOrderPairKeepsDraftAsAfterEvenWhenOlderThanPublished(): void
    {
        $comparator = new RevisionComparator();
        $draft = ['id_everblock_revision' => 5, 'status' => 'draft'];
        $live = ['id_everblock_revision' => 9, 'status' => 'published'];

        $this->assertSame([$draft, $live], $comparator->orderPair($draft, $live));
        $this->assertSame([$draft, $live], $comparator->orderPair($live, $draft));
    }

    public function testOrderPairPutsOlderPublishedRevisionBefore(): void
    {
        $comparator = new RevisionComparator();
        $old = ['id_everblock_revision' => 3, 'status' => 'published'];
        $new = ['id_everblock_revision' => 7, 'status' => 'published'];

        $this->assertSame([$new, $old], $comparator->orderPair($old, $new));
        $this->assertSame([$new, $old], $comparator->orderPair($new, $old));
        $this->assertSame([$old, null], $comparator->orderPair($old, null));
    }
}
