<?php

declare(strict_types=1);

namespace Nubit\Tests\Integration;

use Nubit\AdminBundle\Auth\JWTAuthenticator;
use Nubit\Tests\Integration\Fixture\Entity\ScopedUser;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;

/**
 * A firewall that really authenticates, people to sign in as, and requests sent in their name.
 *
 * For the tests of the bundle's own routes: who is asking is most of what those routes decide.
 */
abstract class SignedInTestCase extends IntegrationTestCase
{
    protected const string PASSWORD = 'correct-horse-battery';

    /** @return array<string, mixed> */
    protected function signInSecurity(): array
    {
        return [
            'password_hashers' => [
                PasswordAuthenticatedUserInterface::class => [
                    'algorithm' => 'auto',
                    'cost' => 4,
                    'time_cost' => 3,
                    'memory_cost' => 10,
                ],
            ],
            'providers' => [
                'app_users' => ['entity' => ['class' => ScopedUser::class, 'property' => 'email']],
            ],
            'firewalls' => [
                'api' => [
                    'pattern' => '^/api',
                    'stateless' => true,
                    'provider' => 'app_users',
                    'custom_authenticator' => JWTAuthenticator::class,
                ],
            ],
            'access_control' => [
                ['path' => '^/api/auth/(login|refresh)', 'roles' => 'PUBLIC_ACCESS'],
                ['path' => '^/api/docs', 'roles' => 'PUBLIC_ACCESS'],
                ['path' => '^/api', 'roles' => 'ROLE_USER'],
            ],
        ];
    }

    /**
     * Creates the person and signs them in.
     *
     * @param list<string>   $roles
     * @param list<int>|null $warehouses the rows they may see; null is all of them
     *
     * @return string their access token
     */
    protected function signIn(string $email, array $roles = [], ?array $warehouses = null): string
    {
        $hasher = $this->container()->get(UserPasswordHasherInterface::class);
        self::assertInstanceOf(UserPasswordHasherInterface::class, $hasher);

        $user = new ScopedUser();
        $user->setEmail($email)->setRoles($roles)->setWarehouses($warehouses);
        $user->setPassword($hasher->hashPassword($user, self::PASSWORD));

        $entityManager = $this->entityManager();
        $entityManager->persist($user);
        $entityManager->flush();

        return $this->tokenFor($email, self::PASSWORD);
    }

    protected function tokenFor(string $email, string $password): string
    {
        $response = $this->send('POST', '/api/auth/login', null, ['username' => $email, 'password' => $password]);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        foreach ($response->headers->getCookies() as $cookie) {
            if (JWTAuthenticator::AUTH_COOKIE === $cookie->getName()) {
                return (string) $cookie->getValue();
            }
        }

        self::fail('Login issued no access token.');
    }

    /**
     * @param array<string, mixed>        $body  sent as JSON, or as form fields next to an upload
     * @param array<string, UploadedFile> $files
     */
    protected function send(
        string $method,
        string $path,
        ?string $token = null,
        array $body = [],
        array $files = [],
    ): Response {
        $this->entityManager()->clear();

        $server = ['HTTP_ACCEPT' => 'application/json'];
        if (null !== $token) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }

        if ([] === $files) {
            $server['CONTENT_TYPE'] = 'application/json';
            $request = Request::create(
                $path,
                $method,
                [],
                [],
                [],
                $server,
                [] === $body ? null : json_encode($body, JSON_THROW_ON_ERROR),
            );
        } else {
            $request = Request::create($path, $method, $body, [], $files, $server);
        }

        if (null === $this->kernel) {
            self::fail('Boot the kernel before issuing requests.');
        }

        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response;
    }

    /** @return array<array-key, mixed> */
    protected function json(Response $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
