<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Tests\Auth\Oidc;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Nubit\AdminBundle\Auth\CookieFactory;
use Nubit\AdminBundle\Auth\DefaultTokenClaimsProvider;
use Nubit\AdminBundle\Auth\JWTAuthenticationToken;
use Nubit\AdminBundle\Auth\JWTManager;
use Nubit\AdminBundle\Auth\Oidc\Controller\OidcRedirectController;
use Nubit\AdminBundle\Auth\Oidc\IdTokenVerifier;
use Nubit\AdminBundle\Auth\Oidc\JwksKeyProviderInterface;
use Nubit\AdminBundle\Auth\Oidc\OidcAuthenticationException;
use Nubit\AdminBundle\Auth\Oidc\OidcAuthenticator;
use Nubit\AdminBundle\Auth\Oidc\OidcDiscoveryClient;
use Nubit\AdminBundle\Auth\Oidc\OidcFlowState;
use Nubit\AdminBundle\Auth\Oidc\OidcFlowStateCodec;
use Nubit\AdminBundle\Auth\Oidc\OidcProviderConfig;
use Nubit\AdminBundle\Auth\Oidc\OidcProviderRegistry;
use Nubit\AdminBundle\Auth\Oidc\OidcUserResolverInterface;
use Nubit\AdminBundle\Auth\RefreshTokenStoreInterface;
use Nubit\AdminBundle\Auth\TokenGenerator;
use Nubit\AdminBundle\Tests\Support\InMemoryRefreshTokenStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Covers the callback leg end to end with a stubbed IdP: the flow cookie, the
 * state check, the code exchange and the resulting passport. The happy path
 * matters beyond its assertions — it is the only place that executes
 * `authenticate()`'s references to OidcRedirectController::FLOW_COOKIE, which
 * a missing import turns into a fatal "class not found" at runtime rather
 * than a failure any of the unit-level OIDC tests would notice.
 */
final class OidcAuthenticatorTest extends TestCase
{
    private const string SECRET = 'a-signing-secret-at-least-32-bytes-long';
    private const string ISSUER = 'https://idp.example.com';
    private const string CLIENT_ID = 'test-client-id';

    public function testAuthenticatesACallbackThatMatchesTheFlowCookie(): void
    {
        $passport = $this->authenticator()->authenticate($this->callbackRequest());

        static::assertSame('alice@example.com', $passport->getUser()->getUserIdentifier());
    }

    public function testRejectsACallbackWithNoFlowCookie(): void
    {
        $request = $this->callbackRequest();
        $request->cookies->remove(OidcRedirectController::FLOW_COOKIE);

        $this->expectException(OidcAuthenticationException::class);
        $this->expectExceptionMessageMatches('/Missing or expired/');

        $this->authenticator()->authenticate($request);
    }

    public function testRejectsACallbackWhoseStateDoesNotMatchTheFlowCookie(): void
    {
        $request = $this->callbackRequest(returnedState: 'a-state-we-never-issued');

        $this->expectException(OidcAuthenticationException::class);
        $this->expectExceptionMessageMatches('/state mismatch/');

        $this->authenticator()->authenticate($request);
    }

    public function testRejectsAFlowCookieIssuedForAnotherProvider(): void
    {
        $request = $this->callbackRequest(cookieProvider: 'another-idp');

        $this->expectException(OidcAuthenticationException::class);
        $this->expectExceptionMessageMatches('/provider mismatch/');

        $this->authenticator()->authenticate($request);
    }

    public function testRejectsAnUnknownProvider(): void
    {
        $request = $this->callbackRequest();
        $request->attributes->set('provider', 'not-configured');

        $this->expectException(OidcAuthenticationException::class);
        $this->expectExceptionMessageMatches('/Unknown OIDC provider/');

        $this->authenticator()->authenticate($request);
    }

    public function testOnlyTakesTheCallbackRoute(): void
    {
        $other = Request::create('/api/auth/login', 'POST');
        $other->attributes->set('_route', 'nubit_admin_login');

        static::assertTrue($this->authenticator()->supports($this->callbackRequest()));
        static::assertFalse($this->authenticator()->supports($other));
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function callbacksWithoutACode(): iterable
    {
        yield 'the provider explains why' => [
            ['error' => 'access_denied', 'error_description' => 'The user cancelled the sign-in.'],
            'The user cancelled the sign-in.',
        ];
        yield 'the provider only names the error' => [['error' => 'access_denied'], 'access_denied'];
        yield 'the provider says nothing' => [[], 'OIDC provider did not return an authorization code.'];
        yield 'an empty code' => [['code' => ''], 'OIDC provider did not return an authorization code.'];
    }

    /** @param array<string, string> $query */
    #[DataProvider('callbacksWithoutACode')]
    public function testRejectsACallbackWithoutACodeWithWhatTheProviderSaid(array $query, string $message): void
    {
        $request = $this->callbackRequest();
        $request->query->remove('code');
        $request->query->add($query);

        $this->expectException(OidcAuthenticationException::class);
        $this->expectExceptionMessage($message);

        $this->authenticator()->authenticate($request);
    }

    public function testAProviderWhoseConfigurationCannotBeReadIsAFailedSignInNotACrash(): void
    {
        $authenticator = $this->authenticator([new MockResponse('', ['http_code' => 503])]);

        $this->expectException(OidcAuthenticationException::class);
        $this->expectExceptionMessage('Could not read the OIDC provider configuration.');

        $authenticator->authenticate($this->callbackRequest());
    }

    public function testATokenEndpointThatCannotBeReachedIsAFailedSignIn(): void
    {
        $authenticator = $this->authenticator([
            new JsonMockResponse($this->discoveryDocument()),
            new MockResponse('', ['error' => 'connection refused']),
        ]);

        $this->expectException(OidcAuthenticationException::class);
        $this->expectExceptionMessage('Failed to reach the OIDC token endpoint.');

        $authenticator->authenticate($this->callbackRequest());
    }

    public function testATokenEndpointThatRefusesTheCodeIsAFailedSignIn(): void
    {
        $authenticator = $this->authenticator([
            new JsonMockResponse($this->discoveryDocument()),
            new JsonMockResponse(['error' => 'invalid_grant'], ['http_code' => 400]),
        ]);

        $this->expectException(OidcAuthenticationException::class);
        $this->expectExceptionMessage('OIDC token endpoint returned an error.');

        $authenticator->authenticate($this->callbackRequest());
    }

    public function testATokenAnswerWithoutAnIdTokenIsAFailedSignIn(): void
    {
        $authenticator = $this->authenticator([
            new JsonMockResponse($this->discoveryDocument()),
            new JsonMockResponse(['access_token' => 'only-this']),
        ]);

        $this->expectException(OidcAuthenticationException::class);
        $this->expectExceptionMessage('OIDC token response did not include an id_token.');

        $authenticator->authenticate($this->callbackRequest());
    }

    public function testSendsTheCodeWithItsVerifierToTheTokenEndpoint(): void
    {
        $sent = [];
        $authenticator = $this->authenticator([
            new JsonMockResponse($this->discoveryDocument()),
            function (string $method, string $url, array $options) use (&$sent): JsonMockResponse {
                parse_str((string) ($options['body'] ?? ''), $body);
                $sent = ['method' => $method, 'url' => $url, 'body' => $body];

                return new JsonMockResponse(['id_token' => $this->idToken()]);
            },
        ]);

        $authenticator->authenticate($this->callbackRequest());

        static::assertSame('POST', $sent['method'] ?? null);
        static::assertSame(self::ISSUER . '/token', $sent['url'] ?? null);
        static::assertSame(
            [
                'grant_type' => 'authorization_code',
                'code' => 'an-authorization-code',
                'redirect_uri' => 'https://app.example.com/api/auth/oidc/test/callback',
                'client_id' => self::CLIENT_ID,
                'client_secret' => 'a-client-secret',
                'code_verifier' => 'verifier-789',
            ],
            $sent['body'] ?? null,
        );
    }

    public function testASignInEndsInTheAppWithItsOwnSessionCookies(): void
    {
        $authenticator = $this->authenticator();
        $request = $this->callbackRequest();

        $token = $authenticator->createToken($authenticator->authenticate($request), 'main');
        $response = $authenticator->onAuthenticationSuccess($request, $token, 'main');

        static::assertInstanceOf(JWTAuthenticationToken::class, $token);
        static::assertSame('alice@example.com', $token->getUserIdentifier());
        static::assertInstanceOf(RedirectResponse::class, $response);
        static::assertSame('https://app.example.com/', $response->getTargetUrl());

        $cookies = $this->cookiesOf($response);
        static::assertSame($token->getCredentials(), $cookies['AUTH_TOKEN']->getValue());
        static::assertNotSame('', (string) $cookies['REFRESH_TOKEN']->getValue());
        static::assertTrue($cookies[OidcRedirectController::FLOW_COOKIE]->isCleared());
    }

    public function testASignInWhoseSessionCannotBeStoredIsAFailedSignIn(): void
    {
        $refreshTokens = $this->createStub(RefreshTokenStoreInterface::class);
        $refreshTokens->method('save')->willThrowException(new \RuntimeException('The database is away.'));
        $authenticator = $this->authenticator(refreshTokens: $refreshTokens);
        $passport = $authenticator->authenticate($this->callbackRequest());

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Could not generate tokens');

        $authenticator->createToken($passport, 'main');
    }

    public function testATokenThatLostItsSessionGoesBackToTheAppWithAnError(): void
    {
        $authenticator = $this->authenticator();
        $user = new InMemoryUser('alice@example.com', null, ['ROLE_USER']);

        $response = $authenticator->onAuthenticationSuccess(
            $this->callbackRequest(),
            new JWTAuthenticationToken($user, 'main', $user->getRoles(), 'an-access-token'),
            'main',
        );

        static::assertInstanceOf(RedirectResponse::class, $response);
        static::assertSame('https://app.example.com/?error=internal_error', $response->getTargetUrl());
        static::assertArrayNotHasKey('AUTH_TOKEN', $this->cookiesOf($response));
    }

    public function testAFailedSignInGoesBackToTheAppWithAnErrorAndDropsTheAttempt(): void
    {
        $response = $this->authenticator()->onAuthenticationFailure(
            $this->callbackRequest(),
            new OidcAuthenticationException('OIDC state mismatch.'),
        );

        static::assertInstanceOf(RedirectResponse::class, $response);
        static::assertSame('https://app.example.com/?error=oidc_failed', $response->getTargetUrl());
        static::assertTrue($this->cookiesOf($response)[OidcRedirectController::FLOW_COOKIE]->isCleared());
    }

    public function testTheErrorIsAddedToAnAddressThatAlreadyHasAQuery(): void
    {
        $response = $this->authenticator(
            postLoginRedirectUri: 'https://app.example.com/login?from=sso',
        )->onAuthenticationFailure($this->callbackRequest(), new OidcAuthenticationException('No.'));

        static::assertInstanceOf(RedirectResponse::class, $response);
        static::assertSame('https://app.example.com/login?from=sso&error=oidc_failed', $response->getTargetUrl());
    }

    public function testAFailedSignInForAnUnknownProviderGoesToTheFrontPage(): void
    {
        $request = $this->callbackRequest();
        $request->attributes->set('provider', 'not-configured');

        $response = $this->authenticator()->onAuthenticationFailure(
            $request,
            new OidcAuthenticationException('Unknown OIDC provider.'),
        );

        static::assertInstanceOf(RedirectResponse::class, $response);
        static::assertSame('/?error=oidc_failed', $response->getTargetUrl());
    }

    /** @return array<string, Cookie> */
    private function cookiesOf(Response $response): array
    {
        $cookies = [];
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = $cookie;
        }

        return $cookies;
    }

    private function callbackRequest(string $returnedState = 'state-123', string $cookieProvider = 'test'): Request
    {
        $flowState = new OidcFlowState($cookieProvider, 'state-123', 'nonce-456', 'verifier-789', time());

        $request = Request::create(
            '/api/auth/oidc/test/callback',
            'GET',
            [
                'state' => $returnedState,
                'code' => 'an-authorization-code',
            ],
            [
                OidcRedirectController::FLOW_COOKIE => new OidcFlowStateCodec(self::SECRET)->encode($flowState),
            ],
        );
        $request->attributes->set('_route', OidcAuthenticator::CALLBACK_ROUTE);
        $request->attributes->set('provider', 'test');

        return $request;
    }

    /**
     * @param list<ResponseInterface|\Closure>|null $answers what the provider answers, in order: discovery, then the token
     *                                              endpoint. Null for a provider that answers well.
     */
    private function authenticator(
        ?array $answers = null,
        ?RefreshTokenStoreInterface $refreshTokens = null,
        string $postLoginRedirectUri = 'https://app.example.com/',
    ): OidcAuthenticator {
        $httpClient = new MockHttpClient(
            $answers ?? [
                new JsonMockResponse($this->discoveryDocument()),
                new JsonMockResponse(['id_token' => $this->idToken()]),
            ],
        );

        return new OidcAuthenticator(
            new OidcProviderRegistry([
                'test' => [
                    'issuer' => self::ISSUER,
                    'client_id' => self::CLIENT_ID,
                    'client_secret' => 'a-client-secret',
                    'scopes' => ['openid'],
                    'redirect_uri' => 'https://app.example.com/api/auth/oidc/test/callback',
                    'post_login_redirect_uri' => $postLoginRedirectUri,
                ],
            ]),
            new OidcDiscoveryClient($httpClient, new ArrayAdapter()),
            new IdTokenVerifier($this->jwksKeyProvider()),
            $this->userResolver(),
            new OidcFlowStateCodec(self::SECRET),
            new TokenGenerator(
                new JWTManager(self::SECRET, new NullLogger()),
                new DefaultTokenClaimsProvider(),
                $refreshTokens ?? new InMemoryRefreshTokenStore(),
                accessTokenTtl: 3600,
                refreshTokenTtl: 7200,
            ),
            new CookieFactory(),
            $httpClient,
            new NullLogger(),
        );
    }

    /**
     * @return array<string, string>
     */
    private function discoveryDocument(): array
    {
        return [
            'issuer' => self::ISSUER,
            'authorization_endpoint' => self::ISSUER . '/authorize',
            'token_endpoint' => self::ISSUER . '/token',
            'jwks_uri' => self::ISSUER . '/jwks',
        ];
    }

    private function idToken(): string
    {
        return JWT::encode(
            [
                'iss' => self::ISSUER,
                'aud' => self::CLIENT_ID,
                'sub' => 'user-42',
                'email' => 'alice@example.com',
                'nonce' => 'nonce-456',
                'iat' => time(),
                'exp' => time() + 300,
            ],
            self::SECRET,
            'HS256',
            'kid',
        );
    }

    private function jwksKeyProvider(): JwksKeyProviderInterface
    {
        $keyProvider = $this->createStub(JwksKeyProviderInterface::class);
        $keyProvider->method('keysFor')->willReturn(['kid' => new Key(self::SECRET, 'HS256')]);

        return $keyProvider;
    }

    private function userResolver(): OidcUserResolverInterface
    {
        return new class() implements OidcUserResolverInterface {
            public function resolve(array $claims, OidcProviderConfig $provider): UserInterface
            {
                if (!isset($claims['email']) || !is_string($claims['email'])) {
                    throw new OidcAuthenticationException('ID token carries no email claim.');
                }

                return new InMemoryUser($claims['email'], null, ['ROLE_USER']);
            }
        };
    }
}
