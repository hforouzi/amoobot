<?php

declare(strict_types=1);

namespace App\Module\Application;

use App\Entity\VpnPanel;
use App\Provisioning\Domain\VpnPanelDriverInterface;

/** Package lookup after the existing tagged drivers have declined a connection. */
final class VpnProviderResolver
{
    public function __construct(private readonly ProviderDriverRegistry $providers, private readonly RemoteAccessGate $gate)
    {
    }

    /**
     * @throws DriverDisabledException the vpn module or the package's driver is disabled (PM3b-2a)
     */
    public function forPanel(VpnPanel $panel): ?VpnPanelDriverInterface
    {
        if (!$this->providers->has('vpn', $panel->getType())) {
            return null;
        }
        $this->gate->assertOpen($panel);
        $driver = $this->providers->get('vpn', $panel->getType());

        return $driver instanceof VpnPanelDriverInterface && $driver->supports($panel) ? $driver : null;
    }
}
