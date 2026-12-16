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
 * 9.0.11 : corrections de l'audit de décembre 2026.
 *
 * - Supprime dump.sql et configuration.sql laissés dans le dossier du module par les anciennes
 *   sauvegardes : servis en clair par un serveur qui ignore .htaccess (nginx), le second contenait
 *   toute la table de configuration, secrets compris. Les sauvegardes vont désormais dans var/.
 * - Passe les tables du module en utf8mb4, comme le cœur depuis PrestaShop 8 (emoji perdus,
 *   « Illegal mix of collations » sur les jointures). Les clés sont entières : pas de limite
 *   d'index à craindre.
 * - Le mot de passe de maintenance en clair est haché à sa première utilisation réussie (voir
 *   Everblock::checkMaintenancePassword), pas ici : il faut la valeur saisie pour le hacher.
 */
function upgrade_module_9_0_11($module)
{
    foreach ([_PS_MODULE_DIR_ . 'everblock/dump.sql', _PS_MODULE_DIR_ . 'everblock/configuration.sql'] as $legacyFile) {
        if (is_file($legacyFile)) {
            @unlink($legacyFile);
        }
    }

    $db = Db::getInstance();
    $prefix = _DB_PREFIX_ . 'everblock';
    $rows = $db->executeS('SHOW TABLES LIKE "' . pSQL(addcslashes($prefix, '%_')) . '%"');
    foreach ((array) $rows as $row) {
        $table = (string) reset($row);
        if ($table !== $prefix && strpos($table, $prefix . '_') !== 0) {
            continue;
        }
        if (!$db->execute('ALTER TABLE `' . bqSQL($table) . '` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci')) {
            PrestaShopLogger::addLog('everblock 9.0.11: conversion utf8mb4 impossible pour ' . $table . ' : ' . $db->getMsgError(), 3);
        }
    }

    return true;
}
