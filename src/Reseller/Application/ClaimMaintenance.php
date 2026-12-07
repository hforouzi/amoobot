<?php

declare(strict_types=1);

namespace App\Reseller\Application;

use App\Entity\ServiceClaim;
use App\Module\Application\ClosedPanelFilter;
use App\Module\Application\RemoteAccessGate;
use App\Module\Application\UnknownProductTypeGuard;
use App\Reseller\Domain\ClaimStatus;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * The scheduled side of claim links (app:claims:expire, app:automation:run --only=claims; every 15 minutes):
 *
 * - expire(): open links past their expiry become expired (open_service_id cleared), so lists are honest and a new
 *   link can be made. A link is already refused at claim time once expired; this only tidies up. The links are found
 *   by a plain read and then expired one by one by their primary key (each its own statement, "still open and past
 *   its time" checked again in it): claim rows only, never through a secondary index (ClaimTransactions), so it cannot
 *   deadlock with a claim (claim row, then service row); a claim and the sweep on the same link are serialized by its
 *   row lock, and the claim re-checks the expiry under it.
 * - retryPanelSync(): claimed links whose panel update is pending and due (ClaimPanelSync, with its back-off).
 *
 * Runs whatever reseller.claims_enabled says: closing links and finishing panel updates is only ever tidying up.
 *
 * PM2a: a link whose service has a product type without a module is left alone by both (fail closed,
 * UnknownProductTypeGuard): not expired, no panel update; counted as skipped by retryPanelSync().
 *
 * PM3b-2b (design 4.6): retryPanelSync() leaves a link whose service's panel module or driver is disabled exactly as
 * it is (no panel call, no attempt counted, its back-off unchanged; driver_unavailable). expire() is not gated: it
 * only closes links already past their time, which a claim refuses anyway; no panel, no service row.
 */
class ClaimMaintenance
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClaimPanelSync $panelSync,
        private readonly ClockInterface $clock,
        private readonly UnknownProductTypeGuard $unknownTypes,
        private readonly RemoteAccessGate $gate,
        private readonly ClosedPanelFilter $closedPanels,
    ) {
    }

    /**
     * @return int the links expired (or, with $dryRun, that would be)
     */
    public function expire(int $limit, bool $dryRun = false): int
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $connection = $this->entityManager->getConnection();
        if ($dryRun) {
            return (int) $connection->fetchOne('SELECT COUNT(*) FROM service_claim WHERE status = ? AND expires_at <= ?', [ClaimStatus::OPEN, $now]);
        }

        // A plain (non-locking) read; the service's type comes along for the fail-closed check.
        $rows = $connection->fetchAllAssociative(
            sprintf('SELECT c.id, c.service_id, s.product_type FROM service_claim c JOIN vpn_service s ON s.id = c.service_id WHERE c.status = ? AND c.expires_at <= ? ORDER BY c.id LIMIT %d', max(1, $limit)),
            [ClaimStatus::OPEN, $now],
        );
        $expired = 0;
        foreach ($rows as ['id' => $id, 'service_id' => $serviceId, 'product_type' => $productType]) {
            if ($this->unknownTypes->skipsRow((int) $serviceId, (string) $productType)) {
                continue;
            }
            $expired += (int) $connection->executeStatement(
                'UPDATE service_claim SET status = ?, open_service_id = NULL, expired_at = ? WHERE id = ? AND status = ? AND expires_at <= ?',
                [ClaimStatus::EXPIRED, $now, (int) $id, ClaimStatus::OPEN, $now],
            );
        }

        return $expired;
    }

    /**
     * @return array{tried: int, synced: int, skipped: int, not_applicable: int, failed: int, driver_unavailable?: int}
     *                                                                                          driver_unavailable only when above 0
     */
    public function retryPanelSync(int $limit, bool $dryRun = false): array
    {
        $queryBuilder = $this->entityManager->getRepository(ServiceClaim::class)->createQueryBuilder('c')
            ->join('c.service', 'claimedService')
            ->where('c.status = :claimed')
            ->andWhere('c.panelSyncStatus = :pending')
            ->andWhere('c.panelSyncNextAt IS NULL OR c.panelSyncNextAt <= :now')
            ->setParameter('claimed', ClaimStatus::CLAIMED)
            ->setParameter('pending', ServiceClaim::SYNC_PENDING)
            ->setParameter('now', $this->clock->now())
            ->orderBy('c.id', 'ASC')
            ->setMaxResults(max(1, $limit));
        // PM3b-2b (no starvation): links of services on closed panels are left out by the query, before its LIMIT.
        $closed = $this->closedPanels->closedPanelIds();
        $driverUnavailable = $this->closedPanels->countClosed($queryBuilder, 'c', 'claimedService.panel', $closed);
        /** @var list<ServiceClaim> $due */
        $due = $this->closedPanels->restrict($queryBuilder, 'claimedService.panel', $closed) ? $queryBuilder->getQuery()->getResult() : [];
        $summary = ['tried' => count($due), 'synced' => 0, 'skipped' => 0, 'not_applicable' => 0, 'failed' => 0];
        if ($driverUnavailable > 0) {
            $summary['driver_unavailable'] = $driverUnavailable;
        }
        if ($dryRun) {
            return $summary;
        }
        foreach ($due as $claim) {
            if ($this->unknownTypes->skips($claim->getService())) {
                ++$summary['skipped'];
                continue;
            }
            if (null !== $this->gate->closedForService($claim->getService())) {
                $summary['driver_unavailable'] = ($summary['driver_unavailable'] ?? 0) + 1;
                continue;
            }
            match ($this->panelSync->sync($claim)) {
                ServiceClaim::SYNC_SYNCED => ++$summary['synced'],
                ServiceClaim::SYNC_SKIPPED => ++$summary['skipped'],
                ServiceClaim::SYNC_NOT_APPLICABLE => ++$summary['not_applicable'],
                default => ++$summary['failed'],
            };
        }

        return $summary;
    }
}
