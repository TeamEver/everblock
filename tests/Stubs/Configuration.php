<?php

/**
 * Stub minimal de Configuration, adossé à la table ps_configuration de test.
 * Non livré (tests/ n'est pas dans config/allowed_files.php).
 */
class Configuration
{
    public static function get($key, $idLang = null, $idShopGroup = null, $idShop = null, $default = false)
    {
        $value = everblock_test_connection()->fetchOne('SELECT `value` FROM `' . _DB_PREFIX_ . 'configuration` WHERE `name` = ?', [(string) $key]);

        return $value === false ? $default : $value;
    }

    public static function updateValue($key, $values, $html = false, $idShopGroup = null, $idShop = null)
    {
        $connection = everblock_test_connection();
        $table = _DB_PREFIX_ . 'configuration';
        if ($connection->fetchOne('SELECT COUNT(*) FROM `' . $table . '` WHERE `name` = ?', [(string) $key]) > 0) {
            $connection->update($table, ['value' => (string) $values], ['name' => (string) $key]);
        } else {
            $connection->insert($table, ['name' => (string) $key, 'value' => (string) $values]);
        }

        return true;
    }

    public static function deleteByName($key)
    {
        everblock_test_connection()->delete(_DB_PREFIX_ . 'configuration', ['name' => (string) $key]);

        return true;
    }

    public static function getGlobalValue($key)
    {
        return self::get($key);
    }

    public static function updateGlobalValue($key, $values)
    {
        return self::updateValue($key, $values);
    }
}
