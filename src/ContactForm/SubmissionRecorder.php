<?php

declare(strict_types=1);

namespace Everblock\Tools\ContactForm;

/**
 * Enregistre un envoi de formulaire avant l'e-mail. N'interrompt jamais l'envoi : toute erreur est journalisee.
 */
final class SubmissionRecorder
{
    public const SETTING_STORE = 'EVERBLOCK_FORM_STORE';

    private SubmissionRepository $submissions;

    /** @var callable(string): string */
    private $settings;

    /**
     * @param (callable(string): string)|null $settings lecteur de reglage, par defaut Configuration::get
     */
    public function __construct(SubmissionRepository $submissions, ?callable $settings = null)
    {
        $this->submissions = $submissions;
        $this->settings = $settings ?? static fn (string $key): string => (string) \Configuration::get($key);
    }

    public function isEnabled(): bool
    {
        return (int) ($this->settings)(self::SETTING_STORE) === 1;
    }

    /**
     * Liste ordonnee {key, label, value} des champs a conserver.
     *
     * @param array<int|string, mixed> $posted valeurs POST
     * @param array<string, string> $keyLabels libelles verifies des champs a cle (cle => libelle)
     * @param string[] $attachmentNames noms de fichiers assainis, jamais le contenu
     *
     * @return array<int, array{key: string, label: string, value: string|array}>
     */
    public static function buildFields(array $posted, array $keyLabels, array $attachmentNames): array
    {
        $entries = [];
        foreach ($posted as $name => $value) {
            $name = (string) $name;
            if (in_array($name, FormIdentity::RESERVED_KEYS, true)
                || in_array($name, FormIdentity::CAPTCHA_FIELDS, true)
                || strpos($name, ConsentCapture::PSGDPR_FIELD_PREFIX) === 0) {
                continue;
            }
            if (isset($keyLabels[$name])) {
                $key = $name;
                $label = $keyLabels[$name];
            } else {
                // PHP a deja remplace espaces et points du nom HTML par "_" : le mail affiche ce libelle.
                $label = str_replace('_', ' ', $name);
                $key = FormIdentity::keyFromLabel($label);
            }
            $entries[] = ['key' => $key, 'label' => $label, 'value' => self::normalizeValue($value)];
        }
        if ($attachmentNames !== []) {
            $entries[] = ['key' => 'attachments', 'label' => 'Attachments', 'value' => array_values(array_map('strval', $attachmentNames))];
        }

        $keys = FormIdentity::uniqueKeys(array_column($entries, 'key'));
        foreach ($entries as $index => $entry) {
            $entries[$index]['key'] = $keys[$index];
        }

        return $entries;
    }

    /**
     * Adresse de la page d'envoi : le Referer s'il pointe vers la boutique (http/https, meme hote, port ignore), sinon vide.
     *
     * @param string[] $shopHosts
     */
    public static function pageUrlFromReferer(?string $referer, array $shopHosts): string
    {
        $referer = trim((string) $referer);
        $parts = $referer === '' ? false : parse_url($referer);
        if (!is_array($parts) || empty($parts['host']) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return '';
        }
        $host = strtolower((string) $parts['host']);
        foreach ($shopHosts as $shopHost) {
            // Le port est ignore des deux cotes (le domaine d'une boutique peut en contenir un).
            $shopHost = strtolower((string) preg_replace('/:\d*$/', '', trim((string) $shopHost)));
            if ($shopHost !== '' && $shopHost === $host) {
                $fragment = strpos($referer, '#');

                return $fragment === false ? $referer : substr($referer, 0, $fragment);
            }
        }

        return '';
    }

    /**
     * @param array<int, array{key: string, label: string, value: string|array}> $fields
     * @param array<string, mixed>|null $consent
     */
    public function record(string $formName, int $shopId, int $langId, string $pageUrl, array $fields, ?array $consent = null): ?int
    {
        try {
            if (!$this->isEnabled()) {
                return null;
            }

            return $this->submissions->insert($formName, $shopId, $langId, $pageUrl, $fields, $consent);
        } catch (\Throwable $exception) {
            // Deploiement avant la mise a jour du module : la table n'existe pas encore, l'envoi continue.
            self::log('submission not stored: ' . $exception->getMessage());

            return null;
        }
    }

    public function markMailSent(?int $id, bool $sent): void
    {
        if ($id === null) {
            return;
        }
        try {
            $this->submissions->markMailSent($id, $sent);
        } catch (\Throwable $exception) {
            self::log('mail_sent not updated: ' . $exception->getMessage());
        }
    }

    /**
     * @param mixed $value
     *
     * @return string|string[]
     */
    private static function normalizeValue($value)
    {
        if (!is_array($value)) {
            return (string) $value;
        }
        $flat = [];
        array_walk_recursive($value, static function ($item) use (&$flat): void {
            $flat[] = (string) $item;
        });

        return $flat;
    }

    private static function log(string $message): void
    {
        if (class_exists('PrestaShopLogger')) {
            \PrestaShopLogger::addLog('everblock contact: ' . $message, 3);
        }
    }
}
