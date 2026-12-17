<?php

/**
 * Stub minimal de Validate.
 */
class Validate
{
    public static function isEmail($email)
    {
        return (bool) filter_var((string) $email, FILTER_VALIDATE_EMAIL);
    }
}
