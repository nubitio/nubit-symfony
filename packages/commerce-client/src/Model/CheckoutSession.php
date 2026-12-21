<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Model;

/** Where to send the person to pay the first charge of a new subscription (the page also saves the card). */
final readonly class CheckoutSession
{
    public function __construct(
        public string $subscriptionId,
        public int $totalCents,
        public string $checkoutUrl,
    ) {}
}
