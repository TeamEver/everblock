<?php

declare(strict_types=1);

namespace Everblock\Tools\ContactForm;

use Everblock\Tools\Repository\AbstractEverblockRepository;

/**
 * Stockage des envois de formulaires (table everblock_form_submission), sans logique metier.
 */
final class SubmissionRepository extends AbstractEverblockRepository
{
    public const MAX_PAGE_URL_LENGTH = 512;
    /** Flags of every JSON written to the table: the LIKE prefilter of findByEmail() relies on them. */
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    private const DELETE_CHUNK = 500;
    private const LIST_COLUMNS = 'id_everblock_form_submission, form_name, id_shop, id_lang, page_url, data, consent, mail_sent, date_add';

    /**
     * @param array<int, array{key: string, label: string, value: string|array}> $fields
     * @param array<string, mixed>|null $consent
     */
    public function insert(string $formName, int $shopId, int $langId, string $pageUrl, array $fields, ?array $consent): int
    {
        $this->connection->insert($this->table('everblock_form_submission'), [
            'form_name' => $formName,
            'id_shop' => $shopId,
            'id_lang' => $langId,
            'page_url' => mb_substr($pageUrl, 0, self::MAX_PAGE_URL_LENGTH, 'UTF-8'),
            'data' => json_encode(array_values($fields), self::JSON_FLAGS | JSON_THROW_ON_ERROR),
            'consent' => $consent === null ? null : json_encode($consent, self::JSON_FLAGS | JSON_THROW_ON_ERROR),
            'mail_sent' => 0,
            'date_add' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->connection->lastInsertId();
    }

    public function markMailSent(int $id, bool $sent): void
    {
        $this->connection->update(
            $this->table('everblock_form_submission'),
            ['mail_sent' => $sent ? 1 : 0],
            ['id_everblock_form_submission' => $id]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id, int $shopId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM ' . $this->table('everblock_form_submission')
            . ' WHERE id_everblock_form_submission = :id AND id_shop = :shop',
            ['id' => $id, 'shop' => $shopId]
        );

        return $row === false ? null : $this->decode($row);
    }

    /**
     * @return array<int, array{form_name: string, total: int, last_date: string, unsent: int}>
     */
    public function listForms(int $shopId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT form_name, COUNT(*) AS total, MAX(date_add) AS last_date, SUM(CASE WHEN mail_sent = 0 THEN 1 ELSE 0 END) AS unsent'
            . ' FROM ' . $this->table('everblock_form_submission')
            . ' WHERE id_shop = :shop GROUP BY form_name ORDER BY form_name ASC',
            ['shop' => $shopId]
        );

        return array_map(static fn (array $row): array => [
            'form_name' => (string) $row['form_name'],
            'total' => (int) $row['total'],
            'last_date' => (string) $row['last_date'],
            'unsent' => (int) $row['unsent'],
        ], $rows);
    }

    /**
     * Envois d'un formulaire, du plus recent au plus ancien. $from et $to : dates Y-m-d inclusives.
     *
     * @return array<int, array<string, mixed>> lignes decodees comme find() (fields, consent)
     */
    public function listByForm(int $shopId, string $formName, ?string $from, ?string $to, int $page, int $perPage = 50): array
    {
        $perPage = max(1, $perPage);
        $offset = (max(1, $page) - 1) * $perPage;
        [$where, $params] = $this->formFilter($shopId, $formName, $from, $to);

        $rows = $this->connection->fetchAllAssociative(
            'SELECT ' . self::LIST_COLUMNS . ' FROM ' . $this->table('everblock_form_submission')
            . ' WHERE ' . $where
            . ' ORDER BY date_add DESC, id_everblock_form_submission DESC LIMIT ' . $perPage . ' OFFSET ' . $offset,
            $params
        );

        return array_map([$this, 'decode'], $rows);
    }

    /**
     * Tous les envois d'un formulaire dans la periode (export), valeurs decodees comme find(), du plus ancien au plus recent.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listAllByForm(int $shopId, string $formName, ?string $from, ?string $to): array
    {
        [$where, $params] = $this->formFilter($shopId, $formName, $from, $to);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT * FROM ' . $this->table('everblock_form_submission')
            . ' WHERE ' . $where . ' ORDER BY date_add ASC, id_everblock_form_submission ASC',
            $params
        );

        return array_map([$this, 'decode'], $rows);
    }

    public function countByForm(int $shopId, string $formName, ?string $from, ?string $to): int
    {
        [$where, $params] = $this->formFilter($shopId, $formName, $from, $to);

        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM ' . $this->table('everblock_form_submission') . ' WHERE ' . $where,
            $params
        );
    }

    /**
     * @param int[] $ids
     */
    public function deleteIds(int $shopId, array $ids): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        $deleted = 0;
        foreach (array_chunk($ids, self::DELETE_CHUNK) as $chunk) {
            $deleted += (int) $this->connection->executeStatement(
                'DELETE FROM ' . $this->table('everblock_form_submission')
                . ' WHERE id_shop = ? AND id_everblock_form_submission IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')',
                array_merge([$shopId], $chunk)
            );
        }

        return $deleted;
    }

    public function deleteForm(int $shopId, string $formName): int
    {
        return (int) $this->connection->executeStatement(
            'DELETE FROM ' . $this->table('everblock_form_submission') . ' WHERE id_shop = :shop AND form_name = :name',
            ['shop' => $shopId, 'name' => $formName]
        );
    }

    /**
     * Purge de toutes les boutiques ; sans effet si $days <= 0 (conservation illimitee).
     */
    public function deleteOlderThan(int $days): int
    {
        if ($days <= 0) {
            return 0;
        }

        return (int) $this->connection->executeStatement(
            'DELETE FROM ' . $this->table('everblock_form_submission') . ' WHERE date_add < :limit',
            ['limit' => date('Y-m-d H:i:s', time() - $days * 86400)]
        );
    }

    /**
     * Envois (toutes boutiques) dont une valeur, ou un element d'une valeur tableau, est exactement cette adresse
     * (sans tenir compte de la casse). Prefiltre SQL LIKE, puis verification exacte sur les donnees decodees.
     *
     * @return array<int, array<string, mixed>> lignes decodees comme find(), du plus ancien au plus recent
     */
    public function findByEmail(string $email): array
    {
        $needle = $this->normalizeEmail($email);
        if ($needle === '') {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT * FROM ' . $this->table('everblock_form_submission')
            . " WHERE data LIKE :pattern ESCAPE '!' ORDER BY date_add ASC, id_everblock_form_submission ASC",
            ['pattern' => $this->likePattern($needle)]
        );

        $matches = [];
        foreach ($rows as $row) {
            $decoded = $this->decode($row);
            if ($this->containsEmail($decoded['fields'], $needle)) {
                $matches[] = $decoded;
            }
        }

        return $matches;
    }

    /**
     * Supprime les envois que findByEmail() renverrait ; retourne leur nombre.
     */
    public function deleteByEmail(string $email): int
    {
        $ids = array_map(static function (array $row): int {
            return (int) $row['id_everblock_form_submission'];
        }, $this->findByEmail($email));
        $deleted = 0;
        foreach (array_chunk($ids, self::DELETE_CHUNK) as $chunk) {
            $deleted += (int) $this->connection->executeStatement(
                'DELETE FROM ' . $this->table('everblock_form_submission')
                . ' WHERE id_everblock_form_submission IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')',
                $chunk
            );
        }

        return $deleted;
    }

    private function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email), 'UTF-8');
    }

    /**
     * Motif LIKE du texte tel qu'il est ecrit dans le JSON stocke (guillemets, barres obliques echappes),
     * avec % _ et le caractere d'echappement neutralises.
     */
    private function likePattern(string $needle): string
    {
        $encoded = substr((string) json_encode($needle, self::JSON_FLAGS), 1, -1);

        return '%' . strtr($encoded, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }

    /**
     * @param array<int, mixed> $fields
     */
    private function containsEmail(array $fields, string $needle): bool
    {
        foreach ($fields as $field) {
            $value = is_array($field) ? ($field['value'] ?? null) : null;
            foreach (is_array($value) ? $value : [$value] as $item) {
                if (is_string($item) && $this->normalizeEmail($item) === $needle) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function formFilter(int $shopId, string $formName, ?string $from, ?string $to): array
    {
        $where = 'id_shop = :shop AND form_name = :name';
        $params = ['shop' => $shopId, 'name' => $formName];
        if ($from !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) === 1) {
            $where .= ' AND date_add >= :from';
            $params['from'] = $from . ' 00:00:00';
        }
        if ($to !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) === 1) {
            $where .= ' AND date_add <= :to';
            $params['to'] = $to . ' 23:59:59';
        }

        return [$where, $params];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function decode(array $row): array
    {
        $fields = json_decode((string) ($row['data'] ?? ''), true);
        $row['fields'] = is_array($fields) ? $fields : [];
        $consent = $row['consent'] === null ? null : json_decode((string) $row['consent'], true);
        $row['consent'] = is_array($consent) ? $consent : null;
        unset($row['data']);

        return $row;
    }
}
