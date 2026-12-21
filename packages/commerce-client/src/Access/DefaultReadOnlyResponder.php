<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Access;

use Nubit\CommerceClient\Subscription\Subscriber;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `402 Payment Required` with `{"code": "trial_expired"|"subscription_lapsed", "message": <message>, "error": <message>,
 * "manage_url": <where to pay, if set>}` for API and JSON requests, and the message as plain text otherwise. Every Nubit
 * product answers this same body, so a screen can show one "subscription suspended" page instead of failing each list.
 */
final readonly class DefaultReadOnlyResponder implements ReadOnlyResponder
{
    public const string TRIAL_EXPIRED_MESSAGE = 'La prueba gratis terminó: la cuenta está en modo solo lectura. Tus datos están a salvo; contrata un plan para seguir trabajando.';
    public const string LAPSED_MESSAGE = 'La suscripción está suspendida: la cuenta está en modo solo lectura. Tus datos están a salvo; regulariza el pago para seguir trabajando.';

    public function __construct(
        private string $trialExpiredMessage = self::TRIAL_EXPIRED_MESSAGE,
        private string $lapsedMessage = self::LAPSED_MESSAGE,
        private ?string $manageUrl = null,
    ) {}

    public function respond(Request $request, Subscriber $subscriber, AccessState $state): Response
    {
        $lapsed = AccessState::Lapsed === $state;
        $message = $lapsed ? $this->lapsedMessage : $this->trialExpiredMessage;
        if (str_starts_with($request->getPathInfo(), '/api/') || 'json' === $request->getContentTypeFormat()) {
            $body = [
                'code' => $lapsed ? 'subscription_lapsed' : 'trial_expired',
                'message' => $message,
                'error' => $message,
            ];
            if (null !== $this->manageUrl && '' !== $this->manageUrl) {
                $body['manage_url'] = $this->manageUrl;
            }

            return new JsonResponse($body, Response::HTTP_PAYMENT_REQUIRED);
        }

        return new Response($message, Response::HTTP_PAYMENT_REQUIRED, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
