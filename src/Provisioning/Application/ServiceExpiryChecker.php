<?php

declare(strict_types=1);

namespace App\Provisioning\Application;

use App\Entity\VpnService;
use App\Module\Application\ClosedPanelFilter;
use App\Module\Application\RemoteAccessGate;
use App\Module\Application\UnknownProductTypeGuard;
use App\Provisioning\Domain\VpnServiceStatus;
use App\Shared\Infrastructure\SafeErrorLog;
use Doctrine\ORM\EntityManagerInterface;

final class ServiceExpiryChecker
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UnknownProductTypeGuard $unknownTypes,
        private readonly RemoteAccessGate $gate,
        private readonly ClosedPanelFilter $closedPanels,
    ) {
    }

    public function checkOne(VpnService $service, bool $dryRun = false, bool $flush = true): ExpiryCheckResult
    {
        $serviceId = (int) ($service->getId() ?? 0);
        if (VpnServiceStatus::DELETED === $service->getStatus()) {
            return new ExpiryCheckResult($serviceId, 'skipped', false, 'deleted');
        }

        $now = new \DateTimeImmutable();
        $statusChanged = false;

        if ($service->getExpiresAt() instanceof \DateTimeImmutable
            && $service->getExpiresAt() < $now
            && VpnServiceStatus::ACTIVE === $service->getStatus()) {
            $statusChanged = true;
        }

        if (!$dryRun) {
            if ($statusChanged) {
                $service->setStatus(VpnServiceStatus::EXPIRED)->setUpdatedAt($now);
            }

            $service->setLastStatusCheckedAt($now);

            if ($flush) {
                $this->entityManager->flush();
            }
        }

        return new ExpiryCheckResult(
            serviceId: $serviceId,
            outcome: $statusChanged ? 'updated' : 'checked',
            statusChanged: $statusChanged,
            message: $statusChanged ? 'expired' : null,
        );
    }

    public function checkAll(bool $dryRun = false, ?int $limit = null): ExpirySummary
    {
        $queryBuilder = $this->entityManager->getRepository(VpnService::class)
            ->createQueryBuilder('service')
            ->orderBy('service.id', 'DESC');

        if (null !== $limit && $limit > 0) {
            $queryBuilder->setMaxResults($limit);
        }

        $closed = $this->closedPanels->closedPanelIds();
        $driverUnavailable = $this->closedPanels->countClosed($queryBuilder, 'service', 'service.panel', $closed);
        /** @var VpnService[] $services */
        $services = $this->closedPanels->restrict($queryBuilder, 'service.panel', $closed) ? $queryBuilder->getQuery()->getResult() : [];

        $checked = 0;
        $updated = 0;
        $failed = 0;
        $skipped = 0;

        foreach ($services as $service) {
            // PM2a: a service of a type without a module is left alone (fail closed).
            if ($this->unknownTypes->skips($service)) {
                ++$skipped;
                continue;
            }
            // PM3b-2b (design 4.6): its module or driver is disabled: not expired, not even stamped as checked.
            if (null !== $this->gate->closedForService($service)) {
                ++$driverUnavailable;
                continue;
            }
            ++$checked;
            try {
                $result = $this->checkOne($service, $dryRun, false);
            } catch (\Throwable $e) {
                ++$failed;
                $this->log(sprintf('expiry_check_failed service_id=%d message="%s"', $service->getId() ?? 0, $e->getMessage()));
                continue;
            }
            if ($result->isUpdated()) {
                ++$updated;
                continue;
            }
            if ($result->isSkipped()) {
                ++$skipped;
            }
        }

        if (!$dryRun) {
            $this->entityManager->flush();
        }

        return new ExpirySummary($checked, $updated, $failed, $skipped, $driverUnavailable);
    }

    private function log(string $message): void
    {
        SafeErrorLog::write('[ServiceExpiryChecker] '.$message);
    }
}
