<?php

/**
 * Stub minimal de Cache : aucune donnee conservee.
 */
class Cache
{
    public static function clean($key)
    {
        return true;
    }

    public static function retrieve($key)
    {
        return null;
    }

    public static function isStored($key)
    {
        return false;
    }

    public static function store($key, $value)
    {
        return true;
    }
}
