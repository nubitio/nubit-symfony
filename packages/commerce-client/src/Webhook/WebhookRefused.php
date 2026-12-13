<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Webhook;

/**
 * A call to the webhook endpoint that does not carry a valid `Nb-Signature`. Answer it 403: the ERP retries, but a
 * wrong secret never heals by itself, so log the reason — this is how a rotated secret shows up.
 */
final class WebhookRefused extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
    ) {
        parent::__construct('ERP webhook refused: ' . $reason);
    }
}
