<?php

use Everblock\Tools\ContactForm\SubmissionListQuery;
use PHPUnit\Framework\TestCase;

final class SubmissionListQueryTest extends TestCase
{
    public function testValidDatesArePassedThrough(): void
    {
        $query = SubmissionListQuery::fromArray(['from' => '2026-12-01', 'to' => '2026-12-31', 'page' => '3']);

        $this->assertSame('2026-12-01', $query->from);
        $this->assertSame('2026-12-31', $query->to);
        $this->assertSame(3, $query->page);
    }

    public function testInvalidValuesAreDropped(): void
    {
        $query = SubmissionListQuery::fromArray(['from' => '2026-13-45', 'to' => "2026-12-01'; DROP", 'page' => '-4']);

        $this->assertNull($query->from);
        $this->assertNull($query->to);
        $this->assertSame(1, $query->page);
    }

    public function testMissingAndArrayValuesAreIgnored(): void
    {
        $query = SubmissionListQuery::fromArray(['from' => ['2026-12-01'], 'page' => ['x']]);

        $this->assertNull($query->from);
        $this->assertNull($query->to);
        $this->assertSame(1, $query->page);
        $this->assertSame([], $query->toParameters());
    }

    public function testToParametersKeepsOnlyPeriodAndPageAboveOne(): void
    {
        $query = SubmissionListQuery::fromArray(['from' => '2026-12-01', 'page' => '2']);

        $this->assertSame(['from' => '2026-12-01', 'page' => 2], $query->toParameters());
        $this->assertSame(['from' => '2026-12-01'], $query->toParameters(false));
    }

    public function testReversedPeriodIsSwapped(): void
    {
        $query = SubmissionListQuery::fromArray(['from' => '2026-12-31', 'to' => '2026-12-01']);

        $this->assertSame('2026-12-01', $query->from);
        $this->assertSame('2026-12-31', $query->to);
    }
}
