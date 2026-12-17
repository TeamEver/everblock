<?php

use Everblock\Tools\ContactForm\SubmissionRepository;
use PHPUnit\Framework\TestCase;

final class SubmissionRepositoryTest extends TestCase
{
    private SubmissionRepository $repository;

    protected function setUp(): void
    {
        everblock_test_reset();
        $this->repository = new SubmissionRepository(everblock_test_connection(), 'ps_');
    }

    private function fields(string $value = 'x'): array
    {
        return [['key' => 'name', 'label' => 'Name', 'value' => $value]];
    }

    private function add(string $form = 'contact', int $shop = 1, string $value = 'x'): int
    {
        return $this->repository->insert($form, $shop, 1, '', $this->fields($value), null);
    }

    private function setDate(int $id, string $date): void
    {
        everblock_test_connection()->executeStatement(
            'UPDATE ps_everblock_form_submission SET date_add = ? WHERE id_everblock_form_submission = ?',
            [$date, $id]
        );
    }

    public function testInvalidUtf8ValueIsStoredSubstituted(): void
    {
        $id = $this->repository->insert('contact', 1, 1, '', [
            ['key' => 'name', 'label' => 'Name', 'value' => "caf\xE9"],
            ['key' => 'email', 'label' => 'Email', 'value' => 'jean@ex.com'],
        ], ['label' => "bad\xFF"]);

        $row = $this->repository->find($id, 1);
        $this->assertSame("caf\u{FFFD}", $row['fields'][0]['value']);
        $this->assertSame("bad\u{FFFD}", $row['consent']['label']);
        $this->assertCount(1, $this->repository->findByEmail('jean@ex.com'));
    }

    public function testInsertFindRoundTrip(): void
    {
        $fields = [
            ['key' => 'nom', 'label' => 'Nom', 'value' => 'Jean'],
            ['key' => 'choix', 'label' => 'Choix', 'value' => ['a', 'b']],
        ];
        $consent = ['label' => 'J\'accepte', 'id_lang' => 2, 'date' => '2026-12-16 10:00:00'];

        $id = $this->repository->insert('contact', 1, 2, 'https://shop.test/page', $fields, $consent);
        $row = $this->repository->find($id, 1);

        $this->assertSame('contact', $row['form_name']);
        $this->assertSame(2, (int) $row['id_lang']);
        $this->assertSame('https://shop.test/page', $row['page_url']);
        $this->assertSame($fields, $row['fields']);
        $this->assertSame($consent, $row['consent']);
        $this->assertSame(0, (int) $row['mail_sent']);
        $this->assertNotEmpty($row['date_add']);
        $this->assertNull($this->repository->find($id + 100, 1));

        $this->repository->markMailSent($id, true);
        $this->assertSame(1, (int) $this->repository->find($id, 1)['mail_sent']);
        $this->repository->markMailSent($id, false);
        $this->assertSame(0, (int) $this->repository->find($id, 1)['mail_sent']);

        $noConsent = $this->repository->find($this->add(), 1);
        $this->assertNull($noConsent['consent']);
    }

    public function testStoresMultilineEmojiAndLongValuesUnchanged(): void
    {
        $long = str_repeat("Ligne de texte é 🌳\n", 600);
        $long = mb_substr($long, 0, 10000, 'UTF-8');
        $this->assertSame(10000, mb_strlen($long, 'UTF-8'));

        $id = $this->repository->insert('contact', 1, 1, '', [
            ['key' => 'message', 'label' => 'Message', 'value' => $long],
            ['key' => 'emoji', 'label' => 'Emoji', 'value' => "a\r\nb\n🌳 \"quoted\" <b>&</b> \\"],
        ], null);

        $row = $this->repository->find($id, 1);
        $this->assertSame($long, $row['fields'][0]['value']);
        $this->assertSame("a\r\nb\n🌳 \"quoted\" <b>&</b> \\", $row['fields'][1]['value']);
    }

    public function testPageUrlIsTruncatedMultibyteSafe(): void
    {
        $id = $this->repository->insert('contact', 1, 1, str_repeat('é', 600), $this->fields(), null);

        $this->assertSame(str_repeat('é', 512), $this->repository->find($id, 1)['page_url']);
    }

    public function testListFormsCountsAndUnsent(): void
    {
        $a1 = $this->add('contact');
        $a2 = $this->add('contact');
        $this->add('devis');
        $this->add('contact', 2);
        $this->repository->markMailSent($a1, true);
        $this->setDate($a2, '2026-01-02 10:00:00');
        $this->setDate($a1, '2026-01-01 10:00:00');

        $forms = $this->repository->listForms(1);

        $this->assertSame(['contact', 'devis'], array_column($forms, 'form_name'));
        $this->assertSame(2, $forms[0]['total']);
        $this->assertSame(1, $forms[0]['unsent']);
        $this->assertSame(1, $forms[1]['total']);
        $this->assertSame(1, $forms[1]['unsent']);
        $this->assertGreaterThanOrEqual('2026-01-02 10:00:00', $forms[0]['last_date']);
        $this->assertSame([], $this->repository->listForms(3));
    }

    public function testListByFormPaginatesAndFiltersPeriod(): void
    {
        $ids = [];
        for ($day = 1; $day <= 5; ++$day) {
            $id = $this->add('contact');
            $this->setDate($id, sprintf('2026-03-%02d 12:00:00', $day));
            $ids[$day] = $id;
        }
        $this->add('devis');

        $this->assertSame(5, $this->repository->countByForm(1, 'contact', null, null));
        $page1 = $this->repository->listByForm(1, 'contact', null, null, 1, 2);
        $page3 = $this->repository->listByForm(1, 'contact', null, null, 3, 2);
        $this->assertSame([$ids[5], $ids[4]], array_map('intval', array_column($page1, 'id_everblock_form_submission')));
        $this->assertSame([$ids[1]], array_map('intval', array_column($page3, 'id_everblock_form_submission')));
        $this->assertArrayNotHasKey('data', $page1[0]);

        $this->assertSame(3, $this->repository->countByForm(1, 'contact', '2026-03-02', '2026-03-04'));
        $period = $this->repository->listByForm(1, 'contact', '2026-03-02', '2026-03-04', 1);
        $this->assertSame([$ids[4], $ids[3], $ids[2]], array_map('intval', array_column($period, 'id_everblock_form_submission')));
        $this->assertSame(2, $this->repository->countByForm(1, 'contact', '2026-03-04', null));
        $this->assertSame(5, $this->repository->countByForm(1, 'contact', 'garbage', "' OR 1=1 --"));
    }

    public function testDeleteIdsAndDeleteForm(): void
    {
        $a = $this->add('contact');
        $b = $this->add('contact');
        $c = $this->add('devis');
        $other = $this->add('contact', 2);

        $this->assertSame(1, $this->repository->deleteIds(1, [$a, $other, 0, -1]));
        $this->assertNull($this->repository->find($a, 1));
        $this->assertNotNull($this->repository->find($other, 2));
        $this->assertSame(0, $this->repository->deleteIds(1, []));

        $this->assertSame(1, $this->repository->deleteForm(1, 'contact'));
        $this->assertNull($this->repository->find($b, 1));
        $this->assertNotNull($this->repository->find($c, 1));
        $this->assertNotNull($this->repository->find($other, 2));
    }

    public function testDeleteOlderThanRespectsZero(): void
    {
        $old = $this->add();
        $recent = $this->add();
        $this->setDate($old, date('Y-m-d H:i:s', time() - 100 * 86400));
        $this->setDate($recent, date('Y-m-d H:i:s', time() - 10 * 86400));

        $this->assertSame(0, $this->repository->deleteOlderThan(0));
        $this->assertSame(0, $this->repository->deleteOlderThan(-5));
        $this->assertSame(2, $this->repository->countByForm(1, 'contact', null, null));

        $this->assertSame(1, $this->repository->deleteOlderThan(90));
        $this->assertNull($this->repository->find($old, 1));
        $this->assertNotNull($this->repository->find($recent, 1));
    }

    public function testShopIsolation(): void
    {
        $one = $this->add('contact', 1);
        $two = $this->add('contact', 2);

        $this->assertNull($this->repository->find($one, 2));
        $this->assertNotNull($this->repository->find($two, 2));
        $this->assertSame(1, $this->repository->countByForm(2, 'contact', null, null));
        $this->assertCount(1, $this->repository->listByForm(2, 'contact', null, null, 1));
        $this->assertSame(0, $this->repository->deleteForm(3, 'contact'));
        $this->assertSame(0, $this->repository->deleteIds(2, [$one]));
        $this->assertNotNull($this->repository->find($one, 1));
    }

    public function testListAllByFormReturnsDecodedValuesInPeriodForShopOnly(): void
    {
        $old = $this->add('contact', 1, 'old');
        $new = $this->add('contact', 1, 'new');
        $this->add('contact', 2, 'other shop');
        $this->add('devis', 1, 'other form');
        $this->setDate($old, '2026-11-01 10:00:00');
        $this->setDate($new, '2026-12-01 10:00:00');

        $all = $this->repository->listAllByForm(1, 'contact', null, null);
        $this->assertSame([$old, $new], array_map(static fn (array $r): int => (int) $r['id_everblock_form_submission'], $all));
        $this->assertSame('old', $all[0]['fields'][0]['value']);

        $period = $this->repository->listAllByForm(1, 'contact', '2026-12-01', '2026-12-31');
        $this->assertCount(1, $period);
        $this->assertSame('new', $period[0]['fields'][0]['value']);
    }

    public function testListByFormReturnsDecodedFieldsAndConsent(): void
    {
        $this->repository->insert('contact', 1, 1, 'https://x.test', [
            ['key' => 'a', 'label' => 'A', 'value' => 'one'],
            ['key' => 'b', 'label' => 'B', 'value' => ['x', 'y']],
        ], ['source' => 'everblock']);

        $rows = $this->repository->listByForm(1, 'contact', null, null, 1);

        $this->assertCount(1, $rows);
        $this->assertSame('one', $rows[0]['fields'][0]['value']);
        $this->assertSame(['x', 'y'], $rows[0]['fields'][1]['value']);
        $this->assertSame('everblock', $rows[0]['consent']['source']);
        $this->assertArrayNotHasKey('data', $rows[0]);
    }
}
