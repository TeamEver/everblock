<?php

use PHPUnit\Framework\TestCase;

/**
 * The real Everblock class needs the PrestaShop kernel (Db, Language, Module): the stub used by the
 * suite has no translation import. These checks pin the plumbing of the insert-only mode in the source.
 */
final class TranslationInsertOnlyTest extends TestCase
{
    private function source(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);
    }

    public function testUpgradeImportsTranslationsInsertOnly(): void
    {
        $this->assertStringContainsString('$module->refreshTranslations(null, true);', $this->source('upgrade/upgrade-9.2.0.php'));
    }

    public function testInstallAndLanguageAddKeepTheOverwritingImport(): void
    {
        $module = $this->source('everblock.php');

        $this->assertStringContainsString('public function refreshTranslations(?int $idLang = null, bool $insertOnly = false): bool', $module);
        $this->assertStringContainsString('return $this->refreshTranslations();', $module);
        $this->assertStringContainsString('$this->refreshTranslations((int) $language->id);', $module);
        // upsert: an existing row is left alone only in insert-only mode, otherwise still updated.
        $this->assertMatchesRegularExpression('/if \(\$idTranslation > 0\) \{\s*if \(\$insertOnly\) \{\s*return;\s*\}\s*\$db->update\(/', $module);
        $this->assertStringContainsString('$this->upsertTranslation(' . "\n" . '                    (int) $language[\'id_lang\'],', $module);
    }
}
