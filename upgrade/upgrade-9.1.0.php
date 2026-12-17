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
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 9.1.0 : historique des versions des blocs.
 *
 * - Crée la table everblock_revision (même SQL que l'installation).
 * - Pose les deux réglages de rétention s'ils sont absents (une valeur déjà saisie est conservée).
 * Aucun comportement front ne change.
 */
function upgrade_module_9_1_0($module)
{
    if (!function_exists('everblock_revision_table_sql')) {
        require dirname(__DIR__) . '/sql/install.php';
    }

    if (!Db::getInstance()->execute(everblock_revision_table_sql())) {
        PrestaShopLogger::addLog('everblock 9.1.0: création de la table everblock_revision impossible : ' . Db::getInstance()->getMsgError(), 3);

        return false;
    }

    // Configuration::hasKey n'existe pas en PrestaShop 8.0 : get() renvoie false si la clé est absente.
    $defaults = [
        'EVERBLOCK_REVISION_LIMIT' => 50,
        'EVERBLOCK_REVISION_DELETED_DAYS' => 30,
    ];
    foreach ($defaults as $key => $value) {
        if (Configuration::get($key) === false) {
            Configuration::updateValue($key, $value);
        }
    }

    return true;
}
