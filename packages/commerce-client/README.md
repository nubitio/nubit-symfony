# nubitio/commerce-client

How a Nubit product sells itself through the Nubit ERP. The ERP (Nubit Labs' own tenant) owns the catalog, the prices,
the subscriptions, the card charges and the SUNAT vouchers; the product only asks for things and applies what the ERP
says. This package is the product's side of that conversation, shared so that Illari, Inbox, control and the next
product stop each keeping their own copy.

It holds:

- **`CommerceClient`**: the ERP's `/api/v1` product API (catalog, subscription, checkout, offers, quotes and changes,
  cancel and resume, pack purchases, charges and their PDFs, the card on file and a link to replace it, customer data,
  personal-data erasure). Every failure is a
  `CommerceException`: a refusal keeps the ERP's error code, an outage is `retryable`.
- **Webhooks**: `WebhookReceiver` checks `Nb-Signature` (HMAC-SHA256 of `"<t>.<body>"`, five minutes of tolerance) and
  `SubscriptionEventHandler` applies `subscription.*` events.
- **`SubscriptionApplier`**: the one writer of a subscriber's billing fields. Idempotent; an older state never moves a
  subscriber backwards.
- **`Reconciler`** and `nubit:commerce:reconcile`: the hourly safety net that heals lost webhooks.
- **`SkuMap`**: the SKU naming convention (`<product>.<plan>`, `<product>.<addon>.<plan>`, `<product>.pack-<name>`,
  `.annual`).
- **Access**: the 14-day `Trial`, `AccessPolicy` (trialing, trial expired, active, past due, lapsed: suspended, paused
  or canceled) and the opt-in `ReadOnlyGuard`, which answers `402` to writes of a subscriber whose trial ended or whose
  subscription lapsed. Every product answers the same body, `{code, message, error, manage_url?}`, so its screens can
  show one "subscription suspended" page instead of an error in each list.

What a plan *means* (limits, features, which plan sells which add-on) stays in the product.

## Install

```bash
composer require nubitio/commerce-client
```

```yaml
# config/packages/nubit_commerce_client.yaml
nubit_commerce_client:
    erp:
        base_url: '%env(BILLING_URL)%'            # the ERP as the product's server reaches it
        api_key: '%env(BILLING_API_KEY)%'         # ERP key, preset "Suscripciones de un producto"
        webhook_secret: '%env(BILLING_WEBHOOK_SECRET)%'
    sku:
        product: illari
        addons: { extra-student: active_students, extra-branch: branches }
        # packs: { inbox.pack-5k: 5000 }
    webhook:
        refetch: false                            # true: read the subscription again on each event, as the ERP's control plane does
    read_only_guard:
        enabled: true
        manage_url: /suscripcion                  # sent as manage_url in the 402 body
        allowed_routes: [app_subscription_checkout, app_subscription_show]
        allowed_route_prefixes: [app_auth_]
```

Leave any `erp` value empty and nothing is sent: the product keeps managing plans by hand.

## What the product implements

```php
use Nubit\CommerceClient\Subscription\Subscriber;

final class Tenant implements Subscriber
{
    public function billingReference(): string { return (string) $this->id; } // the ERP's external_tenant_id
    public function billingLabel(): string { return $this->name; }
    public function billingStatus(): ?string { return $this->billingStatus; }
    public function billingEventAt(): ?\DateTimeImmutable { return $this->billingEventAt; }
    public function recordBilling(string $status, \DateTimeImmutable $eventAt, ?\DateTimeImmutable $nextDueAt, bool $cancelAtPeriodEnd): void { /* store them */ }
    public function trialEndsAt(): ?\DateTimeImmutable { return $this->trialEndsAt; }
}
```

Then register, as services:

- a `SubscriberStore` (find by reference, list those the ERP manages, save);
- an `EntitlementGranter`, to turn an `active` or `past_due` state into the product's plan and add-ons (`SkuMap::interpret()`
  reads the items); optional;
- a `CurrentSubscriberResolver`, when the read-only guard is enabled;
- optionally your own `ReadOnlyResponder`, to word or render the 402 differently.

## The webhook endpoint

The route stays in the product, so it can also handle `purchase.paid`, `product.updated` and `customer.updated`:

```php
#[Route('/webhooks/nubit-erp', methods: ['POST'])]
public function __invoke(Request $request, WebhookReceiver $receiver, SubscriptionEventHandler $handler): Response
{
    try {
        $event = $receiver->receive($request);
    } catch (WebhookRefused $e) {
        $this->logger->warning($e->getMessage());

        return new Response('', 403);
    }
    $handler->handle($event); // every outcome is answered 200: the reconciliation heals what was dropped

    return new Response('', 200);
}
```

## Scheduling

Run `bin/console nubit:commerce:reconcile` hourly. It exits 0 while the ERP is not connected and 1 when a subscriber
could not be checked.

## Messages

Exception messages are in English and meant for logs. Show your users your own words, chosen from
`CommerceException::$errorCode` and `$retryable`. The 402 messages of `DefaultReadOnlyResponder` are in Spanish, for
Nubit's customers; pass your own to its constructor or replace the `ReadOnlyResponder` service.
