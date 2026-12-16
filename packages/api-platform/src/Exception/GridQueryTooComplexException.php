<?php

declare(strict_types=1);

namespace Nubit\ApiPlatform\Exception;

use Nubit\Platform\Exception\ServiceException;

/**
 * A grid query that asks for more work than one request is allowed to cost.
 *
 * Client input, so it becomes a 400. It is refused rather than trimmed: dropping
 * criteria from a filter returns rows the user asked to exclude, and nothing on
 * screen would say so.
 */
final class GridQueryTooComplexException extends ServiceException {}
