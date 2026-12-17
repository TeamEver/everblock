<?php

use Everblock\Tools\ContactForm\SubmissionRecorder;
use Everblock\Tools\ContactForm\SubmissionRepository;
use PHPUnit\Framework\TestCase;

final class SubmissionRecorderTest extends TestCase
{
    private SubmissionRepository $repository;

    protected function setUp(): void
    {
        everblock_test_reset();
        PrestaShopLogger::$logs = [];
        $this->repository = new SubmissionRepository(everblock_test_connection(), 'ps_');
    }

    private function recorder(string $store = '1'): SubmissionRecorder
    {
        return new SubmissionRecorder($this->repository, static fn (string $key): string => $key === 'EVERBLOCK_FORM_STORE' ? $store : '');
    }

    private function rowCount(): int
    {
        return (int) everblock_test_connection()->fetchOne('SELECT COUNT(*) FROM ps_everblock_form_submission');
    }

    public function testBuildFieldsExcludesTechnicalAndReservedValues(): void
    {
        $posted = [
            'token' => 'abc', 'everHide' => 'x::y', 'submit' => '1', 'action' => 'a', 'fc' => 'module',
            'module' => 'everblock', 'controller' => 'contact', 'isolang' => 'fr', 'id_lang' => '1', 'ajax' => '1',
            'everform' => 'sig', 'everform_ts' => '123.sig', 'ever_website' => '', 'everconsent' => '1',
            'Votre_téléphone' => '0102',
            'email' => 'a@b.c',
        ];

        $fields = SubmissionRecorder::buildFields($posted, ['email' => 'Adresse e-mail'], []);

        $this->assertSame([
            ['key' => 'votre_telephone', 'label' => 'Votre téléphone', 'value' => '0102'],
            ['key' => 'email', 'label' => 'Adresse e-mail', 'value' => 'a@b.c'],
        ], $fields);
        $this->assertStringNotContainsString('abc', json_encode($fields));
    }

    public function testBuildFieldsDropsThirdPartyCaptchaTokens(): void
    {
        $fields = SubmissionRecorder::buildFields([
            'g-recaptcha-response' => 'tok1', 'h-captcha-response' => 'tok2', 'cf-turnstile-response' => 'tok3', 'nom' => 'Jean',
        ], [], []);

        $this->assertSame(['nom'], array_column($fields, 'key'));
        $this->assertStringNotContainsString('tok', (string) json_encode($fields));
    }

    public function testBuildFieldsKeepsArraysForMultipleValues(): void
    {
        $fields = SubmissionRecorder::buildFields(
            ['choix' => ['a', 'b'], 'nested' => ['x' => ['y' => 'z']], 'Téléphone' => '1', 'Téléphone_' => '2'],  // same derived key: uniqueKeys suffixes it
            ['choix' => 'Vos choix'],
            ['devis.pdf', 'photo.png']
        );

        $this->assertSame(['a', 'b'], $fields[0]['value']);
        $this->assertSame('Vos choix', $fields[0]['label']);
        $this->assertSame(['z'], $fields[1]['value']);
        $this->assertSame(['telephone', 'telephone_2', 'attachments'], array_slice(array_column($fields, 'key'), 2));
        $this->assertSame(['devis.pdf', 'photo.png'], $fields[4]['value']);
        $this->assertSame('Attachments', $fields[4]['label']);
        $this->assertCount(5, $fields);
    }

    public function testBuildFieldsSuffixesKeyCollidingWithAttachments(): void
    {
        $fields = SubmissionRecorder::buildFields(['attachments' => 'mine'], [], ['a.pdf']);

        $this->assertSame(['attachments', 'attachments_2'], array_column($fields, 'key'));
    }

    public function testPageUrlFromRefererKeepsSameHostOnly(): void
    {
        $hosts = ['shop.test', 'ssl.shop.test'];

        $this->assertSame('https://shop.test/a?b=1', SubmissionRecorder::pageUrlFromReferer('https://shop.test/a?b=1#frag', $hosts));
        $this->assertSame('https://SSL.shop.test/', SubmissionRecorder::pageUrlFromReferer('https://SSL.shop.test/', $hosts));
        $this->assertSame('', SubmissionRecorder::pageUrlFromReferer('https://evil.test/', $hosts));
        $this->assertSame('', SubmissionRecorder::pageUrlFromReferer('https://shop.test.evil.test/', $hosts));
        $this->assertSame('', SubmissionRecorder::pageUrlFromReferer('javascript://shop.test/%0Aalert(1)', $hosts));
        $this->assertSame('', SubmissionRecorder::pageUrlFromReferer('', $hosts));
        $this->assertSame('', SubmissionRecorder::pageUrlFromReferer(null, $hosts));
    }

    public function testPageUrlFromRefererIgnoresPortOnBothSides(): void
    {
        $this->assertSame('https://shop.test:8443/a', SubmissionRecorder::pageUrlFromReferer('https://shop.test:8443/a', ['shop.test']));
        $this->assertSame('https://shop.test/a', SubmissionRecorder::pageUrlFromReferer('https://shop.test/a', ['shop.test:8080']));
        $this->assertSame('', SubmissionRecorder::pageUrlFromReferer('https://evil.test:80/a', ['shop.test:80']));
    }

    public function testRecordDoesNothingWhenStorageDisabled(): void
    {
        $this->assertNull($this->recorder('0')->record('contact', 1, 1, '', [['key' => 'a', 'label' => 'A', 'value' => 'b']]));
        $this->assertSame(0, $this->rowCount());
    }

    public function testRecordStoresAndMarksMailSent(): void
    {
        $recorder = $this->recorder();
        $id = $recorder->record('contact', 1, 2, 'https://shop.test/', [['key' => 'a', 'label' => 'A', 'value' => 'b']]);

        $this->assertIsInt($id);
        $this->assertSame(0, (int) $this->repository->find($id, 1)['mail_sent']);
        $recorder->markMailSent($id, true);
        $this->assertSame(1, (int) $this->repository->find($id, 1)['mail_sent']);
        $recorder->markMailSent(null, true);
    }

    public function testRecordFailureNeverThrows(): void
    {
        // Valeur non encodable en JSON (NAN) : l'insertion echoue, l'envoi doit continuer.
        $id = $this->recorder()->record('contact', 1, 1, '', [['key' => 'a', 'label' => 'A', 'value' => NAN]]);

        $this->assertNull($id);
        $this->assertSame(0, $this->rowCount());
        $this->assertNotEmpty(PrestaShopLogger::$logs);
        $this->assertSame(3, PrestaShopLogger::$logs[0][1]);
    }

    public function testRecordWithMissingTableReturnsNullAndMarkMailSentNeverThrows(): void
    {
        $connection = everblock_test_connection();
        $connection->executeStatement('DROP TABLE ps_everblock_form_submission');
        try {
            $recorder = $this->recorder();
            $this->assertNull($recorder->record('contact', 1, 1, '', [['key' => 'a', 'label' => 'A', 'value' => 'b']]));
            $recorder->markMailSent(5, true);
            $this->assertNotEmpty(PrestaShopLogger::$logs);
        } finally {
            $connection->executeStatement(everblock_form_submission_table_sql());
        }
        $this->assertSame(0, $this->rowCount());
    }
}
