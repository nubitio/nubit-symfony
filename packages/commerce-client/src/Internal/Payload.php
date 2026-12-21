<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Internal;

/**
 * Typed reads of the ERP's JSON. The ERP is another service: a field can be missing or of an unexpected type after a
 * deploy on either side, so every read says what it falls back to instead of casting `mixed`.
 *
 * @internal
 */
final class Payload
{
    /** @param array<array-key, mixed> $data */
    public static function string(array $data, string $key, string $default = ''): string
    {
        if (\is_string($data[$key] ?? null)) {
            return $data[$key];
        }
        if (\is_int($data[$key] ?? null)) {
            return (string) $data[$key];
        }

        return $default;
    }

    /** @param array<array-key, mixed> $data */
    public static function nullableString(array $data, string $key): ?string
    {
        return \is_string($data[$key] ?? null) || \is_int($data[$key] ?? null) ? self::string($data, $key) : null;
    }

    /** @param array<array-key, mixed> $data */
    public static function int(array $data, string $key, int $default = 0): int
    {
        if (\is_int($data[$key] ?? null)) {
            return $data[$key];
        }
        if (\is_string($data[$key] ?? null) && is_numeric($data[$key])) {
            return (int) $data[$key];
        }

        return $default;
    }

    /** @param array<array-key, mixed> $data */
    public static function nullableInt(array $data, string $key): ?int
    {
        return null === ($data[$key] ?? null) ? null : self::int($data, $key);
    }

    /** @param array<array-key, mixed> $data */
    public static function bool(array $data, string $key, bool $default = false): bool
    {
        return \is_bool($data[$key] ?? null) ? $data[$key] : $default;
    }

    /** @param array<array-key, mixed> $data */
    public static function date(array $data, string $key): ?\DateTimeImmutable
    {
        if (!\is_string($data[$key] ?? null) || '' === $data[$key]) {
            return null;
        }
        try {
            return new \DateTimeImmutable($data[$key]);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * A nested JSON object, or null.
     *
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>|null
     */
    public static function object(array $data, string $key): ?array
    {
        return \is_array($data[$key] ?? null) ? $data[$key] : null;
    }

    /**
     * A JSON list of objects; anything in it that is not an object is dropped.
     *
     * @param array<array-key, mixed> $data
     *
     * @return list<array<array-key, mixed>>
     */
    public static function objects(array $data, string $key): array
    {
        if (!\is_array($data[$key] ?? null)) {
            return [];
        }
        $objects = [];
        foreach (array_keys($data[$key]) as $index) {
            if (\is_array($data[$key][$index] ?? null)) {
                $objects[] = $data[$key][$index];
            }
        }

        return $objects;
    }

    /**
     * A JSON object of scalars (entitlements, grants): anything that is not an int or a bool is dropped.
     *
     * @param array<array-key, mixed> $data
     *
     * @return array<string, int|bool>
     */
    public static function scalars(array $data, string $key): array
    {
        if (!\is_array($data[$key] ?? null)) {
            return [];
        }
        $scalars = [];
        foreach (array_keys($data[$key]) as $name) {
            if (\is_int($data[$key][$name] ?? null) || \is_bool($data[$key][$name] ?? null)) {
                $scalars[(string) $name] = $data[$key][$name];
            }
        }

        return $scalars;
    }

    /**
     * A decoded JSON body as an object; anything else (a list, a scalar, invalid JSON) is an empty one.
     *
     * @return array<array-key, mixed>
     */
    public static function decode(string $json): array
    {
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return \is_array($decoded) ? $decoded : [];
    }
}
