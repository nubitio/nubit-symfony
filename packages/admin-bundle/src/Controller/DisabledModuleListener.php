<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Controller;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Answers 404 for a route of a module that is off, before its arguments are resolved.
 *
 * {@see DisabledModuleController} alone is enough for a single-action
 * controller. A named action (`[IdentityController::class, 'totpBegin']`)
 * reaches it through `__call`, whose `$arguments` the kernel then tries to
 * resolve from the request and cannot: the route answered 500. Stopping here,
 * once the controller is known and before anything is resolved, is the same
 * answer for both shapes.
 */
#[AsEventListener(event: KernelEvents::CONTROLLER)]
final class DisabledModuleListener
{
    public function __invoke(ControllerEvent $event): void
    {
        $controller = $event->getController();
        $target = \is_array($controller) ? $controller[0] : $controller;

        if ($target instanceof DisabledModuleController) {
            throw new NotFoundHttpException();
        }
    }
}
