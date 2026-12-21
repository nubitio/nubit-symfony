<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Client;

use Nubit\CommerceClient\ErpConnection;
use Nubit\CommerceClient\Exception\CommerceException;
use Nubit\CommerceClient\Internal\Payload;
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
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The ERP's product API over HTTP: `/api/v1`, `Authorization: Bearer <the product's ERP key>`. Every failure becomes a
 * {@see CommerceException}: a refusal keeps the ERP's error code, an outage is `retryable`. Money is never computed
 * here. Moved from Illari's HttpBillingGateway, the most exercised of the three copies (Illari, Inbox, control).
 *
 * The catalog is kept for one request only: {@see reset()} forgets it between requests, so a long-running worker
 * (FrankenPHP) never serves the prices of an earlier request.
 */
final class HttpCommerceClient implements CommerceClient, ResetInterface
{
    private const int TIMEOUT = 10;
    private const int MAX_DURATION = 25;

    /** @var list<CatalogEntry>|null one catalog lookup per request */
    private ?array $catalog = null;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly ErpConnection $connection,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    public function isConfigured(): bool
    {
        return $this->connection->isReady();
    }

    public function catalog(): array
    {
        return $this->catalog ??= array_map(
            CatalogEntry::fromArray(...),
            Payload::objects($this->call('GET', '/catalog'), 'data'),
        );
    }

    public function subscription(Subscriber $subscriber): ?SubscriptionState
    {
        try {
            return SubscriptionState::fromArray($this->call('GET', $this->path($subscriber)));
        } catch (CommerceException $e) {
            if (404 === $e->httpStatus) {
                return null; // the ERP has no subscription for this subscriber (yet)
            }

            throw $e;
        }
    }

    public function checkout(
        Subscriber $subscriber,
        array $customer,
        array $items,
        string $successUrl,
        string $cancelUrl,
        ?string $offerCode = null,
    ): CheckoutSession {
        // One subscription behind the ERP's checkout group: its payment page charges the first period and saves the card.
        // The ERP reads the document type from the number (11 digits: RUC, 8: DNI).
        $body = [
            'customer' => self::filled([
                'documentNumber' => $customer['document_number'],
                'name' => $customer['name'],
                'email' => $customer['email'] ?? null,
                'address' => $customer['address'] ?? null,
            ]),
            'subscriptions' => [[
                'externalTenantId' => $subscriber->billingReference(),
                'label' => $subscriber->billingLabel(),
                'items' => $items,
            ]],
            'successUrl' => $successUrl,
            'cancelUrl' => $cancelUrl,
        ];
        if (null !== $offerCode && '' !== $offerCode) {
            $body['offerCode'] = $offerCode;
        }
        $data = $this->call('POST', '/checkout-groups', $body);
        $first = Payload::objects($data, 'subscriptions')[0] ?? [];

        return new CheckoutSession(
            Payload::string($first, 'subscription_id'),
            Payload::int($data, 'total_minor'),
            Payload::string($data, 'checkout_url'),
        );
    }

    public function checkOffer(string $code): OfferInfo
    {
        return OfferInfo::fromArray($this->call('POST', '/offers/check', ['code' => $code]));
    }

    public function applyOffer(Subscriber $subscriber, string $code): void
    {
        $this->call('POST', $this->path($subscriber, '/offer'), ['code' => $code]);
    }

    public function quote(Subscriber $subscriber, ChangeRequest $change): Quote
    {
        $data = $this->call('POST', $this->path($subscriber, '/changes/quote'), $change->toPayload());

        return Quote::fromArray(Payload::object($data, 'quote') ?? []);
    }

    public function change(Subscriber $subscriber, ChangeRequest $change, string $idempotencyKey): ChangeOutcome
    {
        $data = $this->call('POST', $this->path($subscriber, '/changes'), $change->toPayload(), [
            'Idempotency-Key' => $idempotencyKey,
        ]);

        return new ChangeOutcome(
            Payload::string($data, 'status'),
            Quote::fromArray(Payload::object($data, 'quote') ?? []),
            Payload::nullableString($data, 'payment_url'),
            SubscriptionState::fromArray(Payload::object($data, 'subscription') ?? []),
        );
    }

    public function cancelPendingChange(Subscriber $subscriber): SubscriptionState
    {
        return SubscriptionState::fromArray($this->call('DELETE', $this->path($subscriber, '/changes/pending')));
    }

    public function cancel(Subscriber $subscriber): SubscriptionState
    {
        return SubscriptionState::fromArray($this->call('POST', $this->path($subscriber, '/cancel')));
    }

    public function resume(Subscriber $subscriber): SubscriptionState
    {
        return SubscriptionState::fromArray($this->call('POST', $this->path($subscriber, '/resume')));
    }

    public function purchase(Subscriber $subscriber, array $items, string $idempotencyKey): PurchaseOutcome
    {
        return PurchaseOutcome::fromArray($this->call(
            'POST',
            $this->path($subscriber, '/purchases'),
            [
                'items' => $items,
            ],
            ['Idempotency-Key' => $idempotencyKey],
        ));
    }

    public function charges(Subscriber $subscriber): array
    {
        return array_map(
            ChargeRow::fromArray(...),
            Payload::objects($this->call('GET', $this->path($subscriber, '/charges')), 'data'),
        );
    }

    /** The ERP lists each charge's voucher with its public PDF: the product downloads it for its customer. */
    public function chargePdf(Subscriber $subscriber, string $chargeId): string
    {
        foreach ($this->charges($subscriber) as $charge) {
            if ($chargeId === $charge->id && null !== $charge->pdfUrl) {
                return $this->download($charge->pdfUrl);
            }
        }

        throw new CommerceException('That voucher does not exist or has not been issued yet.', 'not_found', 404);
    }

    /** The subscription's customer is the ERP's: it is changed there, for every product that bills it. */
    public function updateCustomer(Subscriber $subscriber, array $changes): array
    {
        $state = $this->subscription($subscriber);
        $id = $state?->customer['customer_id'] ?? null;
        if (null === $id) {
            throw new CommerceException('The ERP did not report the subscription\'s customer.', 'not_found', 404);
        }
        $body = [];
        foreach (['document_number', 'name', 'email', 'address'] as $key) {
            if (!\array_key_exists($key, $changes)) {
                continue;
            }
            $value = $changes[$key];
            if (null === $value || '' === $value) {
                // Contact data can be cleared; the document and the name cannot.
                if ('email' === $key || 'address' === $key) {
                    $body[$key] = null;
                }

                continue;
            }
            $body[$key] = $value;
        }

        return SubscriptionState::customerFrom($this->call('PATCH', '/customers/' . $id, $body));
    }

    public function cardLink(Subscriber $subscriber): CardLink
    {
        return CardLink::fromArray($this->call('POST', $this->path($subscriber, '/card-link')));
    }

    public function reset(): void
    {
        $this->catalog = null;
    }

    public function erasePersonalData(Subscriber $subscriber): void
    {
        $this->call('DELETE', $this->path($subscriber, '/personal-data'));
    }

    private function path(Subscriber $subscriber, string $suffix = ''): string
    {
        return '/subscriptions/' . rawurlencode($subscriber->billingReference()) . $suffix;
    }

    /**
     * @param array<string, string|null> $values
     *
     * @return array<string, string>
     */
    private static function filled(array $values): array
    {
        $filled = [];
        foreach ($values as $key => $value) {
            if (null !== $value && '' !== $value) {
                $filled[$key] = $value;
            }
        }

        return $filled;
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string>     $headers
     *
     * @return array<array-key, mixed>
     */
    private function call(string $method, string $path, ?array $body = null, array $headers = []): array
    {
        if (!$this->isConfigured()) {
            throw new CommerceException(
                'The ERP connection is not configured (' . implode(', ', $this->connection->missing()) . ').',
                'not_configured',
            );
        }
        $options = [
            'headers' => $headers
                + [
                    'Authorization' => 'Bearer ' . $this->connection->apiKey,
                    'Accept' => 'application/json',
                ],
            'timeout' => self::TIMEOUT,
            'max_duration' => self::MAX_DURATION,
        ];
        if (null !== $body) {
            $options['json'] = $body;
        }
        try {
            $response = $this->http->request(
                $method,
                rtrim($this->connection->baseUrl, '/') . '/api/v1' . $path,
                $options,
            );
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (ExceptionInterface $e) {
            $this->logger->warning('ERP unreachable', ['method' => $method, 'path' => $path, 'exception' => $e]);

            throw new CommerceException('The ERP could not be reached.', null, null, true, $e);
        }

        if ($status >= 200 && $status < 300) {
            return Payload::decode($content);
        }
        $error = Payload::object(Payload::decode($content), 'error') ?? [];
        $code = Payload::nullableString($error, 'code');
        // 404 is a normal answer ("no subscription yet"), not worth a warning.
        if (404 !== $status) {
            $this->logger->warning('ERP refused', [
                'method' => $method,
                'path' => $path,
                'status' => $status,
                'code' => $code,
            ]);
        }

        throw new CommerceException(
            Payload::string($error, 'message', 'The ERP answered HTTP ' . $status),
            $code,
            $status,
            $status >= 500 || \in_array($status, [408, 425, 429], true),
        );
    }

    /** A public URL the ERP gave (the voucher's PDF): fetched without the product's key, which only its API needs. */
    private function download(string $url): string
    {
        try {
            $response = $this->http->request('GET', $url, [
                'timeout' => self::TIMEOUT,
                'max_duration' => self::MAX_DURATION,
            ]);
            if (200 === $response->getStatusCode()) {
                return $response->getContent();
            }
        } catch (ExceptionInterface $e) {
            $this->logger->warning('Voucher PDF unreachable', ['exception' => $e]);

            throw new CommerceException('The voucher PDF could not be reached.', null, null, true, $e);
        }

        throw new CommerceException('That voucher is not available.', 'not_found', 404);
    }
}
