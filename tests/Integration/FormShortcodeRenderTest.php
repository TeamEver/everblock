<?php

use Everblock\Tools\ContactForm\FormIdentity;
use Everblock\Tools\Service\EverblockTools;
use PHPUnit\Framework\TestCase;

final class FormShortcodeRenderTest extends TestCase
{
    /** @var Context */
    private $context;

    protected function setUp(): void
    {
        everblock_test_reset();
        Hook::$outputs = [];
        $this->context = Context::getContext();
        $this->context->shop = (object) ['id' => 1];
        // The real field template is a Smarty file; here a fake renders what the template receives.
        $this->context->smarty = new class () {
            private $field;

            public function assign($name, $value)
            {
                $this->field = $value;
            }

            public function fetch($path)
            {
                return '<field label="' . $this->field['label'] . '" name="' . $this->field['input_name'] . '">';
            }
        };
    }

    private function render(string $text): string
    {
        return EverblockTools::getFormShortcode($text, $this->context, new Everblock());
    }

    /**
     * @return array{name: string, labels: array<string, string>}[]
     */
    private function identities(string $html): array
    {
        preg_match_all('/name="everform" value="([^"]*)"/', $html, $matches);

        return array_map(function ($value) {
            return FormIdentity::verifiedForm(html_entity_decode($value, ENT_QUOTES), 1);
        }, $matches[1]);
    }

    public function testFormWithoutAttributeKeepsMarkupAndGetsDefaultIdentity(): void
    {
        $html = $this->render('[evercontactform_open][evercontact type="text" label="Nom"][evercontactform_close]');

        $this->assertStringStartsWith('<div class="container"><form method="POST" enctype="multipart/form-data" class="evercontactform" action="#">', $html);
        $this->assertStringContainsString('<field label="Nom" name="Nom">', $html);
        $this->assertStringEndsWith('<input type="hidden" name="token" value="test-token"></form></div>', $html);
        $this->assertSame([['name' => 'default', 'labels' => []]], $this->identities($html));
    }

    public function testOpenTagAcceptsNameAndFieldKeysAreCollected(): void
    {
        $html = $this->render('[evercontactform_open name="Devis"][evercontact type="text" label="Votre nom" key="nom"][evercontact type="text" label="Autre"][evercontactform_close]');

        $this->assertStringContainsString('<field label="Votre nom" name="nom">', $html);
        $this->assertStringContainsString('<field label="Autre" name="Autre">', $html);
        $this->assertSame([['name' => 'devis', 'labels' => ['nom' => 'Votre nom']]], $this->identities($html));
    }

    public function testInvalidNameFallsBackToDefault(): void
    {
        $html = $this->render('[evercontactform_open name="a b"][evercontactform_close]');

        $this->assertSame([['name' => 'default', 'labels' => []]], $this->identities($html));
    }

    public function testInvalidOrReservedKeyIsIgnored(): void
    {
        $html = $this->render('[evercontactform_open][evercontact type="text" label="A" key="token"][evercontact type="text" label="B" key="Bad Key"][evercontact type="text" label="C" key="everconsent"][evercontactform_close]');

        $this->assertStringContainsString('<field label="A" name="A">', $html);
        $this->assertStringContainsString('<field label="B" name="B">', $html);
        $this->assertStringContainsString('<field label="C" name="C">', $html);
        $this->assertSame([['name' => 'default', 'labels' => []]], $this->identities($html));
    }

    public function testRepeatedKeyIsHonouredOnlyForFirstField(): void
    {
        $html = $this->render('[evercontactform_open][evercontact type="text" label="Tel 1" key="tel"][evercontact type="text" label="Tel 2" key="tel"][evercontactform_close]');

        $this->assertStringContainsString('<field label="Tel 1" name="tel">', $html);
        $this->assertStringContainsString('<field label="Tel 2" name="Tel 2">', $html);
        $this->assertSame([['name' => 'default', 'labels' => ['tel' => 'Tel 1']]], $this->identities($html));
    }

    public function testEachFormOfAPageGetsItsOwnNameAndMap(): void
    {
        $html = $this->render('[evercontactform_open name="a"][evercontact type="text" label="Un" key="un"][evercontactform_close] texte [evercontactform_open name="b"][evercontact type="text" label="Deux" key="un"][evercontactform_close] [evercontactform_open][evercontact type="text" label="Trois"][evercontactform_close]');

        $this->assertSame([
            ['name' => 'a', 'labels' => ['un' => 'Un']],
            ['name' => 'b', 'labels' => ['un' => 'Deux']],
            ['name' => 'default', 'labels' => []],
        ], $this->identities($html));
    }

    public function testAntiSpamHookOutputPrecedesTechnicalFields(): void
    {
        Hook::$outputs['displayEverblockContactForm'] = '<input name="guard">';
        $html = $this->render('[evercontactform_open][evercontactform_close]');

        $this->assertStringContainsString('<input name="guard"><input type="hidden" name="everform"', $html);
    }

    /**
     * Smarty is not available in the test environment: the template is checked statically.
     */
    public function testFieldTemplatePostsUnderInputNameWithLabelFallback(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__, 2) . '/views/templates/hook/contact_field.tpl');

        $this->assertStringContainsString('{assign var="inputName" value=$field.input_name|default:$field.label}', $template);
        $this->assertStringNotContainsString('name="{$label}', $template);
        $this->assertSame(7, preg_match_all('/name="\{\$inputName\}(\[\])?"/', $template));
    }

    public function testKeyOnNonPostingFieldTypesIsIgnored(): void
    {
        $html = $this->render('[evercontactform_open][evercontact type="hidden" label="H" key="h"][evercontact type="submit" label="Go" key="go"][evercontact type="text" label="T" key="t"][evercontactform_close]');

        $this->assertStringContainsString('<field label="H" name="H">', $html);
        $this->assertStringContainsString('<field label="Go" name="Go">', $html);
        $this->assertSame([['name' => 'default', 'labels' => ['t' => 'T']]], $this->identities($html));
    }

    public function testHookRenderingAnotherFormDoesNotClobberCurrentForm(): void
    {
        Hook::$callback = function () {
            Hook::$callback = null;

            return $this->render('[evercontactform_open name="inner"][evercontactform_close]');
        };
        $html = $this->render('[evercontactform_open name="outer"][evercontact type="text" label="A" key="a"][evercontactform_close]');
        Hook::$callback = null;

        $identities = $this->identities($html);
        $this->assertSame(['name' => 'outer', 'labels' => ['a' => 'A']], end($identities));
    }

    public function testRepeatedUnkeyedLabelsPostDistinctNames(): void
    {
        $html = $this->render(
            '[evercontactform_open][evercontact type="tel" label="Téléphone"][evercontact type="tel" label="Téléphone"]'
            . '[evercontact type="text" label="Nom"][evercontact type="tel" label="Téléphone"][evercontactform_close]'
        );

        $this->assertStringContainsString('<field label="Téléphone" name="Téléphone">', $html);
        $this->assertStringContainsString('<field label="Téléphone" name="Téléphone 2">', $html);
        $this->assertStringContainsString('<field label="Téléphone" name="Téléphone 3">', $html);
        $this->assertStringContainsString('<field label="Nom" name="Nom">', $html);

        // What the browser posts, once PHP has turned spaces into underscores.
        $fields = \Everblock\Tools\ContactForm\SubmissionRecorder::buildFields(
            ['Téléphone' => '0102', 'Téléphone_2' => '0304', 'Téléphone_3' => '0506', 'Nom' => 'Jean'],
            [],
            []
        );
        $this->assertSame(['telephone', 'telephone_2', 'telephone_3', 'nom'], array_column($fields, 'key'));
        $this->assertSame(['0102', '0304', '0506', 'Jean'], array_column($fields, 'value'));
        $this->assertSame(['Téléphone', 'Téléphone 2', 'Téléphone 3', 'Nom'], array_column($fields, 'label'));
    }

    public function testRepeatedLabelStateIsPerFormAndKeyedFieldsAreUntouched(): void
    {
        $html = $this->render(
            '[evercontactform_open][evercontact type="text" label="A" key="a"][evercontact type="text" label="A" key="b"]'
            . '[evercontact type="text" label="A"][evercontactform_close]'
            . '[evercontactform_open][evercontact type="text" label="A"][evercontactform_close]'
        );

        $this->assertSame(2, substr_count($html, 'name="A"'), 'one per form: the state is per form');
        $this->assertStringContainsString('name="a"', $html);
        $this->assertStringContainsString('name="b"', $html);
        $this->assertStringNotContainsString('name="A 2"', $html);
    }

    public function testCloseEmitsHoneypotAndSignedTimestampBeforeHookOutput(): void
    {
        Configuration::updateValue('EVERBLOCK_FORM_HONEYPOT', '1');
        Configuration::updateValue('EVERBLOCK_FORM_MIN_DELAY', '1');
        Hook::$outputs['displayEverblockContactForm'] = '<hook-output>';

        $html = $this->render('[evercontactform_open][evercontactform_close]');

        $this->assertMatchesRegularExpression('/<div class="everform-hp" aria-hidden="true" style="[^"]*">.*name="ever_website".*tabindex="-1".*autocomplete="off".*data-lpignore="true" data-1p-ignore/', $html);
        // Invisible even when the module stylesheet is off (EVERBLOCK_LOAD_FRONT_CSS=0).
        $this->assertStringContainsString(
            'style="position:absolute!important;left:-10000px!important;top:auto;width:1px;height:1px;overflow:hidden"',
            $html
        );
        $this->assertStringContainsString('Leave this field empty', $html);
        $this->assertStringNotContainsString('Website', $html);
        $this->assertStringNotContainsString('type="url"', $html);
        $this->assertSame(1, preg_match('/name="everform_ts" value="(\d+)::([0-9a-f]{64})"/', $html, $m));
        $this->assertTrue(\Everblock\Tools\Service\EverblockSignedToken::verifyValue('contact_form_ts', $m[1], $m[2]));
        $this->assertLessThan(strpos($html, '<hook-output>'), strpos($html, 'ever_website'));
        $this->assertLessThan(strpos($html, '<hook-output>'), strpos($html, 'everform_ts'));
        $this->assertLessThan(strpos($html, 'name="everform" value'), strpos($html, '<hook-output>'));
    }

    public function testCloseEmitsNoAntiSpamFieldWhenSettingsAreOff(): void
    {
        Configuration::updateValue('EVERBLOCK_FORM_HONEYPOT', '0');
        Configuration::updateValue('EVERBLOCK_FORM_MIN_DELAY', '0');

        $html = $this->render('[evercontactform_open][evercontactform_close]');

        $this->assertStringNotContainsString('ever_website', $html);
        $this->assertStringNotContainsString('everform_ts', $html);
    }
}
