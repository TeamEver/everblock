<?php

declare(strict_types=1);

namespace Everblock\Tools\Revision;

/**
 * Diff ligne a ligne de deux contenus HTML (LCS, sans dependance externe).
 *
 * Un saut de ligne est insere avant chaque balise bloc pour qu'un HTML sur une seule ligne
 * donne un diff lisible. Au-dela de MAX_LINES lignes d'un cote, le contenu est remplace en bloc
 * (pas de calcul quadratique).
 */
final class LineDiff
{
    public const MAX_LINES = 2000;

    private const BLOCK_TAGS = '/(?<!^)(?<![\r\n])(<(?:p|div|h[1-6]|li|tr|section)(?=[\s>\/]))/i';

    /**
     * @return array<int, array{op: string, line: string}> op : same, add ou del
     */
    public static function compare(string $before, string $after): array
    {
        $a = self::split($before);
        $b = self::split($after);

        if (count($a) > self::MAX_LINES || count($b) > self::MAX_LINES) {
            $result = [];
            if ($a !== []) {
                $result[] = ['op' => 'del', 'line' => implode("\n", $a)];
            }
            if ($b !== []) {
                $result[] = ['op' => 'add', 'line' => implode("\n", $b)];
            }

            return $result;
        }

        $start = 0;
        $endA = count($a);
        $endB = count($b);
        while ($start < $endA && $start < $endB && $a[$start] === $b[$start]) {
            ++$start;
        }
        while ($endA > $start && $endB > $start && $a[$endA - 1] === $b[$endB - 1]) {
            --$endA;
            --$endB;
        }

        $result = [];
        for ($i = 0; $i < $start; ++$i) {
            $result[] = ['op' => 'same', 'line' => $a[$i]];
        }
        foreach (self::lcs(array_slice($a, $start, $endA - $start), array_slice($b, $start, $endB - $start)) as $entry) {
            $result[] = $entry;
        }
        for ($i = $endA, $count = count($a); $i < $count; ++$i) {
            $result[] = ['op' => 'same', 'line' => $a[$i]];
        }

        return $result;
    }

    /**
     * @return string[]
     */
    private static function split(string $text): array
    {
        if ($text === '') {
            return [];
        }
        $text = (string) preg_replace(self::BLOCK_TAGS, "\n$1", $text);

        return preg_split('/\R/', $text) ?: [];
    }

    /**
     * @param string[] $a
     * @param string[] $b
     *
     * @return array<int, array{op: string, line: string}>
     */
    private static function lcs(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);
        $result = [];

        $table = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; --$i) {
            for ($j = $m - 1; $j >= 0; --$j) {
                $table[$i][$j] = $a[$i] === $b[$j] ? $table[$i + 1][$j + 1] + 1 : max($table[$i + 1][$j], $table[$i][$j + 1]);
            }
        }

        $i = 0;
        $j = 0;
        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $result[] = ['op' => 'same', 'line' => $a[$i]];
                ++$i;
                ++$j;
            } elseif ($table[$i + 1][$j] >= $table[$i][$j + 1]) {
                $result[] = ['op' => 'del', 'line' => $a[$i++]];
            } else {
                $result[] = ['op' => 'add', 'line' => $b[$j++]];
            }
        }
        while ($i < $n) {
            $result[] = ['op' => 'del', 'line' => $a[$i++]];
        }
        while ($j < $m) {
            $result[] = ['op' => 'add', 'line' => $b[$j++]];
        }

        return $result;
    }
}
