<?php

declare(strict_types=1);

namespace Nubit\Platform\Exception;

use Nubit\Platform\Internal\Text;

class NotFoundException extends ServiceException
{
    public static function forResource(string $resource, mixed $identifier): self
    {
        return new self(sprintf('%s with identifier "%s" not found', $resource, Text::describe($identifier)), 404);
    }
}
