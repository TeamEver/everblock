<?php

use PHPUnit\Framework\TestCase;

/**
 * The admin controller needs the Symfony kernel (not runnable here): these checks read its source.
 */
final class EverblockFormControllerSourceTest extends TestCase
{
    private string $source;

    protected function setUp(): void
    {
        $this->source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Controller/Admin/EverblockFormController.php');
    }

    public function testEveryActionEnsuresTheStorageFirst(): void
    {
        $count = preg_match_all('/public function (\w+Action)\([^)]*\): \w+\s*\{\s*(\$ready = )?\$this->ensureStorage\(\);/', $this->source, $matches);

        $this->assertSame(preg_match_all('/public function \w+Action\(/', $this->source), $count);
        $this->assertGreaterThanOrEqual(6, $count);
    }

    public function testFormsScreenPurgesSubmissionsAndThrottleWindowsThroughTheSharedPurge(): void
    {
        $this->assertStringContainsString('EverblockTools::purgeFormSubmissions()', $this->source);
        $this->assertStringNotContainsString('deleteOlderThan', $this->source);
    }

    public function testNavShowsTheFormsEntryOnlyWithReadAccessOnTheFormTab(): void
    {
        $nav = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/admin/_nav.html.twig');

        $this->assertMatchesRegularExpression(
            "/\{% if is_granted\('read', 'AdminEverBlockForm'\) %\}\s*<a[^>]*path\('admin_everblock_forms'\).*?\{% endif %\}/s",
            $nav
        );
    }
}
