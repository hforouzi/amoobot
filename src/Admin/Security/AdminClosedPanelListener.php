<?php

declare(strict_types=1);

namespace App\Admin\Security;

use App\Entity\VpnInbound;
use App\Entity\VpnPanel;
use App\Entity\VpnService;
use App\Module\Application\RemoteAccessGate;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * PM3b-4 (docs/design/product-modules.md 4.6, driver disabled): the admin actions that call a service's or a panel's
 * panel answer, while its driver is disabled, with one flash ("panel unavailable: its driver is disabled") and a
 * redirect back, before their controller runs: nothing is sent to the panel and nothing is written (no audit row, no
 * idempotency claim, no rate-limit token). Their pages (GET: the confirm pages, the forms, the detail pages) still
 * work from the stored data.
 *
 * Runs after AdminPermissionListener (a page of a disabled module is a 404 there, and a missing permission a 403).
 * The transports refuse a closed panel anyway (RemoteAccessGate in PM3b-2a); this answers before any of it.
 */
#[AsEventListener(event: KernelEvents::CONTROLLER, priority: -8)]
final class AdminClosedPanelListener
{
    public const FLASH = 'flash.panel_driver_disabled';

    /** Routes that call the panel (or write for it), => what their {id} is. */
    private const ROUTES = [
        // AD5 service actions (suspend, activate, reset usage, extend, add traffic, resend) and the service actions.
        'admin_vpn_service_action' => VpnService::class,
        'admin_vpn_service_regenerate_config' => VpnService::class,
        'admin_vpn_service_retry_attach' => VpnService::class,
        'admin_vpn_service_retry_move' => VpnService::class,
        'admin_vpn_service_delete_on_panel' => VpnService::class,
        // Panel and inbound actions (VpnPanelInboundActionsController).
        'admin_vpn_panel_sync_inbounds' => VpnPanel::class,
        'admin_vpn_inbound_test_create_client' => VpnInbound::class,
        'admin_vpn_inbound_resync' => VpnInbound::class,
        'admin_vpn_inbound_sync_access_metadata' => VpnInbound::class,
        'admin_vpn_inbound_regenerate_service_configs' => VpnInbound::class,
        // The guided panel setup's steps (saving the connection asks ModernModeGuard, the test and inbounds steps call
        // the panel, the plans step writes for it).
        'admin_panel_setup_edit' => VpnPanel::class,
        'admin_panel_setup_test' => VpnPanel::class,
        'admin_panel_setup_inbounds' => VpnPanel::class,
        'admin_panel_setup_plans' => VpnPanel::class,
    ];

    public function __construct(
        private readonly RemoteAccessGate $gate,
        private readonly EntityManagerInterface $entityManager,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * @return list<string>
     */
    public static function routes(): array
    {
        return array_keys(self::ROUTES);
    }

    public function __invoke(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        if (!is_string($route) || !isset(self::ROUTES[$route]) || $request->isMethodSafe()) {
            return;
        }
        $id = $request->attributes->get('id');
        if (!is_scalar($id) || !ctype_digit((string) $id)) {
            return;
        }
        $subject = $this->entityManager->find(self::ROUTES[$route], (int) $id);
        $panel = match (true) {
            $subject instanceof VpnService => $subject->getPanel(),
            $subject instanceof VpnInbound => $subject->getPanel(),
            $subject instanceof VpnPanel => $subject,
            default => null,
        };
        // A missing row or a service without a panel: the controller answers as before.
        if (null === $panel || null === $this->gate->closedForPanel($panel)) {
            return;
        }

        $session = $request->hasSession() ? $request->getSession() : null;
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('danger', new TranslatableMessage(self::FLASH, [], 'admin'));
        }
        $url = $this->back($request, $subject);
        $event->setController(static fn (): RedirectResponse => new RedirectResponse($url));
    }

    /** The page the action came from (same host only), else the subject's own page. */
    private function back(Request $request, object $subject): string
    {
        $referer = (string) $request->headers->get('referer', '');
        if ('' !== $referer && parse_url($referer, PHP_URL_HOST) === $request->getHost()) {
            return $referer;
        }

        return match (true) {
            $subject instanceof VpnService => $this->urls->generate('admin_vpn_service_detail', ['entityId' => $subject->getId()]),
            $subject instanceof VpnInbound => $this->urls->generate('admin_vpn_panel_view_inbounds', ['id' => $subject->getPanel()->getId()]),
            $subject instanceof VpnPanel => $this->urls->generate('admin_panel_setup_show', ['id' => $subject->getId()]),
            default => $this->urls->generate('admin'),
        };
    }
}
