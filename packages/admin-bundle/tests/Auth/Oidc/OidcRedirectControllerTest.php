<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Tests\Auth\Oidc;

use Nubit\AdminBundle\Auth\CookieFactory;
use Nubit\AdminBundle\Auth\Oidc\Controller\OidcRedirectController;
use Nubit\AdminBundle\Auth\Oidc\OidcDiscoveryClient;
use Nubit\AdminBundle\Auth\Oidc\OidcFlowStateCodec;
use Nubit\AdminBundle\Auth\Oidc\OidcProviderRegistry;
use Nubit\AdminBundle\Auth\Oidc\Pkce;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** The first leg: where the person is sent, and what the callback will need to find in the cookie. */
final class OidcRedirectControllerTest extends TestCase
{
    private const string SECRET = 'a-signing-secret-at-least-32-bytes-long';
    private const string ISSUER = 'https://idp.example.com';

    public function testAnUnknownProviderIsNotFound(): void
    {
        $response = $this->controller()('not-configured');

        static::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        static::assertSame([], $response->headers->getCookies());
    }

    public function testSendsThePersonToTheProviderWithEverythingTheFlowNeeds(): void
    {
        $response = $this->controller()('test');

        static::assertInstanceOf(RedirectResponse::class, $response);
        [$address, $query] = explode('?', $response->getTargetUrl(), limit: 2);
        parse_str($query, $sent);

        static::assertSame(self::ISSUER . '/authorize', $address);
        static::assertSame('code', $sent['response_type'] ?? null);
        static::assertSame('test-client-id', $sent['client_id'] ?? null);
        static::assertSame('https://app.example.com/api/auth/oidc/test/callback', $sent['redirect_uri'] ?? null);
        static::assertSame('openid email', $sent['scope'] ?? null);
        static::assertSame('S256', $sent['code_challenge_method'] ?? null);
        static::assertArrayNotHasKey('client_secret', $sent);
    }

    public function testTheCookieHoldsWhatTheCallbackHasToMatch(): void
    {
        $response = $this->controller()('test');

        static::assertInstanceOf(RedirectResponse::class, $response);
        parse_str((string) parse_url($response->getTargetUrl(), PHP_URL_QUERY), $sent);
        $cookie = $this->flowCookie($response);
        $flow = new OidcFlowStateCodec(self::SECRET)->decode((string) $cookie->getValue());

        static::assertNotNull($flow);
        static::assertSame('test', $flow->provider);
        static::assertSame($sent['state'] ?? null, $flow->state);
        static::assertSame($sent['nonce'] ?? null, $flow->nonce);
        // The provider gets the challenge; only this browser holds the verifier it was made from.
        static::assertSame($sent['code_challenge'] ?? null, Pkce::challengeFor($flow->codeVerifier));
        static::assertNotSame($flow->state, $flow->nonce);
    }

    public function testTheCookieComesBackWithTheProvidersRedirect(): void
    {
        $cookie = $this->flowCookie($this->controller()('test'));

        // Strict would drop it on the navigation back from the provider's domain.
        static::assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite());
        static::assertTrue($cookie->isHttpOnly());
        static::assertEqualsWithDelta(time() + 600, $cookie->getExpiresTime(), 5);
    }

    public function testEveryAttemptGetsItsOwnStateAndVerifier(): void
    {
        $controller = $this->controller();
        $codec = new OidcFlowStateCodec(self::SECRET);

        $first = $codec->decode((string) $this->flowCookie($controller('test'))->getValue());
        $second = $codec->decode((string) $this->flowCookie($controller('test'))->getValue());

        static::assertNotNull($first);
        static::assertNotNull($second);
        static::assertNotSame($first->state, $second->state);
        static::assertNotSame($first->nonce, $second->nonce);
        static::assertNotSame($first->codeVerifier, $second->codeVerifier);
    }

    public function testAProviderThatIsDownSendsThePersonBackToTheAppWithAnError(): void
    {
        $response = $this->controller([new MockResponse('', ['http_code' => 503])])('test');

        static::assertInstanceOf(RedirectResponse::class, $response);
        static::assertSame('https://app.example.com/login?from=sso&error=oidc_failed', $response->getTargetUrl());
        static::assertSame([], $response->headers->getCookies());
    }

    private function flowCookie(Response $response): Cookie
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if (OidcRedirectController::FLOW_COOKIE === $cookie->getName()) {
                return $cookie;
            }
        }

        static::fail('The response carries no flow cookie.');
    }

    /** @param list<ResponseInterface>|null $answers what the provider answers; null for one that answers well */
    private function controller(?array $answers = null): OidcRedirectController
    {
        $discovery = [
            'issuer' => self::ISSUER,
            'authorization_endpoint' => self::ISSUER . '/authorize',
            'token_endpoint' => self::ISSUER . '/token',
            'jwks_uri' => self::ISSUER . '/jwks',
        ];

        return new OidcRedirectController(
            new OidcProviderRegistry([
                'test' => [
                    'issuer' => self::ISSUER,
                    'client_id' => 'test-client-id',
                    'client_secret' => 'a-client-secret',
                    'scopes' => ['openid', 'email'],
                    'redirect_uri' => 'https://app.example.com/api/auth/oidc/test/callback',
                    'post_login_redirect_uri' => 'https://app.example.com/login?from=sso',
                ],
            ]),
            new OidcDiscoveryClient(
                new MockHttpClient($answers ?? [new JsonMockResponse($discovery)]),
                new ArrayAdapter(),
            ),
            new OidcFlowStateCodec(self::SECRET),
            new CookieFactory(),
        );
    }
}
