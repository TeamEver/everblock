<?php

use Everblock\Tools\ContactForm\FormIdentity;
use PHPUnit\Framework\TestCase;

final class FormIdentityTest extends TestCase
{
    protected function setUp(): void
    {
        everblock_test_reset();
    }

    public function testNormalizeNameAcceptsValidAndDefaultsInvalid(): void
    {
        $this->assertSame('devis', FormIdentity::normalizeName('Devis'));
        $this->assertSame('a-b_1', FormIdentity::normalizeName('a-b_1'));
        $this->assertSame('default', FormIdentity::normalizeName('a b'));
        $this->assertSame('default', FormIdentity::normalizeName(''));
        $this->assertSame('default', FormIdentity::normalizeName(null));
        $this->assertSame('default', FormIdentity::normalizeName(str_repeat('a', 65)));
        $this->assertSame(str_repeat('a', 64), FormIdentity::normalizeName(str_repeat('a', 64)));
    }

    public function testNormalizeKeyRejectsReservedAndInvalid(): void
    {
        $this->assertSame('telephone', FormIdentity::normalizeKey('telephone'));
        $this->assertNull(FormIdentity::normalizeKey('token'));
        $this->assertNull(FormIdentity::normalizeKey('everform'));
        $this->assertNull(FormIdentity::normalizeKey('everconsent'));
        $this->assertNull(FormIdentity::normalizeKey('everHide'));
        $this->assertNull(FormIdentity::normalizeKey('Tel!'));
        $this->assertNull(FormIdentity::normalizeKey(''));
        $this->assertNull(FormIdentity::normalizeKey(null));
        $this->assertNull(FormIdentity::normalizeKey(str_repeat('a', 65)));
    }

    public function testKeyFromLabel(): void
    {
        $this->assertSame('votre_telephone', FormIdentity::keyFromLabel('Votre téléphone *'));
        $this->assertSame('field', FormIdentity::keyFromLabel('***'));
        $this->assertSame(64, strlen(FormIdentity::keyFromLabel(str_repeat('ab ', 40))));
    }

    /**
     * Key-level only: two inputs with the very same name never reach the server as two values (PHP
     * keeps the last). The renderer gives repeated unkeyed labels distinct names, see
     * FormShortcodeRenderTest::testRepeatedUnkeyedLabelsPostDistinctNames.
     */
    public function testRepeatedKeysGetSuffixed(): void
    {
        $this->assertSame(
            ['tel', 'tel_2', 'x', 'tel_3'],
            FormIdentity::uniqueKeys(['tel', 'tel', 'x', 'tel'])
        );
    }

    public function testSignedFormRoundTripAndForgery(): void
    {
        $signed = FormIdentity::signForm('devis', ['tel' => 'Téléphone « pro »', 'nom' => 'Nom'], 1);
        $this->assertSame(
            ['name' => 'devis', 'labels' => ['tel' => 'Téléphone « pro »', 'nom' => 'Nom']],
            FormIdentity::verifiedForm($signed, 1)
        );

        $default = ['name' => 'default', 'labels' => []];
        $this->assertSame($default, FormIdentity::verifiedForm($signed, 2));
        $this->assertSame($default, FormIdentity::verifiedForm(substr($signed, 0, -1) . 'x', 1));
        $this->assertSame($default, FormIdentity::verifiedForm('nodot', 1));
        $this->assertSame($default, FormIdentity::verifiedForm(null, 1));
        $this->assertSame($default, FormIdentity::verifiedForm('', 1));

        // Tampered payload with the original signature.
        [$payload, $signature] = explode('.', $signed);
        $forged = rtrim(strtr(base64_encode('{"n":"admin","l":{}}'), '+/', '-_'), '=') . '.' . $signature;
        $this->assertSame($default, FormIdentity::verifiedForm($forged, 1));

        // Validly signed but not JSON.
        $junk = rtrim(strtr(base64_encode('not json'), '+/', '-_'), '=');
        $junkSigned = $junk . '.' . \Everblock\Tools\Service\EverblockSignedToken::signValue('contact_form', $junk . '|1');
        $this->assertSame($default, FormIdentity::verifiedForm($junkSigned, 1));
    }

    public function testReservedKeyInjectedInLabelsIsIgnored(): void
    {
        $payload = rtrim(strtr(base64_encode('{"n":"devis","l":{"token":"x","tel":"Tel","Bad Key":"y"}}'), '+/', '-_'), '=');
        $posted = $payload . '.' . \Everblock\Tools\Service\EverblockSignedToken::signValue('contact_form', $payload . '|1');

        $this->assertSame(
            ['name' => 'devis', 'labels' => ['tel' => 'Tel']],
            FormIdentity::verifiedForm($posted, 1)
        );
    }

    public function testInvalidUtf8LabelStillRoundTripsTheName(): void
    {
        $signed = FormIdentity::signForm('devis', ['tel' => "Tel\xB1\xB1"], 1);
        $form = FormIdentity::verifiedForm($signed, 1);

        $this->assertSame('devis', $form['name']);
        $this->assertArrayHasKey('tel', $form['labels']);
    }

    public function testTechnicalFieldsAreReservedKeys(): void
    {
        foreach (FormIdentity::TECHNICAL_FIELDS as $field) {
            $this->assertContains($field, FormIdentity::RESERVED_KEYS);
        }
    }
}
