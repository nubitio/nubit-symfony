<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\ClientTelemetry;

use RuntimeException;

/** The telemetry could not be handed over. The app is told to come back later; nothing else depends on it. */
final class ClientTelemetryUnavailable extends RuntimeException {}
