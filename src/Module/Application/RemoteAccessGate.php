<?php

declare(strict_types=1);

namespace App\Module\Application;

use App\Entity\VpnPanel;
use App\Entity\VpnService;

/**
 * PM3b-2a (design 4.6): no remote call of any kind to a panel while the vpn module or the panel's driver is disabled.
 * Asked by every transport (ModernPanelHttpClient, Sanaei3xuiApiClient) before it sends anything, and by the driver
 * lookup (VpnPanelDriverRegistry, VpnProviderResolver). State comes from ModuleState only: missing built-in plugin
 * rows count as enabled, so an install without rows behaves as before.
 *
 * The driver of a panel is named by its type. A 3x-ui panel that is not in modern mode is also driven by the legacy
 * driver, so its row is asked as well: disabling either closes the gate for it.
 */
final class RemoteAccessGate
{
    public const MODULE = 'vpn';
    public const LEGACY_SANAEI = 'sanaei_3xui_legacy';

    public function __construct(private readonly ModuleState $state)
    {
    }

    /**
     * @phpstan-impure the plugin rows may change between two calls (another request, ModuleState::reset())
     */
    public function isOpen(VpnPanel $panel): bool
    {
        return null === $this->closedBecause($panel);
    }

    /**
     * @throws DriverDisabledException
     */
    public function assertOpen(VpnPanel $panel): void
    {
        $reason = $this->closedBecause($panel);
        if (null !== $reason) {
            throw new DriverDisabledException($panel->getId(), $reason);
        }
    }

    /**
     * Why the gate is closed for this panel ('module_disabled' or 'driver_disabled'), or null when it is open.
     *
     * @phpstan-impure
     */
    public function closedBecause(VpnPanel $panel): ?string
    {
        if (!$this->state->isEnabled(self::MODULE)) {
            return 'module_disabled';
        }
        foreach (self::driverCodes($panel) as $code) {
            if (!$this->state->isDriverEnabled(self::MODULE, $code)) {
                return 'driver_disabled';
            }
        }

        return null;
    }

    /**
     * PM3b-2b: why the jobs must leave this service alone ('module_disabled' or 'driver_disabled'), or null. A service
     * without a panel has no driver to ask: only the module decides. A panel whose type no driver serves at all is not
     * "disabled": the jobs handle it as before (their usual "no driver" failure).
     *
     * @phpstan-impure
     */
    public function closedForService(VpnService $service): ?string
    {
        if (!$this->state->isEnabled(self::MODULE)) {
            return 'module_disabled';
        }
        $panel = $service->getPanel();
        if (null === $panel) {
            return null;
        }
        foreach (self::driverCodes($panel) as $code) {
            if ($this->state->isDriverKnown(self::MODULE, $code) && !$this->state->isDriverEnabled(self::MODULE, $code)) {
                return 'driver_disabled';
            }
        }

        return null;
    }

    /**
     * PM3b-2b (no starvation): the ids of the panels whose services the jobs must leave alone, for their queries to
     * exclude before their LIMIT. Same rules as closedForService(): legacy 3x-ui also asks the legacy driver, a type no
     * driver serves is not closed. null: the vpn module is disabled, every service is closed (load nothing).
     *
     * @param iterable<VpnPanel> $panels every panel (the panels table)
     *
     * @return list<int>|null
     *
     * @phpstan-impure
     */
    public function closedPanelIds(iterable $panels): ?array
    {
        if (!$this->state->isEnabled(self::MODULE)) {
            return null;
        }
        $ids = [];
        foreach ($panels as $panel) {
            foreach (self::driverCodes($panel) as $code) {
                if ($this->state->isDriverKnown(self::MODULE, $code) && !$this->state->isDriverEnabled(self::MODULE, $code)) {
                    $ids[] = (int) $panel->getId();
                    break;
                }
            }
        }

        return $ids;
    }

    /**
     * @return list<string>
     */
    public static function driverCodes(VpnPanel $panel): array
    {
        $type = $panel->getType();

        return 'sanaei_3xui' === $type && !$panel->isModern() ? [$type, self::LEGACY_SANAEI] : [$type];
    }
}
