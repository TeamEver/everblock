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
 * Pont avec le module RGPD officiel (psgdpr) : effacement et export des envois d'un client, par adresse e-mail.
 *
 * Les retours sont ceux attendus par psgdpr : une chaine JSON.
 */
final class GdprBridge
{
    private SubmissionRepository $submissions;

    public function __construct(SubmissionRepository $submissions)
    {
        $this->submissions = $submissions;
    }

    /**
     * @param mixed $customer tableau ou objet avec une cle "email", ou adresse seule
     *
     * @return string json_encode(true) (aussi quand l'adresse est vide ou invalide), ou json_encode('<message>')
     */
    public function delete($customer): string
    {
        try {
            $email = self::emailFrom($customer);
            if ($email !== null) {
                $this->submissions->deleteByEmail($email);
            }

            return (string) json_encode(true);
        } catch (\Throwable $exception) {
            return (string) json_encode($exception->getMessage(), JSON_INVALID_UTF8_SUBSTITUTE);
        }
    }

    /**
     * @param mixed $customer
     *
     * @return string json_encode d'une liste de lignes plates [form, date, page, fields (texte "Libelle: valeur"), consent (texte)], ou json_encode('<message>') en cas d'erreur
     */
    public function export($customer): string
    {
        $email = self::emailFrom($customer);
        $result = [];
        try {
            foreach ($email === null ? [] : $this->submissions->findByEmail($email) as $row) {
                $result[] = [
                    'form' => (string) $row['form_name'],
                    'date' => (string) $row['date_add'],
                    'page' => (string) $row['page_url'],
                    'fields' => self::fieldLines($row['fields']),
                    'consent' => self::consentLine($row['consent']),
                ];
            }
        } catch (\Throwable $exception) {
            \PrestaShopLogger::addLog('everblock gdpr export: ' . $exception->getMessage(), 3);

            return (string) json_encode($exception->getMessage(), JSON_INVALID_UTF8_SUBSTITUTE);
        }

        return (string) json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * @param mixed $customer
     */
    private static function emailFrom($customer): ?string
    {
        if (is_object($customer)) {
            $customer = get_object_vars($customer);
        }
        $email = is_array($customer) ? ($customer['email'] ?? '') : $customer;
        $email = is_string($email) ? trim($email) : '';

        return $email !== '' && \Validate::isEmail($email) ? $email : null;
    }

    /**
     * One "Label: value" line per field; psgdpr renders every cell as a plain string, so a list of
     * values is joined with ", ".
     *
     * @param array<int, array{key: string, label: string, value: string|array}> $fields
     */
    private static function fieldLines(array $fields): string
    {
        $lines = [];
        foreach ($fields as $field) {
            $value = $field['value'] ?? '';
            $value = is_array($value) ? implode(', ', array_map('strval', $value)) : (string) $value;
            $lines[] = (string) ($field['label'] ?? '') . ': ' . $value;
        }

        return implode("\n", $lines);
    }

    /**
     * "date (source) label", or an empty string when no consent was recorded.
     *
     * @param array<string, mixed>|null $consent
     */
    private static function consentLine(?array $consent): string
    {
        if (!is_array($consent) || $consent === []) {
            return '';
        }

        return trim(sprintf(
            '%s (%s) %s',
            (string) ($consent['date'] ?? ''),
            (string) ($consent['source'] ?? ''),
            (string) ($consent['label'] ?? '')
        ));
    }
}
