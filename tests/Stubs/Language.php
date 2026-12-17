<?php

/**
 * Stub minimal de Language : une seule langue (id 1, iso fr).
 */
class Language
{
    public static function getLanguages($active = true)
    {
        return [['id_lang' => 1, 'iso_code' => 'fr']];
    }
}
