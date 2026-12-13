<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Provider;

use Nubit\SubscriptionBundle\Subscription\Subscriber;
use Nubit\SubscriptionBundle\Subscription\SubscriptionState;
use Nubit\SubscriptionBundle\Webhook\ProviderEvent;
use Nubit\SubscriptionBundle\Webhook\WebhookRefused;
use Symfony\Component\HttpFoundation\Request;

/**
 * Whoever charges the subscriptions: the Nubit ERP (`nubitio/erp-sdk`), Stripe, Culqi, a product's own code. The
 * package only needs to read state from it; selling (checkout, plan changes, invoices) is done through the provider's
 * own SDK, which knows its prices and screens. Register one implementation as a service; the bundle aliases it when it
 * is the only one, or set `nubit_subscription.provider`.
 */
interface BillingProvider
{
    /** False while the provider is not set up (keys missing): nothing is asked and nothing is reconciled. */
    public function isConfigured(): bool;

    /**
     * The subscriber's subscription as the provider sees it now, or null when the provider has none for it.
     *
     * @throws BillingProviderException
     */
    public function fetch(Subscriber $subscriber): ?SubscriptionState;

    /**
     * Checks that a call to the product's webhook endpoint really comes from the provider, and reads it.
     *
     * @throws WebhookRefused when the call is not authentic (answer it 403)
     */
    public function parseWebhook(Request $request): ProviderEvent;
}
