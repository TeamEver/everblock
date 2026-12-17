<?php

declare(strict_types=1);

namespace Everblock\Tools\Revision;

use Everblock\Tools\Repository\BlockRepository;

/**
 * Ecrit les versions d'un bloc ; appele par BlockRepository dans la transaction de l'ecriture.
 */
final class RevisionRecorder
{
    public const ENTITY_BLOCK = 'block';
    public const DEFAULT_LIMIT = 50;
    private const MAX_EMPLOYEE_NAME = 128;

    public const BASELINE_SUMMARY = 'baseline';

    /** Desactive l'enregistrement (upgrade, tests). */
    public static bool $enabled = true;

    /** Table everblock_revision absente deja journalisee dans cette requete. */
    private static bool $missingTableLogged = false;

    private RevisionRepository $revisions;

    /** @var callable(string): string */
    private $settings;

    private ?BlockRepository $blocks = null;

    /**
     * @param (callable(string): string)|null $settings lecteur de reglage, par defaut Configuration::get
     */
    public function __construct(RevisionRepository $revisions, ?callable $settings = null)
    {
        $this->revisions = $revisions;
        $this->settings = $settings ?? static fn (string $key): string => (string) \Configuration::get($key);
    }

    public function revisions(): RevisionRepository
    {
        return $this->revisions;
    }

    public function attachBlockRepository(BlockRepository $blocks): void
    {
        $this->blocks = $blocks;
    }

    /**
     * Relit le bloc dans chaque boutique ou sa ligne existe et ajoute une version si l'etat a change.
     */
    public function recordBlock(int $blockId, string $status = 'published', ?string $sourceOverride = null): void
    {
        if (!self::$enabled || $blockId <= 0) {
            return;
        }

        $this->unlessTableMissing(function () use ($blockId, $status, $sourceOverride): void {
            $this->doRecordBlock($blockId, $status, $sourceOverride);
        });
    }

    /**
     * Version de reference (source `upgrade`) de l'etat actuel, pour chaque boutique du bloc qui n'a encore
     * aucune version publiee : un bloc cree avant 9.1.0 n'a pas d'historique, et sa premiere modification
     * doit rester annulable. A appeler AVANT l'ecriture, dans sa transaction. Ne fait rien si une version
     * publiee existe deja.
     */
    public function recordBaseline(int $blockId): void
    {
        if (!self::$enabled || $blockId <= 0) {
            return;
        }

        $this->unlessTableMissing(function () use ($blockId): void {
            $blocks = $this->blocks();
            foreach ($blocks->shopIdsFor($blockId) as $shopId) {
                if ($this->revisions->latest(self::ENTITY_BLOCK, $blockId, $shopId, 'published') !== null) {
                    continue;
                }
                $block = $blocks->find($blockId, $shopId);
                if ($block === null) {
                    continue;
                }
                // Etat anterieur a l'historique : son auteur est inconnu, la version n'est attribuee a personne.
                $this->insert($blockId, $shopId, 'published', 'upgrade', self::BASELINE_SUMMARY, BlockSnapshot::encode(BlockSnapshot::fromBlock($block)), false);
            }
        });
    }

    private function doRecordBlock(int $blockId, string $status, ?string $sourceOverride): void
    {
        $blocks = $this->blocks();
        foreach ($blocks->shopIdsFor($blockId) as $shopId) {
            $block = $blocks->find($blockId, $shopId);
            if ($block === null) {
                continue;
            }

            $snapshot = BlockSnapshot::fromBlock($block);
            $encoded = BlockSnapshot::encode($snapshot);
            $previous = $this->revisions->latest(self::ENTITY_BLOCK, $blockId, $shopId, 'published');
            // Un bloc supprime puis reinsere dans le meme etat doit laisser une version : la
            // derniere version publiee n'est plus l'etat en ligne si une suppression l'a suivie.
            $deleted = $this->revisions->latest(self::ENTITY_BLOCK, $blockId, $shopId, 'deleted');
            if ($previous !== null && $deleted !== null
                && (int) $deleted['id_everblock_revision'] > (int) $previous['id_everblock_revision']
            ) {
                $previous = null;
            }

            if ($status === 'draft') {
                $this->revisions->deleteDraft(self::ENTITY_BLOCK, $blockId, $shopId);
            } elseif ($previous !== null && $status === 'published' && (string) $previous['data'] === $encoded) {
                continue;
            }

            $before = $previous !== null
                ? BlockSnapshot::decode((string) $previous['data'], (int) $previous['data_version'])
                : null;

            $this->insert($blockId, $shopId, $status, $sourceOverride, BlockSnapshot::summarize($before, $snapshot), $encoded);
        }
    }

    /**
     * Enregistre une version de chaque bloc de la boutique dont un contenu contient $needle
     * (chemins en SQL direct : a appeler avant puis apres l'ecriture).
     * La recherche est independante de $shopId (le remplacement global touche toutes les boutiques) ;
     * recordBlock() enregistre chaque ligne boutique du bloc.
     *
     * @return int[] identifiants des blocs concernes
     */
    public function recordBlocksMatching(string $needle, int $shopId, string $source): array
    {
        if (!in_array($source, RevisionContext::SOURCES, true)) {
            throw new \InvalidArgumentException('Unknown revision source "' . $source . '"');
        }

        $ids = $this->blocks()->idsContaining($needle);
        foreach ($ids as $id) {
            $this->recordBlock($id, 'published', $source);
        }

        return $ids;
    }

    /**
     * Version `deleted` portant l'etat du bloc avant suppression.
     *
     * @param array<string, mixed> $snapshot
     */
    public function recordDeletion(int $blockId, int $shopId, array $snapshot): void
    {
        if (!self::$enabled) {
            return;
        }

        $this->unlessTableMissing(function () use ($blockId, $shopId, $snapshot): void {
            $this->insert($blockId, $shopId, 'deleted', null, 'deleted', BlockSnapshot::encode($snapshot));
        });
    }

    /**
     * Fichiers du module deployes avant l'execution de la mise a jour 9.1.0 : la table everblock_revision
     * n'existe pas encore. L'ecriture du bloc ne doit pas echouer pour autant : l'enregistrement est saute
     * et journalise une fois. Toute autre erreur remonte et annule l'ecriture.
     */
    private function unlessTableMissing(callable $record): void
    {
        try {
            $record();
        } catch (\Throwable $exception) {
            if (!self::isMissingRevisionTable($exception)) {
                throw $exception;
            }
            if (!self::$missingTableLogged) {
                self::$missingTableLogged = true;
                if (class_exists('PrestaShopLogger')) {
                    \PrestaShopLogger::addLog('everblock: table everblock_revision missing, block history is not recorded until the module upgrade runs.', 2);
                }
            }
        }
    }

    private static function isMissingRevisionTable(\Throwable $exception): bool
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            $message = $current->getMessage();
            $missing = $current instanceof \Doctrine\DBAL\Exception\TableNotFoundException
                || (string) $current->getCode() === '42S02'
                || (int) $current->getCode() === 1146
                || strpos($message, 'SQLSTATE[42S02]') !== false;
            if ($missing && strpos($message, 'everblock_revision') !== false) {
                return true;
            }
        }

        return false;
    }

    private function insert(int $blockId, int $shopId, string $status, ?string $sourceOverride, string $summary, string $encoded, bool $withAuthor = true): void
    {
        $name = $withAuthor ? RevisionContext::employeeName() : null;
        $this->revisions->insert(
            self::ENTITY_BLOCK,
            $blockId,
            $shopId,
            $status,
            $sourceOverride ?? RevisionContext::source(),
            $withAuthor ? RevisionContext::employeeId() : null,
            $name !== null ? mb_substr($name, 0, self::MAX_EMPLOYEE_NAME) : null,
            $summary,
            $encoded
        );
        $this->revisions->purge(self::ENTITY_BLOCK, $blockId, $shopId, $this->limit());
    }

    private function limit(): int
    {
        $value = trim((string) ($this->settings)('EVERBLOCK_REVISION_LIMIT'));

        return $value === '' ? self::DEFAULT_LIMIT : max(0, (int) $value);
    }

    private function blocks(): BlockRepository
    {
        if ($this->blocks === null) {
            throw new \LogicException('RevisionRecorder is not attached to a BlockRepository.');
        }

        return $this->blocks;
    }
}
