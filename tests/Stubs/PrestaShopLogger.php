<?php

/**
 * Stub minimal de PrestaShopLogger : les messages sont conservés pour les assertions.
 */
class PrestaShopLogger
{
    public static $logs = [];

    public static function addLog($message, $severity = 1, $errorCode = null, $objectType = null, $objectId = null, $allowDuplicate = false, $idEmployee = null)
    {
        self::$logs[] = [$message, $severity];

        return true;
    }
}
