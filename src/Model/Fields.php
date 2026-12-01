<?php

declare(strict_types=1);

namespace Kemo\Monri\Model;

use Kemo\Monri\Exception\MonriException;

/**
 * Typed reads of a decoded Monri answer. A missing or wrong required field throws MonriException, never a TypeError,
 * so a caller that catches MonriException around an API call also catches an answer of an unexpected shape.
 *
 * @internal
 */
final class Fields
{
    /** @param array<string, mixed> $data */
    public static function string(array $data, string $key, string $model): string
    {
        return self::optionalString($data, $key)
            ?? throw new MonriException("Monri {$model}: the field {$key} is missing or not a string");
    }

    /**
     * A scalar as a string; null for a missing, null or structured value.
     *
     * @param array<string, mixed> $data
     */
    public static function optionalString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return \is_scalar($value) ? (string) $value : null;
    }

    /**
     * An int, or a string of digits such as "1000".
     *
     * @param array<string, mixed> $data
     */
    public static function int(array $data, string $key, string $model): int
    {
        $value = $data[$key] ?? null;
        if (\is_int($value)) {
            return $value;
        }
        if (\is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new MonriException("Monri {$model}: the field {$key} is missing or not an integer");
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    public static function optionalObject(array $data, string $key): ?array
    {
        $value = $data[$key] ?? null;
        if (!\is_array($value)) {
            return null;
        }

        $object = [];
        foreach ($value as $name => $item) {
            $object[(string) $name] = $item;
        }

        return $object;
    }
}
