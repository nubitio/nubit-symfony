# nubitio/subscription-bundle

Subscriptions for a Symfony SaaS, whoever charges them. The billing provider (the Nubit ERP, Stripe, Culqi, your own
code) owns the prices, the charges and the invoices; the product only applies what the provider says the subscription
is, and decides what that means inside the product. This bundle is that second half, shared by every product.

It holds:

- **`BillingProvider`**: the interface a provider implements. Three methods: `isConfigured()`, `fetch()` (the current
  state of one subscriber's subscription) and `parseWebhook()` (check the signature of a webhook and read it). Selling
  (checkout, plan changes, invoices) is done with the provider's own SDK, not through this interface.
- **`SubscriptionState`** and **`SubscriptionStatus`**: the full state of a subscription, in five statuses every
  provider is mapped to: `pending`, `active`, `past_due`, `suspended`, `canceled`.
- **`SubscriptionApplier`**: the one writer of a subscriber's billing fields. Every state is a full state, and an older
  one is ignored, so each webhook is applied once: a retried or duplicated delivery cannot move a subscriber backwards.
- **`SubscriptionEventHandler`**: applies a webhook's state to its subscriber. Every outcome is answered 200.
- **`Reconciler`** and `nubit:subscription:reconcile`: the hourly safety net that asks the provider for every managed
  subscriber and heals what a lost webhook left wrong.
- **`SkuMap`**: plan limits by item name (`<product>.<plan>`, `<product>.<addon>.<plan>`, `<product>.pack-<name>`,
  `.annual`), for the `EntitlementGranter` that turns a plan into the product's limits.
- **Access**: the 14-day `Trial`, `AccessPolicy` (trialing, trial expired, active, past due, lapsed) and the opt-in
  `ReadOnlyGuard`, which answers `402` to writes of a subscriber whose trial ended or whose subscription lapsed.

What a plan *means* (limits, features, which plan sells which add-on) stays in the product.

## Providers

| Provider | Package |
| --- | --- |
| Nubit ERP (`/api/v1`, `Nb-Signature`) | `nubitio/erp-sdk` |
| Anything else | implement `BillingProvider` (below) |

## Install

```bash
composer require nubitio/subscription-bundle
```

```yaml
# config/packages/nubit_subscription.yaml
nubit_subscription:
    # provider: App\Billing\StripeProvider   # only when no provider bundle aliases BillingProvider
    sku:
        product: illari
        addons: { extra-student: active_students, extra-branch: branches }
        # packs: { inbox.pack-5k: 5000 }
    read_only_guard:
        enabled: true
        allowed_routes: [app_subscription_checkout, app_subscription_show]
        allowed_route_prefixes: [app_auth_]
```

Without a provider there is no reconciliation: the product keeps managing plans by hand, and the trial and read-only
guard still work.

## What the product implements

```php
use Nubit\SubscriptionBundle\Subscription\Subscriber;

final class Tenant implements Subscriber
{
    public function billingReference(): string { return (string) $this->id; } // the id the provider knows it by
    public function billingLabel(): string { return $this->name; }
    public function billingStatus(): ?string { return $this->billingStatus; } // a SubscriptionStatus value
    public function billingEventAt(): ?\DateTimeImmutable { return $this->billingEventAt; }
    public function recordBilling(string $status, \DateTimeImmutable $eventAt, ?\DateTimeImmutable $nextDueAt, bool $cancelAtPeriodEnd): void { /* store them */ }
    public function trialEndsAt(): ?\DateTimeImmutable { return $this->trialEndsAt; }
}
```

Then register, as services:

- a `SubscriberStore` (find by reference, list those a provider manages, save);
- an `EntitlementGranter`, to turn an `active` or `past_due` state into the product's plan and add-ons (`SkuMap::interpret()`
  reads `$state->items`); optional;
- a `CurrentSubscriberResolver`, when the read-only guard is enabled;
- optionally your own `ReadOnlyResponder`, to word or render the 402 differently.

## Writing a provider

```php
use Nubit\SubscriptionBundle\Provider\BillingProvider;

final class StripeProvider implements BillingProvider
{
    public function isConfigured(): bool { return '' !== $this->secretKey; }

    public function fetch(Subscriber $subscriber): ?SubscriptionState
    {
        // Ask Stripe for the subscription whose metadata names $subscriber->billingReference() and map it:
        // trialing/active => Active, past_due => PastDue, unpaid => Suspended, canceled => Canceled, incomplete => Pending.
        // Throw a BillingProviderException (retryable: true on an outage) when Stripe fails.
    }

    public function parseWebhook(Request $request): ProviderEvent
    {
        // Verify Stripe-Signature (throw WebhookRefused if it fails), then return a ProviderEvent with the subscriber
        // reference and, for customer.subscription.*, the mapped SubscriptionState.
    }
}
```

## The webhook endpoint

The route stays in the product, so it can also handle the provider's other events:

```php
#[Route('/webhooks/billing', methods: ['POST'])]
public function __invoke(Request $request, BillingProvider $provider, SubscriptionEventHandler $handler): Response
{
    try {
        $event = $provider->parseWebhook($request);
    } catch (WebhookRefused $e) {
        $this->logger->warning($e->getMessage());

        return new Response('', 403);
    }
    $handler->handle($event); // every outcome is answered 200: the reconciliation heals what was dropped
    // $event->type and $event->payload for anything that is not a subscription (a pack paid, prices changed)

    return new Response('', 200);
}
```

## Scheduling

Run `bin/console nubit:subscription:reconcile` hourly. It exits 0 while the provider is not set up and 1 when a
subscriber could not be checked.

## Messages

Exception messages are in English and meant for logs. Show your users your own words, chosen from
`BillingProviderException::$errorCode` and `$retryable`. The 402 messages of `DefaultReadOnlyResponder` are in Spanish;
pass your own to its constructor or replace the `ReadOnlyResponder` service.
