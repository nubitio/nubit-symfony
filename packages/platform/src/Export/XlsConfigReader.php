<?php

declare(strict_types=1);

namespace Nubit\Platform\Export;

final class XlsConfigReader
{
    /**
     * @param array<array-key, mixed> $config
     */
    public function string(array $config, string $key): ?string
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return null;
        }

        return (string) $config[$key];
    }

    /**
     * @param array<array-key, mixed> $config
     */
    public function width(array $config): float|string|null
    {
        $value = $config['width'] ?? null;
        if ($value === null) {
            return null;
        }

        return is_float($value) || is_int($value) ? (float) $value : (string) $value;
    }
}
