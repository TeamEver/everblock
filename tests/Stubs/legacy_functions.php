<?php

/**
 * Stubs des fonctions globales d'echappement SQL de PrestaShop.
 */
if (!function_exists('pSQL')) {
    function pSQL($string, $htmlOk = false)
    {
        return addslashes((string) $string);
    }
}

if (!function_exists('bqSQL')) {
    function bqSQL($string)
    {
        return str_replace('`', '\`', (string) $string);
    }
}
