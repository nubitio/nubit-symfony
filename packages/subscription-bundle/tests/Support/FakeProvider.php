<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Tests\Support;

use Nubit\SubscriptionBundle\Provider\BillingProvider;
use Nubit\SubscriptionBundle\Provider\BillingProviderException;
use Nubit\SubscriptionBundle\Subscription\Subscriber;
use Nubit\SubscriptionBundle\Subscription\SubscriptionState;
use Nubit\SubscriptionBundle\Webhook\ProviderEvent;
use Nubit\SubscriptionBundle\Webhook\WebhookRefused;
use Symfony\Component\HttpFoundation\Request;

/** A billing provider answering from a script: by subscriber reference, a state, null (none) or an exception. */
final class FakeProvider implements BillingProvider
{
    /** @var list<string> references asked for, in order */
    public array $asked = [];

    /** @param array<array-key, SubscriptionState|BillingProviderException|null> $answers by reference; PHP keys '7' as 7 */
    public function __construct(
        private array $answers = [],
        private bool $configured = true,
    ) {}

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function fetch(Subscriber $subscriber): ?SubscriptionState
    {
        $reference = $subscriber->billingReference();
        $this->asked[] = $reference;
        $answer = $this->answers[$reference] ?? null;
        if ($answer instanceof BillingProviderException) {
            throw $answer;
        }

        return $answer;
    }

    public function parseWebhook(Request $request): ProviderEvent
    {
        throw new WebhookRefused('the fake provider receives no webhooks');
    }
}
