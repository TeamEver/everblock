<?php

declare(strict_types=1);

namespace Everblock\Tools\Revision;

/**
 * Le bloc publie a change depuis la creation du brouillon : la publication demande une confirmation.
 */
final class DraftConflictException extends \RuntimeException
{
    private int $blockId;

    public function __construct(int $blockId)
    {
        parent::__construct('The published block changed since this draft was created.');
        $this->blockId = $blockId;
    }

    public function getBlockId(): int
    {
        return $this->blockId;
    }
}
