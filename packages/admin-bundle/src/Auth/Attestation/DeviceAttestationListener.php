<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Auth\Attestation;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * Looks at what the phone attests when somebody signs in with a password.
 *
 * The app sends, next to the credentials:
 *
 *     "attestation": { "nonce": "<from /api/auth/attestation-nonce>", "platform": "android", "statement": "<chain>" }
 *
 * `report` logs what is not trusted and lets the sign-in go on: the way to
 * find out what your users' phones answer before refusing anybody. `enforce`
 * refuses it.
 *
 * What this is and is not: it applies to sign-ins that declare one of
 * `platforms` in `X-Client-Type`. A script that declares nothing is a web
 * client as far as this listener knows, so `enforce` closes the door to a
 * tampered app, not to someone who writes their own client. Closing that one
 * is the application's decision (refusing other client types for the users or
 * the routes that must come from the app).
 *
 * Runs before the password is checked, so a refused phone learns nothing
 * about whether the password was right.
 */
final readonly class DeviceAttestationListener
{
    public const string REQUEST_ATTRIBUTE = '_nubit_device_attestation';
    public const string MODE_REPORT = 'report';
    public const string MODE_ENFORCE = 'enforce';

    /** @param list<string> $platforms the client types that are asked for a statement */
    public function __construct(
        private AttestationNonceStore $nonces,
        private DeviceAttestationVerifierInterface $verifier,
        private RequestStack $requestStack,
        private LoggerInterface $logger,
        private string $mode = self::MODE_REPORT,
        private array $platforms = ['android'],
    ) {}

    public function __invoke(CheckPassportEvent $event): void
    {
        if (true !== $event->getPassport()->getAttribute('is_login')) {
            return;
        }

        $request = $this->requestStack->getMainRequest();
        $clientType = $request?->headers->get('X-Client-Type');
        $platform = strtolower(\is_string($clientType) ? $clientType : '');
        if (null === $request || !\in_array($platform, $this->platforms, true)) {
            return;
        }

        $verdict = $this->assess($request, $platform);
        $request->attributes->set(self::REQUEST_ATTRIBUTE, $verdict);

        if ($verdict->trusted) {
            return;
        }

        $this->logger->warning('Device attestation not trusted.', [
            'platform' => $platform,
            'findings' => $verdict->findings,
            'mode' => $this->mode,
            'ip' => $request->getClientIp() ?? 'unknown',
        ]);

        if (self::MODE_ENFORCE === $this->mode) {
            throw new CustomUserMessageAuthenticationException('Device attestation failed.');
        }
    }

    private function assess(Request $request, string $platform): AttestationVerdict
    {
        try {
            $attestation = $request->toArray()['attestation'] ?? null;
        } catch (JsonException) {
            $attestation = null;
        }

        if (!\is_array($attestation)) {
            return AttestationVerdict::refused('no attestation was sent');
        }

        $nonce = $attestation['nonce'] ?? null;
        $statement = $attestation['statement'] ?? null;
        if (!\is_string($nonce) || !\is_string($statement) || '' === $statement) {
            return AttestationVerdict::refused('the attestation is incomplete');
        }

        // Spent here, whatever the verifier says next: a statement is judged once.
        if (!$this->nonces->consume($nonce)) {
            return AttestationVerdict::refused('the nonce is unknown, expired or already used');
        }

        return $this->verifier->verify($platform, $statement, $nonce);
    }
}
