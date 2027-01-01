<?php

declare(strict_types=1);

namespace Nubit\Tests\Integration\AdminBundle;

use Nubit\AdminBundle\NubitAdminBundle;
use Nubit\Tests\Integration\SignedInTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Attestation at the real login: the authenticator of the bundle, its firewall, and the listener between them.
 *
 * The listener has its own suite. What only shows here is whether the firewall really asks it, before the password,
 * and whether everybody who is not a phone still signs in.
 */
final class DeviceAttestationTest extends SignedInTestCase
{
    public function testWithEnforceAPhoneSignsInOnlyWithAFreshGenuineStatement(): void
    {
        $this->bootWith('enforce');
        $this->signIn('ana@example.com');

        // The browser, and anything that does not say it is a phone, is not asked.
        self::assertSame(Response::HTTP_OK, $this->login(null, self::PASSWORD, null)->getStatusCode());

        $refused = $this->login('android', self::PASSWORD, null);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $refused->getStatusCode());
        self::assertSame('Device attestation failed.', $this->json($refused)['message']);

        $nonce = $this->nonce();
        $signedIn = $this->login('android', self::PASSWORD, [
            'nonce' => $nonce,
            'platform' => 'android',
            'statement' => 'genuine',
        ]);
        self::assertSame(Response::HTTP_OK, $signedIn->getStatusCode(), (string) $signedIn->getContent());

        // The same statement, sent again by whoever captured it.
        $replayed = $this->login('android', self::PASSWORD, [
            'nonce' => $nonce,
            'platform' => 'android',
            'statement' => 'genuine',
        ]);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $replayed->getStatusCode());

        $tampered = $this->login('android', self::PASSWORD, [
            'nonce' => $this->nonce(),
            'platform' => 'android',
            'statement' => 'repackaged',
        ]);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $tampered->getStatusCode());
        self::assertSame('Device attestation failed.', $this->json($tampered)['message']);

        // A genuine phone with the wrong password is still a wrong password, and says so.
        $wrong = $this->login('android', 'not-the-password', [
            'nonce' => $this->nonce(),
            'platform' => 'android',
            'statement' => 'genuine',
        ]);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $wrong->getStatusCode());
        self::assertNotSame('Device attestation failed.', $this->json($wrong)['message']);
    }

    public function testWithReportEverybodySignsIn(): void
    {
        $this->bootWith('report');
        $this->signIn('ana@example.com');

        self::assertSame(Response::HTTP_OK, $this->login('android', self::PASSWORD, null)->getStatusCode());
        self::assertSame(Response::HTTP_OK, $this->login('android', self::PASSWORD, [
            'nonce' => $this->nonce(),
            'statement' => 'repackaged',
        ])->getStatusCode());
    }

    private function bootWith(string $mode): void
    {
        $security = $this->signInSecurity();
        /** @var list<array<string, string>> $rules */
        $rules = $security['access_control'];
        // First: the rules are read in order, and the last one closes everything under /api.
        $security['access_control'] = [
            ['path' => '^/api/auth/attestation-nonce$', 'roles' => 'PUBLIC_ACCESS'],
            ...$rules,
        ];

        $this->boot(
            [NubitAdminBundle::class],
            [
                'nubit_admin' => [
                    'app_profile' => 'internal',
                    'auth' => ['secret' => '%env(APP_SECRET)%', 'cookie_secure' => false],
                    'device_attestation' => ['enabled' => true, 'mode' => $mode, 'nonce_requests_per_minute' => 0],
                ],
            ],
            self::fixtureMapping(),
            $security,
        );

        $this->resetSchema();
    }

    private function nonce(): string
    {
        $response = $this->send('POST', '/api/auth/attestation-nonce');
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('no-store, private', $response->headers->get('Cache-Control'));

        $nonce = $this->json($response)['nonce'] ?? null;
        self::assertIsString($nonce);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $nonce);

        return $nonce;
    }

    /** @param array<string, string>|null $attestation */
    private function login(?string $clientType, string $password, ?array $attestation): Response
    {
        $body = ['username' => 'ana@example.com', 'password' => $password];
        if (null !== $attestation) {
            $body['attestation'] = $attestation;
        }

        $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
        if (null !== $clientType) {
            $server['HTTP_X_CLIENT_TYPE'] = $clientType;
        }

        $this->entityManager()->clear();
        $request = Request::create(
            '/api/auth/login',
            'POST',
            server: $server,
            content: json_encode($body, \JSON_THROW_ON_ERROR),
        );

        self::assertNotNull($this->kernel);
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response;
    }
}
