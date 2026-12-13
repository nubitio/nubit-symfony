<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Access;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * A subscriber whose trial ended, or whose subscription lapsed, is read-only until it subscribes or pays: everybody
 * still signs in and sees everything (reports and exports included), but nothing can be created or changed, and nothing
 * is deleted. Safe methods (GET, HEAD, OPTIONS) always pass, and so do the routes that are the way out (the
 * subscription screen, signing in and out, exercising a right over personal data).
 *
 * Registered by the bundle on `kernel.request` when `nubit_subscription.read_only_guard.enabled` is true; give it a
 * priority below the firewall's (8) so the user is known.
 */
final readonly class ReadOnlyGuard
{
    /**
     * @param list<string> $allowedRoutes        route names that keep working
     * @param list<string> $allowedRoutePrefixes route-name prefixes that keep working
     */
    public function __construct(
        private CurrentSubscriberResolver $subscribers,
        private ReadOnlyResponder $responder,
        private AccessPolicy $policy = new AccessPolicy(),
        private array $allowedRoutes = [],
        private array $allowedRoutePrefixes = [],
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (
            !$event->isMainRequest()
            || $request->isMethodSafe()
            || $this->allowed($request->attributes->get('_route'))
        ) {
            return;
        }
        $subscriber = $this->subscribers->resolve($request);
        if (null === $subscriber) {
            return;
        }
        $state = $this->policy->state($subscriber, new \DateTimeImmutable());
        if (!$state->isReadOnly()) {
            return;
        }
        $this->logger->info('Write refused: the subscriber is read-only', [
            'subscriber' => $subscriber->billingReference(),
            'state' => $state->value,
            'route' => $request->attributes->get('_route'),
        ]);
        $event->setResponse($this->responder->respond($request, $subscriber, $state));
    }

    private function allowed(mixed $route): bool
    {
        if (!\is_string($route)) {
            return false;
        }
        if (\in_array($route, $this->allowedRoutes, true)) {
            return true;
        }
        foreach ($this->allowedRoutePrefixes as $prefix) {
            if (str_starts_with($route, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
