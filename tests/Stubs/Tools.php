<?php

/**
 * Stub minimal de Tools : seulement les méthodes appelées par le code sous test.
 */
class Tools
{
    public static function getToken($page = true, $context = null)
    {
        return 'test-token';
    }

    public static function file_get_contents($url)
    {
        return @file_get_contents((string) $url);
    }
}
