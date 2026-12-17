<?php

/**
 * Stub minimal de Context : langue et employe positionnables par les tests.
 */
class Context
{
    public $language;
    public $employee;
    public $shop;

    private static $instance;

    public static function getContext()
    {
        if (self::$instance === null) {
            self::$instance = new self();
            self::$instance->language = (object) ['id' => 1];
        }

        return self::$instance;
    }
}
