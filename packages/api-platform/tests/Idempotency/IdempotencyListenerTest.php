<?php

declare(strict_types=1);

namespace Nubit\ApiPlatform\Tests\Idempotency;

use DateTimeImmutable;
use Nubit\ApiPlatform\Idempotency\IdempotencyListener;
use Nubit\ApiPlatform\Idempotency\InMemoryIdempotencyStore;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * The listener from the outside: requests go in, and either the application runs or it does not.
 *
 * `send()` plays the kernel. It returns the answer and says whether the application was reached, which is the whole
 * point: a repeated write must not reach it.
 */
final class IdempotencyListenerTest extends TestCase
{
    private InMemoryIdempotencyStore $store;
    private TokenStorage $tokens;
    private DateTimeImmutable $now;
    private int $handled = 0;

    protected function setUp(): void
    {
        $this->store = new InMemoryIdempotencyStore();
        $this->tokens = new TokenStorage();
        $this->now = new DateTimeImmutable('2027-01-01 10:00:00');
        $this->signInAs('ana@example.com');
    }

    public function testTheSameKeyGetsTheFirstAnswerAndTheWorkIsDoneOnce(): void
    {
        $first = $this->send($this->post('{"name":"Mate"}', 'k-1'), $this->created(7));
        $again = $this->send($this->post('{"name":"Mate"}', 'k-1'), $this->created(8));

        self::assertSame(1, $this->handled);
        self::assertSame(Response::HTTP_CREATED, $again->getStatusCode());
        self::assertSame($first->getContent(), $again->getContent());
        self::assertSame('/api/products/7', $again->headers->get('Location'));
        self::assertSame('application/json', $again->headers->get('Content-Type'));
        self::assertSame('true', $again->headers->get(IdempotencyListener::REPLAYED_HEADER));
        self::assertFalse($first->headers->has(IdempotencyListener::REPLAYED_HEADER));
    }

    public function testWithoutAKeyEveryRequestRuns(): void
    {
        $this->send($this->post('{"name":"Mate"}', null), $this->created(7));
        $this->send($this->post('{"name":"Mate"}', null), $this->created(8));

        self::assertSame(2, $this->handled);
        self::assertSame(0, $this->store->count());
    }

    public function testAKeyIsNotSharedAcrossPeopleHostsMethodsOrPaths(): void
    {
        $this->send($this->post('{}', 'k-1'), $this->created(1));

        $this->signInAs('luis@example.com');
        $this->send($this->post('{}', 'k-1'), $this->created(2));

        $this->signInAs('ana@example.com');
        $this->send($this->post('{}', 'k-1', host: 'globex.example.com'), $this->created(3));
        $this->send($this->post('{}', 'k-1', path: '/api/sales'), $this->created(4));
        $this->send($this->post('{}', 'k-1', method: 'PUT'), $this->created(5));

        self::assertSame(5, $this->handled);
    }

    public function testTheSameKeyWithAnotherBodyIsRefusedAndNothingRuns(): void
    {
        $this->send($this->post('{"name":"Mate"}', 'k-1'), $this->created(7));
        $other = $this->send($this->post('{"name":"Anis"}', 'k-1'), $this->created(8));
        $otherQuery = $this->send($this->post('{"name":"Mate"}', 'k-1', query: 'draft=1'), $this->created(9));

        self::assertSame(1, $this->handled);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $other->getStatusCode());
        self::assertSame('application/problem+json', $other->headers->get('Content-Type'));
        self::assertStringContainsString('idempotency-key-reused', (string) $other->getContent());
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $otherQuery->getStatusCode());
    }

    public function testWhileTheFirstRequestRunsTheSecondIsToldToWait(): void
    {
        $listener = $this->listener();
        $first = $this->event($this->post('{}', 'k-1'));
        $listener->onRequest($first);
        self::assertNull($first->getResponse());

        $second = $this->event($this->post('{}', 'k-1'));
        $listener->onRequest($second);

        self::assertSame(Response::HTTP_CONFLICT, $second->getResponse()?->getStatusCode());
        self::assertSame('1', $second->getResponse()?->headers->get('Retry-After'));
    }

    public function testARequestThatNeverAnsweredIsTakenOverOnceItsLockRunsOut(): void
    {
        $listener = $this->listener();
        $listener->onRequest($this->event($this->post('{}', 'k-1')));

        $this->now = $this->now->modify('+59 seconds');
        self::assertSame(
            Response::HTTP_CONFLICT,
            $this->send($this->post('{}', 'k-1'), $this->created(1))->getStatusCode(),
        );

        $this->now = $this->now->modify('+2 seconds');
        self::assertSame(
            Response::HTTP_CREATED,
            $this->send($this->post('{}', 'k-1'), $this->created(1))->getStatusCode(),
        );
        self::assertSame(1, $this->handled);
    }

    public function testWhatDidNotTakeEffectIsNotKeptSoTheRetryRuns(): void
    {
        foreach ([400, 403, 404, 409, 422, 500, 503] as $status) {
            $this->send($this->post('{}', 'k-' . $status), new JsonResponse(['status' => $status], $status));
            $retry = $this->send($this->post('{}', 'k-' . $status), $this->created(1));

            self::assertSame(Response::HTTP_CREATED, $retry->getStatusCode(), 'After a ' . $status);
            self::assertFalse($retry->headers->has(IdempotencyListener::REPLAYED_HEADER));
        }
    }

    public function testAnAnswerThatCannotBeKeptIsNotPretendedLater(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'nubit-idempotency');
        self::assertIsString($file);
        file_put_contents($file, 'pdf');

        try {
            $this->send($this->post('{}', 'k-file'), new BinaryFileResponse($file));
            $this->send($this->post('{}', 'k-file'), $this->created(1));

            $this->send($this->post('{}', 'k-big'), new Response(str_repeat('x', 65)), maxBodyBytes: 64);
            $this->send($this->post('{}', 'k-big'), $this->created(2), maxBodyBytes: 64);
        } finally {
            unlink($file);
        }

        self::assertSame(4, $this->handled);
    }

    public function testAKeyIsForgottenAfterItsTime(): void
    {
        $this->send($this->post('{}', 'k-1'), $this->created(1));

        $this->now = $this->now->modify('+23 hours');
        $this->send($this->post('{}', 'k-1'), $this->created(2));
        self::assertSame(1, $this->handled);
        self::assertSame(0, $this->store->purgeExpired($this->now));

        $this->now = $this->now->modify('+2 hours');
        $this->send($this->post('{}', 'k-1'), $this->created(3));
        self::assertSame(2, $this->handled);

        $this->now = $this->now->modify('+2 days');
        self::assertSame(1, $this->store->purgeExpired($this->now));
    }

    public function testNobodySignedInAndReadsAreLeftAlone(): void
    {
        $this->tokens->setToken(null);
        $this->send($this->post('{}', 'k-1'), $this->created(1));
        $this->send($this->post('{}', 'k-1'), $this->created(2));

        $this->signInAs('ana@example.com');
        $this->send($this->post('', 'k-2', method: 'GET'), new JsonResponse([]));
        $this->send($this->post('', 'k-2', method: 'GET'), new JsonResponse([]));

        self::assertSame(4, $this->handled);
        self::assertSame(0, $this->store->count());
    }

    public function testAKeyThatIsNotAKeyIsABadRequest(): void
    {
        foreach (['', 'two words', str_repeat('k', 256), "line\nbreak", 'ñandú'] as $key) {
            $answer = $this->send($this->post('{}', $key), $this->created(1));

            self::assertSame(Response::HTTP_BAD_REQUEST, $answer->getStatusCode(), var_export($key, true));
        }

        self::assertSame(0, $this->handled);
    }

    public function testAnUploadIsToldApartByItsFieldsNotOnlyItsEmptyRawBody(): void
    {
        $upload = fn(string $title): Request => Request::create(
            'https://acme.example.com/api/media',
            'POST',
            ['title' => $title],
            server: ['HTTP_IDEMPOTENCY_KEY' => 'k-1'],
        );

        $this->send($upload('Logo'), $this->created(1));
        $same = $this->send($upload('Logo'), $this->created(2));
        $other = $this->send($upload('Banner'), $this->created(3));

        self::assertSame('true', $same->headers->get(IdempotencyListener::REPLAYED_HEADER));
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $other->getStatusCode());
    }

    private function send(Request $request, Response $answer, int $maxBodyBytes = 1_048_576): Response
    {
        $listener = $this->listener($maxBodyBytes);
        $event = $this->event($request);
        $listener->onRequest($event);

        $response = $event->getResponse();
        if (null === $response) {
            ++$this->handled;
            $response = $answer;
        }

        $kernel = $this->createStub(HttpKernelInterface::class);
        $listener->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        return $response;
    }

    private function listener(int $maxBodyBytes = 1_048_576): IdempotencyListener
    {
        $clock = new class($this) implements ClockInterface {
            public function __construct(
                private readonly IdempotencyListenerTest $test,
            ) {}

            #[\Override]
            public function now(): DateTimeImmutable
            {
                return $this->test->now();
            }
        };

        return new IdempotencyListener($this->store, $this->tokens, 86_400, 60, $maxBodyBytes, $clock);
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    private function event(Request $request): RequestEvent
    {
        return new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );
    }

    private function post(
        string $body,
        ?string $key,
        string $host = 'acme.example.com',
        string $path = '/api/products',
        string $method = 'POST',
        string $query = '',
    ): Request {
        $server = ['CONTENT_TYPE' => 'application/json'];
        if (null !== $key) {
            $server['HTTP_IDEMPOTENCY_KEY'] = $key;
        }

        return Request::create(
            'https://' . $host . $path . ('' === $query ? '' : '?' . $query),
            $method,
            server: $server,
            content: $body,
        );
    }

    private function created(int $id): JsonResponse
    {
        return new JsonResponse(['id' => $id], Response::HTTP_CREATED, ['Location' => '/api/products/' . $id]);
    }

    private function signInAs(string $email): void
    {
        $this->tokens->setToken(new UsernamePasswordToken(new InMemoryUser($email, null), 'api'));
    }
}
