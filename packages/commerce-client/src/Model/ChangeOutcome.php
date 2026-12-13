<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Model;

/** The result of asking the ERP for a change: whether it was made, and where to pay if payment is needed. */
final readonly class ChangeOutcome
{
    public const string AWAITING_PAYMENT = 'awaiting_payment';
    public const string SCHEDULED = 'scheduled';
    public const string APPLIED = 'applied';
    public const string UNCHANGED = 'unchanged';

    public function __construct(
        /** One of the constants: awaiting_payment, scheduled, applied or unchanged. */
        public string $status,
        public Quote $quote,
        public ?string $paymentUrl,
        public SubscriptionState $subscription,
    ) {}
}
