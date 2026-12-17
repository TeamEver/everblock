<?php

declare(strict_types=1);

namespace Everblock\Tools\ContactForm;

/**
 * HTML body of the contact form e-mail, built from the posted values.
 */
final class MailBodyBuilder
{
    /** Routing parameters of the controller and the language: never part of the e-mail. */
    private const ROUTING_FIELDS = ['token', 'everHide', 'submit', 'action', 'fc', 'module', 'controller', 'isolang', 'id_lang', 'ajax'];

    /**
     * @param array<int|string, mixed> $posted
     * @param array<string, string> $labels verified labels of the keyed fields (key => label)
     */
    public static function build(array $posted, array $labels = []): string
    {
        $excluded = array_merge(self::ROUTING_FIELDS, FormIdentity::TECHNICAL_FIELDS, FormIdentity::CAPTCHA_FIELDS);
        $body = '';
        foreach ($posted as $key => $value) {
            $key = (string) $key;
            if (in_array($key, $excluded, true) || strpos($key, ConsentCapture::PSGDPR_FIELD_PREFIX) === 0) {
                continue;
            }

            $label = htmlspecialchars(isset($labels[$key]) ? $labels[$key] : str_replace('_', ' ', $key));
            if (is_array($value)) {
                $body .= '<p><strong>' . $label . ':</strong><br>';
                // Nested arrays (a[b][c]=x) used to reach htmlspecialchars() and end in a 500.
                array_walk_recursive($value, static function ($item) use (&$body): void {
                    $body .= '  - ' . htmlspecialchars((string) $item) . '<br>';
                });
                $body .= '</p>';
            } else {
                $body .= '<p><strong>' . $label . ':</strong> ' . htmlspecialchars((string) $value) . '</p>';
            }
        }

        return $body;
    }
}
