<?php

use Everblock\Tools\ContactForm\ConsentCapture;
use Everblock\Tools\ContactForm\FormIdentity;
use Everblock\Tools\ContactForm\SubmissionRecorder;
use PHPUnit\Framework\TestCase;

final class ConsentCaptureTest extends TestCase
{
    private const NOW = '2026-12-16 10:00:00';

    private function own(bool $required = true, string $label = 'I agree'): array
    {
        return ['label' => $label, 'required' => $required, 'source' => 'everblock'];
    }

    public function testModeIsOwnWithLabelOrWithoutPsgdpr(): void
    {
        $this->assertSame('own', ConsentCapture::mode('I agree', true));
        $this->assertSame('own', ConsentCapture::mode('I agree', false));
        $this->assertSame('own', ConsentCapture::mode('', false));
        $this->assertSame('psgdpr', ConsentCapture::mode('', true));
        $this->assertSame('own', ConsentCapture::mode('   ', false));
        $this->assertSame('psgdpr', ConsentCapture::mode('   ', true));
    }

    public function testNoDeclaredConsentCapturesNothing(): void
    {
        $this->assertSame(['refused' => false, 'consent' => null], ConsentCapture::capture(['everconsent' => '1'], null, 'fr', self::NOW));
    }

    public function testRequiredOwnConsentUncheckedIsRefused(): void
    {
        foreach ([[], ['everconsent' => ''], ['everconsent' => '0'], ['everconsent' => ['1']]] as $posted) {
            $this->assertSame(['refused' => true, 'consent' => null], ConsentCapture::capture($posted, $this->own(), 'fr', self::NOW));
        }
    }

    public function testCheckedOwnConsentStoresDeclaredLabelNotPostedOne(): void
    {
        $result = ConsentCapture::capture(['everconsent' => '1', 'label' => 'forged'], $this->own(true, 'J\'accepte'), 'fr', self::NOW);

        $this->assertSame([
            'refused' => false,
            'consent' => ['source' => 'everblock', 'label' => 'J\'accepte', 'lang' => 'fr', 'date' => self::NOW],
        ], $result);
    }

    public function testOptionalOwnConsentUncheckedStoresNothing(): void
    {
        $this->assertSame(['refused' => false, 'consent' => null], ConsentCapture::capture([], $this->own(false), 'fr', self::NOW));
    }

    public function testPsgdprConsentIsStoredOnlyWhenACheckboxIsPostedChecked(): void
    {
        $declared = ['label' => '', 'required' => false, 'source' => 'psgdpr'];
        $stored = ['refused' => false, 'consent' => ['source' => 'psgdpr', 'label' => '', 'lang' => 'en', 'date' => self::NOW]];

        $this->assertSame($stored, ConsentCapture::capture(['psgdpr_consent_checkbox' => '1'], $declared, 'en', self::NOW));
        $this->assertSame($stored, ConsentCapture::capture(['psgdpr_consent_checkbox_12' => 'on'], $declared, 'en', self::NOW));
    }

    public function testPsgdprWithoutCheckedCheckboxGivesNoConsentAndNeverRefuses(): void
    {
        $declared = ['label' => '', 'required' => true, 'source' => 'psgdpr'];
        $none = ['refused' => false, 'consent' => null];

        $this->assertSame($none, ConsentCapture::capture([], $declared, 'en', self::NOW));
        $this->assertSame($none, ConsentCapture::capture(['psgdpr_consent_checkbox' => ''], $declared, 'en', self::NOW));
        $this->assertSame($none, ConsentCapture::capture(['psgdpr_consent_checkbox' => '0'], $declared, 'en', self::NOW));
        $this->assertSame($none, ConsentCapture::capture(['x_psgdpr_consent_checkbox' => '1', 'name' => 'Jean'], $declared, 'en', self::NOW));
    }

    public function testPsgdprFieldsAreRecognisedByPrefixAndRemoved(): void
    {
        $posted = ['name' => 'Jean', 'psgdpr_consent_checkbox' => '1', 'psgdpr_consent_checkbox_12' => 'on', 'x_psgdpr_consent_checkbox' => 'keep'];

        $this->assertSame(['psgdpr_consent_checkbox', 'psgdpr_consent_checkbox_12'], ConsentCapture::psgdprFields($posted));
        $this->assertSame(['name' => 'Jean', 'x_psgdpr_consent_checkbox' => 'keep'], ConsentCapture::withoutPsgdprFields($posted));
    }

    public function testStoredFieldsNeverContainConsentCheckboxes(): void
    {
        $fields = SubmissionRecorder::buildFields(
            ['name' => 'Jean', 'everconsent' => '1', 'psgdpr_consent_checkbox' => '1', 'psgdpr_consent_checkbox_3' => '1'],
            [],
            []
        );

        $this->assertSame(['name'], array_column($fields, 'key'));
    }

    public function testConsentDescriptorRoundTripsThroughSignedFormField(): void
    {
        $descriptor = ['label' => 'J\'accepte <b>', 'required' => true, 'source' => 'everblock'];
        $posted = FormIdentity::signForm('devis', ['a' => 'A'], 1, $descriptor);

        $this->assertSame($descriptor, FormIdentity::verifiedConsent($posted, 1));
        $this->assertSame(['name' => 'devis', 'labels' => ['a' => 'A']], FormIdentity::verifiedForm($posted, 1));
    }

    public function testFormWithoutConsentOrOldPayloadDeclaresNoConsent(): void
    {
        $this->assertNull(FormIdentity::verifiedConsent(FormIdentity::signForm('devis', [], 1), 1));
        $this->assertNull(FormIdentity::verifiedConsent(null, 1));
        $this->assertNull(FormIdentity::verifiedConsent('garbage', 1));
    }

    public function testForgedOrOtherShopConsentDescriptorIsIgnored(): void
    {
        $posted = FormIdentity::signForm('devis', [], 1, ['label' => 'x', 'required' => false, 'source' => 'everblock']);
        [$payload] = explode('.', $posted);
        $forgedPayload = rtrim(strtr(base64_encode((string) json_encode(['n' => 'devis', 'l' => new stdClass(), 'c' => ['label' => 'x', 'required' => false, 'source' => 'psgdpr']])), '+/', '-_'), '=');

        $this->assertNull(FormIdentity::verifiedConsent($forgedPayload . '.' . explode('.', $posted)[1], 1));
        $this->assertNull(FormIdentity::verifiedConsent($posted, 2));
    }

    public function testInvalidDescriptorSourceIsDropped(): void
    {
        $posted = FormIdentity::signForm('devis', [], 1, ['label' => 'x', 'required' => true, 'source' => 'other']);

        $this->assertNull(FormIdentity::verifiedConsent($posted, 1));
    }

    public function testSafeLinkAcceptsRelativeAndHttpOnly(): void
    {
        $this->assertSame('/content/2-mentions-legales', ConsentCapture::safeLink('/content/2-mentions-legales'));
        $this->assertSame('https://ex.com/p?a=1', ConsentCapture::safeLink('https://ex.com/p?a=1'));
        $this->assertNull(ConsentCapture::safeLink('//evil.test/x'));
        $this->assertNull(ConsentCapture::safeLink('javascript:alert(1)'));
        $this->assertNull(ConsentCapture::safeLink('data:text/html,x'));
        $this->assertNull(ConsentCapture::safeLink('mentions'));
        $this->assertNull(ConsentCapture::safeLink(''));
        $this->assertNull(ConsentCapture::safeLink(null));
    }
}
