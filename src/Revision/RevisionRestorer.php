<?php

declare(strict_types=1);

namespace Everblock\Tools\Revision;

use Everblock\Tools\Entity\Block;
use Everblock\Tools\Repository\BlockRepository;

/**
 * Restaure une version d'un bloc, ou un bloc supprime, en passant par BlockRepository
 * (donc par l'historique : une restauration est elle-meme une version, source `restore`).
 */
final class RevisionRestorer
{
    private BlockRepository $blocks;
    private RevisionRepository $revisions;

    /** @var callable(): array<int, array<string, mixed>> */
    private $languages;

    /** @var callable(): int */
    private $deletedDays;

    /** @var callable(int): void */
    private $hookRegistrar;

    /**
     * @param (callable(): array<int, array<string, mixed>>)|null $languages langues ecrites (defaut : Language::getLanguages(false))
     * @param (callable(): int)|null $deletedDays duree de conservation des blocs supprimes (defaut : EVERBLOCK_REVISION_DELETED_DAYS)
     * @param (callable(int): void)|null $hookRegistrar enregistre le module sur un hook (defaut : HookRegistrar::register)
     */
    public function __construct(BlockRepository $blocks, RevisionRepository $revisions, ?callable $languages = null, ?callable $deletedDays = null, ?callable $hookRegistrar = null)
    {
        $this->hookRegistrar = $hookRegistrar ?? [HookRegistrar::class, 'register'];
        $this->blocks = $blocks;
        $this->revisions = $revisions;
        $this->languages = $languages ?? static fn (): array => \Language::getLanguages(false);
        $this->deletedDays = $deletedDays ?? static function (): int {
            $value = trim((string) \Configuration::get('EVERBLOCK_REVISION_DELETED_DAYS'));

            return $value === '' ? 30 : max(0, (int) $value);
        };
    }

    /**
     * Applique l'etat d'une version publiee au bloc actuel de la boutique.
     *
     * @return int identifiant du bloc restaure
     *
     * @throws \RuntimeException version inconnue, d'une autre boutique, non publiee, ou bloc disparu
     */
    public function restore(int $revisionId, int $shopId): int
    {
        $revision = $this->revisions->find($revisionId);
        if ($revision === null
            || $revision['entity_type'] !== RevisionRecorder::ENTITY_BLOCK
            || (int) $revision['id_shop'] !== $shopId
        ) {
            throw new \RuntimeException('Revision not found for this shop.');
        }
        if ($revision['status'] !== 'published') {
            throw new \RuntimeException('Only a published revision can be restored.');
        }

        $blockId = (int) $revision['entity_id'];
        $current = $this->blocks->find($blockId, $shopId);
        if ($current === null) {
            throw new \RuntimeException('The block of this revision no longer exists.');
        }

        $snapshot = BlockSnapshot::decode((string) $revision['data'], (int) $revision['data_version']);
        $hookIds = [(int) $current->id_hook];
        BlockSnapshot::applyTo($snapshot, $current);
        $hookIds[] = (int) $current->id_hook;

        RevisionContext::run('restore', fn (): int => $this->blocks->save($current, $this->shopLanguages()));
        ($this->hookRegistrar)((int) $current->id_hook);
        $this->clearCache($blockId, $shopId, $hookIds);

        return $blockId;
    }

    /**
     * Reinsere un bloc supprime avec son identifiant d'origine, a partir de sa derniere version `deleted`.
     *
     * @return int identifiant du bloc (inchange)
     *
     * @throws \RuntimeException aucune version supprimee, ou identifiant deja pris dans une boutique
     */
    public function restoreDeleted(int $entityId, int $shopId): int
    {
        $revision = $this->revisions->latest(RevisionRecorder::ENTITY_BLOCK, $entityId, $shopId, 'deleted');
        if ($revision === null) {
            throw new \RuntimeException('No deleted block found for this identifier.');
        }
        if ($this->blocks->shopIdsFor($entityId) !== []) {
            throw new \RuntimeException('A block with this identifier already exists.');
        }

        $snapshot = BlockSnapshot::decode((string) $revision['data'], (int) $revision['data_version']);
        $block = new Block();
        BlockSnapshot::applyTo($snapshot, $block);
        $block->id = $entityId;
        $block->id_everblock = $entityId;
        $block->id_shop = $shopId;

        RevisionContext::run('restore', fn (): int => $this->blocks->insertWithId($block, $this->shopLanguages()));
        ($this->hookRegistrar)((int) $block->id_hook);
        $this->clearCache($entityId, $shopId, [(int) $block->id_hook]);

        return $entityId;
    }

    /**
     * Supprime l'historique des blocs supprimes depuis plus longtemps que la duree de conservation.
     */
    public function purgeExpiredDeleted(): int
    {
        return $this->revisions->purgeDeleted(RevisionRecorder::ENTITY_BLOCK, ($this->deletedDays)());
    }

    public function deletedDays(): int
    {
        return ($this->deletedDays)();
    }

    /**
     * Langues de la boutique : une langue absente du bloc garde sa valeur en base (voir upsertLangRows).
     *
     * @return array<int, array<string, mixed>>
     */
    private function shopLanguages(): array
    {
        return ($this->languages)();
    }

    /**
     * @param int[] $hookIds
     */
    private function clearCache(int $blockId, int $shopId, array $hookIds): void
    {
        Block::clearCache($blockId, $shopId, $this->shopLanguages(), $hookIds);
    }
}
