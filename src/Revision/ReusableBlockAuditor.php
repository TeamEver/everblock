<?php

declare(strict_types=1);

namespace Everblock\Tools\Revision;

use Doctrine\DBAL\Connection;
use Everblock\Tools\Entity\Block;
use Everblock\Tools\Repository\BlockRepository;

/**
 * Blocs inactifs appeles par un [everblock N] et conversion en bloc reutilisable (id_hook = 0).
 *
 * Rien n'est converti automatiquement : le module liste, l'employe decide.
 */
final class ReusableBlockAuditor
{
    private const SHORTCODE_PATTERN = '/\[everblock\s+(\d+)\]/i';

    /**
     * Table (sans prefixe) => [colonne cle, colonnes de contenu, table parente portant id_shop ou null si la table porte id_shop].
     * Seules les lignes de la boutique auditee sont lues.
     */
    private const SOURCES = [
        'everblock_lang' => ['id_everblock', ['content'], 'everblock'],
        'everblock_shortcode_lang' => ['id_everblock_shortcode', ['content'], 'everblock_shortcode'],
        'everblock_page_lang' => ['id_everblock_page', ['content'], 'everblock_page'],
        'cms_lang' => ['id_cms', ['content'], null],
        'product_lang' => ['id_product', ['description', 'description_short'], null],
        'category_lang' => ['id_category', ['description'], null],
    ];

    private Connection $connection;
    private string $databasePrefix;
    private BlockRepository $blocks;

    public function __construct(Connection $connection, string $databasePrefix, BlockRepository $blocks)
    {
        $this->connection = $connection;
        $this->databasePrefix = $databasePrefix;
        $this->blocks = $blocks;
    }

    /**
     * @return array<int, array{id: int, name: string, references: string[]}> blocs inactifs de la boutique
     *                                                                         appeles ailleurs ; references = tables (sans prefixe) ou le code a ete trouve
     */
    public function findInactiveReferencedBlocks(int $shopId): array
    {
        $referenced = $this->referencedBlockIds($shopId);
        if ($referenced === []) {
            return [];
        }

        $placeholders = [];
        $params = ['shopId' => $shopId];
        foreach (array_keys($referenced) as $i => $blockId) {
            $placeholders[] = ':b' . $i;
            $params['b' . $i] = $blockId;
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id_everblock, name FROM ' . $this->table('everblock')
            . ' WHERE id_shop = :shopId AND active = 0 AND id_everblock IN (' . implode(', ', $placeholders) . ')'
            . ' ORDER BY id_everblock ASC',
            $params
        );

        $result = [];
        foreach ($rows as $row) {
            $id = (int) $row['id_everblock'];
            $result[] = [
                'id' => $id,
                'name' => (string) $row['name'],
                'references' => array_keys($referenced[$id]),
            ];
        }

        return $result;
    }

    /**
     * Passe le bloc en bloc reutilisable actif, par BlockRepository::save() (version enregistree, source bo).
     */
    public function convert(int $blockId, int $shopId): void
    {
        $block = $this->blocks->find($blockId, $shopId);
        if (!$block instanceof Block) {
            throw new \RuntimeException(sprintf('Block #%d not found in shop #%d.', $blockId, $shopId));
        }

        $block->id_hook = 0;
        $block->active = true;
        $languages = [];
        foreach (array_keys($block->content + $block->custom_code) as $langId) {
            $languages[] = ['id_lang' => (int) $langId];
        }

        RevisionContext::run('bo', function () use ($block, $languages): void {
            $this->blocks->save($block, $languages);
        });
    }

    /**
     * @return array<int, array<string, true>> identifiant de bloc => tables ou il est appele
     */
    private function referencedBlockIds(int $shopId): array
    {
        $referenced = [];
        $needle = '%[everblock %';

        foreach (self::SOURCES as $table => [$key, $columns, $parent]) {
            $conditions = [];
            $params = ['shopId' => $shopId];
            foreach ($columns as $i => $column) {
                $conditions[] = 't.`' . $column . '` LIKE :needle' . $i;
                $params['needle' . $i] = $needle;
            }
            $selected = 't.`' . implode('`, t.`', $columns) . '`';
            $from = $this->table($table) . ' t';
            $shopCondition = 't.id_shop = :shopId';
            if ($parent !== null) {
                $from .= ' INNER JOIN ' . $this->table($parent) . ' p ON p.`' . $key . '` = t.`' . $key . '` AND p.id_shop = :shopId';
                $shopCondition = '1 = 1';
            }
            $rows = $this->connection->fetchAllAssociative(
                'SELECT t.`' . $key . '` AS owner_id, ' . $selected . ' FROM ' . $from
                . ' WHERE ' . $shopCondition . ' AND (' . implode(' OR ', $conditions) . ')',
                $params
            );
            foreach ($rows as $row) {
                foreach ($columns as $column) {
                    if (!preg_match_all(self::SHORTCODE_PATTERN, (string) ($row[$column] ?? ''), $matches)) {
                        continue;
                    }
                    foreach ($matches[1] as $blockId) {
                        $blockId = (int) $blockId;
                        // Un bloc qui se cite lui-meme n'est pas "utilise ailleurs".
                        if ($table === 'everblock_lang' && $blockId === (int) $row['owner_id']) {
                            continue;
                        }
                        $referenced[$blockId][$table] = true;
                    }
                }
            }
        }

        return $referenced;
    }

    private function table(string $table): string
    {
        return '`' . str_replace('`', '', $this->databasePrefix . $table) . '`';
    }
}
