<?php

declare(strict_types=1);

namespace Nubit\Tests\Integration\Auth;

use Nubit\AdminBundle\Auth\JWTAuthenticator;
use Nubit\AdminBundle\NubitAdminBundle;
use Nubit\Tests\Integration\SignedInTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * POST /api/auth/change-password, for an application whose users can be given a new password.
 *
 * The other half, an application that cannot store one, is in JwtAuthenticationTest: its user class has the
 * repository Doctrine gives by default.
 */
final class ChangePasswordTest extends SignedInTestCase
{
    private const string EMAIL = 'clerk@example.com';
    private const string NEW_PASSWORD = 'a-much-longer-passphrase';

    protected function setUp(): void
    {
        $this->boot(
            [NubitAdminBundle::class],
            [
                'nubit_admin' => [
                    'app_profile' => 'internal',
                    'auth' => ['secret' => '%env(APP_SECRET)%', 'cookie_secure' => false],
                ],
            ],
            self::fixtureMapping(),
            $this->signInSecurity(),
        );

        $this->resetSchema();
    }

    public function testTheNewPasswordSignsInAndTheOldOneNoLongerDoes(): void
    {
        $token = $this->signIn(self::EMAIL);

        $response = $this->send('POST', '/api/auth/change-password', $token, [
            'currentPassword' => self::PASSWORD,
            'newPassword' => self::NEW_PASSWORD,
        ]);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('Password updated successfully.', $this->json($response)['message']);

        $this->tokenFor(self::EMAIL, self::NEW_PASSWORD);
        $old = $this->send('POST', '/api/auth/login', null, ['username' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $old->getStatusCode());
    }

    /** The session that changed the password goes on: it is handed a new pair of tokens in the same answer. */
    public function testTheCurrentSessionIsGivenNewTokens(): void
    {
        $token = $this->signIn(self::EMAIL);

        $response = $this->send('POST', '/api/auth/change-password', $token, [
            'currentPassword' => self::PASSWORD,
            'newPassword' => self::NEW_PASSWORD,
        ]);

        $cookies = [];
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = (string) $cookie->getValue();
        }
        self::assertArrayHasKey(JWTAuthenticator::AUTH_COOKIE, $cookies);
        self::assertNotSame($token, $cookies[JWTAuthenticator::AUTH_COOKIE]);

        $me = $this->send('GET', '/api/me', $cookies[JWTAuthenticator::AUTH_COOKIE]);
        self::assertSame(Response::HTTP_OK, $me->getStatusCode(), (string) $me->getContent());
    }

    /** Every other device is signed out: none of the refresh tokens issued before the change is good any more. */
    public function testTheRefreshTokensIssuedBeforeAreRevoked(): void
    {
        $token = $this->signIn(self::EMAIL);
        $connection = $this->entityManager()->getConnection();
        self::assertSame(
            1,
            (int) $connection->fetchOne('SELECT COUNT(*) FROM nubit_refresh_token WHERE revoked_at IS NULL'),
        );

        $this->send('POST', '/api/auth/change-password', $token, [
            'currentPassword' => self::PASSWORD,
            'newPassword' => self::NEW_PASSWORD,
        ]);

        self::assertSame(
            1,
            (int) $connection->fetchOne('SELECT COUNT(*) FROM nubit_refresh_token WHERE revoked_at IS NOT NULL'),
            'the one from before',
        );
        self::assertSame(
            1,
            (int) $connection->fetchOne('SELECT COUNT(*) FROM nubit_refresh_token WHERE revoked_at IS NULL'),
            'the one this session was just given',
        );
    }

    public function testAWrongCurrentPasswordChangesNothing(): void
    {
        $token = $this->signIn(self::EMAIL);

        $response = $this->send('POST', '/api/auth/change-password', $token, [
            'currentPassword' => 'not-the-password',
            'newPassword' => self::NEW_PASSWORD,
        ]);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('The current password is incorrect.', $this->json($response)['message']);
        $this->tokenFor(self::EMAIL, self::PASSWORD);
    }

    public function testAShortOrMissingPasswordIsRefusedBeforeAnythingIsChecked(): void
    {
        $token = $this->signIn(self::EMAIL);

        $short = $this->send('POST', '/api/auth/change-password', $token, [
            'currentPassword' => self::PASSWORD,
            'newPassword' => 'short',
        ]);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $short->getStatusCode());
        self::assertSame('The new password must be at least 8 characters.', $this->json($short)['message']);

        $missing = $this->send('POST', '/api/auth/change-password', $token, ['currentPassword' => self::PASSWORD]);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $missing->getStatusCode());
        self::assertSame('Current and new password are required.', $this->json($missing)['message']);

        $this->tokenFor(self::EMAIL, self::PASSWORD);
    }

    public function testNobodySignedInCannotChangeAPassword(): void
    {
        $response = $this->send('POST', '/api/auth/change-password', null, [
            'currentPassword' => self::PASSWORD,
            'newPassword' => self::NEW_PASSWORD,
        ]);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
    }
}
