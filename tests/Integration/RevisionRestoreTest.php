<?php

use Everblock\Tools\Entity\Block;
use Everblock\Tools\Repository\BlockRepository;
use Everblock\Tools\Revision\RevisionContext;
use Everblock\Tools\Revision\RevisionRecorder;
use Everblock\Tools\Revision\RevisionRepository;
use Everblock\Tools\Revision\RevisionRestorer;
use PHPUnit\Framework\TestCase;

final class RevisionRestoreTest extends TestCase
{
    private const LANGUAGES = [['id_lang' => 1], ['id_lang' => 2]];

    private RevisionRepository $revisions;
    private BlockRepository $blocks;
    private RevisionRestorer $restorer;

    /** @var int[] */
    private array $registeredHooks = [];

    protected function setUp(): void
    {
        everblock_test_reset();
        RevisionContext::reset();
        RevisionRecorder::$enabled = true;
        $this->revisions = new RevisionRepository(everblock_test_connection(), 'ps_');
        $this->blocks = new BlockRepository(
            everblock_test_connection(),
            'ps_',
            new RevisionRecorder($this->revisions, static fn (string $key): string => '')
        );
        $this->restorer = new RevisionRestorer($this->blocks, $this->revisions, static fn (): array => self::LANGUAGES, static fn (): int => 30, function (int $hookId): void {
            $this->registeredHooks[] = $hookId;
        });
    }

    protected function tearDown(): void
    {
        RevisionContext::reset();
    }

    private function newBlock(string $name = 'Block A', string $fr = '<p>v1</p>', int $shop = 1): Block
    {
        $block = new Block();
        $block->name = $name;
        $block->id_hook = 3;
        $block->id_shop = $shop;
        $block->active = true;
        $block->content = [1 => $fr, 2 => 'en v1'];
        $block->custom_code = [1 => '', 2 => ''];

        return $block;
    }

    private function edit(int $id, callable $change, int $shop = 1): void
    {
        $block = $this->blocks->find($id, $shop);
        $change($block);
        $this->blocks->save($block, self::LANGUAGES);
    }

    private function revisionIdOf(int $id, string $status = 'published', int $shop = 1, int $offset = 0): int
    {
        $rows = $this->revisions->listFor('block', $id, $shop);
        $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['status'] === $status));

        return (int) $rows[$offset]['id_everblock_revision'];
    }

    public function testRestoreCreatesNewRestoreRevisionAndAppliesState(): void
    {
        $id = $this->blocks->save($this->newBlock(), self::LANGUAGES);
        $first = $this->revisionIdOf($id);
        $this->edit($id, static function (Block $b): void {
            $b->name = 'Renamed';
            $b->content[1] = '<p>v2</p>';
        });

        $result = $this->restorer->restore($first, 1);

        $this->assertSame($id, $result);
        $block = $this->blocks->find($id, 1);
        $this->assertSame('Block A', $block->name);
        $this->assertSame('<p>v1</p>', $block->content[1]);
        $this->assertSame([3], $this->registeredHooks);
        $latest = $this->revisions->latest('block', $id, 1, 'published');
        $this->assertSame('restore', $latest['source']);
        $this->assertCount(3, $this->revisions->listFor('block', $id, 1));
        $this->assertSame('bo', RevisionContext::source());
    }

    public function testRestoreKeepsLanguagesMissingFromSnapshot(): void
    {
        $block = $this->newBlock();
        $block->content = [1 => 'fr v1'];
        $block->custom_code = [1 => ''];
        $id = $this->blocks->save($block, [['id_lang' => 1]]);
        $first = $this->revisionIdOf($id);
        // langue 2 ajoutee apres la version
        $this->edit($id, static function (Block $b): void {
            $b->content[1] = 'fr v2';
            $b->content[2] = 'en added later';
        });

        $this->restorer->restore($first, 1);

        $block = $this->blocks->find($id, 1);
        $this->assertSame('fr v1', $block->content[1]);
        $this->assertSame('en added later', $block->content[2]);
    }

    public function testRestoreRefusesRevisionFromAnotherShop(): void
    {
        $id = $this->blocks->save($this->newBlock('Shop2', '<p>x</p>', 2), self::LANGUAGES);
        $revision = $this->revisionIdOf($id, 'published', 2);

        $this->expectException(\RuntimeException::class);
        try {
            $this->restorer->restore($revision, 1);
        } finally {
            $this->assertSame('Shop2', $this->blocks->find($id, 2)->name);
            $this->assertCount(1, $this->revisions->listFor('block', $id, 2));
        }
    }

    public function testRestoreRefusesWhenBlockNoLongerExists(): void
    {
        $id = $this->blocks->save($this->newBlock(), self::LANGUAGES);
        $revision = $this->revisionIdOf($id);
        $this->blocks->delete($id, 1);

        $this->expectException(\RuntimeException::class);
        $this->restorer->restore($revision, 1);
    }

    public function testRestoreDoesNotMoveBlockToAnotherShopRow(): void
    {
        $id = $this->blocks->save($this->newBlock('One', '<p>1</p>', 1), self::LANGUAGES);
        $second = $this->newBlock('Two', '<p>1</p>', 2);
        $second->id = $id;
        $this->blocks->insertWithId($second, self::LANGUAGES);
        $revision = $this->revisionIdOf($id, 'published', 2);
        $this->edit($id, static function (Block $b): void {
            $b->name = 'Two edited';
        }, 2);

        $this->restorer->restore($revision, 2);

        $this->assertSame('Two', $this->blocks->find($id, 2)->name);
        $this->assertSame('One', $this->blocks->find($id, 1)->name);
        $this->assertSame([1, 2], $this->blocks->shopIdsFor($id));
    }

    public function testRestoreDeletedReinsertsWithOriginalId(): void
    {
        $this->blocks->save($this->newBlock('Other'), self::LANGUAGES);
        $id = $this->blocks->save($this->newBlock('Gone', '<p>gone</p>'), self::LANGUAGES);
        $this->blocks->delete($id, 1);
        $this->assertNull($this->blocks->find($id, 1));

        $restored = RevisionContext::run('bo', fn (): int => $this->restorer->restoreDeleted($id, 1));

        $this->assertSame($id, $restored);
        $block = $this->blocks->find($id, 1);
        $this->assertSame('Gone', $block->name);
        $this->assertSame('<p>gone</p>', $block->content[1]);
        $this->assertSame([3], $this->registeredHooks);
        $this->assertSame(1, $block->id_shop);
        $latest = $this->revisions->latest('block', $id, 1, 'published');
        $this->assertSame('restore', $latest['source']);
        // le compteur AUTO_INCREMENT n'est pas perturbe : le bloc suivant a un nouvel identifiant
        $next = $this->blocks->save($this->newBlock('Next'), self::LANGUAGES);
        $this->assertGreaterThan($id, $next);
    }

    public function testRestoreDeletedRefusesWhenIdTaken(): void
    {
        $id = $this->blocks->save($this->newBlock('Gone'), self::LANGUAGES);
        $this->blocks->delete($id, 1);
        // identifiant reutilise (import SQL) dans une autre boutique
        $taken = $this->newBlock('Taker', '<p>taker</p>', 2);
        $taken->id = $id;
        $this->blocks->insertWithId($taken, self::LANGUAGES);

        try {
            $this->restorer->restoreDeleted($id, 1);
            $this->fail('A RuntimeException was expected.');
        } catch (\RuntimeException $exception) {
            $this->assertNull($this->blocks->find($id, 1));
            $this->assertSame('Taker', $this->blocks->find($id, 2)->name);
            $this->assertSame('<p>taker</p>', $this->blocks->find($id, 2)->content[1]);
        }
    }

    public function testRestoreDeletedRefusesUnknownIdentifier(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->restorer->restoreDeleted(999, 1);
    }

    public function testRestoreIsItselfReversible(): void
    {
        $id = $this->blocks->save($this->newBlock('State1', '<p>1</p>'), self::LANGUAGES);
        $v1 = $this->revisionIdOf($id);
        $this->edit($id, static function (Block $b): void {
            $b->name = 'State2';
            $b->content[1] = '<p>2</p>';
        });
        $v2 = $this->revisionIdOf($id);

        $this->restorer->restore($v1, 1);
        $this->assertSame('State1', $this->blocks->find($id, 1)->name);

        // annuler la restauration = restaurer la version d'avant (v2)
        $this->restorer->restore($v2, 1);
        $block = $this->blocks->find($id, 1);
        $this->assertSame('State2', $block->name);
        $this->assertSame('<p>2</p>', $block->content[1]);
        $this->assertCount(4, $this->revisions->listFor('block', $id, 1));
    }

    public function testDeleteInOneShopKeepsOtherShopContent(): void
    {
        $id = $this->blocks->save($this->newBlock('Shared', '<p>kept</p>', 1), self::LANGUAGES);
        $other = $this->newBlock('Shared 2', '<p>kept</p>', 2);
        $other->id = $id;
        $this->blocks->insertWithId($other, self::LANGUAGES);

        $this->blocks->delete($id, 1);

        $this->assertNull($this->blocks->find($id, 1));
        $remaining = $this->blocks->find($id, 2);
        $this->assertSame('<p>kept</p>', $remaining->content[1]);
        $this->assertSame('en v1', $remaining->content[2]);

        $this->blocks->delete($id, 2);
        $this->assertSame(0, (int) everblock_test_connection()->fetchOne('SELECT COUNT(*) FROM ps_everblock_lang WHERE id_everblock = ?', [$id]));
    }

    public function testRestoreDeletedNeverTouchesOtherShopRows(): void
    {
        $id = $this->blocks->save($this->newBlock('S1', '<p>s1</p>', 1), self::LANGUAGES);
        $this->blocks->delete($id, 1);
        $before = everblock_test_connection()->fetchAllAssociative('SELECT * FROM ps_everblock WHERE id_shop = 2');

        $this->restorer->restoreDeleted($id, 1);

        $this->assertSame($before, everblock_test_connection()->fetchAllAssociative('SELECT * FROM ps_everblock WHERE id_shop = 2'));
    }

    public function testPurgeExpiredDeletedUsesConfiguredDays(): void
    {
        $id = $this->blocks->save($this->newBlock(), self::LANGUAGES);
        $this->blocks->delete($id, 1);
        $this->assertSame(0, $this->restorer->purgeExpiredDeleted());

        everblock_test_connection()->executeStatement('UPDATE ps_everblock_revision SET date_add = ?', ['2000-01-01 00:00:00']);
        $this->assertGreaterThan(0, $this->restorer->purgeExpiredDeleted());
        $this->assertSame([], $this->revisions->listDeleted('block', 1, 0));
    }
}
