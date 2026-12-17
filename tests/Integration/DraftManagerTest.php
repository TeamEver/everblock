<?php

use Everblock\Tools\Entity\Block;
use Everblock\Tools\Repository\BlockRepository;
use Everblock\Tools\Revision\DraftConflictException;
use Everblock\Tools\Revision\DraftManager;
use Everblock\Tools\Revision\RevisionContext;
use Everblock\Tools\Revision\RevisionRecorder;
use Everblock\Tools\Revision\RevisionRepository;
use PHPUnit\Framework\TestCase;

final class DraftManagerTest extends TestCase
{
    private const LANGUAGES = [['id_lang' => 1], ['id_lang' => 2]];

    private RevisionRepository $revisions;
    private BlockRepository $blocks;
    private DraftManager $drafts;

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
        $this->drafts = new DraftManager($this->blocks, $this->revisions, fn (): array => self::LANGUAGES, function (int $hookId): void {
            $this->registeredHooks[] = $hookId;
        });
        $this->registeredHooks = [];
    }

    protected function tearDown(): void
    {
        RevisionContext::reset();
    }

    private function createBlock(): int
    {
        $block = new Block();
        $block->name = 'Block A';
        $block->id_hook = 3;
        $block->id_shop = 1;
        $block->active = true;
        $block->content = [1 => '<p>live</p>', 2 => 'en live'];
        $block->custom_code = [1 => '', 2 => ''];

        return $this->blocks->save($block, self::LANGUAGES);
    }

    private function editedCopy(int $id, string $name, string $fr): Block
    {
        $block = $this->blocks->find($id, 1);
        $block->name = $name;
        $block->content[1] = $fr;

        return $block;
    }

    private function publishedCount(int $id): int
    {
        return count(array_filter(
            $this->revisions->listFor('block', $id, 1),
            static fn (array $row): bool => $row['status'] === 'published'
        ));
    }

    public function testSaveDraftDoesNotChangePublishedBlock(): void
    {
        $id = $this->createBlock();

        $revisionId = $this->drafts->saveDraft($this->editedCopy($id, 'Draft name', '<p>draft</p>'), 1);

        $live = $this->blocks->find($id, 1);
        $this->assertSame('Block A', $live->name);
        $this->assertSame('<p>live</p>', $live->content[1]);
        $this->assertSame(1, $this->publishedCount($id));
        $draft = $this->drafts->current($id, 1);
        $this->assertSame($revisionId, (int) $draft['id_everblock_revision']);
        $this->assertSame('draft', $draft['status']);
        $this->assertSame('bo', $draft['source']);
        $this->assertFalse($this->drafts->hasConflict($id, 1));
    }

    public function testSecondDraftReplacesFirst(): void
    {
        $id = $this->createBlock();
        $this->drafts->saveDraft($this->editedCopy($id, 'First', '<p>1</p>'), 1);
        $this->drafts->saveDraft($this->editedCopy($id, 'Second', '<p>2</p>'), 1);

        $drafts = array_filter(
            $this->revisions->listFor('block', $id, 1),
            static fn (array $row): bool => $row['status'] === 'draft'
        );
        $this->assertCount(1, $drafts);
        $this->assertStringContainsString('Second', (string) $this->drafts->current($id, 1)['data']);
    }

    public function testPublishAppliesDraftAndRemovesIt(): void
    {
        $id = $this->createBlock();
        $this->drafts->saveDraft($this->editedCopy($id, 'Draft name', '<p>draft</p>'), 1);

        $result = $this->drafts->publish($id, 1);

        $this->assertSame($id, $result);
        $live = $this->blocks->find($id, 1);
        $this->assertSame('Draft name', $live->name);
        $this->assertSame('<p>draft</p>', $live->content[1]);
        $this->assertSame('en live', $live->content[2]);
        $this->assertNull($this->drafts->current($id, 1));
        $latest = $this->revisions->latest('block', $id, 1, 'published');
        $this->assertSame('bo', $latest['source']);
        $this->assertStringNotContainsString('_base_revision', (string) $latest['data']);
        $this->assertSame(2, $this->publishedCount($id));
    }

    public function testPublishRegistersModuleOnDraftHook(): void
    {
        $id = $this->createBlock();
        $edited = $this->editedCopy($id, 'Moved', '<p>moved</p>');
        $edited->id_hook = 42;
        $this->drafts->saveDraft($edited, 1);
        $this->assertSame([], $this->registeredHooks);

        $this->drafts->publish($id, 1);

        $this->assertSame([42], $this->registeredHooks);
    }

    public function testPublishThrowsOnConflictUnlessForced(): void
    {
        $id = $this->createBlock();
        $this->drafts->saveDraft($this->editedCopy($id, 'Draft name', '<p>draft</p>'), 1);
        $other = $this->blocks->find($id, 1);
        $other->content[2] = 'changed by someone else';
        RevisionContext::run('mcp', fn (): int => $this->blocks->save($other, self::LANGUAGES));

        $this->assertTrue($this->drafts->hasConflict($id, 1));
        try {
            $this->drafts->publish($id, 1);
            $this->fail('A conflicting draft must not be published without force.');
        } catch (DraftConflictException $exception) {
            $this->assertSame($id, $exception->getBlockId());
        }
        $this->assertSame('Block A', $this->blocks->find($id, 1)->name);
        $this->assertNotNull($this->drafts->current($id, 1));

        $this->drafts->publish($id, 1, true);

        $this->assertSame('Draft name', $this->blocks->find($id, 1)->name);
        $this->assertNull($this->drafts->current($id, 1));
    }

    public function testDiscardRemovesDraftOnly(): void
    {
        $id = $this->createBlock();
        $this->drafts->saveDraft($this->editedCopy($id, 'Draft name', '<p>draft</p>'), 1);

        $this->drafts->discard($id, 1);

        $this->assertNull($this->drafts->current($id, 1));
        $this->assertSame('Block A', $this->blocks->find($id, 1)->name);
        $this->assertSame(1, $this->publishedCount($id));
    }

    public function testDraftsAreIsolatedPerShopAndBlock(): void
    {
        $id = $this->createBlock();
        $this->drafts->saveDraft($this->editedCopy($id, 'Draft name', '<p>draft</p>'), 1);

        $this->assertNull($this->drafts->current($id, 2));
        $this->assertNull($this->drafts->current($id + 1, 1));
    }

    public function testPublishWithoutDraftFails(): void
    {
        $id = $this->createBlock();

        $this->expectException(RuntimeException::class);
        $this->drafts->publish($id, 1);
    }
}
