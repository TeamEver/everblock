<?php

use Everblock\Tools\ContactForm\GdprBridge;
use Everblock\Tools\ContactForm\SubmissionRepository;
use PHPUnit\Framework\TestCase;

final class GdprBridgeTest extends TestCase
{
    private SubmissionRepository $repository;

    protected function setUp(): void
    {
        everblock_test_reset();
        $this->repository = new SubmissionRepository(everblock_test_connection(), 'ps_');
    }

    /**
     * @param string|array<int, string> $value
     */
    private function add(string $form, $value, int $shop = 1, ?array $consent = null, string $label = 'Email'): int
    {
        return $this->repository->insert($form, $shop, 1, 'https://shop.test/p', [
            ['key' => 'email', 'label' => $label, 'value' => $value],
            ['key' => 'msg', 'label' => 'Message', 'value' => 'Hello'],
        ], $consent);
    }

    private function rowCount(): int
    {
        return (int) everblock_test_connection()->fetchOne('SELECT COUNT(*) FROM ps_everblock_form_submission');
    }

    public function testDeleteByEmailIsExactAndCaseInsensitive(): void
    {
        $this->add('a', 'Jean@Ex.com');
        $this->add('b', 'jean@ex.com', 2);
        $keptSuperstring = $this->add('a', 'bjean@ex.com');
        $keptSuffix = $this->add('a', 'jean@ex.com.fr');
        $keptNoAddress = $this->repository->insert('a', 1, 1, '', [['key' => 'msg', 'label' => 'Message', 'value' => 'no address']], null);

        $this->assertSame(2, $this->repository->deleteByEmail('jean@ex.com'));

        $left = everblock_test_connection()->fetchFirstColumn('SELECT id_everblock_form_submission FROM ps_everblock_form_submission ORDER BY 1');
        $this->assertSame([$keptSuperstring, $keptSuffix, $keptNoAddress], array_map('intval', $left));
    }

    public function testFindByEmailMatchesArrayValues(): void
    {
        $listed = $this->add('a', ['x@ex.com', 'Jean@ex.com']);
        $this->add('a', ['x@ex.com', 'bjean@ex.com']);

        $found = $this->repository->findByEmail('JEAN@ex.com');

        $this->assertCount(1, $found);
        $this->assertSame($listed, (int) $found[0]['id_everblock_form_submission']);
        $this->assertSame('Jean@ex.com', $found[0]['fields'][0]['value'][1]);
    }

    public function testFindByEmailEscapesLikeWildcards(): void
    {
        $this->add('a', 'axb@ex.com');
        $wanted = $this->add('a', 'a_b@ex.com');
        $this->add('a', 'ab@ex.com');

        $found = $this->repository->findByEmail('a_b@ex.com');
        $this->assertSame([$wanted], array_map(static fn (array $row): int => (int) $row['id_everblock_form_submission'], $found));
        $this->assertSame([], $this->repository->findByEmail('%@ex.com'));
        $this->assertSame(0, $this->repository->deleteByEmail('%'));
        $this->assertSame(3, $this->rowCount());
    }

    public function testFindByEmailMatchesJsonEscapedAndUnicodeAddresses(): void
    {
        $slash = $this->add('a', 'a/b@ex.com');
        $accent = $this->add('a', 'josé@ex.com');

        $this->assertCount(1, $this->repository->findByEmail('a/b@ex.com'));
        $this->assertSame($slash, (int) $this->repository->findByEmail('A/B@ex.com')[0]['id_everblock_form_submission']);
        $this->assertSame($accent, (int) $this->repository->findByEmail('JOSÉ@ex.com')[0]['id_everblock_form_submission']);
    }

    public function testEmptyEmailFindsAndDeletesNothing(): void
    {
        $this->add('a', '');
        $this->assertSame([], $this->repository->findByEmail(''));
        $this->assertSame(0, $this->repository->deleteByEmail('  '));
        $this->assertSame(1, $this->rowCount());
    }

    public function testBridgeDeleteReturnsJsonTrueAndDeletes(): void
    {
        $this->add('a', 'jean@ex.com');
        $keep = $this->add('a', 'paul@ex.com');

        $result = (new GdprBridge($this->repository))->delete(['email' => 'jean@ex.com', 'firstname' => 'Jean']);

        $this->assertSame('true', $result);
        $this->assertSame(1, $this->rowCount());
        $this->assertCount(1, $this->repository->findByEmail('paul@ex.com'));
        $this->assertSame($keep, (int) $this->repository->findByEmail('paul@ex.com')[0]['id_everblock_form_submission']);
    }

    public function testBridgeDeleteWithEmptyEmailDeletesNothing(): void
    {
        $this->add('a', 'jean@ex.com');
        $bridge = new GdprBridge($this->repository);

        $this->assertSame('true', $bridge->delete(['email' => '']));
        $this->assertSame('true', $bridge->delete([]));
        $this->assertSame('true', $bridge->delete('not-an-email'));
        $this->assertSame('true', $bridge->delete(null));
        $this->assertSame(1, $this->rowCount());
        $this->assertSame('[]', $bridge->export(['email' => '']));
        $this->assertSame('[]', $bridge->export('%'));
    }

    public function testBridgeDeleteReturnsErrorMessageAsJsonOnException(): void
    {
        everblock_test_connection()->executeStatement('DROP TABLE ps_everblock_form_submission');
        try {
            $result = (new GdprBridge($this->repository))->delete('jean@ex.com');
        } finally {
            everblock_test_create_schema();
        }

        $this->assertIsString(json_decode($result, true));
        $this->assertStringContainsString('everblock_form_submission', json_decode($result, true));
    }

    public function testBridgeExportReturnsErrorMessageAsJsonOnException(): void
    {
        everblock_test_connection()->executeStatement('DROP TABLE ps_everblock_form_submission');
        try {
            $result = (new GdprBridge($this->repository))->export('jean@ex.com');
        } finally {
            everblock_test_create_schema();
        }

        $this->assertIsString(json_decode($result, true));
        $this->assertStringContainsString('everblock_form_submission', json_decode($result, true));
    }

    public function testBridgeExportReturnsSubmissionsAsJson(): void
    {
        $consent = ['source' => 'everblock', 'label' => 'I agree', 'lang' => 'fr', 'date' => '2026-12-16 10:00:00'];
        $id = $this->add('devis', 'jean@ex.com', 1, $consent);
        $this->add('devis', 'other@ex.com');

        $decoded = json_decode((new GdprBridge($this->repository))->export(['email' => 'JEAN@ex.com']), true);

        $row = $this->repository->find($id, 1);
        $this->assertSame([[
            'form' => 'devis',
            'date' => $row['date_add'],
            'page' => 'https://shop.test/p',
            'fields' => "Email: jean@ex.com\nMessage: Hello",
            'consent' => '2026-12-16 10:00:00 (everblock) I agree',
        ]], $decoded);
    }

    public function testBridgeExportKeepsRepeatedLabelsAndEmptyConsent(): void
    {
        $this->repository->insert('a', 1, 1, '', [
            ['key' => 'tel', 'label' => 'Phone', 'value' => 'jean@ex.com'],
            ['key' => 'tel_2', 'label' => 'Phone', 'value' => '0102'],
        ], null);

        $decoded = json_decode((new GdprBridge($this->repository))->export('jean@ex.com'), true);

        $this->assertSame("Phone: jean@ex.com\nPhone: 0102", $decoded[0]['fields']);
        $this->assertSame('', $decoded[0]['consent']);
    }

    public function testBridgeExportRowsAreFlatScalarCells(): void
    {
        $this->repository->insert('multi', 1, 1, 'https://shop.test/x', [
            ['key' => 'email', 'label' => 'Email', 'value' => 'jean@ex.com'],
            ['key' => 'choix', 'label' => 'Choix', 'value' => ['a', 'b']],
        ], ['source' => 'psgdpr', 'label' => '', 'lang' => 'fr', 'date' => '2026-12-16 10:00:00']);

        $decoded = json_decode((new GdprBridge($this->repository))->export('jean@ex.com'), true);

        $this->assertSame("Email: jean@ex.com\nChoix: a, b", $decoded[0]['fields']);
        $this->assertSame('2026-12-16 10:00:00 (psgdpr)', $decoded[0]['consent']);
        foreach ($decoded[0] as $cell) {
            $this->assertIsString($cell);
        }
    }

    public function testBridgeAcceptsCustomerArrayOrString(): void
    {
        $this->add('a', 'jean@ex.com');
        $bridge = new GdprBridge($this->repository);

        $this->assertCount(1, json_decode($bridge->export('jean@ex.com'), true));
        $this->assertCount(1, json_decode($bridge->export(['email' => ' jean@ex.com ']), true));
        $this->assertCount(1, json_decode($bridge->export((object) ['email' => 'jean@ex.com']), true));
        $this->assertSame('true', $bridge->delete('jean@ex.com'));
        $this->assertSame(0, $this->rowCount());
    }
}
