<?php

declare(strict_types=1);

namespace Everblock\Tools\Revision;

/**
 * Enregistre le module sur le hook d'un bloc, comme le fait un enregistrement normal du formulaire.
 */
final class HookRegistrar
{
    public static function register(int $hookId): void
    {
        if ($hookId <= 0) {
            return;
        }

        $hookName = \Hook::getNameById($hookId);
        if (!$hookName || !\Validate::isHookName($hookName)) {
            return;
        }

        $module = \Module::getInstanceByName('everblock');
        if (!$module instanceof \Module || $module->isRegisteredInHook($hookName)) {
            return;
        }

        $module->registerHook($hookName);
    }
}
