<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\ClientTelemetry;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Forwards what the apps send to an OTLP/HTTP collector, as JSON.
 *
 * The collector's address and credentials stay on the server: an app only
 * ever holds its own session, and a collector open to phones is a collector
 * open to anyone who unpacks the app.
 */
final readonly class OtlpHttpClientTelemetrySink implements ClientTelemetrySinkInterface
{
    /** @param array<string, string> $headers what the collector asks for, such as its API key */
    public function __construct(
        private HttpClientInterface $httpClient,
        private string $endpoint,
        private array $headers = [],
        private float $timeoutSeconds = 3.0,
    ) {}

    #[\Override]
    public function export(string $signal, array $payload): void
    {
        try {
            $status = $this->httpClient->request('POST', rtrim($this->endpoint, '/') . '/v1/' . $signal, [
                'headers' => $this->headers,
                'json' => $payload,
                'timeout' => $this->timeoutSeconds,
                'max_duration' => $this->timeoutSeconds,
                'max_redirects' => 0,
            ])->getStatusCode();
        } catch (ExceptionInterface $error) {
            throw new ClientTelemetryUnavailable('The telemetry collector could not be reached.', 0, $error);
        }

        if ($status >= 300) {
            throw new ClientTelemetryUnavailable(sprintf('The telemetry collector answered %d.', $status));
        }
    }
}
