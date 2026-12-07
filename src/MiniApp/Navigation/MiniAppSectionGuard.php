<?php

declare(strict_types=1);

namespace App\MiniApp\Navigation;

use App\MiniApp\Security\MiniAppAuthenticator;
use App\MiniApp\Security\MiniAppUser;
use App\Module\Application\RemoteAccessGate;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Server-side half of the role-aware navigation: a route with the default "_miniapp_section" runs only for a user
 * MiniAppSections::isAllowed() lets into that section (403 otherwise), whatever the menu showed. A reseller section
 * answers 404 instead: to anybody who is not an active reseller (or while resellers are off) it does not exist. So does
 * a route of a disabled product module (PM3b-3b: the route default "_module" => 'vpn', or a section of that module).
 */
#[AsEventListener(event: KernelEvents::CONTROLLER)]
final class MiniAppSectionGuard
{
    public function __construct(
        private readonly MiniAppSections $sections,
        private readonly Security $security,
        private readonly RemoteAccessGate $gate,
    ) {
    }

    public function __invoke(ControllerEvent $event): void
    {
        $section = $event->getRequest()->attributes->get('_miniapp_section');
        if (null === $section) {
            return;
        }
        // PM3b-3b: a route of a disabled product module (the route default "_module", or its section's module) does not
        // exist: 404 to everybody, before any other check. Only the vpn module has routes; any other value fails closed.
        $module = $event->getRequest()->attributes->get('_module');
        if ((is_string($module) && !(RemoteAccessGate::MODULE === $module && $this->gate->moduleEnabled())) || $this->sections->isSwitchedOff((string) $section)) {
            $event->setController(static fn (): Response => MiniAppAuthenticator::error('not_found', Response::HTTP_NOT_FOUND));

            return;
        }

        $user = $this->security->getUser();
        if ($user instanceof MiniAppUser && $this->sections->isAllowed((string) $section, $user)) {
            return;
        }

        if ($user instanceof MiniAppUser && MiniAppAudience::RESELLER === $this->sections->get((string) $section)?->audience) {
            $event->setController(static fn (): Response => MiniAppAuthenticator::error('not_found', Response::HTTP_NOT_FOUND));

            return;
        }
        $status = $user instanceof MiniAppUser ? Response::HTTP_FORBIDDEN : Response::HTTP_UNAUTHORIZED;
        $event->setController(static fn (): Response => MiniAppAuthenticator::error(Response::HTTP_FORBIDDEN === $status ? 'forbidden' : 'unauthenticated', $status));
    }
}
