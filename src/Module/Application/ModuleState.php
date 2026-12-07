<?php

declare(strict_types=1);

namespace App\Module\Application;

use App\Entity\Plugin;
use App\Plugin\PluginRegistry;
use Symfony\Contracts\Service\ResetInterface;

/** State for this request only; missing built-in rows preserve the pre-PM2b behaviour. */
final class ModuleState implements ResetInterface
{
    /** The vpn drivers that ship with the app: enabled while they have no plugin row. */
    public const BUILT_IN_VPN_DRIVERS = ['sanaei_3xui', 'sanaei_3xui_legacy', 'dummy'];

    /** @var array<string, Plugin|null> */
    private array $rows = [];
    /** @var array<string, list<string>> */
    private array $disabledDrivers = [];

    /**
     * @param list<string> $builtInVpnDrivers the tagged drivers of this build (the test environment adds its own)
     */
    public function __construct(
        private readonly PluginRegistry $plugins,
        private readonly ModuleAllowList $allowList,
        private readonly array $builtInVpnDrivers = self::BUILT_IN_VPN_DRIVERS,
    ) {
    }

    public function isEnabled(string $module): bool
    {
        if (!$this->allowList->allows($module)) {
            return false;
        }
        $row = $this->row($module);

        return null === $row ? in_array($module, ['vpn', 'server'], true)
            : Plugin::TYPE_PRODUCT_MODULE === $row->getType() && Plugin::STATUS_ENABLED === $row->getStatus();
    }

    public function isDriverEnabled(string $module, string $driverCode): bool
    {
        if (!$this->isEnabled($module)) {
            return false;
        }
        $row = $this->row($driverCode);
        if (null === $row) {
            return 'vpn' === $module && in_array($driverCode, $this->builtInVpnDrivers, true);
        }

        return $row->module() === $module && $row->isDriver() && Plugin::STATUS_ENABLED === $row->getStatus();
    }

    /**
     * PM3b-2b: whether this driver exists for the module at all (a plugin row, or a built-in driver), enabled or not.
     * A panel type no driver serves is "missing", not "disabled".
     */
    public function isDriverKnown(string $module, string $driverCode): bool
    {
        $row = $this->row($driverCode);
        if (null === $row) {
            return 'vpn' === $module && in_array($driverCode, $this->builtInVpnDrivers, true);
        }

        return $row->module() === $module && $row->isDriver();
    }

    /**
     * PM3b-4: the codes of this module's drivers whose plugin row is not enabled (a built-in driver without a row is
     * enabled), in one query, remembered for the request. Empty while every driver is enabled.
     *
     * @return list<string>
     */
    public function disabledDrivers(string $module): array
    {
        if (!array_key_exists($module, $this->disabledDrivers)) {
            $this->disabledDrivers[$module] = $this->plugins->notEnabledDriverCodes($module);
        }

        return $this->disabledDrivers[$module];
    }

    /** @return list<string> */
    public function enabledModules(): array
    {
        return array_values(array_filter($this->allowList->modules(), $this->isEnabled(...)));
    }

    public function reset(): void
    {
        $this->rows = [];
        $this->disabledDrivers = [];
    }

    private function row(string $code): ?Plugin
    {
        if (!array_key_exists($code, $this->rows)) {
            $this->rows[$code] = $this->plugins->findByCode($code);
        }

        return $this->rows[$code];
    }
}
