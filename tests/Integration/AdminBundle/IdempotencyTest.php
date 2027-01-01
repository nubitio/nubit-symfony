<?php

declare(strict_types=1);

namespace Nubit\Tests\Integration\AdminBundle;

use DateTimeImmutable;
use Nubit\AdminBundle\Idempotency\DoctrineIdempotencyStore;
use Nubit\AdminBundle\NubitAdminBundle;
use Nubit\ApiPlatform\Idempotency\IdempotencyListener;
use Nubit\ApiPlatform\Idempotency\IdempotencyStoreInterface;
use Nubit\Tests\Integration\Fixture\Entity\Payment;
use Nubit\Tests\Integration\SignedInTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `Idempotency-Key` through the whole stack: a real firewall, a real API Platform write and a real PostgreSQL.
 *
 * The listener has its own suite. What can only be wrong here is the wiring: its place among the other listeners,
 * and whether the database really is the referee when the same key arrives twice.
 */
final class IdempotencyTest extends SignedInTestCase
{
    protected function setUp(): void
    {
        $this->boot(
            [NubitAdminBundle::class],
            [
                'nubit_admin' => [
                    'app_profile' => 'internal',
                    'auth' => ['secret' => '%env(APP_SECRET)%', 'cookie_secure' => false],
                    'idempotency' => ['enabled' => true],
                ],
            ],
            self::fixtureMapping(),
            $this->signInSecurity(),
        );

        $this->resetSchema();
    }

    public function testAWriteSentTwiceWithTheSameKeyHappensOnce(): void
    {
        $token = $this->signIn('clerk@example.com');
        $payment = ['reference' => 'P-1', 'amount' => ['amount' => '42.50', 'currency' => 'EUR']];

        $first = $this->write($token, 'k-1', $payment);
        $again = $this->write($token, 'k-1', $payment);

        self::assertSame(Response::HTTP_CREATED, $first->getStatusCode(), (string) $first->getContent());
        self::assertSame(Response::HTTP_CREATED, $again->getStatusCode());
        self::assertSame($first->getContent(), $again->getContent());
        self::assertSame('true', $again->headers->get(IdempotencyListener::REPLAYED_HEADER));
        self::assertFalse($first->headers->has(IdempotencyListener::REPLAYED_HEADER));
        self::assertSame(1, $this->entityManager()->getRepository(Payment::class)->count([]));

        // Without a key, and with another key, it is a second payment.
        $this->write($token, null, $payment);
        $this->write($token, 'k-2', $payment);
        self::assertSame(3, $this->entityManager()->getRepository(Payment::class)->count([]));
    }

    public function testAKeyBelongsToWhoUsedItAndToOneRequest(): void
    {
        $clerk = $this->signIn('clerk@example.com');
        $other = $this->signIn('other@example.com');
        $payment = ['reference' => 'P-1', 'amount' => ['amount' => '42.50', 'currency' => 'EUR']];

        $this->write($clerk, 'k-1', $payment);
        $theirs = $this->write($other, 'k-1', $payment);
        $changed = $this->write($clerk, 'k-1', ['reference' => 'P-2'] + $payment);

        self::assertSame(Response::HTTP_CREATED, $theirs->getStatusCode());
        self::assertFalse($theirs->headers->has(IdempotencyListener::REPLAYED_HEADER));
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $changed->getStatusCode());
        self::assertSame(2, $this->entityManager()->getRepository(Payment::class)->count([]));
    }

    public function testAWriteThatWasRefusedRunsAgainWhenRetried(): void
    {
        $token = $this->signIn('clerk@example.com');

        $refused = $this->write($token, 'k-1', '{"reference": "P-1", "amount": ');
        self::assertSame(Response::HTTP_BAD_REQUEST, $refused->getStatusCode(), (string) $refused->getContent());
        self::assertSame(
            0,
            (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM nubit_idempotency_key'),
        );

        // Nobody signed in: the firewall answers, and the key is not spent on a 401.
        $anonymous = $this->write(null, 'k-2', [
            'reference' => 'P-1',
            'amount' => ['amount' => '1.00', 'currency' => 'EUR'],
        ]);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $anonymous->getStatusCode());
        $signedIn = $this->write($token, 'k-2', [
            'reference' => 'P-1',
            'amount' => ['amount' => '1.00', 'currency' => 'EUR'],
        ]);
        self::assertSame(Response::HTTP_CREATED, $signedIn->getStatusCode(), (string) $signedIn->getContent());
    }

    public function testTheDatabaseDecidesWhoOwnsAKey(): void
    {
        $store = $this->container()->get(IdempotencyStoreInterface::class);
        self::assertInstanceOf(DoctrineIdempotencyStore::class, $store);

        $now = new DateTimeImmutable('2027-01-01 10:00:00');
        $lock = $now->modify('+60 seconds');
        $expiry = $now->modify('+1 day');
        $scope = hash('sha256', 'scope');

        self::assertNull($store->begin($scope, 'k-1', 'f-1', $now, $lock, $expiry));

        // Claimed and still running: not ours, whatever the body.
        $running = $store->begin($scope, 'k-1', 'f-1', $now, $lock, $expiry);
        self::assertNotNull($running);
        self::assertFalse($running->isCompleted());
        self::assertSame('f-1', $running->fingerprint);

        // Its lock ran out: the retry takes it over, once.
        $later = $now->modify('+61 seconds');
        self::assertNull($store->begin($scope, 'k-1', 'f-2', $later, $later->modify('+60 seconds'), $expiry));
        self::assertNotNull($store->begin($scope, 'k-1', 'f-2', $later, $later->modify('+60 seconds'), $expiry));

        $store->complete(
            $scope,
            'k-1',
            201,
            ['content-type' => 'application/json', 'location' => '/api/payments/1'],
            '{"id":1}',
        );
        $done = $store->begin($scope, 'k-1', 'f-2', $later->modify('+1 hour'), $lock, $expiry);
        self::assertNotNull($done);
        self::assertSame(201, $done->status);
        self::assertSame(['content-type' => 'application/json', 'location' => '/api/payments/1'], $done->headers);
        self::assertSame('{"id":1}', $done->body);

        // A completed key is not released by a late failure, and outlives nothing past its expiry.
        $store->release($scope, 'k-1');
        self::assertNotNull($store->begin($scope, 'k-1', 'f-2', $later, $lock, $expiry));
        $afterExpiry = $expiry->modify('+1 second');
        self::assertNull($store->begin(
            $scope,
            'k-1',
            'f-3',
            $afterExpiry,
            $afterExpiry->modify('+60 seconds'),
            $afterExpiry->modify('+1 day'),
        ));

        // A request that failed frees its key.
        self::assertNull($store->begin($scope, 'k-2', 'f-1', $now, $lock, $expiry));
        $store->release($scope, 'k-2');
        self::assertNull($store->begin($scope, 'k-2', 'f-1', $now, $lock, $expiry));
    }

    public function testThePurgeCommandRemovesOnlyWhatExpired(): void
    {
        $store = $this->container()->get(IdempotencyStoreInterface::class);
        self::assertInstanceOf(IdempotencyStoreInterface::class, $store);

        $now = new DateTimeImmutable();
        $store->begin(
            hash('sha256', 'a'),
            'old',
            'f',
            $now->modify('-3 days'),
            $now->modify('-3 days'),
            $now->modify('-2 days'),
        );
        $store->begin(hash('sha256', 'a'), 'live', 'f', $now, $now->modify('+60 seconds'), $now->modify('+1 day'));

        self::assertNotNull($this->kernel);
        $command = new Application($this->kernel)->find('nubit:idempotency:purge');
        $tester = new CommandTester($command);
        $tester->execute([]);

        self::assertStringContainsString('1 idempotency key(s) purged.', $tester->getDisplay());
        self::assertSame(
            ['live'],
            $this
                ->entityManager()
                ->getConnection()
                ->fetchFirstColumn('SELECT idempotency_key FROM nubit_idempotency_key'),
        );
    }

    /** @param array<string, mixed>|string $body sent as JSON; a string is sent as it is */
    private function write(?string $token, ?string $key, array|string $body): Response
    {
        $this->entityManager()->clear();

        $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
        if (null !== $token) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }
        if (null !== $key) {
            $server['HTTP_IDEMPOTENCY_KEY'] = $key;
        }

        $request = Request::create(
            '/api/payments',
            'POST',
            server: $server,
            content: \is_string($body) ? $body : json_encode($body, \JSON_THROW_ON_ERROR),
        );

        self::assertNotNull($this->kernel);
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response;
    }
}
