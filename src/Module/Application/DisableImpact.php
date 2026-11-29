<?php

declare(strict_types=1);

namespace App\Module\Application;

use App\Entity\Plan;
use App\Entity\Plugin;
use App\Entity\VpnService;
use App\Provisioning\Domain\VpnServiceStatus;
use Doctrine\ORM\EntityManagerInterface;

/** Counts currently active VPN rows before either built-in control is disabled. */
final class DisableImpact
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly ModuleState $state)
    {
    }

    /** @return array{services: int, plans: int, onlyModule: bool, confirmation: bool} */
    public function forPlugin(Plugin $plugin): array
    {
        $module = Plugin::TYPE_PRODUCT_MODULE === $plugin->getType() && 'vpn' === $plugin->getCode();
        $driver = Plugin::TYPE_VPN_DRIVER === $plugin->getType() && 'sanaei_3xui' === $plugin->getCode();
        if (!$module && !$driver) {
            return ['services' => 0, 'plans' => 0, 'onlyModule' => false, 'confirmation' => false];
        }
        $services = $this->em->createQueryBuilder()->select('COUNT(s.id)')->from(VpnService::class, 's')
            ->where('s.productType = :type')->andWhere('s.status = :status')
            ->setParameter('type', 'vpn')->setParameter('status', VpnServiceStatus::ACTIVE);
        $plans = $this->em->createQueryBuilder()->select('COUNT(DISTINCT p.id)')->from(Plan::class, 'p')
            ->where('p.productType = :type')->andWhere('p.isActive = :active')
            ->setParameter('type', 'vpn')->setParameter('active', true);
        if ($driver) {
            $services->join('s.panel', 'panel')->andWhere('panel.type = :driver')->setParameter('driver', 'sanaei_3xui');
            $plans->leftJoin('p.inbound', 'inbound')->leftJoin('inbound.panel', 'panel')
                ->leftJoin('p.additionalInbounds', 'extra')->leftJoin('extra.inbound', 'extraInbound')
                ->leftJoin('extraInbound.panel', 'extraPanel')
                ->andWhere('(panel.type = :driver OR extraPanel.type = :driver)')->setParameter('driver', 'sanaei_3xui');
        }
        $serviceCount = (int) $services->getQuery()->getSingleScalarResult();
        $planCount = (int) $plans->getQuery()->getSingleScalarResult();
        $only = $module && $this->state->isEnabled('vpn') && ['vpn'] === $this->state->enabledModules();

        return ['services' => $serviceCount, 'plans' => $planCount, 'onlyModule' => $only, 'confirmation' => $serviceCount > 0 || $planCount > 0 || $only];
    }
}
