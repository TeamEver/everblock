<?php

declare(strict_types=1);

namespace Everblock\Tools\Revision;

use Everblock\Tools\Entity\Block;
use Everblock\Tools\Repository\BlockRepository;

/**
 * Brouillon d'un bloc existant : un seul par bloc et par boutique, stocke comme version `draft`.
 * Le bloc en ligne ne change qu'a la publication, qui passe par BlockRepository::save().
 */
final class DraftManager
{
    /** Cle de l'instantane : derniere version publiee au moment du brouillon (0 si aucune). */
    public const BASE_KEY = '_base_revision';

    private BlockRepository $blocks;
    private RevisionRepository $revisions;

    /** @var callable(): array<int, array<string, mixed>> */
    private $languages;

    /** @var callable(int): void */
    private $hookRegistrar;

    /**
     * @param (callable(): array<int, array<string, mixed>>)|null $languages langues ecrites (defaut : Language::getLanguages(false))
     * @param (callable(int): void)|null $hookRegistrar enregistre le module sur un hook (defaut : HookRegistrar::register)
     */
    public function __construct(BlockRepository $blocks, RevisionRepository $revisions, ?callable $languages = null, ?callable $hookRegistrar = null)
    {
        $this->hookRegistrar = $hookRegistrar ?? [HookRegistrar::class, 'register'];
        $this->blocks = $blocks;
        $this->revisions = $revisions;
        $this->languages = $languages ?? static fn (): array => \Language::getLanguages(false);
    }

    /**
     * Remplace le brouillon du bloc par l'etat de $edited, sans ecrire le bloc.
     *
     * @return int identifiant de la version brouillon
     */
    public function saveDraft(Block $edited, int $shopId): int
    {
        $blockId = (int) ($edited->id ?: $edited->id_everblock);
        if ($blockId <= 0) {
            throw new \InvalidArgumentException('A draft needs an existing block.');
        }

        $published = $this->revisions->latest(RevisionRecorder::ENTITY_BLOCK, $blockId, $shopId, 'published');
        $before = $published !== null
            ? BlockSnapshot::decode((string) $published['data'], (int) $published['data_version'])
            : null;
        $snapshot = BlockSnapshot::fromBlock($edited);
        $summary = BlockSnapshot::summarize($before, $snapshot);
        $snapshot[self::BASE_KEY] = $published !== null ? (int) $published['id_everblock_revision'] : 0;

        $name = RevisionContext::employeeName();
        $this->revisions->deleteDraft(RevisionRecorder::ENTITY_BLOCK, $blockId, $shopId);

        return $this->revisions->insert(
            RevisionRecorder::ENTITY_BLOCK,
            $blockId,
            $shopId,
            'draft',
            'bo',
            RevisionContext::employeeId(),
            $name !== null ? mb_substr($name, 0, 128) : null,
            $summary,
            BlockSnapshot::encode($snapshot)
        );
    }

    /**
     * @return array<string, mixed>|null ligne de version du brouillon
     */
    public function current(int $blockId, int $shopId): ?array
    {
        return $this->revisions->latest(RevisionRecorder::ENTITY_BLOCK, $blockId, $shopId, 'draft');
    }

    /**
     * Etat du brouillon sans la cle technique, pret pour BlockSnapshot::applyTo() ou une comparaison.
     *
     * @param array<string, mixed> $draft ligne de version du brouillon
     *
     * @return array<string, mixed>
     */
    public static function snapshotOf(array $draft): array
    {
        $snapshot = BlockSnapshot::decode((string) $draft['data'], (int) $draft['data_version']);
        unset($snapshot[self::BASE_KEY]);

        return $snapshot;
    }

    /**
     * Vrai si la version publiee en ligne n'est plus celle sur laquelle le brouillon a ete cree.
     */
    public function hasConflict(int $blockId, int $shopId): bool
    {
        $draft = $this->current($blockId, $shopId);
        if ($draft === null) {
            return false;
        }

        $base = (int) (BlockSnapshot::decode((string) $draft['data'], (int) $draft['data_version'])[self::BASE_KEY] ?? 0);
        $published = $this->revisions->latest(RevisionRecorder::ENTITY_BLOCK, $blockId, $shopId, 'published');

        return ($published !== null ? (int) $published['id_everblock_revision'] : 0) !== $base;
    }

    /**
     * Enregistre l'etat du brouillon comme un enregistrement normal (version `published`, source `bo`),
     * puis supprime le brouillon.
     *
     * @return int identifiant du bloc
     *
     * @throws DraftConflictException le bloc publie a change depuis le brouillon et $force est faux
     * @throws \RuntimeException aucun brouillon, ou bloc disparu
     */
    public function publish(int $blockId, int $shopId, bool $force = false): int
    {
        $draft = $this->current($blockId, $shopId);
        if ($draft === null) {
            throw new \RuntimeException('No draft found for this block.');
        }
        if (!$force && $this->hasConflict($blockId, $shopId)) {
            throw new DraftConflictException($blockId);
        }

        $block = $this->blocks->find($blockId, $shopId);
        if ($block === null) {
            throw new \RuntimeException('The block of this draft no longer exists.');
        }

        $hookIds = [(int) $block->id_hook];
        BlockSnapshot::applyTo(self::snapshotOf($draft), $block);
        $hookIds[] = (int) $block->id_hook;

        $languages = ($this->languages)();
        RevisionContext::run('bo', fn (): int => $this->blocks->save($block, $languages));
        ($this->hookRegistrar)((int) $block->id_hook);
        $this->revisions->deleteDraft(RevisionRecorder::ENTITY_BLOCK, $blockId, $shopId);
        Block::clearCache($blockId, $shopId, $languages, $hookIds);

        return $blockId;
    }

    public function discard(int $blockId, int $shopId): void
    {
        $this->revisions->deleteDraft(RevisionRecorder::ENTITY_BLOCK, $blockId, $shopId);
    }
}
