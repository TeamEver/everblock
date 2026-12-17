<?php

/**
 * 2019-2025 Team Ever
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to license@prestashop.com so we can send you a copy immediately.
 *
 *  @author    Team Ever <https://www.team-ever.com/>
 *  @copyright 2019-2025 Team Ever
 *  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 */

namespace Everblock\Tools\ContactForm;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Export CSV des envois d'un formulaire : une colonne par cle de champ rencontree, UTF-8 avec BOM, separateur ";".
 * Toute cellule pouvant etre lue comme une formule par un tableur est neutralisee.
 */
final class SubmissionCsvExporter
{
    private const SEPARATOR = ';';
    private const BOM = "\xEF\xBB\xBF";
    private const FORMULA_PREFIXES = ['=', '+', '-', '@', "\t", "\r"];

    /**
     * Les envois sont ranges du plus ancien au plus recent : l'ordre des colonnes est celui de premiere apparition,
     * l'intitule celui du libelle le plus recent de chaque cle, quel que soit l'ordre d'entree.
     *
     * @param array<int, array<string, mixed>> $submissions lignes decodees (fields, consent, page_url, date_add, lang ou id_lang)
     */
    public function export(array $submissions): string
    {
        $submissions = array_values($submissions);
        usort($submissions, static function (array $a, array $b): int {
            return [(string) ($a['date_add'] ?? ''), (int) ($a['id_everblock_form_submission'] ?? 0)]
                <=> [(string) ($b['date_add'] ?? ''), (int) ($b['id_everblock_form_submission'] ?? 0)];
        });

        /** @var array<string, string> $labels key => latest label, in first appearance order */
        $labels = [];
        foreach ($submissions as $submission) {
            foreach ($this->fieldsOf($submission) as $field) {
                $labels[$field['key']] = $field['label'];
            }
        }

        $csv = self::BOM . $this->line(array_merge(['date', 'lang', 'page', 'consent'], array_values($labels)));
        foreach ($submissions as $submission) {
            $values = [];
            foreach ($this->fieldsOf($submission) as $field) {
                $values[$field['key']] = $field['value'];
            }
            $row = [
                (string) ($submission['date_add'] ?? ''),
                (string) ($submission['lang'] ?? $submission['id_lang'] ?? ''),
                (string) ($submission['page_url'] ?? ''),
                $this->consentCell($submission['consent'] ?? null),
            ];
            foreach (array_keys($labels) as $key) {
                $row[] = $values[$key] ?? '';
            }
            $csv .= $this->line($row);
        }

        return $csv;
    }

    /**
     * @param array<string, mixed> $submission
     *
     * @return array<int, array{key: string, label: string, value: string}>
     */
    private function fieldsOf(array $submission): array
    {
        $fields = [];
        foreach ((array) ($submission['fields'] ?? []) as $field) {
            if (!is_array($field) || !isset($field['key'])) {
                continue;
            }
            $value = $field['value'] ?? '';
            $fields[] = [
                'key' => (string) $field['key'],
                'label' => (string) ($field['label'] ?? $field['key']),
                'value' => is_array($value) ? implode(', ', array_map('strval', $value)) : (string) $value,
            ];
        }

        return $fields;
    }

    /**
     * @param mixed $consent
     */
    private function consentCell($consent): string
    {
        if (!is_array($consent)) {
            return '';
        }
        $date = (string) ($consent['date'] ?? '');
        $source = (string) ($consent['source'] ?? '');

        return trim($date . ($source !== '' ? ' (' . $source . ')' : ''));
    }

    /**
     * @param string[] $cells
     */
    private function line(array $cells): string
    {
        return implode(self::SEPARATOR, array_map([$this, 'cell'], $cells)) . "\r\n";
    }

    private function cell(string $value): string
    {
        if ($value !== '' && in_array($value[0], self::FORMULA_PREFIXES, true)) {
            $value = "'" . $value;
        }
        if (strpbrk($value, self::SEPARATOR . "\"\r\n") !== false) {
            return '"' . str_replace('"', '""', $value) . '"';
        }

        return $value;
    }
}
