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

use Doctrine\DBAL\Connection;
use Everblock\Tools\Service\EverblockSignedToken;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Built-in anti-spam of the contact forms: honeypot, minimal delay and per-IP rate limit.
 *
 * Every check runs only when its setting is on, and a legacy POST (page cached before the
 * feature, without `ever_website` nor `everform_ts`) always passes. The rate limit fails open:
 * a contact form must keep working if the throttle table is missing or the database hiccups.
 */
final class SpamGuard
{
    public const RESULT_OK = 'ok';
    public const RESULT_TRAP = 'trap';
    public const RESULT_TOO_FAST = 'too_fast';
    public const RESULT_RATE_LIMITED = 'rate_limited';

    public const SETTING_HONEYPOT = 'EVERBLOCK_FORM_HONEYPOT';
    public const SETTING_MIN_DELAY = 'EVERBLOCK_FORM_MIN_DELAY';
    public const SETTING_MIN_DELAY_SECONDS = 'EVERBLOCK_FORM_MIN_DELAY_SECONDS';
    public const SETTING_RATE_LIMIT = 'EVERBLOCK_FORM_RATE_LIMIT';
    public const SETTING_RATE_LIMIT_MAX = 'EVERBLOCK_FORM_RATE_LIMIT_MAX';
    public const SETTING_RATE_LIMIT_WINDOW = 'EVERBLOCK_FORM_RATE_LIMIT_WINDOW';

    public const HONEYPOT_FIELD = 'ever_website';
    public const TIMESTAMP_FIELD = 'everform_ts';
    public const TIMESTAMP_PURPOSE = 'contact_form_ts';

    /** Inline so the trap stays invisible even when the module stylesheet is switched off. */
    private const HONEYPOT_STYLE = 'position:absolute!important;left:-10000px!important;top:auto;width:1px;height:1px;overflow:hidden';

    private const DEFAULT_MIN_DELAY_SECONDS = 3;
    private const DEFAULT_RATE_LIMIT_MAX = 5;
    private const DEFAULT_RATE_LIMIT_WINDOW = 600;

    /** @var Connection */
    private $connection;

    /** @var string */
    private $table;

    /** @var callable(string): string */
    private $settings;

    /** @var callable(): int */
    private $clock;

    /** @var bool */
    private $failureLogged = false;

    /**
     * @param (callable(string): string)|null $settings setting reader, defaults to Configuration::get
     * @param (callable(): int)|null $clock current timestamp, defaults to time()
     */
    public function __construct(Connection $connection, string $databasePrefix, ?callable $settings = null, ?callable $clock = null)
    {
        $this->connection = $connection;
        $this->table = $databasePrefix . 'everblock_form_throttle';
        $this->settings = $settings ?? static function (string $key): string {
            return (string) \Configuration::get($key);
        };
        $this->clock = $clock ?? static function (): int {
            return time();
        };
    }

    /**
     * @param array<int|string, mixed> $posted POST values
     *
     * @return string one of the RESULT_* constants
     */
    public function check(array $posted, string $ip): string
    {
        if ($this->enabled(self::SETTING_HONEYPOT) && $this->isHoneypotFilled($posted)) {
            return self::RESULT_TRAP;
        }
        if ($this->enabled(self::SETTING_MIN_DELAY) && $this->isTooFast($posted)) {
            return self::RESULT_TOO_FAST;
        }
        // Reading only: the hit is counted by registerHit(), once the submission passed every other
        // validation (consent, uploads). An unknown IP is not limited: it would share one counter with
        // every other unknown visitor.
        if ($this->enabled(self::SETTING_RATE_LIMIT) && trim($ip) !== '' && $this->isRateLimited($ip)) {
            return self::RESULT_RATE_LIMITED;
        }

        return self::RESULT_OK;
    }

    /**
     * Fields added at the close of a form: the honeypot and the signed timestamp. Static, so
     * rendering a page never needs a database connection.
     *
     * @param (callable(string): string)|null $settings
     * @param (callable(): int)|null $clock
     */
    public static function renderFields(?callable $settings = null, ?callable $clock = null): string
    {
        $settings = $settings ?? static function (string $key): string {
            return (string) \Configuration::get($key);
        };
        $html = '';
        if ((int) $settings(self::SETTING_HONEYPOT) === 1) {
            $html .= '<div class="everform-hp" aria-hidden="true" style="' . self::HONEYPOT_STYLE . '"><label>Leave this field empty'
                . '<input type="text" name="' . self::HONEYPOT_FIELD . '" value="" tabindex="-1" autocomplete="off"'
                . ' data-lpignore="true" data-1p-ignore></label></div>';
        }
        if ((int) $settings(self::SETTING_MIN_DELAY) === 1) {
            $now = $clock !== null ? (int) $clock() : time();
            $html .= '<input type="hidden" name="' . self::TIMESTAMP_FIELD . '" value="'
                . htmlspecialchars(self::signTimestamp($now), ENT_QUOTES) . '">';
        }

        return $html;
    }

    /**
     * Signed timestamp, `<ts>::<signature>`.
     */
    public function timestampField(int $now): string
    {
        return self::signTimestamp($now);
    }

    private static function signTimestamp(int $now): string
    {
        return $now . '::' . EverblockSignedToken::signValue(self::TIMESTAMP_PURPOSE, (string) $now);
    }

    /**
     * Counts one accepted submission against the limit of this IP. To call right before the
     * submission is recorded and sent, so refused submissions (honeypot, delay, missing consent,
     * bad upload) never use up the visitor's quota. Check and count are two steps: simultaneous
     * submissions of one IP can slightly exceed the limit, which is harmless for an anti-spam
     * throttle (each hit itself is counted atomically). Fails open like check().
     */
    public function registerHit(string $ip): void
    {
        if (!$this->enabled(self::SETTING_RATE_LIMIT) || trim($ip) === '') {
            return;
        }
        $now = ($this->clock)();
        $window = $this->window();

        try {
            // Atomic: the first hit of a window creates the row, the next ones increment it, and a
            // hit after the window restarts the counter. hits is assigned before window_start,
            // so both CASE expressions see the previous window_start.
            $this->connection->executeStatement(
                'INSERT INTO `' . $this->table . '` (ip_hash, hits, window_start) VALUES (?, 1, ?) '
                . 'ON DUPLICATE KEY UPDATE '
                . 'hits = CASE WHEN window_start + ? < ? THEN 1 ELSE hits + 1 END, '
                . 'window_start = CASE WHEN window_start + ? < ? THEN ? ELSE window_start END',
                [$this->ipHash($ip), $now, $window, $now, $window, $now, $now]
            );
        } catch (\Throwable $exception) {
            $this->logFailure($exception);
        }
    }

    public function ipHash(string $ip): string
    {
        return hash_hmac('sha256', $ip, EverblockSignedToken::getSecret());
    }

    /**
     * Deletes the windows that are over.
     *
     * @return int number of deleted rows
     */
    public function purge(int $now): int
    {
        return (int) $this->connection->executeStatement(
            'DELETE FROM `' . $this->table . '` WHERE window_start + ? < ?',
            [$this->window(), $now]
        );
    }

    private function enabled(string $setting): bool
    {
        return (int) ($this->settings)($setting) === 1;
    }

    private function positiveSetting(string $setting, int $default): int
    {
        $value = (int) ($this->settings)($setting);

        return $value > 0 ? $value : $default;
    }

    private function window(): int
    {
        return $this->positiveSetting(self::SETTING_RATE_LIMIT_WINDOW, self::DEFAULT_RATE_LIMIT_WINDOW);
    }

    /**
     * @param array<int|string, mixed> $posted
     */
    private function isHoneypotFilled(array $posted): bool
    {
        if (!isset($posted[self::HONEYPOT_FIELD])) {
            return false;
        }
        $value = $posted[self::HONEYPOT_FIELD];

        return is_array($value) || trim((string) $value) !== '';
    }

    /**
     * A missing, malformed or badly signed timestamp is ignored. An old one is fine: the page may
     * come from a cache, only a submission that is too recent is refused.
     *
     * @param array<int|string, mixed> $posted
     */
    private function isTooFast(array $posted): bool
    {
        $posted = $posted[self::TIMESTAMP_FIELD] ?? null;
        if (!is_string($posted) || strpos($posted, '::') === false) {
            return false;
        }
        [$timestamp, $signature] = explode('::', $posted, 2);
        if (!ctype_digit($timestamp) || strlen($timestamp) > 12
            || !EverblockSignedToken::verifyValue(self::TIMESTAMP_PURPOSE, $timestamp, $signature)
        ) {
            return false;
        }

        $minimum = $this->positiveSetting(self::SETTING_MIN_DELAY_SECONDS, self::DEFAULT_MIN_DELAY_SECONDS);

        $elapsed = ($this->clock)() - (int) $timestamp;

        // A timestamp in the future (clock skew between servers) is ignored, never a refusal.
        return $elapsed >= 0 && $elapsed < $minimum;
    }

    private function isRateLimited(string $ip): bool
    {
        $now = ($this->clock)();
        $window = $this->window();
        $max = $this->positiveSetting(self::SETTING_RATE_LIMIT_MAX, self::DEFAULT_RATE_LIMIT_MAX);

        try {
            $row = $this->connection->fetchAssociative(
                'SELECT hits, window_start FROM `' . $this->table . '` WHERE ip_hash = ?',
                [$this->ipHash($ip)]
            );
        } catch (\Throwable $exception) {
            $this->logFailure($exception);

            return false;
        }

        // A window that is over no longer counts: the next registered hit restarts the counter.
        return $row !== false && (int) $row['window_start'] + $window >= $now && (int) $row['hits'] >= $max;
    }

    private function logFailure(\Throwable $exception): void
    {
        if ($this->failureLogged) {
            return;
        }
        $this->failureLogged = true;
        if (class_exists('PrestaShopLogger')) {
            \PrestaShopLogger::addLog(
                'Everblock contact: rate limit skipped (' . ($this->isMissingTable($exception)
                    ? 'table everblock_form_throttle missing, the module upgrade has not run yet'
                    : $exception->getMessage()) . ').',
                3
            );
        }
    }

    private function isMissingTable(\Throwable $exception): bool
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof \Doctrine\DBAL\Exception\TableNotFoundException
                || (string) $current->getCode() === '42S02'
                || (int) $current->getCode() === 1146
                || strpos($current->getMessage(), 'SQLSTATE[42S02]') !== false
            ) {
                return true;
            }
        }

        return false;
    }
}
