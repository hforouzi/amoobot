<?php

declare(strict_types=1);

namespace App\Provisioning\Infrastructure;

use App\Entity\VpnPanel;
use App\Module\Application\RemoteAccessGate;
use App\Module\Application\VpnProviderResolver;
use App\Provisioning\Domain\VpnPanelDriverInterface;

class VpnPanelDriverRegistry
{
    /**
     * @param iterable<VpnPanelDriverInterface> $drivers
     */
    public function __construct(private readonly iterable $drivers, private readonly RemoteAccessGate $gate, private readonly ?VpnProviderResolver $providers = null)
    {
    }

    /**
     * The driver of the panel, only while the vpn module and that driver are enabled (PM3b-2a): no driver is handed out
     * for a closed panel, so nothing can call it. A panel no driver supports is refused as before.
     *
     * @throws \App\Module\Application\DriverDisabledException the vpn module or the panel's driver is disabled
     */
    public function resolve(?VpnPanel $panel): VpnPanelDriverInterface
    {
        foreach ($this->drivers as $driver) {
            if ($driver->supports($panel)) {
                if (null !== $panel) {
                    $this->gate->assertOpen($panel);
                }

                return $driver;
            }
        }

        if (null !== $panel && null !== ($driver = $this->providers?->forPanel($panel))) {
            return $driver;
        }

        throw new \RuntimeException('No VPN driver supports requested panel');
    }
}
