<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Tests\Support;

use Nubit\CommerceClient\Client\HttpCommerceClient;
use Nubit\CommerceClient\ErpConnection;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** The ERP's API answering from a queue, recording what it was asked. */
final class ErpStub
{
    /** @var list<array{method: string, url: string, options: array<array-key, mixed>}> */
    public array $seen = [];

    /** @var list<MockResponse> */
    private array $queue;

    public function __construct(MockResponse ...$responses)
    {
        $this->queue = array_values($responses);
    }

    public function client(?ErpConnection $connection = null): HttpCommerceClient
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->seen[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($this->queue) ?? new MockResponse('{}', ['http_code' => 500]);
        });

        return new HttpCommerceClient($http, $connection ?? self::connection());
    }

    public static function connection(): ErpConnection
    {
        return new ErpConnection('https://erp.test', 'nbk_product_key', 'whsec_x');
    }

    /** @param array<array-key, mixed> $body */
    public static function json(array $body, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode($body, \JSON_THROW_ON_ERROR), [
            'http_code' => $status,
            'response_headers' => ['Content-Type: application/json'],
        ]);
    }

    /** The headers of the n-th request, one per line. */
    public function headers(int $n): string
    {
        $headers = $this->seen[$n]['options']['headers'] ?? [];

        return \is_array($headers) ? implode("\n", array_map(strval(...), $headers)) : '';
    }

    /** @return array<array-key, mixed> */
    public function body(int $n): array
    {
        $body = $this->seen[$n]['options']['body'] ?? '';
        $decoded = json_decode(\is_string($body) ? $body : '', true);

        return \is_array($decoded) ? $decoded : [];
    }

    public function rawBody(int $n): string
    {
        $body = $this->seen[$n]['options']['body'] ?? '';

        return \is_string($body) ? $body : '';
    }
}
