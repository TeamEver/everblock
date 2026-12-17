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

use Everblock\Tools\Service\EverblockSignedToken;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Identity of a custom contact form: its name and the stable keys of its fields.
 *
 * The name and the key => label map are rendered in a hidden field (`everform`) and signed, so a
 * visitor cannot post an arbitrary form name or arbitrary labels.
 */
final class FormIdentity
{
    public const DEFAULT_NAME = 'default';

    public const SIGNATURE_PURPOSE = 'contact_form';

    /** Names a field key can never take: they are used by the form itself or by PrestaShop routing. */
    public const RESERVED_KEYS = [
        'token',
        'everHide',
        'submit',
        'action',
        'fc',
        'module',
        'controller',
        'isolang',
        'id_lang',
        'ajax',
        'everform',
        'everform_ts',
        'ever_website',
        'everconsent',
    ];

    /** Fields added by the module itself: never part of the message body nor of the stored values. */
    public const TECHNICAL_FIELDS = ['everform', 'everform_ts', 'ever_website', 'everconsent'];

    /** Third-party captcha tokens: useless once the visitor is verified, never kept nor mailed. */
    public const CAPTCHA_FIELDS = ['g-recaptcha-response', 'h-captcha-response', 'cf-turnstile-response'];

    /** Field types that post an input under their name, hence the only ones that can carry a key. */
    public const KEYABLE_TYPES = [
        'password', 'tel', 'email', 'datetime-local', 'date', 'text', 'number',
        'textarea', 'select', 'multiselect', 'radio', 'checkbox', 'file',
    ];

    /** Sources of a stored consent: the module's own checkbox or the psgdpr one. */
    public const CONSENT_SOURCES = ['everblock', 'psgdpr'];

    private const MAX_LABEL_LENGTH = 255;

    /** The stored consent label is capped at 1000 characters. */
    private const MAX_CONSENT_LABEL_LENGTH = 1000;

    private const TRANSLITERATION = [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'æ' => 'ae',
        'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'œ' => 'oe',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y', 'ß' => 'ss',
    ];

    /**
     * Lowercase form name made of [a-z0-9_-], 1 to 64 characters; anything else gives "default".
     */
    public static function normalizeName(?string $name): string
    {
        $name = strtolower(trim((string) $name));

        return preg_match('/^[a-z0-9_-]{1,64}$/', $name) === 1 ? $name : self::DEFAULT_NAME;
    }

    /**
     * Field key ([a-z0-9_], 1 to 64 characters, not reserved) or null when unusable.
     */
    public static function normalizeKey(?string $key): ?string
    {
        $key = (string) $key;
        if (preg_match('/^[a-z0-9_]{1,64}$/', $key) !== 1) {
            return null;
        }
        foreach (self::RESERVED_KEYS as $reserved) {
            if (strcasecmp($reserved, $key) === 0) {
                return null;
            }
        }

        return $key;
    }

    /**
     * Key derived from a field label: ASCII lowercase, [a-z0-9_] only.
     */
    public static function keyFromLabel(string $label): string
    {
        $key = strtr(mb_strtolower($label, 'UTF-8'), self::TRANSLITERATION);
        $key = (string) preg_replace('/[^a-z0-9_]+/', '_', $key);
        $key = trim((string) preg_replace('/_+/', '_', $key), '_');
        $key = substr($key, 0, 64);
        $key = rtrim($key, '_');

        return $key === '' ? 'field' : $key;
    }

    /**
     * Suffixes repeated keys with _2, _3... in order of appearance.
     *
     * @param string[] $keys
     *
     * @return string[]
     */
    public static function uniqueKeys(array $keys): array
    {
        $seen = [];
        $result = [];
        foreach ($keys as $key) {
            $key = (string) $key;
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            $result[] = $seen[$key] === 1 ? $key : $key . '_' . $seen[$key];
        }

        return $result;
    }

    /**
     * Value of the hidden `everform` field.
     *
     * @param array<string, string> $keyLabels key => label of the fields that declare a key
     * @param array{label: string, required: bool, source: string}|null $consent consent field declared by the form
     */
    public static function signForm(string $name, array $keyLabels, int $shopId, ?array $consent = null): string
    {
        $data = ['n' => self::normalizeName($name), 'l' => (object) $keyLabels];
        if ($consent !== null) {
            $data['c'] = [
                'label' => (string) ($consent['label'] ?? ''),
                'required' => !empty($consent['required']),
                'source' => (string) ($consent['source'] ?? ''),
            ];
        }
        $payload = self::base64UrlEncode((string) json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        ));

        return $payload . '.' . EverblockSignedToken::signValue(
            self::SIGNATURE_PURPOSE,
            $payload . '|' . $shopId
        );
    }

    /**
     * Reads a posted `everform` value.
     *
     * @return array{name: string, labels: array<string, string>}
     */
    public static function verifiedForm(?string $posted, int $shopId): array
    {
        $fallback = ['name' => self::DEFAULT_NAME, 'labels' => []];
        $data = self::verifiedPayload($posted, $shopId);
        if ($data === null) {
            return $fallback;
        }

        $labels = [];
        if (isset($data['l']) && is_array($data['l'])) {
            foreach ($data['l'] as $key => $label) {
                $key = self::normalizeKey((string) $key);
                if ($key !== null && is_string($label)) {
                    $labels[$key] = mb_substr($label, 0, self::MAX_LABEL_LENGTH, 'UTF-8');
                }
            }
        }

        return [
            'name' => self::normalizeName(isset($data['n']) && is_string($data['n']) ? $data['n'] : null),
            'labels' => $labels,
        ];
    }

    /**
     * Consent field declared by the form (signed), or null: no consent field, old payload,
     * bad signature or unknown source.
     *
     * @return array{label: string, required: bool, source: string}|null
     */
    public static function verifiedConsent(?string $posted, int $shopId): ?array
    {
        $data = self::verifiedPayload($posted, $shopId);
        $consent = $data['c'] ?? null;
        if (!is_array($consent) || !isset($consent['label']) || !is_string($consent['label'])
            || !isset($consent['source']) || !in_array($consent['source'], self::CONSENT_SOURCES, true)
        ) {
            return null;
        }

        return [
            'label' => mb_substr($consent['label'], 0, self::MAX_CONSENT_LABEL_LENGTH, 'UTF-8'),
            'required' => !empty($consent['required']),
            'source' => $consent['source'],
        ];
    }

    /**
     * @return array<string, mixed>|null decoded payload when the signature matches this shop
     */
    private static function verifiedPayload(?string $posted, int $shopId): ?array
    {
        $posted = (string) $posted;
        $dot = strrpos($posted, '.');
        if ($dot === false) {
            return null;
        }
        $payload = substr($posted, 0, $dot);
        $signature = substr($posted, $dot + 1);
        if (!EverblockSignedToken::verifyValue(self::SIGNATURE_PURPOSE, $payload . '|' . $shopId, $signature)) {
            return null;
        }
        $json = self::base64UrlDecode($payload);
        $data = $json === null ? null : json_decode($json, true);

        return is_array($data) ? $data : null;
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]*$/', $value) !== 1) {
            return null;
        }
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
