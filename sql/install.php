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

if (!defined('_PS_VERSION_')) {
    exit;
}

$sql = [];

$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'everblock` (
        `id_everblock` int(10) unsigned NOT NULL auto_increment,
        `name` text NOT NULL,
        `id_hook` int(10) unsigned NOT NULL,
        `only_home` int(10) unsigned DEFAULT NULL,
        `only_category` int(10) unsigned DEFAULT NULL,
        `only_category_product` int(10) unsigned DEFAULT NULL,
        `only_manufacturer` int(10) unsigned DEFAULT NULL,
        `only_supplier` int(10) unsigned DEFAULT NULL,
        `only_cms_category` int(10) unsigned DEFAULT NULL,
        `obfuscate_link` int(10) unsigned DEFAULT NULL,
        `add_container` int(10) unsigned DEFAULT NULL,
        `lazyload` int(10) unsigned DEFAULT NULL,
        `device` int(10) unsigned NOT NULL DEFAULT 0,
        `id_shop` int(10) unsigned NOT NULL DEFAULT 1,
        `position` int(10) unsigned DEFAULT 0,
        `categories` text DEFAULT NULL,
        `manufacturers` text DEFAULT NULL,
        `suppliers` text DEFAULT NULL,
        `cms_categories` text DEFAULT NULL,
        `groups` text DEFAULT NULL,
        `background` varchar(255) DEFAULT NULL,
        `css_class` varchar(255) DEFAULT NULL,
        `data_attribute` varchar(255) DEFAULT NULL,
        `bootstrap_class` varchar(255) DEFAULT NULL,
        `modal` int(10) unsigned NOT NULL DEFAULT 0,
        `delay` int(10) unsigned NOT NULL DEFAULT 0,
        `timeout` int(10) unsigned NOT NULL DEFAULT 0,
        `date_start` DATETIME DEFAULT NULL,
        `date_end` DATETIME DEFAULT NULL,
        `active` int(10) unsigned NOT NULL DEFAULT 0,
        PRIMARY KEY (`id_everblock`, `id_shop`)
    ) ENGINE='._MYSQL_ENGINE_.' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci';

$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'everblock_lang` (
    	`id_everblock` int(10) unsigned NOT NULL,
        `id_lang` int(10) unsigned NOT NULL,
    	`content` text DEFAULT NULL,
        `custom_code` text DEFAULT NULL,
    	PRIMARY KEY (`id_everblock`, `id_lang`)
    ) ENGINE='._MYSQL_ENGINE_.' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci';

// Shortcodes
$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'everblock_shortcode` (
        `id_everblock_shortcode` int(10) unsigned NOT NULL auto_increment,
        `shortcode` text DEFAULT NULL,
        `id_shop` int(10) unsigned NOT NULL,
        PRIMARY KEY (`id_everblock_shortcode`, `id_shop`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci';

$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'everblock_shortcode_lang` (
        `id_everblock_shortcode` int(10) unsigned NOT NULL,
        `id_lang` int(10) unsigned NOT NULL,
        `title` text DEFAULT NULL,
        `content` text DEFAULT NULL,
        PRIMARY KEY (`id_everblock_shortcode`, `id_lang`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci';

/* Tabs */
$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'everblock_tabs` (
         `id_everblock_tabs` int(10) unsigned NOT NULL auto_increment,
         `id_product` int(10) unsigned NOT NULL,
         `id_tab` int(10) unsigned DEFAULT 0,
         `id_shop` int(10) unsigned DEFAULT 0,
         PRIMARY KEY (`id_everblock_tabs`, `id_tab`))
         ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;';

$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'everblock_tabs_lang` (
         `id_everblock_tabs` int(10) unsigned NOT NULL,
         `id_lang` int(10) unsigned NOT NULL,
         `title` varchar(255) DEFAULT NULL,
         `content` text DEFAULT NULL,
         PRIMARY KEY (`id_everblock_tabs`, `id_lang`))
         ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;';

/* Tabs */
$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'everblock_flags` (
         `id_everblock_flags` int(10) unsigned NOT NULL auto_increment,
         `id_product` int(10) unsigned NOT NULL,
         `id_flag` int(10) unsigned DEFAULT 0,
         `id_shop` int(10) unsigned DEFAULT 0,
         PRIMARY KEY (`id_everblock_flags`, `id_flag`))
         ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;';

$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'everblock_flags_lang` (
         `id_everblock_flags` int(10) unsigned NOT NULL,
         `id_lang` int(10) unsigned NOT NULL,
         `title` varchar(255) DEFAULT NULL,
         `content` text DEFAULT NULL,
         PRIMARY KEY (`id_everblock_flags`, `id_lang`))
         ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;';

$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'everblock_modal` (
        `id_everblock_modal` int(10) unsigned NOT NULL auto_increment,
        `id_product` int(10) unsigned NOT NULL,
        `id_shop` int(10) unsigned NOT NULL,
        `file` varchar(255) DEFAULT NULL,
        `button_file` varchar(255) DEFAULT NULL,
        PRIMARY KEY (`id_everblock_modal`))
        ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;';

$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'everblock_modal_lang` (
        `id_everblock_modal` int(10) unsigned NOT NULL,
        `id_lang` int(10) unsigned NOT NULL,
        `content` text DEFAULT NULL,
        `button_label` text DEFAULT NULL,
        PRIMARY KEY (`id_everblock_modal`, `id_lang`))
        ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;';

// Pages
$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'everblock_page` (
        `id_everblock_page` int(10) unsigned NOT NULL auto_increment,
        `id_shop` int(10) unsigned NOT NULL DEFAULT 1,
        `groups` text DEFAULT NULL,
        `cover_image` varchar(255) DEFAULT NULL,
        `active` int(10) unsigned NOT NULL DEFAULT 1,
        `position` int(10) unsigned NOT NULL DEFAULT 0,
        `date_add` DATETIME DEFAULT NULL,
        `date_upd` DATETIME DEFAULT NULL,
        PRIMARY KEY (`id_everblock_page`, `id_shop`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;';

$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'everblock_page_lang` (
        `id_everblock_page` int(10) unsigned NOT NULL,
        `id_lang` int(10) unsigned NOT NULL,
        `name` varchar(255) DEFAULT NULL,
        `title` varchar(255) DEFAULT NULL,
        `meta_description` text DEFAULT NULL,
        `short_description` text DEFAULT NULL,
        `link_rewrite` varchar(255) DEFAULT NULL,
        `content` text DEFAULT NULL,
        PRIMARY KEY (`id_everblock_page`, `id_lang`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;';

return $sql;
