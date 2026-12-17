<?php

use Everblock\Tools\Revision\RevisionRepository;
use PHPUnit\Framework\TestCase;

final class RevisionRepositoryTest extends TestCase
{
    private RevisionRepository $repository;

    protected function setUp(): void
    {
        everblock_test_reset();
        $this->repository = new RevisionRepository(everblock_test_connection(), 'ps_');
    }

    private function add(int $id, string $status = 'published', int $shop = 1, string $data = '{}'): int
    {
        return $this->repository->insert('block', $id, $shop, $status, 'bo', 1, 'Jane Doe', 'summary', $data);
    }

    private function age(int $revisionId, int $days): void
    {
        everblock_test_connection()->executeStatement(
            'UPDATE ps_everblock_revision SET date_add = DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY) WHERE id_everblock_revision = ' . $revisionId
        );
    }

    public function testInsertAndReadBack(): void
    {
        $id = $this->repository->insert('block', 5, 1, 'published', 'bo', null, null, 'created', '{"a":"🌳"}');

        $row = $this->repository->find($id);
        $this->assertSame('{"a":"🌳"}', $row['data']);
        $this->assertSame('published', $row['status']);
        $this->assertNull($row['id_employee']);
        $this->assertNotEmpty($row['date_add']);
        $this->assertSame($id, (int) $this->repository->latest('block', 5, 1, 'published')['id_everblock_revision']);
        $this->assertNull($this->repository->latest('block', 5, 1, 'draft'));
        $this->assertNull($this->repository->find($id + 100));
    }

    public function testListForOmitsDataAndOrdersNewestFirst(): void
    {
        $first = $this->add(5);
        $second = $this->add(5);
        $this->add(6);
        $this->add(5, 'published', 2);

        $rows = $this->repository->listFor('block', 5, 1);

        $this->assertSame([$second, $first], array_map(static fn (array $r): int => (int) $r['id_everblock_revision'], $rows));
        $this->assertArrayNotHasKey('data', $rows[0]);
        $this->assertCount(1, $this->repository->listFor('block', 5, 1, 1));
    }

    public function testDeleteDraftOnlyRemovesDraftOfThatShop(): void
    {
        $this->add(5, 'draft');
        $this->add(5, 'draft', 2);
        $this->add(5, 'published');

        $this->repository->deleteDraft('block', 5, 1);

        $this->assertNull($this->repository->latest('block', 5, 1, 'draft'));
        $this->assertNotNull($this->repository->latest('block', 5, 2, 'draft'));
        $this->assertNotNull($this->repository->latest('block', 5, 1, 'published'));
    }

    public function testPurgeKeepsDraftAndLatestPublished(): void
    {
        for ($i = 0; $i < 60; ++$i) {
            $this->add(5);
        }
        $draft = $this->add(5, 'draft');
        $this->add(6);

        $deleted = $this->repository->purge('block', 5, 1, 50);

        $this->assertSame(10, $deleted);
        $count = static fn (string $status): int => (int) everblock_test_connection()->fetchOne(
            'SELECT COUNT(*) FROM ps_everblock_revision WHERE entity_id = 5 AND status = ?',
            [$status]
        );
        $this->assertSame(50, $count('published'));
        $this->assertSame(1, $count('draft'));
        $this->assertNotNull($this->repository->find($draft));
        $this->assertCount(1, $this->repository->listFor('block', 6, 1));
    }

    public function testPurgeWithZeroKeepsEverything(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->add(5);
        }

        $this->assertSame(0, $this->repository->purge('block', 5, 1, 0));
        $this->assertCount(5, $this->repository->listFor('block', 5, 1));
    }

    public function testPurgeNeverDeletesLatestPublishedEvenWhenDeletedAreNewer(): void
    {
        $published = $this->add(5, 'published');
        $this->add(5, 'deleted');
        $this->add(5, 'deleted');

        $this->repository->purge('block', 5, 1, 1);

        $this->assertNotNull($this->repository->find($published));
    }

    public function testListDeletedOnlyReturnsObjectsWhoseLastRevisionIsDeleted(): void
    {
        $this->add(1, 'published');
        $this->add(1, 'deleted');
        $this->add(2, 'published');
        $this->add(3, 'deleted');
        $this->add(3, 'published');
        $this->add(4, 'deleted', 2);

        $rows = $this->repository->listDeleted('block', 1, 30);

        $this->assertSame([1], array_map(static fn (array $r): int => (int) $r['entity_id'], $rows));
        $this->assertSame('deleted', $rows[0]['status']);
        $this->assertArrayNotHasKey('data', $rows[0]);
    }

    public function testPurgeDeletedRemovesOnlyOlderThanDays(): void
    {
        $oldPublished = $this->add(1, 'published');
        $old = $this->add(1, 'deleted');
        $this->add(2, 'published');
        $recent = $this->add(2, 'deleted');
        $this->add(3, 'published');
        $live = $this->add(3, 'published');
        $this->age($old, 40);
        $this->age($recent, 5);
        $this->age($live, 90);
        $this->age($oldPublished, 41);

        $removed = $this->repository->purgeDeleted('block', 30);

        $this->assertSame(2, $removed);
        $this->assertCount(0, $this->repository->listFor('block', 1, 1));
        $this->assertCount(2, $this->repository->listFor('block', 2, 1));
        $this->assertCount(2, $this->repository->listFor('block', 3, 1));
        $this->assertSame([2], array_map(static fn (array $r): int => (int) $r['entity_id'], $this->repository->listDeleted('block', 1, 30)));
    }
}
