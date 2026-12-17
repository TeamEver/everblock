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
 * Consent of a contact form: which checkbox is rendered and what is stored at submission time.
 *
 * The consent field a form declares (label, required, source) travels in the signed `everform`
 * field: the posted data only says whether the box was checked, never what it said.
 */
final class ConsentCapture
{
    public const MODE_OWN = 'own';

    public const MODE_PSGDPR = 'psgdpr';

    /** Name of the Everblock checkbox. */
    public const OWN_FIELD = 'everconsent';

    /** psgdpr posts its checkbox under a name starting with this prefix (possibly suffixed). */
    public const PSGDPR_FIELD_PREFIX = 'psgdpr_consent_checkbox';

    /**
     * Checkbox to render: psgdpr only when the field has no label of its own and psgdpr is usable.
     */
    public static function mode(string $label, bool $psgdprAvailable): string
    {
        return trim($label) === '' && $psgdprAvailable ? self::MODE_PSGDPR : self::MODE_OWN;
    }

    /**
     * Link shown in the consent label: a path of the shop or an http(s) address, nothing else.
     */
    public static function safeLink(?string $link): ?string
    {
        $link = trim((string) $link);
        if ($link === '' || preg_match('/[\x00-\x20"<>\\\\]/', $link) === 1) {
            return null;
        }
        if ($link[0] === '/') {
            return isset($link[1]) && $link[1] === '/' ? null : $link;
        }

        return preg_match('#^https?://[^/]+#i', $link) === 1 ? $link : null;
    }

    /**
     * Names of the posted psgdpr consent checkboxes.
     *
     * @param array<int|string, mixed> $posted
     *
     * @return string[]
     */
    public static function psgdprFields(array $posted): array
    {
        $names = [];
        foreach (array_keys($posted) as $name) {
            if (strpos((string) $name, self::PSGDPR_FIELD_PREFIX) === 0) {
                $names[] = (string) $name;
            }
        }

        return $names;
    }

    /**
     * @param array<int|string, mixed> $posted
     *
     * @return array<int|string, mixed>
     */
    public static function withoutPsgdprFields(array $posted): array
    {
        foreach (self::psgdprFields($posted) as $name) {
            unset($posted[$name]);
        }

        return $posted;
    }

    /**
     * Decides what a submission does with the consent its form declares.
     *
     * - no consent field declared: nothing captured;
     * - own checkbox: checked -> consent with the signed label; unchecked and required -> refused;
     * - psgdpr: never refused here (psgdpr blocks the browser side); a consent (source psgdpr, empty
     *   label, the text lives in psgdpr) only when a posted `psgdpr_consent_checkbox*` field has a
     *   non-empty, non-"0" value, otherwise null.
     *
     * @param array<int|string, mixed> $posted
     * @param array{label: string, required: bool, source: string}|null $declared verified descriptor
     *
     * @return array{refused: bool, consent: array{source: string, label: string, lang: string, date: string}|null}
     */
    public static function capture(array $posted, ?array $declared, string $langIso, ?string $now = null): array
    {
        if ($declared === null) {
            return ['refused' => false, 'consent' => null];
        }
        $date = $now ?? date('Y-m-d H:i:s');
        if ($declared['source'] === 'psgdpr') {
            // Never refused here. Recorded only when a psgdpr checkbox was really posted checked: a
            // visitor without JavaScript can submit without ticking it, and nothing was consented to then.
            foreach (self::psgdprFields($posted) as $name) {
                if (self::isChecked($posted[$name])) {
                    return ['refused' => false, 'consent' => ['source' => 'psgdpr', 'label' => '', 'lang' => $langIso, 'date' => $date]];
                }
            }

            return ['refused' => false, 'consent' => null];
        }
        if (!self::isChecked($posted[self::OWN_FIELD] ?? null)) {
            return ['refused' => !empty($declared['required']), 'consent' => null];
        }

        return ['refused' => false, 'consent' => ['source' => 'everblock', 'label' => $declared['label'], 'lang' => $langIso, 'date' => $date]];
    }

    /**
     * @param mixed $value
     */
    private static function isChecked($value): bool
    {
        return is_string($value) && !in_array(strtolower(trim($value)), ['', '0', 'off', 'false'], true);
    }
}
