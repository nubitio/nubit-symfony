<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Webhook;

/**
 * A call to the webhook endpoint that the provider did not sign, or signed with another secret. Answer it 403: the
 * provider retries, but a wrong secret never heals by itself, so log the reason — this is how a rotated secret shows up.
 */
final class WebhookRefused extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
    ) {
        parent::__construct('Billing webhook refused: ' . $reason);
    }
}
