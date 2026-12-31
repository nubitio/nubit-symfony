<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Tests\Auth;

use Nubit\AdminBundle\Auth\CookieFactory;
use Nubit\AdminBundle\Auth\CsrfTokenPolicy;
use Nubit\AdminBundle\Auth\DefaultTokenClaimsProvider;
use Nubit\AdminBundle\Auth\JWTAuthenticator;
use Nubit\AdminBundle\Auth\JWTManager;
use Nubit\AdminBundle\Auth\RefreshTokenStoreInterface;
use Nubit\AdminBundle\Auth\ResponseModeResolver;
use Nubit\AdminBundle\Auth\TokenClaimsProviderInterface;
use Nubit\AdminBundle\Auth\TokenGenerator;
use Nubit\AdminBundle\Tests\Support\InMemoryRefreshTokenStore;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

final class JWTAuthenticatorTest extends TestCase
{
    private JWTManager $jwtManager;
    private TokenGenerator $tokenGenerator;
    private JWTAuthenticator $authenticator;
    private InMemoryRefreshTokenStore $store;

    private UserProviderInterface $userProvider;

    protected function setUp(): void
    {
        $this->jwtManager = new JWTManager('test-secret-key-with-32-or-more-chars!', new NullLogger());
        $claimsProvider = new class implements TokenClaimsProviderInterface {
            public function claims(UserInterface $user, array $previousClaims = []): array
            {
                return ['roles' => $user->getRoles()];
            }

            public function userData(UserInterface $user): array
            {
                return ['username' => $user->getUserIdentifier(), 'roles' => $user->getRoles()];
            }
        };

        $this->store = new InMemoryRefreshTokenStore();
        $this->tokenGenerator = new TokenGenerator(
            $this->jwtManager,
            $claimsProvider,
            $this->store,
            accessTokenTtl: 3600,
            refreshTokenTtl: 7200,
        );

        $userProvider = new /** @implements UserProviderInterface<UserInterface> */ class implements
            UserProviderInterface {
            public function refreshUser(UserInterface $user): UserInterface
            {
                return $user;
            }

            public function supportsClass(string $class): bool
            {
                return true;
            }

            public function loadUserByIdentifier(string $identifier): UserInterface
            {
                return new InMemoryUser($identifier, null, ['ROLE_USER']);
            }
        };

        $this->userProvider = $userProvider;
        $this->authenticator = $this->authenticatorWith($this->store);
    }

    private function authenticatorWith(?RefreshTokenStoreInterface $store): JWTAuthenticator
    {
        return new JWTAuthenticator(
            $this->userProvider,
            $this->jwtManager,
            $this->tokenGenerator,
            new ResponseModeResolver(),
            new CookieFactory(),
            new NullLogger(),
            refreshTokenStore: $store,
        );
    }

    private function requestWith(string $accessToken): Request
    {
        $request = Request::create('/api/protected');
        $request->cookies->set(JWTAuthenticator::AUTH_COOKIE, $accessToken);

        return $request;
    }

    // ── An access token dies with its session ─────────────────────────────

    public function testAnAccessTokenIsRefusedOnceItsSessionIsSignedOut(): void
    {
        $pair = $this->tokenGenerator->generateTokenPair(new InMemoryUser('jane@example.com', null, ['ROLE_USER']));
        $this->authenticator->authenticate($this->requestWith($pair->accessToken));

        $this->store->revokeByHash(hash('sha256', $pair->refreshToken));

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Session expired');

        $this->authenticator->authenticate($this->requestWith($pair->accessToken));
    }

    /** Changing a password kills every session, including the access tokens already handed out. */
    public function testEveryAccessTokenOfAUserIsRefusedOnceTheirSessionsAreKilled(): void
    {
        $user = new InMemoryUser('jane@example.com', null, ['ROLE_USER']);
        $laptop = $this->tokenGenerator->generateTokenPair($user);
        $phone = $this->tokenGenerator->generateTokenPair($user);
        $someoneElse = $this->tokenGenerator->generateTokenPair(new InMemoryUser('joe@example.com', null, []));

        $this->store->revokeAllForUser('jane@example.com');

        foreach ([$laptop, $phone] as $pair) {
            try {
                $this->authenticator->authenticate($this->requestWith($pair->accessToken));
                self::fail('An access token outlived its session.');
            } catch (AuthenticationException $refused) {
                self::assertSame('Session expired', $refused->getMessage());
            }
        }

        $passport = $this->authenticator->authenticate($this->requestWith($someoneElse->accessToken));
        self::assertSame($someoneElse->accessToken, $passport->getAttribute('token'));
    }

    /** Refreshing replaces the pair, so the access token of the replaced one stops working too. */
    public function testRotatingASessionRetiresItsAccessToken(): void
    {
        $user = new InMemoryUser('jane@example.com', null, ['ROLE_USER']);
        $old = $this->tokenGenerator->generateTokenPair($user);

        self::assertTrue($this->store->consumeByHash(hash('sha256', $old->refreshToken)));
        $new = $this->tokenGenerator->generateTokenPair($user);

        $passport = $this->authenticator->authenticate($this->requestWith($new->accessToken));
        self::assertSame($new->accessToken, $passport->getAttribute('token'));

        $this->expectException(AuthenticationException::class);
        $this->authenticator->authenticate($this->requestWith($old->accessToken));
    }

    /**
     * Tokens issued before sessions were bound to them carry no `sid`. They are
     * accepted so an upgrade signs nobody out, and are gone within one
     * access-token lifetime.
     */
    public function testAnAccessTokenIssuedBeforeSessionsWereBoundIsAccepted(): void
    {
        $legacy = $this->jwtManager->encode([
            'username' => 'jane@example.com',
            'type' => 'access',
            'roles' => ['ROLE_USER'],
        ], 3600);

        $passport = $this->authenticator->authenticate($this->requestWith($legacy));

        self::assertSame($legacy, $passport->getAttribute('token'));
    }

    /** A store written before this existed cannot answer, so it is not asked. */
    public function testAStoreThatCannotAnswerLeavesAccessTokensUntilTheyExpire(): void
    {
        $pair = $this->tokenGenerator->generateTokenPair(new InMemoryUser('jane@example.com', null, ['ROLE_USER']));
        $this->store->revokeByHash(hash('sha256', $pair->refreshToken));

        $legacyStore = new class implements RefreshTokenStoreInterface {
            public function save(
                string $jti,
                string $tokenHash,
                string $userIdentifier,
                \DateTimeImmutable $expiresAt,
            ): void {}

            public function isActiveByHash(string $tokenHash): bool
            {
                return false;
            }

            public function consumeByHash(string $tokenHash): bool
            {
                return false;
            }

            public function revokeByHash(string $tokenHash): void {}

            public function revokeAllForUser(string $userIdentifier): int
            {
                return 0;
            }

            public function purgeExpired(): int
            {
                return 0;
            }
        };

        foreach ([$legacyStore, null] as $store) {
            $passport = $this->authenticatorWith($store)->authenticate($this->requestWith($pair->accessToken));
            self::assertSame($pair->accessToken, $passport->getAttribute('token'));
        }
    }

    public function testAuthenticateAcceptsAccessToken(): void
    {
        $pair = $this->tokenGenerator->generateTokenPair(new InMemoryUser('jane@example.com', null, ['ROLE_USER']));

        $request = Request::create('/api/protected');
        $request->cookies->set(JWTAuthenticator::AUTH_COOKIE, $pair->accessToken);

        $passport = $this->authenticator->authenticate($request);

        self::assertSame($pair->accessToken, $passport->getAttribute('token'));
    }

    public function testAuthenticateRejectsRefreshTokenUsedAsAccessToken(): void
    {
        $pair = $this->tokenGenerator->generateTokenPair(new InMemoryUser('jane@example.com', null, ['ROLE_USER']));

        $request = Request::create('/api/protected');
        $request->cookies->set(JWTAuthenticator::AUTH_COOKIE, $pair->refreshToken);

        $this->expectException(AuthenticationException::class);

        $this->authenticator->authenticate($request);
    }

    public function testAuthenticateAcceptsAccessTokenWithNoActiveTenant(): void
    {
        // DefaultTokenClaimsProvider (the bundle's default) sets tenantName
        // explicitly to null when no TenantContext is active — that must not
        // be mistaken for a tampered claim and reject every request.
        $generator = new TokenGenerator(
            $this->jwtManager,
            new DefaultTokenClaimsProvider(),
            $this->store,
            accessTokenTtl: 3600,
            refreshTokenTtl: 7200,
        );
        $pair = $generator->generateTokenPair(new InMemoryUser('jane@example.com', null, ['ROLE_USER']));

        $request = Request::create('/api/protected');
        $request->cookies->set(JWTAuthenticator::AUTH_COOKIE, $pair->accessToken);

        $passport = $this->authenticator->authenticate($request);

        self::assertSame($pair->accessToken, $passport->getAttribute('token'));
    }

    public function testBuildCookieResponseSetsAReadableCsrfCookieAlongsideTheAuthCookies(): void
    {
        $user = new InMemoryUser('jane@example.com', null, ['ROLE_USER']);
        $pair = $this->tokenGenerator->generateTokenPair($user);

        $response = $this->authenticator->buildCookieResponse(Request::create('/api/auth/login'), $user, $pair);

        $csrfCookie = self::findCookie($response, CsrfTokenPolicy::COOKIE_NAME);

        self::assertNotNull($csrfCookie);
        self::assertSame(CsrfTokenPolicy::COOKIE_NAME, $csrfCookie->getName());
        self::assertNotSame('', $csrfCookie->getValue());
        // Must be readable by frontend JavaScript — the whole point of the
        // double-submit pattern is that the client echoes it back as a
        // header, unlike the HttpOnly AUTH_TOKEN/REFRESH_TOKEN cookies.
        self::assertFalse($csrfCookie->isHttpOnly());
    }

    public function testBuildCookieResponseGeneratesADifferentCsrfTokenEachTime(): void
    {
        $user = new InMemoryUser('jane@example.com', null, ['ROLE_USER']);
        $pairA = $this->tokenGenerator->generateTokenPair($user);
        $pairB = $this->tokenGenerator->generateTokenPair($user);

        $responseA = $this->authenticator->buildCookieResponse(Request::create('/api/auth/login'), $user, $pairA);
        $responseB = $this->authenticator->buildCookieResponse(Request::create('/api/auth/refresh'), $user, $pairB);

        $tokenA = self::findCookie($responseA, CsrfTokenPolicy::COOKIE_NAME)?->getValue();
        $tokenB = self::findCookie($responseB, CsrfTokenPolicy::COOKIE_NAME)?->getValue();

        self::assertNotNull($tokenA);
        self::assertNotNull($tokenB);
        self::assertNotSame($tokenA, $tokenB);
    }

    private static function findCookie(Response $response, string $name): ?Cookie
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name) {
                return $cookie;
            }
        }

        return null;
    }
}
