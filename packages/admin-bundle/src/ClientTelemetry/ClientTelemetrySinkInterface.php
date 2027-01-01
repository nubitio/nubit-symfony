<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\ClientTelemetry;

/**
 * Where the telemetry the apps send ends up.
 *
 * The bundle ships one that forwards to an OTLP collector. Alias your own to
 * keep it somewhere else.
 */
interface ClientTelemetrySinkInterface
{
    public const string TRACES = 'traces';
    public const string LOGS = 'logs';

    /**
     * @param self::TRACES|self::LOGS $signal
     * @param array<string, mixed>    $payload an OTLP/JSON export request, already checked and stamped
     *
     * @throws ClientTelemetryUnavailable when it could not be delivered
     */
    public function export(string $signal, array $payload): void;
}
