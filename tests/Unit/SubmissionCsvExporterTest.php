<?php

use Everblock\Tools\ContactForm\SubmissionCsvExporter;
use PHPUnit\Framework\TestCase;

final class SubmissionCsvExporterTest extends TestCase
{
    private const BOM = "\xEF\xBB\xBF";

    private function submission(int $id, string $date, array $fields, ?array $consent = null, string $page = 'https://shop.test/contact', string $lang = 'fr'): array
    {
        return [
            'id_everblock_form_submission' => $id,
            'date_add' => $date,
            'lang' => $lang,
            'page_url' => $page,
            'consent' => $consent,
            'fields' => $fields,
        ];
    }

    private function field(string $key, string $label, $value): array
    {
        return ['key' => $key, 'label' => $label, 'value' => $value];
    }

    /**
     * @return array<int, array<int, string>> rows of cells, BOM stripped
     */
    private function parse(string $csv): array
    {
        $this->assertStringStartsWith(self::BOM, $csv);
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, substr($csv, 3));
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, 0, ';', '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($stream);

        return $rows;
    }

    public function testCsvColumnsInFirstAppearanceOrder(): void
    {
        $csv = (new SubmissionCsvExporter())->export([
            $this->submission(1, '2026-12-01 10:00:00', [$this->field('nom', 'Nom', 'A'), $this->field('mail', 'Mail', 'a@ex.com')]),
            $this->submission(2, '2026-12-02 10:00:00', [$this->field('tel', 'Tel', '0102'), $this->field('nom', 'Nom', 'B')]),
        ]);
        $rows = $this->parse($csv);

        $this->assertSame(['date', 'lang', 'page', 'consent', 'Nom', 'Mail', 'Tel'], $rows[0]);
        $this->assertSame(['2026-12-01 10:00:00', 'fr', 'https://shop.test/contact', '', 'A', 'a@ex.com', ''], $rows[1]);
        $this->assertSame(['2026-12-02 10:00:00', 'fr', 'https://shop.test/contact', '', 'B', '', '0102'], $rows[2]);
        $this->assertCount(3, $rows);
    }

    public function testCsvUsesLatestLabelForStableKey(): void
    {
        // Given newest first, as the list screen does: the order of the input must not matter.
        $csv = (new SubmissionCsvExporter())->export([
            $this->submission(2, '2026-12-02 10:00:00', [$this->field('tel', 'Mobile phone', '0607')]),
            $this->submission(1, '2026-12-01 10:00:00', [$this->field('tel', 'Phone', '0102')]),
        ]);
        $rows = $this->parse($csv);

        $this->assertSame(['date', 'lang', 'page', 'consent', 'Mobile phone'], $rows[0]);
        $this->assertSame('0102', $rows[1][4]);
        $this->assertSame('0607', $rows[2][4]);
    }

    public function testCsvNeutralizesFormulaInjection(): void
    {
        $csv = (new SubmissionCsvExporter())->export([
            $this->submission(1, '2026-12-01 10:00:00', [
                $this->field('a', 'A', '=1+1'),
                $this->field('b', 'B', '+33612345678'),
                $this->field('c', 'C', '-2'),
                $this->field('d', 'D', '@SUM(A1)'),
                $this->field('e', 'E', "\tcmd"),
                $this->field('f', 'F', "\rcmd"),
                $this->field('g', 'G', 'safe=1'),
            ], null, '=HYPERLINK("x")'),
        ]);
        $row = $this->parse($csv)[1];

        $this->assertSame("'=HYPERLINK(\"x\")", $row[2]);
        $this->assertSame(["'=1+1", "'+33612345678", "'-2", "'@SUM(A1)", "'\tcmd", "'\rcmd", 'safe=1'], array_slice($row, 4));
    }

    public function testCsvNeutralizesFormulaInArrayValueAndLabel(): void
    {
        $csv = (new SubmissionCsvExporter())->export([
            $this->submission(1, '2026-12-01 10:00:00', [$this->field('a', '=Label', ['=x', 'y'])]),
        ]);
        $rows = $this->parse($csv);

        $this->assertSame("'=Label", $rows[0][4]);
        $this->assertSame("'=x, y", $rows[1][4]);
    }

    public function testCsvHasBomAndSemicolonSeparator(): void
    {
        $csv = (new SubmissionCsvExporter())->export([
            $this->submission(1, '2026-12-01 10:00:00', [$this->field('m', 'Message', "line1\nline2; \"quoted\" é😀")]),
        ]);

        $this->assertSame(self::BOM, substr($csv, 0, 3));
        $this->assertStringStartsWith(self::BOM . "date;lang;page;consent;Message\r\n", $csv);
        $this->assertStringContainsString(';"line1' . "\n" . 'line2; ""quoted"" é😀"' . "\r\n", $csv);
        $this->assertSame("line1\nline2; \"quoted\" é😀", $this->parse($csv)[1][4]);
    }

    public function testCsvJoinsArrayValues(): void
    {
        $csv = (new SubmissionCsvExporter())->export([
            $this->submission(1, '2026-12-01 10:00:00', [$this->field('c', 'Choices', ['a', 'b', 'c'])]),
        ]);

        $this->assertSame('a, b, c', $this->parse($csv)[1][4]);
    }

    public function testCsvConsentColumnAndEmptyExport(): void
    {
        $csv = (new SubmissionCsvExporter())->export([
            $this->submission(1, '2026-12-01 10:00:00', [], ['source' => 'everblock', 'label' => 'OK', 'lang' => 'fr', 'date' => '2026-12-01 10:00:00']),
        ]);
        $this->assertSame('2026-12-01 10:00:00 (everblock)', $this->parse($csv)[1][3]);

        $empty = $this->parse((new SubmissionCsvExporter())->export([]));
        $this->assertSame([['date', 'lang', 'page', 'consent']], $empty);
    }
}
