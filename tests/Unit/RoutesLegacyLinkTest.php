<?php

/**
 * 2019-2026 Team Ever
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 *
 *  @author    Team Ever <https://www.team-ever.com/>
 *  @copyright 2019-2026 Team Ever
 *  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 */

use PHPUnit\Framework\TestCase;

/**
 * PrestaShop converts Link::getAdminLink('<Controller>') to the first route whose _legacy_link is the bare
 * controller name. If that route needs parameters, every legacy link to the tab throws
 * "Some mandatory parameters are missing". Each bare legacy link of the module's own tabs must therefore belong to
 * one parameterless route. Links to core controllers (AdminCustomers, AdminOrders) are resolved to the core route first.
 */
final class RoutesLegacyLinkTest extends TestCase
{
    public function testBareLegacyLinksPointToOneParameterlessRoute(): void
    {
        $routes = $this->parseRoutes((string) file_get_contents(dirname(__DIR__, 2) . '/config/routes.yml'));
        $byLink = [];
        foreach ($routes as $name => $route) {
            if ($route['legacy_link'] !== null && strpos($route['legacy_link'], ':') === false && strpos($route['legacy_link'], 'AdminEverBlock') === 0) {
                $byLink[$route['legacy_link']][] = $name;
            }
        }

        $this->assertNotEmpty($byLink);
        foreach ($byLink as $link => $names) {
            $this->assertCount(1, $names, $link . ' is the bare _legacy_link of several routes: ' . implode(', ', $names));
            $this->assertStringNotContainsString('{', $routes[$names[0]]['path'], $link . ' must point to a route without parameters');
        }
    }

    /**
     * @return array<string, array{path: string, legacy_link: string|null}>
     */
    private function parseRoutes(string $yaml): array
    {
        $routes = [];
        $current = null;
        foreach (preg_split('/\R/', $yaml) as $line) {
            if (preg_match('/^([a-z0-9_]+):\s*$/', $line, $m)) {
                $current = $m[1];
                $routes[$current] = ['path' => '', 'legacy_link' => null];
            } elseif ($current !== null && preg_match('/^\s+path:\s*(\S+)/', $line, $m)) {
                $routes[$current]['path'] = $m[1];
            } elseif ($current !== null && preg_match('/^\s+_legacy_link:\s*(\S+)/', $line, $m)) {
                $routes[$current]['legacy_link'] = $m[1];
            }
        }

        return $routes;
    }
}
