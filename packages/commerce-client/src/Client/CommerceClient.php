<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Client;

use Nubit\CommerceClient\Exception\CommerceException;
use Nubit\CommerceClient\Model\CardLink;
use Nubit\CommerceClient\Model\CatalogEntry;
use Nubit\CommerceClient\Model\ChangeOutcome;
use Nubit\CommerceClient\Model\ChargeRow;
use Nubit\CommerceClient\Model\CheckoutSession;
use Nubit\CommerceClient\Model\OfferInfo;
use Nubit\CommerceClient\Model\PurchaseOutcome;
use Nubit\CommerceClient\Model\Quote;
use Nubit\CommerceClient\Model\SubscriptionState;
use Nubit\CommerceClient\Subscription\Subscriber;

/**
 * The ERP's subscriptions API (`/api/v1`) as a product uses it. Production: {@see HttpCommerceClient}; tests: a fake
 * implementing this interface. The product never computes a price: it shows what the ERP answers.
 */
interface CommerceClient
{
    /** False while any connection setting is empty: then nothing is sent and every call throws. */
    public function isConfigured(): bool;

    /**
     * What the product sells, with the prices in force.
     *
     * @return list<CatalogEntry>
     *
     * @throws CommerceException
     */
    public function catalog(): array;

    /** The subscriber's subscription, or null when the ERP has none for it (yet). @throws CommerceException */
    public function subscription(Subscriber $subscriber): ?SubscriptionState;

    /**
     * Starts a subscription; the customer pays at the returned URL, which also saves the card later charges use.
     *
     * @param array{document_number: string, name: string, email?: ?string, address?: ?string} $customer
     * @param list<array{sku: string, quantity: int}>                                             $items
     *
     * @throws CommerceException
     */
    public function checkout(
        Subscriber $subscriber,
        array $customer,
        array $items,
        string $successUrl,
        string $cancelUrl,
        ?string $offerCode = null,
    ): CheckoutSession;

    /**
     * Looks an offer code up; nothing is reserved.
     *
     * @throws CommerceException with the ERP's code (`offer_unknown`, `offer_expired`, `offer_exhausted`)
     */
    public function checkOffer(string $code): OfferInfo;

    /** Gives an existing subscription an offer; the lower prices start with the next renewal. @throws CommerceException */
    public function applyOffer(Subscriber $subscriber, string $code): void;

    /** What a change would cost, without making it. @throws CommerceException */
    public function quote(Subscriber $subscriber, ChangeRequest $change): Quote;

    /** Makes a change; one idempotency key never charges twice. @throws CommerceException */
    public function change(Subscriber $subscriber, ChangeRequest $change, string $idempotencyKey): ChangeOutcome;

    /** Drops the outstanding change (an unpaid increase, or a scheduled decrease). @throws CommerceException */
    public function cancelPendingChange(Subscriber $subscriber): SubscriptionState;

    /** Ends the subscription when the paid period does. @throws CommerceException */
    public function cancel(Subscriber $subscriber): SubscriptionState;

    /** Undoes a pending cancellation. @throws CommerceException */
    public function resume(Subscriber $subscriber): SubscriptionState;

    /**
     * Buys packs on top of the subscription, charged at once to its card.
     *
     * @param list<array{sku: string, quantity: int}> $items
     *
     * @throws CommerceException `payment_declined` (nothing was sold), `payment_required` (no card on file)
     */
    public function purchase(Subscriber $subscriber, array $items, string $idempotencyKey): PurchaseOutcome;

    /**
     * Charges, newest first, each with its comprobante once issued.
     *
     * @return list<ChargeRow>
     *
     * @throws CommerceException
     */
    public function charges(Subscriber $subscriber): array;

    /** The comprobante PDF of one charge (the ERP's sale id). @throws CommerceException */
    public function chargePdf(Subscriber $subscriber, string $chargeId): string;

    /**
     * Changes the subscription's customer in the ERP, for every product that bills it. A key left out is not changed;
     * an empty `email` or `address` clears it.
     *
     * @param array{document_number?: string, name?: string, email?: ?string, address?: ?string} $changes
     *
     * @return array{customer_id: ?int, document_type: string, document_number: string, name: string, email: ?string, address: ?string}
     *
     * @throws CommerceException
     */
    public function updateCustomer(Subscriber $subscriber, array $changes): array;

    /**
     * A page where the customer registers or replaces the card its renewals are charged to.
     *
     * @throws CommerceException `not_found` (no live subscription), `card_not_supported` or another refusal (409)
     */
    public function cardLink(Subscriber $subscriber): CardLink;

    /** The subscriber's data were erased (Ley 29733): the ERP ends the subscription and drops the contact data. @throws CommerceException */
    public function erasePersonalData(Subscriber $subscriber): void;
}
