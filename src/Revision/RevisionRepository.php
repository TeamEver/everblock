<?php

declare(strict_types=1);

namespace Everblock\Tools\Revision;

use Everblock\Tools\Repository\AbstractEverblockRepository;

/**
 * Stockage generique des versions (table everblock_revision), sans logique metier.
 */
final class RevisionRepository extends AbstractEverblockRepository
{
    private const LIST_COLUMNS = 'id_everblock_revision, entity_type, entity_id, id_shop, status, source, id_employee, employee_name, summary, data_version, date_add';
    private const DELETE_CHUNK = 500;

    public function insert(string $entityType, int $entityId, int $shopId, string $status, string $source, ?int $employeeId, ?string $employeeName, string $summary, string $data): int
    {
        $this->connection->insert($this->table('everblock_revision'), [
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'id_shop' => $shopId,
            'status' => $status,
            'source' => $source,
            'id_employee' => $employeeId,
            'employee_name' => $employeeName,
            'summary' => $summary,
            'data' => $data,
            'data_version' => BlockSnapshot::DATA_VERSION,
            'date_add' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function latest(string $entityType, int $entityId, int $shopId, string $status): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM ' . $this->table('everblock_revision')
            . ' WHERE entity_type = :type AND entity_id = :id AND id_shop = :shop AND status = :status'
            . ' ORDER BY id_everblock_revision DESC LIMIT 1',
            ['type' => $entityType, 'id' => $entityId, 'shop' => $shopId, 'status' => $status]
        );

        return $row === false ? null : $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $revisionId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM ' . $this->table('everblock_revision') . ' WHERE id_everblock_revision = :id',
            ['id' => $revisionId]
        );

        return $row === false ? null : $row;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listFor(string $entityType, int $entityId, int $shopId, int $limit = 200): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT ' . self::LIST_COLUMNS . ' FROM ' . $this->table('everblock_revision')
            . ' WHERE entity_type = :type AND entity_id = :id AND id_shop = :shop'
            . ' ORDER BY id_everblock_revision DESC LIMIT ' . max(1, $limit),
            ['type' => $entityType, 'id' => $entityId, 'shop' => $shopId]
        );
    }

    public function deleteDraft(string $entityType, int $entityId, int $shopId): void
    {
        $this->connection->executeStatement(
            'DELETE FROM ' . $this->table('everblock_revision')
            . ' WHERE entity_type = :type AND entity_id = :id AND id_shop = :shop AND status = \'draft\'',
            ['type' => $entityType, 'id' => $entityId, 'shop' => $shopId]
        );
    }

    /**
     * Garde les $keep versions published/deleted les plus recentes ; ne touche ni au brouillon ni a la derniere published.
     */
    public function purge(string $entityType, int $entityId, int $shopId, int $keep): int
    {
        if ($keep <= 0) {
            return 0;
        }

        $ids = $this->connection->fetchAllAssociative(
            'SELECT id_everblock_revision, status FROM ' . $this->table('everblock_revision')
            . ' WHERE entity_type = :type AND entity_id = :id AND id_shop = :shop AND status IN (\'published\', \'deleted\')'
            . ' ORDER BY id_everblock_revision DESC',
            ['type' => $entityType, 'id' => $entityId, 'shop' => $shopId]
        );

        $toDelete = [];
        $latestPublishedSeen = false;
        foreach ($ids as $position => $row) {
            $isLatestPublished = !$latestPublishedSeen && $row['status'] === 'published';
            $latestPublishedSeen = $latestPublishedSeen || $isLatestPublished;
            if ($position >= $keep && !$isLatestPublished) {
                $toDelete[] = (int) $row['id_everblock_revision'];
            }
        }

        return $this->deleteByIds($toDelete);
    }

    /**
     * Objets dont la version la plus recente (hors brouillon) est `deleted` et encore dans le delai de conservation.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listDeleted(string $entityType, int $shopId, int $maxAgeDays): array
    {
        $params = ['type' => $entityType, 'shop' => $shopId];
        $age = '';
        if ($maxAgeDays > 0) {
            $age = ' AND r.date_add >= :cutoff';
            $params['cutoff'] = $this->cutoff($maxAgeDays);
        }

        return $this->connection->fetchAllAssociative(
            'SELECT r.id_everblock_revision, r.entity_type, r.entity_id, r.id_shop, r.status, r.source, r.id_employee, r.employee_name, r.summary, r.data_version, r.date_add'
            . ' FROM ' . $this->table('everblock_revision') . ' r'
            . ' INNER JOIN (SELECT MAX(id_everblock_revision) AS last_id FROM ' . $this->table('everblock_revision')
            . ' WHERE entity_type = :type AND id_shop = :shop AND status <> \'draft\' GROUP BY entity_id) l'
            . ' ON l.last_id = r.id_everblock_revision'
            . ' WHERE r.status = \'deleted\'' . $age
            . ' ORDER BY r.id_everblock_revision DESC',
            $params
        );
    }

    /**
     * Supprime tout l'historique des objets supprimes depuis plus de $maxAgeDays jours (toutes boutiques).
     */
    public function purgeDeleted(string $entityType, int $maxAgeDays): int
    {
        if ($maxAgeDays <= 0) {
            return 0;
        }

        $expired = $this->connection->fetchAllAssociative(
            'SELECT r.entity_id, r.id_shop FROM ' . $this->table('everblock_revision') . ' r'
            . ' INNER JOIN (SELECT MAX(id_everblock_revision) AS last_id FROM ' . $this->table('everblock_revision')
            . ' WHERE entity_type = :type AND status <> \'draft\' GROUP BY entity_id, id_shop) l'
            . ' ON l.last_id = r.id_everblock_revision'
            . ' WHERE r.status = \'deleted\' AND r.date_add < :cutoff',
            ['type' => $entityType, 'cutoff' => $this->cutoff($maxAgeDays)]
        );

        $removed = 0;
        foreach ($expired as $row) {
            $removed += (int) $this->connection->executeStatement(
                'DELETE FROM ' . $this->table('everblock_revision')
                . ' WHERE entity_type = :type AND entity_id = :id AND id_shop = :shop',
                ['type' => $entityType, 'id' => (int) $row['entity_id'], 'shop' => (int) $row['id_shop']]
            );
        }

        return $removed;
    }

    private function cutoff(int $days): string
    {
        return date('Y-m-d H:i:s', time() - $days * 86400);
    }

    /**
     * @param int[] $ids
     */
    private function deleteByIds(array $ids): int
    {
        $removed = 0;
        foreach (array_chunk($ids, self::DELETE_CHUNK) as $chunk) {
            $removed += (int) $this->connection->executeStatement(
                'DELETE FROM ' . $this->table('everblock_revision')
                . ' WHERE id_everblock_revision IN (' . implode(', ', array_map('intval', $chunk)) . ')'
            );
        }

        return $removed;
    }
}
