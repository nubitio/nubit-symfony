<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Push\Controller;

use Nubit\AdminBundle\Push\PushDeviceRegistry;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * POST /api/push-devices — the app says where to notify the person signed in:
 *
 *     { "installationId": "…", "token": "…", "provider": "fcm", "platform": "android", "app": "com.example.app" }
 *
 * DELETE /api/push-devices/{installationId} — the person is signing out there.
 *
 * Both answer 204, and both are safe to repeat. There is no route that lists
 * devices or returns a token: whoever has a token can notify that phone.
 */
final readonly class PushDeviceController
{
    private const string INSTALLATION = '/^[A-Za-z0-9._-]{8,64}$/';
    private const string NAME = '/^[A-Za-z0-9._-]{1,%d}$/';

    /** @param list<string> $providers the providers the application can send through */
    public function __construct(
        private PushDeviceRegistry $registry,
        private Security $security,
        private array $providers = ['fcm', 'apns'],
    ) {}

    public function register(Request $request): Response
    {
        $user = $this->user();
        $body = json_decode($request->getContent(), true);
        if (!\is_array($body)) {
            throw new BadRequestHttpException('Expected a JSON object.');
        }

        $installationId = self::text($body, 'installationId', self::INSTALLATION);
        $provider = self::text($body, 'provider', sprintf(self::NAME, 32));
        $platform = self::text($body, 'platform', sprintf(self::NAME, 16));
        $app = self::text($body, 'app', sprintf(self::NAME, 191));

        $token = $body['token'] ?? null;
        if (!\is_string($token) || 1 !== preg_match('/^[\x21-\x7E]{8,4096}$/', $token)) {
            throw new BadRequestHttpException('"token" must be 8 to 4096 printable characters without spaces.');
        }
        if (!\in_array($provider, $this->providers, true)) {
            throw new BadRequestHttpException(sprintf('"provider" must be one of: %s.', implode(
                ', ',
                $this->providers,
            )));
        }

        $this->registry->register($user, $installationId, $token, $provider, $platform, $app);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    public function forget(string $installationId): Response
    {
        $user = $this->user();
        if (1 === preg_match(self::INSTALLATION, $installationId)) {
            $this->registry->forget($user, $installationId);
        }

        // Nothing to tell apart: "it was not yours" and "it was already gone" look the same from outside.
        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    private function user(): string
    {
        $user = $this->security->getUser()?->getUserIdentifier();
        if (null === $user || '' === $user) {
            throw new AccessDeniedHttpException();
        }

        return $user;
    }

    /** @param array<array-key, mixed> $body */
    private static function text(array $body, string $field, string $pattern): string
    {
        $value = $body[$field] ?? null;
        if (!\is_string($value) || 1 !== preg_match($pattern, $value)) {
            throw new BadRequestHttpException(sprintf('"%s" is missing or not valid.', $field));
        }

        return $value;
    }
}
