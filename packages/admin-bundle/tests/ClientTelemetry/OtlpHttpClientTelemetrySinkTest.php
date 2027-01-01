<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Tests\ClientTelemetry;

use Nubit\AdminBundle\ClientTelemetry\ClientTelemetrySinkInterface;
use Nubit\AdminBundle\ClientTelemetry\ClientTelemetryUnavailable;
use Nubit\AdminBundle\ClientTelemetry\OtlpHttpClientTelemetrySink;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OtlpHttpClientTelemetrySinkTest extends TestCase
{
    public function testItPostsTheRequestToTheSignalOfTheCollectorWithItsCredentials(): void
    {
        /** @var list<string> $seen what reached the collector, one line per request */
        $seen = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen) {
            $seen[] = implode(' ', [$method, $url, json_encode($options['body'] ?? null, \JSON_THROW_ON_ERROR)]);
            $seen[] = json_encode($options['normalized_headers'] ?? null, \JSON_THROW_ON_ERROR);

            return new MockResponse('{}');
        });

        $sink = new OtlpHttpClientTelemetrySink($client, 'http://collector:4318/', ['X-Api-Key' => 'k']);
        $sink->export(ClientTelemetrySinkInterface::TRACES, ['resourceSpans' => [['scopeSpans' => []]]]);
        $sink->export(ClientTelemetrySinkInterface::LOGS, ['resourceLogs' => []]);

        self::assertCount(4, $seen);
        self::assertSame(
            'POST http://collector:4318/v1/traces ' . json_encode('{"resourceSpans":[{"scopeSpans":[]}]}'),
            $seen[0],
        );
        self::assertStringContainsString('"x-api-key":["X-Api-Key: k"]', $seen[1]);
        self::assertStringContainsString('"content-type":["Content-Type: application\\/json"]', $seen[1]);
        self::assertStringStartsWith('POST http://collector:4318/v1/logs ', $seen[2]);
    }

    public function testACollectorThatRefusesOrCannotBeReachedIsUnavailableNotAnError(): void
    {
        $refusing = new OtlpHttpClientTelemetrySink(new MockHttpClient(new MockResponse('', [
            'http_code' => 500,
        ])), 'http://c');
        $unreachable = new OtlpHttpClientTelemetrySink(
            new MockHttpClient(static fn() => throw new TransportException('Connection refused')),
            'http://c',
        );
        $redirecting = new OtlpHttpClientTelemetrySink(new MockHttpClient(new MockResponse('', [
            'http_code' => 302,
            'response_headers' => ['Location: http://x'],
        ])), 'http://c');

        foreach ([$refusing, $unreachable, $redirecting] as $sink) {
            try {
                $sink->export(ClientTelemetrySinkInterface::LOGS, ['resourceLogs' => []]);
                self::fail('Nothing was delivered, and nobody was told.');
            } catch (ClientTelemetryUnavailable) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
