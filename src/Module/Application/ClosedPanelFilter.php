<?php

declare(strict_types=1);

namespace App\Module\Application;

use App\Entity\VpnPanel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * PM3b-2b (no starvation): the jobs leave the services of closed panels out of their queries, before their LIMIT. If
 * they loaded N services and only then skipped the closed ones, more than N services on closed panels would fill
 * every batch and the services on open panels would never be handled. The PHP check after loading
 * (RemoteAccessGate::closedForService()) stays, as defence in depth.
 */
final class ClosedPanelFilter
{
    private const PARAMETER = 'pm3b2bClosedPanels';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RemoteAccessGate $gate,
    ) {
    }

    /**
     * @return list<int>|null the closed panels' ids; null when the vpn module is disabled (every service is closed)
     *
     * @phpstan-impure
     */
    public function closedPanelIds(): ?array
    {
        return $this->gate->closedPanelIds($this->entityManager->getRepository(VpnPanel::class)->findAll());
    }

    /**
     * How many services $queryBuilder (its conditions, without its order and limit) finds on closed panels. Call it
     * before restrict().
     *
     * @param list<int>|null $closed from closedPanelIds()
     */
    public function countClosed(QueryBuilder $queryBuilder, string $rootAlias, string $panelPath, ?array $closed): int
    {
        if ([] === $closed) {
            return 0;
        }
        $count = (clone $queryBuilder)
            ->select(sprintf('COUNT(%s.id)', $rootAlias))
            ->resetDQLPart('orderBy')
            ->setFirstResult(0)
            ->setMaxResults(null);
        if (null !== $closed) {
            $count->andWhere(sprintf('%s IN (:%s)', $panelPath, self::PARAMETER))->setParameter(self::PARAMETER, $closed);
        }

        return (int) $count->getQuery()->getSingleScalarResult();
    }

    /**
     * Leaves the services of closed panels out of $queryBuilder (a service without a panel stays in). False when the
     * vpn module is disabled: the caller loads nothing.
     *
     * @param list<int>|null $closed from closedPanelIds()
     */
    public function restrict(QueryBuilder $queryBuilder, string $panelPath, ?array $closed): bool
    {
        if (null === $closed) {
            return false;
        }
        if ([] !== $closed) {
            $queryBuilder->andWhere(sprintf('(%1$s IS NULL OR %1$s NOT IN (:%2$s))', $panelPath, self::PARAMETER))
                ->setParameter(self::PARAMETER, $closed);
        }

        return true;
    }
}
