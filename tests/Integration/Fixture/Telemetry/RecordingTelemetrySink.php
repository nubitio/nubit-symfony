<?php

declare(strict_types=1);

namespace Nubit\Tests\Integration\Fixture\Telemetry;

use Nubit\AdminBundle\ClientTelemetry\ClientTelemetrySinkInterface;
use Nubit\AdminBundle\ClientTelemetry\ClientTelemetryUnavailable;

/** Stands in for the collector: keeps what it was handed, and can be told to be down. */
final class RecordingTelemetrySink implements ClientTelemetrySinkInterface
{
    /** @var list<array{string, array<string, mixed>}> */
    public array $exports = [];

    public bool $down = false;

    #[\Override]
    public function export(string $signal, array $payload): void
    {
        if ($this->down) {
            throw new ClientTelemetryUnavailable('The collector is down.');
        }

        $this->exports[] = [$signal, $payload];
    }
}
