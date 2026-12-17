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
 * 9.2.0 : formulaires nommes, envois conserves, anti-spam, couplage psgdpr.
 *
 * - Cree les tables everblock_form_submission et everblock_form_throttle (meme SQL que l'installation).
 * - Pose les reglages absents (une valeur deja saisie est conservee).
 * - Cree l'onglet Formulaires et enregistre les trois hooks psgdpr.
 * Aucun formulaire existant ne change de comportement : la conservation est desactivee par defaut.
 */
function upgrade_module_9_2_0($module)
{
    // Tables and missing settings: same code as the database check, single list of defaults.
    if (!\Everblock\Tools\Service\EverblockTools::ensureFormStorage()) {
        PrestaShopLogger::addLog('everblock 9.2.0: creation des tables de formulaires impossible', 3);

        return false;
    }

    if (!$module->installFormsTab()) {
        PrestaShopLogger::addLog('everblock 9.2.0: creation de l\'onglet Formulaires impossible', 3);

        return false;
    }

    // registerHook cree le hook s'il n'existe pas (psgdpr absent : jamais appele, sans effet).
    foreach (['registerGDPRConsent', 'actionDeleteGDPRCustomer', 'actionExportGDPRData'] as $hook) {
        if (!$module->registerHook($hook)) {
            return false;
        }
    }

    // New French strings (consent, anti-spam messages) : same import as upgrade-8.3.1, but insert-only:
    // a translation row that already exists (possibly edited by the merchant) is never overwritten. Not blocking.
    if (method_exists($module, 'refreshTranslations')) {
        $module->refreshTranslations(null, true);
    }

    return true;
}
