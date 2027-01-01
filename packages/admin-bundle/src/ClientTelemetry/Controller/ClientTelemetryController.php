<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\ClientTelemetry\Controller;

use JsonException;
use Nubit\AdminBundle\ClientTelemetry\ClientTelemetrySinkInterface;
use Nubit\AdminBundle\ClientTelemetry\ClientTelemetryStamper;
use Nubit\AdminBundle\ClientTelemetry\ClientTelemetryUnavailable;
use Nubit\AdminBundle\Identity\AttemptLimiter;
use Nubit\Platform\Tenant\Context\TenantContext;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * POST /api/telemetry/v1/traces and /api/telemetry/v1/logs — an OTLP/HTTP
 * collector, as far as an app can tell, that only a signed-in person reaches.
 *
 * The body is OTLP/JSON. It is checked, cut to size, stamped with the tenant
 * the session belongs to and handed to {@see ClientTelemetrySinkInterface}.
 * Telemetry is never worth an error in the app: the only answers are "taken",
 * "not like that" and "later".
 */
final readonly class ClientTelemetryController
{
    public function __construct(
        private ClientTelemetrySinkInterface $sink,
        private ClientTelemetryStamper $stamper,
        private Security $security,
        private TenantContext $tenantContext,
        private AttemptLimiter $limiter,
        private LoggerInterface $logger,
        private int $maxBodyBytes = 262_144,
        private bool $identifyUsers = false,
    ) {}

    public function traces(Request $request): Response
    {
        return $this->ingest(ClientTelemetrySinkInterface::TRACES, $request);
    }

    public function logs(Request $request): Response
    {
        return $this->ingest(ClientTelemetrySinkInterface::LOGS, $request);
    }

    /** @param ClientTelemetrySinkInterface::TRACES|ClientTelemetrySinkInterface::LOGS $signal */
    private function ingest(string $signal, Request $request): Response
    {
        $user = $this->security->getUser()?->getUserIdentifier();
        if (null === $user || '' === $user) {
            throw new AccessDeniedHttpException();
        }

        if (!$this->limiter->allow($request->getHost() . '|' . $user)) {
            throw new TooManyRequestsHttpException(60, 'Too much telemetry.');
        }

        $body = $request->getContent();
        if (\strlen($body) > $this->maxBodyBytes) {
            throw new HttpException(413, sprintf('At most %d bytes per request.', $this->maxBodyBytes));
        }

        try {
            $decoded = json_decode($body, true, 32, \JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BadRequestHttpException('Expected an OTLP/JSON body.');
        }

        $stamp = [ClientTelemetryStamper::SOURCE_ATTRIBUTE => 'client'];
        $tenantId = $this->tenantContext->getTenantId();
        if (null !== $tenantId) {
            $stamp[ClientTelemetryStamper::TENANT_ATTRIBUTE] = (string) $tenantId;
        }
        if ($this->identifyUsers) {
            $stamp[ClientTelemetryStamper::USER_ATTRIBUTE] = $user;
        }

        $payload = $this->stamper->stamp($signal, $decoded, $stamp);

        if (null !== $payload) {
            try {
                $this->sink->export($signal, $payload);
            } catch (ClientTelemetryUnavailable $error) {
                $this->logger->warning('Client telemetry could not be delivered.', [
                    'signal' => $signal,
                    'reason' => $error->getMessage(),
                ]);

                return new JsonResponse(new \stdClass(), Response::HTTP_SERVICE_UNAVAILABLE, ['Retry-After' => '60']);
            }
        }

        // What OTLP/HTTP answers on success: an empty export response.
        return new JsonResponse(new \stdClass());
    }
}
