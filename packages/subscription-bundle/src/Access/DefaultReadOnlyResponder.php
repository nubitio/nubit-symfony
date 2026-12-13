<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Access;

use Nubit\SubscriptionBundle\Subscription\Subscriber;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `402 Payment Required` with `{"error": <message>, "code": "trial_expired"|"subscription_lapsed"}` for API and JSON
 * requests, and the message as plain text otherwise.
 */
final readonly class DefaultReadOnlyResponder implements ReadOnlyResponder
{
    public const string TRIAL_EXPIRED_MESSAGE = 'La prueba gratis terminó: la cuenta está en modo solo lectura. Tus datos están a salvo; contrata un plan para seguir trabajando.';
    public const string LAPSED_MESSAGE = 'La suscripción está suspendida: la cuenta está en modo solo lectura. Tus datos están a salvo; regulariza el pago para seguir trabajando.';

    public function __construct(
        private string $trialExpiredMessage = self::TRIAL_EXPIRED_MESSAGE,
        private string $lapsedMessage = self::LAPSED_MESSAGE,
    ) {}

    public function respond(Request $request, Subscriber $subscriber, AccessState $state): Response
    {
        $lapsed = AccessState::Lapsed === $state;
        $message = $lapsed ? $this->lapsedMessage : $this->trialExpiredMessage;
        if (str_starts_with($request->getPathInfo(), '/api/') || 'json' === $request->getContentTypeFormat()) {
            return new JsonResponse([
                'error' => $message,
                'code' => $lapsed ? 'subscription_lapsed' : 'trial_expired',
            ], Response::HTTP_PAYMENT_REQUIRED);
        }

        return new Response($message, Response::HTTP_PAYMENT_REQUIRED, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
