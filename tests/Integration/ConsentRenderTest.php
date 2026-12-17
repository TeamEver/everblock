<?php

use Everblock\Tools\ContactForm\FormIdentity;
use Everblock\Tools\Service\EverblockTools;
use PHPUnit\Framework\TestCase;

final class ConsentRenderTest extends TestCase
{
    /** @var Context */
    private $context;

    /** @var array<int, array<string, mixed>> */
    public $fields = [];

    protected function setUp(): void
    {
        everblock_test_reset();
        Hook::$outputs = [];
        Hook::$callback = null;
        Module::$activeModules = [];
        $this->fields = [];
        $this->context = Context::getContext();
        $this->context->shop = (object) ['id' => 1];
        $test = $this;
        $this->context->smarty = new class ($test) {
            private $test;
            private $field;

            public function __construct($test)
            {
                $this->test = $test;
            }

            public function assign($name, $value)
            {
                $this->field = $value;
            }

            public function fetch($path)
            {
                $this->test->fields[] = $this->field;

                return '<field type="' . $this->field['type'] . '">';
            }
        };
    }

    private function render(string $text): string
    {
        return EverblockTools::getFormShortcode($text, $this->context, new Everblock());
    }

    private function descriptor(string $html): ?array
    {
        preg_match('/name="everform" value="([^"]*)"/', $html, $matches);

        return FormIdentity::verifiedConsent(html_entity_decode($matches[1], ENT_QUOTES), 1);
    }

    public function testLabelGivesOwnCheckboxAndSignedDescriptor(): void
    {
        $html = $this->render('[evercontactform_open][evercontact type="consent" label="J\'accepte les <CGV>" required=true link="/content/2-cgv"][evercontactform_close]');

        $field = $this->fields[0];
        $this->assertSame('own', $field['consent_mode']);
        $this->assertSame('/content/2-cgv', $field['consent_link']);
        $this->assertTrue($field['required']);
        $this->assertSame(['label' => 'J\'accepte les <CGV>', 'required' => true, 'source' => 'everblock'], $this->descriptor($html));
    }

    public function testUnsafeLinkIsDropped(): void
    {
        $this->render('[evercontactform_open][evercontact type="consent" label="OK" link="javascript:alert(1)"][evercontactform_close]');

        $this->assertNull($this->fields[0]['consent_link']);
    }

    public function testWithoutLabelAndWithoutPsgdprUsesGenericLabel(): void
    {
        $html = $this->render('[evercontactform_open][evercontact type="consent" required=true][evercontactform_close]');

        $this->assertSame('own', $this->fields[0]['consent_mode']);
        $this->assertSame('I agree to the processing of my personal data.', $this->fields[0]['raw_label']);
        $this->assertSame(['label' => 'I agree to the processing of my personal data.', 'required' => true, 'source' => 'everblock'], $this->descriptor($html));
    }

    public function testWithoutLabelAndWithPsgdprRendersPsgdprHook(): void
    {
        Module::$activeModules = ['psgdpr'];
        Hook::$outputs['displayGDPRConsent'] = '<input name="psgdpr_consent_checkbox">';

        $html = $this->render('[evercontactform_open][evercontact type="consent"][evercontactform_close]');

        $field = $this->fields[0];
        $this->assertSame('psgdpr', $field['consent_mode']);
        $this->assertSame('<input name="psgdpr_consent_checkbox">', $field['consent_html']);
        $this->assertSame(['label' => '', 'required' => false, 'source' => 'psgdpr'], $this->descriptor($html));
    }

    public function testPsgdprHookWithoutOutputFallsBackToOwnCheckbox(): void
    {
        Module::$activeModules = ['psgdpr'];
        Hook::$outputs['displayGDPRConsent'] = '   ';

        $html = $this->render('[evercontactform_open][evercontact type="consent"][evercontactform_close]');

        $this->assertSame('own', $this->fields[0]['consent_mode']);
        $this->assertSame('everblock', $this->descriptor($html)['source']);
    }

    public function testLabelKeepsOwnCheckboxEvenWithPsgdpr(): void
    {
        Module::$activeModules = ['psgdpr'];
        Hook::$outputs['displayGDPRConsent'] = '<input name="psgdpr_consent_checkbox">';

        $html = $this->render('[evercontactform_open][evercontact type="consent" label="Mon texte"][evercontactform_close]');

        $this->assertSame('own', $this->fields[0]['consent_mode']);
        $this->assertSame(['label' => 'Mon texte', 'required' => false, 'source' => 'everblock'], $this->descriptor($html));
    }

    public function testOnlyFirstConsentFieldOfAFormIsRendered(): void
    {
        $html = $this->render('[evercontactform_open][evercontact type="consent" label="Premier"][evercontact type="consent" label="Second"][evercontactform_close]');

        $this->assertCount(1, $this->fields);
        $this->assertSame('Premier', $this->descriptor($html)['label']);
    }

    public function testFormWithoutConsentDeclaresNone(): void
    {
        $html = $this->render('[evercontactform_open][evercontactform_close]');

        $this->assertNull($this->descriptor($html));
    }

    /**
     * Smarty is not available in the test environment: the template is checked statically.
     */
    public function testFieldTemplateRendersConsentBranches(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__, 2) . '/views/templates/hook/contact_field.tpl');

        $this->assertStringContainsString("{elseif \$type == 'consent'}", $template);
        $this->assertStringContainsString('{if $field.consent_mode == \'psgdpr\'}{$field.consent_html nofilter}', $template);
        $this->assertMatchesRegularExpression('/<input type="checkbox"[^>]*name="everconsent"[^>]*value="1"/', $template);
        $this->assertStringContainsString('{$field.consent_link|escape:\'htmlall\':\'UTF-8\'}', $template);
        $this->assertStringContainsString('rel="noopener noreferrer"', $template);
    }
}
