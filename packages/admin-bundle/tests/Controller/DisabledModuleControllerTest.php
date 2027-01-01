<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Tests\Controller;

use Nubit\AdminBundle\Controller\DisabledModuleController;
use Nubit\AdminBundle\Controller\DisabledModuleListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class DisabledModuleControllerTest extends TestCase
{
    public function testInvokeIsNotFound(): void
    {
        $this->expectException(NotFoundHttpException::class);
        new DisabledModuleController()();
    }

    public function testNamedActionsAreNotFound(): void
    {
        $this->expectException(NotFoundHttpException::class);
        new DisabledModuleController()->__call('forgotPassword', []);
    }

    /**
     * The kernel reaches a named action through `__call` and would then try to resolve its `$arguments` from the
     * request. The listener answers before that, for both shapes of controller, and leaves every other one alone.
     */
    public function testTheListenerAnswersBeforeArgumentsAreResolved(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $listener = new DisabledModuleListener();
        $event = static fn(callable $controller): ControllerEvent => new ControllerEvent(
            $kernel,
            $controller,
            Request::create('/api/auth/totp', 'POST'),
            HttpKernelInterface::MAIN_REQUEST,
        );

        $listener($event(static fn(): string => 'a module that is on'));

        /** @var callable $namedAction */
        $namedAction = [new DisabledModuleController(), 'totpBegin'];

        foreach ([new DisabledModuleController(), $namedAction] as $controller) {
            try {
                $listener($event($controller));
                static::fail('A disabled module answered.');
            } catch (NotFoundHttpException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
