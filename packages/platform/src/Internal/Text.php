<?php

declare(strict_types=1);

namespace Nubit\Platform\Internal;

/**
 * The text of a value whose type the caller does not control: a query string, a decoded JSON document, a console
 * option.
 *
 * @internal
 */
final class Text
{
    /**
     * The value as PHP prints it, when it has a text: a scalar, null or a Stringable. Null for anything else (a list,
     * an object with no text), which PHP would print as "Array" with a warning or refuse with an Error.
     */
    public static function ofOrNull(mixed $value): ?string
    {
        if (null === $value || is_scalar($value) || $value instanceof \Stringable) {
            return (string) $value;
        }

        return null;
    }

    /** The text of the value, or the name of its type when it has none: for messages. */
    public static function describe(mixed $value): string
    {
        return self::ofOrNull($value) ?? get_debug_type($value);
    }
}
