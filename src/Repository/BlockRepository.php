<?php

declare(strict_types=1);

namespace Everblock\Tools\Repository;

use Doctrine\DBAL\Connection;
use Everblock\Tools\Entity\Block;
use Everblock\Tools\Revision\RevisionRecorder;
use Everblock\Tools\Revision\RevisionRepository;
use Everblock\Tools\Revision\BlockSnapshot;

final class BlockRepository extends AbstractEverblockRepository
{
    private RevisionRecorder $recorder;

    public function __construct(Connection $connection, string $databasePrefix, ?RevisionRecorder $recorder = null)
    {
        parent::__construct($connection, $databasePrefix);
        $this->recorder = $recorder ?? new RevisionRecorder(new RevisionRepository($connection, $databasePrefix));
        $this->recorder->attachBlockRepository($this);
    }

    /**
     * @return int[] identifiants de boutique ou la ligne everblock existe
     */
    public function shopIdsFor(int $id): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT id_shop FROM ' . $this->table('everblock') . ' WHERE id_everblock = :id ORDER BY id_shop ASC',
            ['id' => $id]
        ));
    }

    public function revisionRecorder(): RevisionRecorder
    {
        return $this->recorder;
    }

    /**
     * Blocs dont un contenu (everblock_lang.content / custom_code) ou une colonne texte de everblock
     * contient $needle (LIKE echappe). Independant de la boutique : un rechercher-remplacer global
     * reecrit toutes les boutiques, et recordBlock() enregistre chaque ligne boutique du bloc.
     *
     * @return int[]
     */
    public function idsContaining(string $needle): array
    {
        if ($needle === '') {
            return [];
        }

        $pattern = '%' . addcslashes($needle, '\\%_') . '%';
        $conditions = ['l.content LIKE :needle', 'l.custom_code LIKE :needle2'];
        $params = ['needle' => $pattern, 'needle2' => $pattern];
        $i = 0;
        foreach ($this->connection->fetchAllAssociative('SHOW COLUMNS FROM ' . $this->table('everblock')) as $column) {
            if (!preg_match('/char|text/i', (string) $column['Type'])) {
                continue;
            }
            $key = 'c' . $i++;
            $conditions[] = 'e.`' . str_replace('`', '', (string) $column['Field']) . '` LIKE :' . $key;
            $params[$key] = $pattern;
        }

        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT DISTINCT e.id_everblock FROM ' . $this->table('everblock') . ' e'
            . ' LEFT JOIN ' . $this->table('everblock_lang') . ' l ON l.id_everblock = e.id_everblock'
            . ' WHERE ' . implode(' OR ', $conditions)
            . ' ORDER BY e.id_everblock ASC',
            $params
        ));
    }

    /**
     * Liste des blocs de la boutique. Un bloc reutilisable (id_hook = 0) n'a pas de hook : hook_name vaut NULL
     * et reusable 1. Filtre optionnel `reusable` : true = uniquement les reutilisables, false = les autres.
     *
     * @param array{reusable?: bool|null} $filters
     */
    public function list(int $shopId, int $langId, array $filters = []): array
    {
        $where = 'b.id_shop = :shopId';
        if (isset($filters['reusable'])) {
            $where .= $filters['reusable'] ? ' AND b.id_hook = 0' : ' AND b.id_hook <> 0';
        }

        return $this->connection->fetchAllAssociative(
            'SELECT b.*, bl.content, bl.custom_code, h.title AS hook_name, (b.id_hook = 0) AS reusable
            FROM ' . $this->table('everblock') . ' b
            LEFT JOIN ' . $this->table('everblock_lang') . ' bl ON b.id_everblock = bl.id_everblock AND bl.id_lang = :langId
            LEFT JOIN ' . $this->table('hook') . ' h ON h.id_hook = b.id_hook AND b.id_hook <> 0
            WHERE ' . $where . '
            ORDER BY h.title ASC, b.position ASC, b.id_everblock ASC',
            ['shopId' => $shopId, 'langId' => $langId]
        );
    }

    public function find(int $id, ?int $shopId = null, ?int $langId = null): ?Block
    {
        $where = 'id_everblock = :id';
        $params = ['id' => $id];
        if ($shopId !== null && $shopId > 0) {
            $where .= ' AND id_shop = :shopId';
            $params['shopId'] = $shopId;
        }

        $row = $this->connection->fetchAssociative(
            'SELECT * FROM ' . $this->table('everblock') . ' WHERE ' . $where,
            $params
        );
        if (!$row) {
            return null;
        }

        $langRows = $this->langRows('everblock_lang', 'id_everblock', $id);
        if ($langId !== null && $langId > 0) {
            $langRows = array_values(array_filter($langRows, static fn (array $row): bool => (int) $row['id_lang'] === $langId));
        }

        return Block::fromDatabase($row, $langRows);
    }

    public function save(Block $block, array $languages): int
    {
        $data = $this->columns($block);

        $this->connection->beginTransaction();
        try {
            if ($block->id) {
                // Bloc anterieur a 9.1.0 sans historique : on garde l'etat d'avant la modification.
                $this->recorder->recordBaseline((int) $block->id);
                $this->connection->update($this->databasePrefix . 'everblock', $this->quotedColumns($data), [
                    'id_everblock' => $block->id,
                    'id_shop' => $block->id_shop,
                ]);
                $id = (int) $block->id;
            } else {
                $this->connection->insert($this->databasePrefix . 'everblock', $this->quotedColumns($data));
                $id = (int) $this->connection->lastInsertId();
            }

            $this->upsertLangRows('everblock_lang', 'id_everblock', $id, $languages, [
                'content' => $block->content,
                'custom_code' => $block->custom_code,
            ]);

            $this->recorder->recordBlock($id);

            $this->connection->commit();

            return $id;
        } catch (\Throwable $exception) {
            $this->connection->rollBack();
            throw $exception;
        }
    }

    /**
     * Reinsere un bloc avec son identifiant d'origine (restauration d'un bloc supprime), dans la boutique
     * $block->id_shop. L'appelant verifie que l'identifiant est libre ; la cle primaire (id, boutique)
     * fait echouer l'insertion sinon.
     *
     * @param array<int, array<string, mixed>> $languages
     */
    public function insertWithId(Block $block, array $languages): int
    {
        $id = (int) ($block->id ?: $block->id_everblock);
        if ($id <= 0) {
            throw new \InvalidArgumentException('insertWithId() needs the original block identifier.');
        }

        $this->connection->beginTransaction();
        try {
            $this->connection->insert(
                $this->databasePrefix . 'everblock',
                $this->quotedColumns(['id_everblock' => $id] + $this->columns($block))
            );
            $this->upsertLangRows('everblock_lang', 'id_everblock', $id, $languages, [
                'content' => $block->content,
                'custom_code' => $block->custom_code,
            ]);
            $this->recorder->recordBlock($id);

            $this->connection->commit();

            return $id;
        } catch (\Throwable $exception) {
            $this->connection->rollBack();
            throw $exception;
        }
    }

    /**
     * Colonnes de la table everblock pour un bloc : mapping unique de save() et insertWithId().
     *
     * @return array<string, mixed>
     */
    private function columns(Block $block): array
    {
        return [
            'name' => $block->name,
            'id_hook' => $block->id_hook,
            'only_home' => (int) $block->only_home,
            'only_category' => (int) $block->only_category,
            'only_category_product' => (int) $block->only_category_product,
            'only_manufacturer' => (int) $block->only_manufacturer,
            'only_supplier' => (int) $block->only_supplier,
            'only_cms_category' => (int) $block->only_cms_category,
            'obfuscate_link' => (int) $block->obfuscate_link,
            'add_container' => (int) $block->add_container,
            'lazyload' => (int) $block->lazyload,
            'device' => $block->device,
            'id_shop' => $block->id_shop,
            'position' => $block->position,
            'categories' => $block->categories,
            'manufacturers' => $block->manufacturers,
            'suppliers' => $block->suppliers,
            'cms_categories' => $block->cms_categories,
            'groups' => $block->groups,
            'background' => $block->background,
            'css_class' => $block->css_class,
            'data_attribute' => $block->data_attribute,
            'bootstrap_class' => $block->bootstrap_class,
            'modal' => (int) $block->modal,
            'delay' => $block->delay,
            'timeout' => $block->timeout,
            'date_start' => $this->normalizeNullableDate($block->date_start),
            'date_end' => $this->normalizeNullableDate($block->date_end),
            'active' => (int) $block->active,
        ];
    }

    public function setActive(int $id, int $shopId, bool $active): bool
    {
        $this->connection->beginTransaction();
        try {
            $this->recorder->recordBaseline($id);
            $updated = $this->connection->update($this->databasePrefix . 'everblock', [
                'active' => $active ? 1 : 0,
            ], [
                'id_everblock' => $id,
                'id_shop' => $shopId,
            ]) > 0;
            if ($updated) {
                $this->recorder->recordBlock($id);
            }
            $this->connection->commit();

            return $updated;
        } catch (\Throwable $exception) {
            $this->connection->rollBack();
            throw $exception;
        }
    }

    public function duplicate(int $id, int $shopId, array $languages): int
    {
        $block = $this->find($id, $shopId);
        if (!$block instanceof Block) {
            return 0;
        }

        $block->id = null;
        $block->id_everblock = null;
        $block->name = trim($block->name . ' (copy)');
        $block->position = $this->getNextPosition($shopId, (int) $block->id_hook);

        return $this->save($block, $languages);
    }

    public function getNextPosition(int $shopId, int $hookId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COALESCE(MAX(position), 0) + 1
            FROM ' . $this->table('everblock') . '
            WHERE id_shop = :shopId AND id_hook = :hookId',
            ['shopId' => $shopId, 'hookId' => $hookId]
        );
    }

    public function delete(int $id, int $shopId): bool
    {
        $this->connection->beginTransaction();
        try {
            $previous = $this->find($id, $shopId);
            $deleted = $this->connection->delete($this->databasePrefix . 'everblock', [
                'id_everblock' => $id,
                'id_shop' => $shopId,
            ]);
            // Les lignes de langue sont partagees par toutes les boutiques du bloc : on ne les
            // supprime que lorsqu'aucune boutique ne l'utilise plus.
            if ($this->shopIdsFor($id) === []) {
                $this->connection->delete($this->databasePrefix . 'everblock_lang', ['id_everblock' => $id]);
            }
            if ($deleted > 0 && $previous instanceof Block) {
                $this->recorder->recordDeletion($id, $shopId, BlockSnapshot::fromBlock($previous));
            }
            $this->connection->commit();

            return $deleted > 0;
        } catch (\Throwable $exception) {
            $this->connection->rollBack();
            throw $exception;
        }
    }
}
