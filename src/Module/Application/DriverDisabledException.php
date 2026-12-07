<?php

declare(strict_types=1);

namespace App\Module\Application;

use App\Provisioning\Infrastructure\Sanaei3xui\Modern\Http\PanelApiException;
use App\Provisioning\Infrastructure\Sanaei3xui\Modern\Http\PanelFailure;

/**
 * PM3b-2a (design 4.6): the vpn module or the panel's driver is disabled, so nothing was sent to the panel.
 *
 * A PanelApiException with failure NOT_CONFIGURED, so every caller that already handles a panel failure handles this
 * one the same way (PANEL_FAILED, "panel unavailable", a failed settlement for an admin retry) and the panel is not
 * counted as degraded. The paths that write local rows after a remote failure check RemoteAccessGate first and leave
 * their rows as they were.
 */
final class DriverDisabledException extends PanelApiException
{
    public const MESSAGE = 'The VPN module or this panel\'s driver is disabled: nothing was sent to the panel.';

    public function __construct(public readonly ?int $panelId = null, public readonly string $reason = 'driver_disabled')
    {
        parent::__construct(PanelFailure::NOT_CONFIGURED, self::MESSAGE);
    }
}
