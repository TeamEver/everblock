<?php

use Everblock\Tools\Revision\LineDiff;
use PHPUnit\Framework\TestCase;

final class LineDiffTest extends TestCase
{
    public function testIdenticalTextsAreAllSame(): void
    {
        $html = '<p>One</p><p>Two</p><div>Three</div>';
        $diff = LineDiff::compare($html, $html);

        $this->assertCount(3, $diff);
        foreach ($diff as $entry) {
            $this->assertSame('same', $entry['op']);
        }
    }

    public function testAddedParagraphIsReportedAsAdd(): void
    {
        $diff = LineDiff::compare('<p>One</p><p>Two</p>', '<p>One</p><p>Two</p><p>Three</p>');

        $this->assertSame([
            ['op' => 'same', 'line' => '<p>One</p>'],
            ['op' => 'same', 'line' => '<p>Two</p>'],
            ['op' => 'add', 'line' => '<p>Three</p>'],
        ], $diff);
    }

    public function testChangedLineIsDelThenAdd(): void
    {
        $diff = LineDiff::compare('<h2>A</h2><p>x</p>', '<h2>A</h2><p>y</p>');

        $this->assertSame(['same', 'del', 'add'], array_column($diff, 'op'));
    }

    public function testPreTagIsNotSplitAsParagraph(): void
    {
        $this->assertCount(1, LineDiff::compare('<pre>a</pre>', '<pre>a</pre>'));
    }

    public function testEmptySides(): void
    {
        $this->assertSame([], LineDiff::compare('', ''));
        $this->assertSame([['op' => 'add', 'line' => 'x']], LineDiff::compare('', 'x'));
        $this->assertSame([['op' => 'del', 'line' => 'x']], LineDiff::compare('x', ''));
    }

    public function testHugeInputFallsBackToWholeReplace(): void
    {
        $big = implode("\n", array_fill(0, 2001, 'line'));
        $diff = LineDiff::compare($big, "other\n" . $big);

        $this->assertCount(2, $diff);
        $this->assertSame('del', $diff[0]['op']);
        $this->assertSame('add', $diff[1]['op']);
    }
}
