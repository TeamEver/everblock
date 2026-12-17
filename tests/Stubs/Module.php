<?php

/**
 * Stub minimal de Module : modules actifs positionnables par les tests.
 */
class Module
{
    public $id = 1;
    public $name = 'everblock';

    /** @var string[] noms des modules installes et actifs */
    public static $activeModules = [];

    public static function isInstalled($name)
    {
        return in_array($name, self::$activeModules, true);
    }

    public static function isEnabled($name)
    {
        return in_array($name, self::$activeModules, true);
    }

    public function l($string, $specific = false)
    {
        return $string;
    }
}
