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
 * Filtre de periode et page de l'ecran des envois, lus dans une requete non fiable : toute valeur invalide est ignoree.
 */
final class SubmissionListQuery
{
    public ?string $from;
    public ?string $to;
    public int $page;

    private function __construct(?string $from, ?string $to, int $page)
    {
        if ($from !== null && $to !== null && $from > $to) {
            [$from, $to] = [$to, $from];
        }
        $this->from = $from;
        $this->to = $to;
        $this->page = $page;
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function fromArray(array $input): self
    {
        $page = isset($input['page']) && is_scalar($input['page']) ? (int) $input['page'] : 1;

        return new self(self::date($input['from'] ?? null), self::date($input['to'] ?? null), max(1, $page));
    }

    /**
     * Parametres de route pour revenir a la meme vue.
     *
     * @return array<string, string|int>
     */
    public function toParameters(bool $withPage = true): array
    {
        $parameters = [];
        if ($this->from !== null) {
            $parameters['from'] = $this->from;
        }
        if ($this->to !== null) {
            $parameters['to'] = $this->to;
        }
        if ($withPage && $this->page > 1) {
            $parameters['page'] = $this->page;
        }

        return $parameters;
    }

    /**
     * @param mixed $value
     */
    private static function date($value): ?string
    {
        if (!is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : null;
    }
}
