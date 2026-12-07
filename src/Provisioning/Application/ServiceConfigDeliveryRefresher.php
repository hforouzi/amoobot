<?php

declare(strict_types=1);

namespace App\Provisioning\Application;

use App\Entity\VpnService;
use App\Module\Application\RemoteAccessGate;
use App\Shared\Infrastructure\SafeErrorLog;

final class ServiceConfigDeliveryRefresher
{
    public function __construct(
        private readonly VpnServiceConfigRefreshService $configRefreshService,
        // Null: a caller of its own (a unit test) without the module state; every panel open.
        private readonly ?RemoteAccessGate $gate = null,
    ) {
    }

    public function refreshBeforeDelivery(VpnService $service, string $sourceFlow): ServiceConfigRefreshOutcome
    {
        $this->log(sprintf(
            'config_delivery_online_refresh_attempt source_flow="%s" service_id=%d',
            $sourceFlow,
            $service->getId() ?? 0
        ));

        // PM3b-3b: a closed panel (vpn module or its driver disabled) is not asked; the stored configs are used.
        $closed = $this->gate?->closedForService($service);
        if (null !== $closed) {
            $this->log(sprintf('config_delivery_online_refresh_skipped source_flow="%s" service_id=%d reason="%s"', $sourceFlow, $service->getId() ?? 0, $closed));

            return ServiceConfigRefreshOutcome::skipped($closed);
        }

        if (!$this->configRefreshService->isSanaeiLegacyService($service)) {
            $this->log(sprintf(
                'config_delivery_online_refresh_skipped source_flow="%s" service_id=%d reason="not_sanaei_legacy"',
                $sourceFlow,
                $service->getId() ?? 0
            ));

            return ServiceConfigRefreshOutcome::skipped('not_sanaei_legacy');
        }

        $fallbackToStored = $this->hasStoredAccess($service);
        $result = $this->configRefreshService->refreshSanaeiLegacy($service, $sourceFlow);
        if ($result->succeeded) {
            $this->log(sprintf(
                'config_delivery_online_refresh_success source_flow="%s" service_id=%d refreshed_link_count=%d',
                $sourceFlow,
                $service->getId() ?? 0,
                count($result->configLinks)
            ));

            return ServiceConfigRefreshOutcome::success(count($result->configLinks));
        }

        $this->log(sprintf(
            'config_delivery_online_refresh_failed source_flow="%s" service_id=%d reason="%s" fallback_to_stored=%s',
            $sourceFlow,
            $service->getId() ?? 0,
            ServiceErrorText::redact($service, (string) ($result->failureReason ?? 'unknown'), 240),
            $fallbackToStored ? 'yes' : 'no'
        ));

        return ServiceConfigRefreshOutcome::failed((string) ($result->failureReason ?? 'unknown'), $fallbackToStored);
    }

    /**
     * @return list<string>
     */
    private function hasStoredAccess(VpnService $service): bool
    {
        if ('' !== trim((string) ($service->getSubscriptionUrl() ?? ''))) {
            return true;
        }
        if ('' !== trim((string) ($service->getConfigText() ?? ''))) {
            return true;
        }

        return [] !== $this->storedLinks($service);
    }

    /**
     * @return list<string>
     */
    private function storedLinks(VpnService $service): array
    {
        return array_values(array_filter(
            array_map(static fn (mixed $link): string => trim((string) $link), (array) ($service->getConfigLinks() ?? [])),
            static fn (string $link): bool => '' !== $link
        ));
    }

    private function log(string $message): void
    {
        SafeErrorLog::write('[ServiceConfigDeliveryRefresher] '.$message);
    }
}
