<?php

declare(strict_types=1);

namespace App\Admin\Application;

use App\Bot\Application\ServiceManagementService;
use App\Entity\VpnService;
use App\Module\Application\ProductModuleResolver;
use App\Provisioning\Application\ServiceAdministration;
use App\Provisioning\Application\ServiceAdminOutcome;

/** The web's entry point to the same service operations used by the bot. */
final class ServiceActions
{
    public function __construct(
        private readonly ProductModuleResolver $modules,
        private readonly ServiceAdministration $administration,
        private readonly ServiceManagementService $management,
    ) {
    }

    public function suspend(VpnService $service): ServiceAdminOutcome
    {
        return $this->modules->forService($service)->suspend($service);
    }

    public function activate(VpnService $service): ServiceAdminOutcome
    {
        return $this->modules->forService($service)->resume($service);
    }

    public function resetUsage(VpnService $service): ServiceAdminOutcome
    {
        return $this->administration->resetUsage($service);
    }

    public function extend(VpnService $service, int $days): ServiceAdminOutcome
    {
        return $this->administration->extend($service, $days);
    }

    public function addTraffic(VpnService $service, int $gb): ServiceAdminOutcome
    {
        return $this->administration->addTraffic($service, $gb);
    }

    /** Returns false when the customer has no Telegram account. */
    public function resend(VpnService $service): bool
    {
        $account = $service->getUser()->getTelegramAccount();
        if (null === $account || null === $service->getId()) {
            return false;
        }

        $this->management->resendConfig($account, $service->getId(), $account->getTelegramId(), '', adminMode: true);

        return true;
    }
}
