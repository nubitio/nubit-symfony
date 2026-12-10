<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Identity\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Nubit\AdminBundle\Auth\JWTAuthenticator;
use Nubit\AdminBundle\Identity\ApiKeyManager;
use Nubit\AdminBundle\Identity\Entity\ApiKey;
use Nubit\AdminBundle\Identity\Exception\IdentityException;
use Nubit\AdminBundle\Identity\Exception\TotpException;
use Nubit\AdminBundle\Identity\InvitationService;
use Nubit\AdminBundle\Identity\PasswordResetService;
use Nubit\AdminBundle\Identity\SessionRegistry;
use Nubit\AdminBundle\Identity\TotpManager;
use Nubit\AdminBundle\Security\PrivilegedAccess;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The identity lifecycle endpoints.
 *
 * Grouped in one controller because they share the same two constraints: they
 * answer without revealing whether an account exists, and the secrets they
 * produce — a TOTP secret, a recovery code, an invitation token, an API key —
 * are readable exactly once, in the response that creates them.
 */
final readonly class IdentityController
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Security $security,
        private TotpManager $totp,
        private PasswordResetService $passwordReset,
        private InvitationService $invitations,
        private ApiKeyManager $apiKeys,
        private SessionRegistry $sessions,
        private PrivilegedAccess $access,
    ) {}

    // ── Second factor ─────────────────────────────────────────────────────

    public function totpBegin(): JsonResponse
    {
        $identifier = $this->currentUserIdentifier();

        try {
            return new JsonResponse($this->totp->beginEnrolment($identifier), Response::HTTP_CREATED);
        } catch (TotpException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], Response::HTTP_CONFLICT);
        }
    }

    public function totpConfirm(Request $request): JsonResponse
    {
        try {
            $this->totp->confirmEnrolment($this->currentUserIdentifier(), self::field($request, 'code'));
        } catch (TotpException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse(['enrolled' => true]);
    }

    public function totpStatus(): JsonResponse
    {
        $identifier = $this->currentUserIdentifier();
        $credential = $this->totp->find($identifier);

        return new JsonResponse([
            'enrolled' => $credential?->isConfirmed() ?? false,
            'pending' => null !== $credential && !$credential->isConfirmed(),
            'recoveryCodesLeft' => $credential?->countRecoveryCodes() ?? 0,
        ]);
    }

    public function totpDisable(Request $request): JsonResponse
    {
        $identifier = $this->currentUserIdentifier();

        // A stolen access cookie must not be enough to turn the second factor
        // off. The code (or a recovery code) is the proof the person holding
        // the session can still produce the factor they are about to remove.
        if ($this->totp->isEnrolled($identifier)) {
            try {
                $this->totp->verify($identifier, self::field($request, 'code'));
            } catch (TotpException $exception) {
                return new JsonResponse(['message' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
            }
        }

        $this->totp->disable($identifier);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    public function totpRecoveryCodes(Request $request): JsonResponse
    {
        $identifier = $this->currentUserIdentifier();

        try {
            $this->totp->verify($identifier, self::field($request, 'code'));

            return new JsonResponse([
                'recoveryCodes' => $this->totp->regenerateRecoveryCodes($identifier),
            ]);
        } catch (TotpException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    // ── Password recovery ─────────────────────────────────────────────────

    /**
     * Always 204, always.
     *
     * The response must not differ by so much as a status code between a known
     * and an unknown address, or the endpoint becomes a way to test whether a
     * person works at the customer.
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $this->passwordReset->request(self::field($request, 'username'), (string) $request->getClientIp());

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        try {
            $this->passwordReset->reset(self::field($request, 'token'), self::field($request, 'password'));
        } catch (IdentityException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse(['reset' => true]);
    }

    // ── Invitations ───────────────────────────────────────────────────────

    public function invite(Request $request): JsonResponse
    {
        // Inviting is creating an account with chosen roles. Any authenticated
        // caller doing that is a privilege escalation, not a convenience.
        $this->access->requireAdmin();

        /** @var list<string> $roles */
        $roles = self::arrayField($request, 'roles');

        // Being an admin lets you invite; it does not let you invite with a
        // role you do not yourself hold. An empty list is always safe here —
        // there is no pre-existing account to inherit from, so it grants
        // nothing beyond the invited account's baseline.
        $this->access->assertRolesWithinAuthority($roles);

        try {
            $issued = $this->invitations->invite(
                self::field($request, 'email'),
                $roles,
                $this->security->getUser()?->getUserIdentifier(),
            );
        } catch (IdentityException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], Response::HTTP_CONFLICT);
        }

        return new JsonResponse(
            [
                'email' => $issued['record']->getSubject(),
                'roles' => $issued['record']->getRoles(),
                'expiresAt' => $issued['record']->getExpiresAt()->format(\DATE_ATOM),
                // Returned so an application without a mail listener can still
                // deliver the invitation some other way.
                'token' => $issued['token'],
            ],
            Response::HTTP_CREATED,
        );
    }

    public function previewInvitation(string $token): JsonResponse
    {
        try {
            $record = $this->invitations->preview($token);
        } catch (IdentityException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse([
            'email' => $record->getSubject(),
            'roles' => $record->getRoles(),
            'expiresAt' => $record->getExpiresAt()->format(\DATE_ATOM),
        ]);
    }

    public function acceptInvitation(Request $request, string $token): JsonResponse
    {
        try {
            $user = $this->invitations->accept($token, self::field($request, 'password'));
        } catch (IdentityException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse(['username' => $user->getUserIdentifier()], Response::HTTP_CREATED);
    }

    // ── API keys ──────────────────────────────────────────────────────────

    public function createApiKey(Request $request): JsonResponse
    {
        $username = self::field($request, 'username') ?: $this->currentUserIdentifier();
        if (!$this->access->ownsOrAdmin($username)) {
            throw new AccessDeniedHttpException();
        }

        /** @var list<string> $roles */
        $roles = self::arrayField($request, 'roles');
        $expires = self::field($request, 'expiresAt');

        // A key's role scope is a restriction on the principal it acts as,
        // not a grant of its own — so it can never be wider than what the
        // caller minting it is themselves allowed to wield.
        $this->access->assertRolesWithinAuthority($roles);

        // An empty scope means "inherit the acting principal unrestricted" —
        // safe when that principal is the caller themselves (they are simply
        // handed a credential for their own account) but not when it is
        // someone else: an admin could otherwise mint an unscoped key for a
        // more privileged account and use the key to act with roles the
        // admin never held. Acting on someone else's behalf therefore
        // requires an explicit, issuer-bounded scope.
        if ($username !== $this->currentUserIdentifier() && [] === $roles) {
            throw new AccessDeniedHttpException(
                'A key created on behalf of another user must declare an explicit role scope.',
            );
        }

        try {
            $issued = $this->apiKeys->create(
                self::field($request, 'name'),
                $username,
                $roles,
                '' === $expires ? null : new \DateTimeImmutable($expires, new \DateTimeZone('UTC')),
                $this->security->getUser()?->getUserIdentifier(),
            );
        } catch (IdentityException|\Exception $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse(
            [
                ...self::describeKey($issued['record']),
                // The only moment this is readable.
                'key' => $issued['key'],
            ],
            Response::HTTP_CREATED,
        );
    }

    public function listApiKeys(): JsonResponse
    {
        $keys = $this->access->isAdmin()
            ? $this->apiKeys->all()
            : $this->apiKeys->forUser($this->currentUserIdentifier());

        return new JsonResponse(['keys' => array_map(self::describeKey(...), $keys)]);
    }

    public function rotateApiKey(int $id): JsonResponse
    {
        $key = $this->ownedApiKey($id);
        $issued = $this->apiKeys->rotate($key, $this->security->getUser()?->getUserIdentifier());

        return new JsonResponse([...self::describeKey($issued['record']), 'key' => $issued['key']]);
    }

    public function revokeApiKey(int $id): JsonResponse
    {
        $this->apiKeys->revoke($this->ownedApiKey($id));

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    // ── Sessions ──────────────────────────────────────────────────────────

    public function listSessions(Request $request): JsonResponse
    {
        $identifier = $this->currentUserIdentifier();

        // The session the user is reading from is the one whose refresh token
        // came with the request. Without it the list marks no session as
        // current, and "close the others" closes this one too.
        $refreshToken = $request->cookies->get(JWTAuthenticator::REFRESH_COOKIE);
        $currentHash = \is_string($refreshToken) && '' !== $refreshToken ? hash('sha256', $refreshToken) : null;

        return new JsonResponse([
            'sessions' => array_map(fn($session): array => $this->sessions->describe(
                $session,
                $currentHash,
            ), $this->sessions->activeFor($identifier)),
        ]);
    }

    public function revokeSession(int $id): JsonResponse
    {
        if (!$this->sessions->revoke($this->currentUserIdentifier(), $id)) {
            throw new NotFoundHttpException('Session not found.');
        }

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private static function describeKey(ApiKey $key): array
    {
        return [
            'id' => $key->getId(),
            'name' => $key->getName(),
            'prefix' => $key->getPrefix(),
            'username' => $key->getUserIdentifier(),
            'roles' => $key->getRoles(),
            'active' => $key->isActive(),
            'expiresAt' => $key->getExpiresAt()?->format(\DATE_ATOM),
            'revokedAt' => $key->getRevokedAt()?->format(\DATE_ATOM),
            'lastUsedAt' => $key->getLastUsedAt()?->format(\DATE_ATOM),
            'createdAt' => $key->getCreatedAt()->format(\DATE_ATOM),
            'createdBy' => $key->getCreatedBy(),
        ];
    }

    private function apiKey(int $id): ApiKey
    {
        $key = $this->entityManager->find(ApiKey::class, $id);

        return $key instanceof ApiKey ? $key : throw new NotFoundHttpException('API key not found.');
    }

    private function ownedApiKey(int $id): ApiKey
    {
        $key = $this->apiKey($id);

        if (!$this->access->ownsOrAdmin($key->getUserIdentifier())) {
            throw new NotFoundHttpException('API key not found.');
        }

        return $key;
    }

    private function currentUserIdentifier(): string
    {
        $user = $this->security->getUser();

        return null === $user ? throw new AccessDeniedHttpException() : $user->getUserIdentifier();
    }

    private static function field(Request $request, string $name): string
    {
        $value = self::body($request)[$name] ?? $request->request->get($name) ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /** @return list<string> */
    private static function arrayField(Request $request, string $name): array
    {
        $value = self::body($request)[$name] ?? $request->request->all()[$name] ?? [];

        if (!is_array($value)) {
            return [];
        }

        $values = [];
        /** @var mixed $entry */
        foreach ($value as $entry) {
            if (is_string($entry)) {
                $values[] = $entry;
            }
        }

        return $values;
    }

    /** @return array<string, mixed> */
    private static function body(Request $request): array
    {
        $content = $request->getContent();
        if ('' === $content) {
            return [];
        }

        /** @var mixed $decoded */
        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            return [];
        }

        $body = [];
        /** @var mixed $entry */
        foreach ($decoded as $key => $entry) {
            $body[(string) $key] = $entry;
        }

        return $body;
    }
}
