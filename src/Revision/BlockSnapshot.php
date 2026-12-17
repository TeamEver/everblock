<?php

declare(strict_types=1);

namespace Everblock\Tools\Revision;

use Everblock\Tools\Entity\Block;

/**
 * Etat complet d'un bloc, sous forme de tableau serialisable (une version).
 */
final class BlockSnapshot
{
    public const DATA_VERSION = 1;

    private const EXCLUDED_FIELDS = ['id', 'id_everblock'];
    /** Champs du snapshot jamais reappliques : une version ne deplace pas un bloc d'une boutique a l'autre. */
    private const NOT_RESTORED_FIELDS = ['id_shop'];
    private const LANG_FIELDS = ['content', 'custom_code'];
    private const SUMMARY_LIMIT = 255;

    /**
     * @return array<string, mixed>
     */
    public static function fromBlock(Block $block): array
    {
        $snapshot = [];
        foreach (self::fields() as $field) {
            $value = $block->{$field};
            if (in_array($field, self::LANG_FIELDS, true)) {
                $langs = [];
                foreach ((array) $value as $langId => $text) {
                    $langs[(string) $langId] = (string) $text;
                }
                $value = $langs;
            }
            $snapshot[$field] = $value;
        }

        return $snapshot;
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public static function encode(array $snapshot): string
    {
        return json_encode(self::sortKeys($snapshot), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    public static function decode(string $json, int $dataVersion): array
    {
        if ($dataVersion !== self::DATA_VERSION) {
            throw new \RuntimeException('Unsupported block snapshot version ' . $dataVersion);
        }

        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Invalid block snapshot');
        }

        return $decoded;
    }

    /**
     * Copie l'instantane sur $target ; les langues absentes de l'instantane gardent leur valeur actuelle.
     *
     * @param array<string, mixed> $snapshot
     */
    public static function applyTo(array $snapshot, Block $target): Block
    {
        foreach (self::fields() as $field) {
            if (in_array($field, self::NOT_RESTORED_FIELDS, true) || !array_key_exists($field, $snapshot)) {
                continue;
            }
            if (in_array($field, self::LANG_FIELDS, true)) {
                if (!is_array($snapshot[$field])) {
                    continue;
                }
                $merged = $target->{$field};
                foreach ($snapshot[$field] as $langId => $text) {
                    if (is_scalar($text) || $text === null) {
                        $merged[(int) $langId] = (string) $text;
                    }
                }
                $target->{$field} = $merged;
                continue;
            }
            $property = new \ReflectionProperty(Block::class, $field);
            $type = $property->getType();
            $value = self::coerce($snapshot[$field], $type instanceof \ReflectionNamedType ? $type : null, $found);
            if ($found) {
                $target->{$field} = $value;
            }
        }

        return $target;
    }

    /**
     * Bloc tel qu'il serait avec l'etat de cette version (ou de ce brouillon) applique sur $live,
     * sans rien ecrire en base. $live fournit les identifiants et la boutique.
     *
     * @param array<string, mixed> $revision ligne de everblock_revision
     */
    public static function applyRevisionTo(array $revision, Block $live): Block
    {
        $snapshot = self::decode((string) $revision['data'], (int) $revision['data_version']);
        unset($snapshot[DraftManager::BASE_KEY]);

        return self::applyTo($snapshot, $live);
    }

    /**
     * Convertit $value vers le type declare de la propriete ; $accepted vaut false si la valeur est incompatible.
     *
     * @param mixed $value
     *
     * @return mixed
     */
    private static function coerce($value, ?\ReflectionNamedType $type, ?bool &$accepted)
    {
        $accepted = true;
        if ($type === null) {
            return $value;
        }
        if ($value === null) {
            $accepted = $type->allowsNull();

            return null;
        }
        $name = $type->getName();
        if ($name === 'array') {
            $accepted = is_array($value);

            return $value;
        }
        if (!is_scalar($value)) {
            $accepted = false;

            return null;
        }
        switch ($name) {
            case 'string':
                return (string) $value;
            case 'int':
                if (is_bool($value) || is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', trim($value)))) {
                    return (int) $value;
                }
                break;
            case 'bool':
                if (is_bool($value) || $value === 0 || $value === 1 || (is_string($value) && in_array(trim($value), ['0', '1'], true))) {
                    return (bool) (is_string($value) ? (int) $value : $value);
                }
                break;
            default:
                return $value;
        }
        $accepted = false;

        return null;
    }

    /**
     * Resume en anglais (traduit a l'affichage) des champs modifies.
     *
     * @param array<string, mixed>|null $before
     * @param array<string, mixed> $after
     */
    public static function summarize(?array $before, array $after): string
    {
        if ($before === null) {
            return 'created';
        }

        $labels = [];
        foreach (array_keys($after + $before) as $field) {
            $old = $before[$field] ?? null;
            $new = $after[$field] ?? null;
            if (in_array($field, self::LANG_FIELDS, true)) {
                $old = (array) $old;
                $new = (array) $new;
                $changed = [];
                foreach (array_keys($new + $old) as $langId) {
                    if (($old[$langId] ?? null) !== ($new[$langId] ?? null)) {
                        $changed[] = (string) $langId;
                    }
                }
                if ($changed !== []) {
                    sort($changed);
                    $labels[] = $field . ' (' . implode(', ', $changed) . ')';
                }
                continue;
            }
            if (self::sortKeys($old) === self::sortKeys($new)) {
                continue;
            }
            $label = in_array($field, ['date_start', 'date_end'], true) ? 'dates' : $field;
            if (!in_array($label, $labels, true)) {
                $labels[] = $label;
            }
        }

        if ($labels === []) {
            return 'no change';
        }

        $summary = implode(', ', $labels) . ' changed';
        if (strlen($summary) > self::SUMMARY_LIMIT) {
            $summary = rtrim(substr($summary, 0, self::SUMMARY_LIMIT - 3)) . '...';
        }

        return $summary;
    }

    /**
     * @return string[]
     */
    private static function fields(): array
    {
        $fields = [];
        foreach ((new \ReflectionClass(Block::class))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic() || in_array($property->getName(), self::EXCLUDED_FIELDS, true)) {
                continue;
            }
            $fields[] = $property->getName();
        }

        return $fields;
    }

    /**
     * @param mixed $value
     *
     * @return mixed
     */
    private static function sortKeys($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::sortKeys($item);
        }
        ksort($value, SORT_STRING);

        return $value;
    }
}
