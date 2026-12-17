<?php

declare(strict_types=1);

namespace Everblock\Tools\Revision;

/**
 * Source et auteur de l'ecriture en cours, renseignes par chaque point d'entree.
 *
 * Statique et sans dependance : seule la lecture de l'employe du Context PrestaShop est protegee.
 */
final class RevisionContext
{
    public const DEFAULT_SOURCE = 'bo';
    public const SOURCES = ['bo', 'bulk', 'mcp', 'import', 'replace', 'restore', 'cli', 'upgrade'];

    private static string $source = self::DEFAULT_SOURCE;
    private static ?int $employeeId = null;

    public static function set(string $source, ?int $employeeId = null): void
    {
        if (!in_array($source, self::SOURCES, true)) {
            throw new \InvalidArgumentException('Unknown revision source "' . $source . '"');
        }

        self::$source = $source;
        self::$employeeId = $employeeId !== null && $employeeId > 0 ? $employeeId : null;
    }

    /**
     * Execute $callback avec la source donnee puis restaure le contexte precedent, meme en cas d'exception.
     *
     * @return mixed
     */
    public static function run(string $source, callable $callback, ?int $employeeId = null)
    {
        $previousSource = self::$source;
        $previousEmployeeId = self::$employeeId;
        self::set($source, $employeeId);

        try {
            return $callback();
        } finally {
            self::$source = $previousSource;
            self::$employeeId = $previousEmployeeId;
        }
    }

    public static function source(): string
    {
        return self::$source;
    }

    public static function employeeId(): ?int
    {
        if (self::$employeeId !== null) {
            return self::$employeeId;
        }

        $employee = self::contextEmployee();

        return $employee !== null ? (int) $employee->id : null;
    }

    public static function employeeName(): ?string
    {
        $employee = self::contextEmployee();
        if ($employee === null || (self::$employeeId !== null && self::$employeeId !== (int) $employee->id)) {
            return null;
        }

        $name = trim(trim((string) ($employee->firstname ?? '')) . ' ' . trim((string) ($employee->lastname ?? '')));

        return $name !== '' ? $name : null;
    }

    public static function reset(): void
    {
        self::$source = self::DEFAULT_SOURCE;
        self::$employeeId = null;
    }

    private static function contextEmployee(): ?object
    {
        if (!class_exists('\Context')) {
            return null;
        }

        $context = \Context::getContext();
        $employee = $context->employee ?? null;
        if (!is_object($employee) || !isset($employee->id) || (int) $employee->id <= 0) {
            return null;
        }

        return $employee;
    }
}
