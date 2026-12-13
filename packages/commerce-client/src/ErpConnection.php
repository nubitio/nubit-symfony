<?php

declare(strict_types=1);

namespace Nubit\CommerceClient;

/**
 * How a product reaches the ERP that sells, charges and invoices its subscriptions (Nubit Labs' own ERP tenant).
 * `apiKey` is an ERP API key with the "Suscripciones de un producto" preset limited to the product's category, sent as
 * `Authorization: Bearer`; `webhookSecret` is what the ERP signs its webhooks with (`Nb-Signature`). Both are shown once
 * in the ERP. Any of them empty means "not connected": nothing is sent and the product keeps managing plans by hand.
 */
final readonly class ErpConnection
{
    public function __construct(
        /** The ERP's base URL as the product's SERVER reaches it, e.g. https://nubitlabs.erp.nubit.pe */
        public string $baseUrl,
        #[\SensitiveParameter]
        public string $apiKey,
        #[\SensitiveParameter]
        public string $webhookSecret,
    ) {}

    public function isReady(): bool
    {
        return [] === $this->missing();
    }

    /**
     * The settings still empty, named as the bundle's configuration keys (`nubit_commerce_client.erp.*`).
     *
     * @return list<string>
     */
    public function missing(): array
    {
        $missing = [];
        foreach ([
            'base_url' => $this->baseUrl,
            'api_key' => $this->apiKey,
            'webhook_secret' => $this->webhookSecret,
        ] as $name => $value) {
            if ('' === $value) {
                $missing[] = $name;
            }
        }

        return $missing;
    }
}
