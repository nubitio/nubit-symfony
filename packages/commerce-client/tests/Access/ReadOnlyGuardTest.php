<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Tests\Access;

use Nubit\CommerceClient\Access\CurrentSubscriberResolver;
use Nubit\CommerceClient\Access\DefaultReadOnlyResponder;
use Nubit\CommerceClient\Access\ReadOnlyGuard;
use Nubit\CommerceClient\Subscription\Subscriber;
use Nubit\CommerceClient\Tests\Support\FakeSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/** Moved from Illari's TrialGuard: read-only, never locked out, nothing deleted. */
final class ReadOnlyGuardTest extends TestCase
{
    private static function expired(): FakeSubscriber
    {
        return new FakeSubscriber(trialEnd: new \DateTimeImmutable('-1 day'));
    }

    private static function guard(?Subscriber $subscriber): ReadOnlyGuard
    {
        $resolver = new class($subscriber) implements CurrentSubscriberResolver {
            public function __construct(
                private readonly ?Subscriber $subscriber,
            ) {}

            public function resolve(Request $request): ?Subscriber
            {
                return $this->subscriber;
            }
        };

        return new ReadOnlyGuard(
            $resolver,
            new DefaultReadOnlyResponder(),
            allowedRoutes: ['app_subscription_checkout'],
            allowedRoutePrefixes: ['app_auth_'],
        );
    }

    private static function respond(
        ReadOnlyGuard $guard,
        Request $request,
        int $type = HttpKernelInterface::MAIN_REQUEST,
    ): ?Response {
        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response();
            }
        };
        $event = new RequestEvent($kernel, $request, $type);
        $guard($event);

        return $event->getResponse();
    }

    private static function post(string $path, ?string $route = null): Request
    {
        $request = Request::create($path, 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        if (null !== $route) {
            $request->attributes->set('_route', $route);
        }

        return $request;
    }

    public function testAWriteAfterTheTrialIsAnswered402WithItsCode(): void
    {
        $response = self::respond(self::guard(self::expired()), self::post('/api/students'));

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(402, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        self::assertIsArray($body);
        self::assertSame('trial_expired', $body['code'] ?? null);
        self::assertSame(DefaultReadOnlyResponder::TRIAL_EXPIRED_MESSAGE, $body['error'] ?? null);
        self::assertSame(DefaultReadOnlyResponder::TRIAL_EXPIRED_MESSAGE, $body['message'] ?? null);
        self::assertArrayNotHasKey('manage_url', $body);
    }

    public function testALapsedSubscriptionSaysSo(): void
    {
        $response = self::respond(self::guard(new FakeSubscriber(status: 'suspended')), self::post('/api/students'));

        self::assertNotNull($response);
        self::assertStringContainsString('"code":"subscription_lapsed"', (string) $response->getContent());
    }

    public function testReadingIsNeverBlocked(): void
    {
        self::assertNull(self::respond(self::guard(self::expired()), Request::create('/api/students')));
    }

    public function testTheWayOutKeepsWorking(): void
    {
        $guard = self::guard(self::expired());

        self::assertNull(self::respond($guard, self::post('/api/subscription/checkout', 'app_subscription_checkout')));
        self::assertNull(self::respond($guard, self::post('/api/auth/logout', 'app_auth_logout')));
    }

    public function testAPayingOrUnmanagedSubscriberIsLetThrough(): void
    {
        self::assertNull(self::respond(self::guard(new FakeSubscriber(status: 'active')), self::post('/api/students')));
        self::assertNull(self::respond(self::guard(new FakeSubscriber()), self::post('/api/students')));
        self::assertNull(
            self::respond(self::guard(null), self::post('/api/students')),
            'nobody resolved: not the guard\'s call',
        );
    }

    public function testSubRequestsAreNotChecked(): void
    {
        self::assertNull(self::respond(
            self::guard(self::expired()),
            self::post('/api/students'),
            HttpKernelInterface::SUB_REQUEST,
        ));
    }

    public function testAPageGetsThePlainMessage(): void
    {
        $request = Request::create('/students/new', 'POST', ['name' => 'Ana']);

        $response = self::respond(self::guard(self::expired()), $request);

        self::assertNotNull($response);
        self::assertSame(402, $response->getStatusCode());
        self::assertSame(DefaultReadOnlyResponder::TRIAL_EXPIRED_MESSAGE, $response->getContent());
    }
}
