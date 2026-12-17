<?php

/**
 * Stub minimal de Hook : aucun module ne greffe de sortie.
 */
class Hook
{
    public static $outputs = [];

    /** @var callable|null */
    public static $callback;

    public static function exec($hookName, $params = [], $idModule = null, $arrayReturn = false)
    {
        if (self::$callback !== null) {
            return call_user_func(self::$callback, $hookName);
        }

        return self::$outputs[$hookName] ?? '';
    }
}
