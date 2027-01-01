<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Auth\Attestation;

use Nubit\AdminBundle\Identity\AttemptLimiter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * POST /api/auth/attestation-nonce — the value a phone signs before it signs in:
 *
 *     { "nonce": "9f…", "expiresIn": 120 }
 *
 * Public by nature (nobody is signed in yet): add it to the firewall's
 * `PUBLIC_ACCESS` rules next to the login route.
 */
final readonly class AttestationNonceController
{
    public function __construct(
        private AttestationNonceStore $nonces,
        private AttemptLimiter $limiter,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        if (!$this->limiter->allow('attestation-nonce|' . ($request->getClientIp() ?? 'unknown'))) {
            throw new TooManyRequestsHttpException(60);
        }

        return new JsonResponse([
            'nonce' => $this->nonces->issue(),
            'expiresIn' => $this->nonces->ttlSeconds(),
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
