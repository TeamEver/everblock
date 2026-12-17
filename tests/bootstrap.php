<?php

/**
 * Bootstrap des tests d'integration d'Everblock.
 *
 * - connexion MySQL/MariaDB via EVERBLOCK_TEST_DSN (defaut mysql://root:root@127.0.0.1:3306/everblock_test) ;
 * - tables du module recreees a partir de sql/install.php, plus les tables du coeur lues par le module ;
 * - stubs des classes globales PrestaShop (tests/Stubs), charges seulement si la classe n'existe pas.
 *
 * Helpers : everblock_test_connection(), everblock_test_reset().
 */

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

define('_PS_VERSION_', '9.0.0');
define('_DB_PREFIX_', 'ps_');
define('_MYSQL_ENGINE_', 'InnoDB');

$moduleDir = dirname(__DIR__);

if (is_file($moduleDir . '/vendor/autoload.php')) {
    require_once $moduleDir . '/vendor/autoload.php';
}
if (is_file(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
} elseif (is_file('/usr/share/php/Doctrine/DBAL/autoload.php')) {
    require_once '/usr/share/php/Doctrine/DBAL/autoload.php';
}

/**
 * DSN des tests. Les tests vident et suppriment les tables everblock* : on refuse toute base dont le nom
 * ne contient pas "test", pour ne jamais toucher une base de boutique par erreur.
 */
function everblock_test_dsn_parts(): array
{
    $dsn = getenv('EVERBLOCK_TEST_DSN') ?: 'mysql://root:root@127.0.0.1:3306/everblock_test';
    $parts = parse_url($dsn);
    $database = ltrim((string) (($parts ?: [])['path'] ?? '/everblock_test'), '/');
    if (!is_array($parts) || stripos($database, 'test') === false) {
        fwrite(STDERR, 'Everblock tests refused to run: the database name "' . $database . '" must contain "test" (EVERBLOCK_TEST_DSN). The tests drop and truncate the everblock tables.' . PHP_EOL);
        exit(1);
    }

    return $parts;
}

function everblock_test_connection(): Connection
{
    static $connection = null;
    if ($connection === null) {
        $parts = everblock_test_dsn_parts();
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_mysql',
            'host' => $parts['host'] ?? '127.0.0.1',
            'port' => $parts['port'] ?? 3306,
            'user' => isset($parts['user']) ? rawurldecode($parts['user']) : 'root',
            'password' => isset($parts['pass']) ? rawurldecode($parts['pass']) : '',
            'dbname' => ltrim($parts['path'] ?? '/everblock_test', '/'),
            'charset' => 'utf8mb4',
        ]);
    }

    return $connection;
}

/**
 * Noms des tables du module (prefixe + everblock*) presentes en base.
 *
 * @return string[]
 */
function everblock_test_module_tables(): array
{
    return everblock_test_connection()->fetchFirstColumn(
        'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE ?',
        [str_replace('_', '\_', _DB_PREFIX_) . 'everblock%']
    );
}

/**
 * Vide toutes les tables du module et la configuration, a appeler dans setUp() des tests.
 * Les tables du coeur (hook, *_lang) sont laissees : un test qui les remplit les vide lui-meme.
 */
function everblock_test_reset(): void
{
    $connection = everblock_test_connection();
    $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
    foreach (array_merge(everblock_test_module_tables(), [_DB_PREFIX_ . 'configuration']) as $table) {
        $connection->executeStatement('TRUNCATE TABLE `' . $table . '`');
    }
    $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
}

function everblock_test_create_schema(): void
{
    $connection = everblock_test_connection();
    $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
    foreach (everblock_test_module_tables() as $table) {
        $connection->executeStatement('DROP TABLE `' . $table . '`');
    }
    $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');

    $sql = require dirname(__DIR__) . '/sql/install.php';
    foreach ($sql as $statement) {
        $connection->executeStatement($statement);
    }

    // Tables minimales du coeur lues par le module (colonnes utiles seulement).
    $core = [
        'hook' => '`id_hook` int unsigned NOT NULL AUTO_INCREMENT, `name` varchar(191) NOT NULL, `title` varchar(191) DEFAULT NULL, PRIMARY KEY (`id_hook`)',
        'configuration' => '`id_configuration` int unsigned NOT NULL AUTO_INCREMENT, `name` varchar(254) NOT NULL, `value` text, PRIMARY KEY (`id_configuration`), UNIQUE KEY `name` (`name`)',
        'cms_lang' => '`id_cms` int unsigned NOT NULL, `id_lang` int unsigned NOT NULL, `id_shop` int unsigned NOT NULL DEFAULT 1, `meta_title` varchar(255) DEFAULT NULL, `content` longtext, `link_rewrite` varchar(128) DEFAULT NULL, PRIMARY KEY (`id_cms`, `id_lang`, `id_shop`)',
        'product_lang' => '`id_product` int unsigned NOT NULL, `id_lang` int unsigned NOT NULL, `id_shop` int unsigned NOT NULL DEFAULT 1, `name` varchar(128) DEFAULT NULL, `description` longtext, `description_short` text, PRIMARY KEY (`id_product`, `id_lang`, `id_shop`)',
        'category_lang' => '`id_category` int unsigned NOT NULL, `id_lang` int unsigned NOT NULL, `id_shop` int unsigned NOT NULL DEFAULT 1, `name` varchar(128) DEFAULT NULL, `description` longtext, PRIMARY KEY (`id_category`, `id_lang`, `id_shop`)',
    ];
    foreach ($core as $table => $columns) {
        $connection->executeStatement('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . $table . '`');
        $connection->executeStatement('CREATE TABLE `' . _DB_PREFIX_ . $table . '` (' . $columns . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }
}

// Stubs PrestaShop : seulement si la vraie classe n'est pas chargee.
foreach (glob(__DIR__ . '/Stubs/*.php') as $stub) {
    if (!class_exists(basename($stub, '.php'), false)) {
        require_once $stub;
    }
}

everblock_test_create_schema();
