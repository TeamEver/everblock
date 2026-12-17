<?php

declare(strict_types=1);

namespace Everblock\Tools\Revision;

/**
 * Compare deux instantanes de bloc cote serveur : champs de reglage avant / apres et
 * contenus ligne a ligne par langue (aucune dependance externe).
 */
final class RevisionComparator
{
    private const LANG_FIELDS = ['content', 'custom_code'];

    /**
     * Cote "apres" et cote "avant" d'une comparaison de deux versions. Un brouillon est toujours le cote
     * "apres" (il propose un changement de la version publiee, meme s'il est plus ancien qu'elle) ; entre
     * deux versions de meme nature, la plus ancienne est le cote "avant", quel que soit l'ordre recu.
     *
     * @param array<string, mixed> $revision
     * @param array<string, mixed>|null $other
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>|null} [apres, avant]
     */
    public function orderPair(array $revision, ?array $other): array
    {
        if ($other === null) {
            return [$revision, null];
        }

        $revisionIsDraft = ($revision['status'] ?? '') === 'draft';
        $otherIsDraft = ($other['status'] ?? '') === 'draft';
        if ($revisionIsDraft !== $otherIsDraft) {
            return $revisionIsDraft ? [$revision, $other] : [$other, $revision];
        }

        return (int) $other['id_everblock_revision'] > (int) $revision['id_everblock_revision']
            ? [$other, $revision]
            : [$revision, $other];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     *
     * @return array<int, array{field: string, before: string, after: string}>
     */
    public function settings(array $before, array $after): array
    {
        $changes = [];
        $fields = array_keys($after + $before);
        sort($fields, SORT_STRING);
        foreach ($fields as $field) {
            if (in_array($field, self::LANG_FIELDS, true)) {
                continue;
            }
            $old = $before[$field] ?? null;
            $new = $after[$field] ?? null;
            if ($this->display($old) === $this->display($new)) {
                continue;
            }
            $changes[] = ['field' => (string) $field, 'before' => $this->display($old), 'after' => $this->display($new)];
        }

        return $changes;
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     *
     * @return array<int, array{field: string, lang: string, changed: bool, lines: array<int, array{type: string, text: string}>}>
     */
    public function contents(array $before, array $after): array
    {
        $result = [];
        foreach (self::LANG_FIELDS as $field) {
            $old = is_array($before[$field] ?? null) ? $before[$field] : [];
            $new = is_array($after[$field] ?? null) ? $after[$field] : [];
            $langs = array_map('strval', array_keys($new + $old));
            sort($langs, SORT_NATURAL);
            foreach ($langs as $lang) {
                $oldText = (string) ($old[$lang] ?? '');
                $newText = (string) ($new[$lang] ?? '');
                $result[] = [
                    'field' => $field,
                    'lang' => $lang,
                    'changed' => $oldText !== $newText,
                    'lines' => $this->diffLines($oldText, $newText),
                ];
            }
        }

        return $result;
    }

    /**
     * @return array<int, array{type: string, text: string}> type : same, add ou del
     */
    public function diffLines(string $before, string $after): array
    {
        return array_map(
            static fn (array $entry): array => ['type' => $entry['op'], 'text' => $entry['line']],
            LineDiff::compare($before, $after)
        );
    }

    /**
     * @param mixed $value
     */
    private function display($value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_array($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        return (string) $value;
    }
}
