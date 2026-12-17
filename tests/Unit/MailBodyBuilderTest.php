<?php

use Everblock\Tools\ContactForm\MailBodyBuilder;
use PHPUnit\Framework\TestCase;

final class MailBodyBuilderTest extends TestCase
{
    public function testTechnicalConsentAndCaptchaFieldsAreExcluded(): void
    {
        $body = MailBodyBuilder::build([
            'token' => 't', 'everHide' => 'x', 'submit' => '1', 'action' => 'a', 'fc' => 'module', 'module' => 'everblock',
            'controller' => 'contact', 'isolang' => 'fr', 'id_lang' => '1', 'ajax' => '1',
            'everform' => 'sig', 'everform_ts' => '1::s', 'ever_website' => '', 'everconsent' => '1',
            'psgdpr_consent_checkbox' => '1', 'psgdpr_consent_checkbox_4' => '1',
            'g-recaptcha-response' => 'a', 'h-captcha-response' => 'b', 'cf-turnstile-response' => 'c',
            'Nom' => 'Jean',
        ]);

        $this->assertSame('<p><strong>Nom:</strong> Jean</p>', $body);
    }

    public function testKeyedFieldUsesVerifiedLabelAndUnkeyedKeepsLegacyOutput(): void
    {
        $body = MailBodyBuilder::build(
            ['tel' => '0102', 'Votre_nom' => 'Jean', 'tel_x' => '1'],
            ['tel' => 'Téléphone <pro>']
        );

        $this->assertSame(
            '<p><strong>Téléphone &lt;pro&gt;:</strong> 0102</p>'
            . '<p><strong>Votre nom:</strong> Jean</p>'
            . '<p><strong>tel x:</strong> 1</p>',
            $body
        );
    }

    public function testUnkeyedOutputIsByteIdenticalToLegacyRendering(): void
    {
        $posted = ['Votre_nom' => 'Jean "J" <b>', 'choix' => ['a', '<i>b</i>'], 'a&b' => 'x'];
        $legacy = '';
        foreach ($posted as $key => $value) {
            $key = htmlspecialchars(str_replace('_', ' ', $key));
            if (is_array($value)) {
                $legacy .= '<p><strong>' . $key . ':</strong><br>';
                array_walk_recursive($value, function ($item) use (&$legacy) {
                    $legacy .= '  - ' . htmlspecialchars((string) $item) . '<br>';
                });
                $legacy .= '</p>';
            } else {
                $legacy .= '<p><strong>' . $key . ':</strong> ' . htmlspecialchars((string) $value) . '</p>';
            }
        }

        $this->assertSame($legacy, MailBodyBuilder::build($posted));
        $this->assertSame($legacy, MailBodyBuilder::build($posted, ['other' => 'Label']));
    }

    public function testNestedArraysAreEscaped(): void
    {
        $body = MailBodyBuilder::build(['a' => ['b' => ['c' => '<script>x</script>'], 'd' => 'y']]);

        $this->assertSame('<p><strong>a:</strong><br>  - &lt;script&gt;x&lt;/script&gt;<br>  - y<br></p>', $body);
    }
}
