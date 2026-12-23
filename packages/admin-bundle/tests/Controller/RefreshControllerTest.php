<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Tests\Controller;

use Nubit\AdminBundle\Auth\CookieFactory;
use Nubit\AdminBundle\Auth\DefaultTokenClaimsProvider;
use Nubit\AdminBundle\Auth\JWTAuthenticator;
use Nubit\AdminBundle\Auth\JWTManager;
use Nubit\AdminBundle\Auth\ResponseModeResolver;
use Nubit\AdminBundle\Auth\TokenGenerator;
use Nubit\AdminBundle\Controller\RefreshController;
use Nubit\AdminBundle\Tests\Support\InMemoryRefreshTokenStore;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Throwable;

final class RefreshControllerTest extends TestCase
{
    private JWTManager $jwtManager;
    private InMemoryRefreshTokenStore $store;
    private TokenGenerator $tokenGenerator;
    private InMemoryUser $user;

    protected function setUp(): void
    {
        $this->jwtManager = new JWTManager('test-secret-key-with-32-or-more-chars!', new NullLogger());
        $this->store = new InMemoryRefreshTokenStore();
        $this->tokenGenerator = new TokenGenerator(
            $this->jwtManager,
            new DefaultTokenClaimsProvider(),
            $this->store,
            accessTokenTtl: 3600,
            refreshTokenTtl: 7200,
        );
        $this->user = new InMemoryUser('jane@example.com', null, ['ROLE_USER']);
    }

    public function testAnAppGetsANewPairAndTheOldTokenStopsWorking(): void
    {
        $old = $this->tokenGenerator->generateTokenPair($this->user)->refreshToken;

        $response = $this->controller()($this->request($old));

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($this->store->isActiveByHash(hash('sha256', $old)));
        self::assertSame(401, $this->controller()($this->request($old))->getStatusCode());
    }

    public function testAUserWhoIsGoneIsRefused(): void
    {
        $token = $this->tokenGenerator->generateTokenPair($this->user)->refreshToken;

        $response = $this->controller(new UserNotFoundException())($this->request($token));

        self::assertSame(401, $response->getStatusCode());
    }

    public function testADatabaseThatIsDownDoesNotEndTheSession(): void
    {
        $token = $this->tokenGenerator->generateTokenPair($this->user)->refreshToken;

        try {
            $this->controller(new RuntimeException('connection refused'))($this->request($token));
            self::fail('A failure of the server must not be answered as a refusal.');
        } catch (RuntimeException $e) {
            self::assertSame('connection refused', $e->getMessage());
        }

        self::assertTrue($this->store->isActiveByHash(hash('sha256', $token)));
        self::assertSame(200, $this->controller()($this->request($token))->getStatusCode());
    }

    private function controller(?Throwable $failure = null): RefreshController
    {
        $userProvider = $this->createStub(UserProviderInterface::class);
        $userProvider
            ->method('loadUserByIdentifier')
            ->willReturnCallback(fn(): UserInterface => null === $failure ? $this->user : throw $failure);
        $responseMode = new ResponseModeResolver();
        $logger = new NullLogger();

        return new RefreshController(
            $this->jwtManager,
            $this->store,
            $this->tokenGenerator,
            $userProvider,
            $responseMode,
            new JWTAuthenticator(
                $userProvider,
                $this->jwtManager,
                $this->tokenGenerator,
                $responseMode,
                new CookieFactory(),
                $logger,
            ),
            $logger,
        );
    }

    private function request(string $refreshToken): Request
    {
        return Request::create(
            '/api/auth/refresh',
            'POST',
            server: ['HTTP_X_CLIENT_TYPE' => 'android'],
            content: json_encode(['refreshToken' => $refreshToken], JSON_THROW_ON_ERROR),
        );
    }
}
