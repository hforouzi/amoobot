<?php

declare(strict_types=1);

namespace App\Admin\Security;

use App\Admin\UI;
use App\Admin\UI\Crud;
use App\Module\Application\RemoteAccessGate;
use Twig\Attribute\AsTwigFunction;

/**
 * PM3b-4 (docs/design/product-modules.md 4.7, "Web menu" and "Web pages"): which admin pages belong to a product
 * module, so that they are gone while it is disabled. One map, asked by AdminPermissionListener (each such page and
 * route answers 404 before its controller runs), by both menus (DashboardController, AdminSections), by the page tabs
 * (AdminTabs) and by the dashboard. A page not listed here belongs to no module and is always there (the plugins page
 * among them, so the module can be enabled again).
 *
 * Only the vpn module exists. Its state is RemoteAccessGate::moduleEnabled() (the module state is read under src/Module only).
 * A module this class does not know is treated as disabled (fail closed).
 */
final class AdminModuleGate
{
    public const VPN = RemoteAccessGate::MODULE;

    /** Admin controllers => the module they belong to: every route of the controller goes with it. */
    private const CONTROLLERS = [
        // VPN services: the list, detail and edit pages, the AD4 panel, the AD5 actions and the other service actions.
        Crud\VpnServiceCrudController::class => self::VPN,
        UI\ServicePanelController::class => self::VPN,
        UI\ServiceActionsController::class => self::VPN,
        UI\SubscriptionPageLinkController::class => self::VPN,
        UI\ServiceDeleteController::class => self::VPN,
        UI\ServiceInboundsController::class => self::VPN,
        // VPN panels: the list, inbounds, the guided setup and the panel and inbound actions.
        Crud\VpnPanelCrudController::class => self::VPN,
        Crud\VpnInboundCrudController::class => self::VPN,
        UI\PanelSetupController::class => self::VPN,
        UI\VpnPanelInboundActionsController::class => self::VPN,
        // Apps: downloads and client apps.
        Crud\AppDownloadCrudController::class => self::VPN,
        Crud\ClientAppCrudController::class => self::VPN,
        // Trial plans and claims, and moving existing services to a plan's inbounds (Plans, 4.7).
        Crud\TrialPlanCrudController::class => self::VPN,
        Crud\TrialClaimCrudController::class => self::VPN,
        UI\InboundMoveAdminController::class => self::VPN,
        // The Mini App guide texts' preview and reset (the guide is the vpn module's, PM3b-3b).
        UI\GuideTextAdminController::class => self::VPN,
    ];

    /** Settings tabs (AdminTabs::SETTINGS) => their module. The traffic add-on is a part of "sales" (SettingsAdminController). */
    private const SETTINGS_TABS = [
        'plans' => self::VPN,
    ];

    public function __construct(private readonly RemoteAccessGate $gate)
    {
    }

    /**
     * The module of an admin controller, or null when it belongs to none.
     */
    public static function moduleOf(string $controllerClass): ?string
    {
        return self::CONTROLLERS[explode('::', $controllerClass, 2)[0]] ?? null;
    }

    /**
     * @return list<class-string>
     */
    public static function controllers(): array
    {
        return array_keys(self::CONTROLLERS);
    }

    /**
     * Whether a product module is on. Unknown modules are off.
     *
     * @phpstan-impure
     */
    #[AsTwigFunction('admin_module_enabled')]
    public function moduleEnabled(string $module = self::VPN): bool
    {
        return self::VPN === $module && $this->gate->moduleEnabled();
    }

    /**
     * Whether the pages of this admin controller exist now (its module, if any, is on).
     *
     * @phpstan-impure
     */
    public function isAvailable(string $controllerClass): bool
    {
        $module = self::moduleOf($controllerClass);

        return null === $module || $this->moduleEnabled($module);
    }

    /**
     * Whether a tab of the settings page exists now.
     *
     * @phpstan-impure
     */
    public function settingsTabAvailable(string $tab): bool
    {
        $module = self::SETTINGS_TABS[$tab] ?? null;

        return null === $module || $this->moduleEnabled($module);
    }
}
