<?php

declare(strict_types=1);

namespace App\Plugin;

use App\Entity\Plugin;
use Doctrine\ORM\EntityManagerInterface;

final class PluginRegistry
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return list<Plugin>
     */
    public function all(): array
    {
        return $this->entityManager->getRepository(Plugin::class)
            ->createQueryBuilder('plugin')
            ->orderBy('plugin.installedAt', 'DESC')
            ->addOrderBy('plugin.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<Plugin>
     */
    public function enabled(): array
    {
        return $this->entityManager->getRepository(Plugin::class)
            ->findBy(['status' => Plugin::STATUS_ENABLED], ['code' => 'ASC']);
    }

    /**
     * PM3b-4: the codes of the driver rows of this product module that are not enabled (one query).
     *
     * @return list<string>
     */
    public function notEnabledDriverCodes(string $module): array
    {
        $codes = [];
        foreach ($this->entityManager->getRepository(Plugin::class)->createQueryBuilder('plugin')
            ->where('plugin.status <> :enabled')->setParameter('enabled', Plugin::STATUS_ENABLED)
            ->getQuery()->getResult() as $plugin) {
            if ($plugin->isDriver() && $module === $plugin->module()) {
                $codes[] = $plugin->getCode();
            }
        }

        return $codes;
    }

    public function findByCode(string $code): ?Plugin
    {
        $plugin = $this->entityManager->getRepository(Plugin::class)->findOneBy(['code' => $code]);

        return $plugin instanceof Plugin ? $plugin : null;
    }

    /**
     * @return list<Plugin>
     */
    public function paymentGatewayPlugins(): array
    {
        return $this->entityManager->getRepository(Plugin::class)
            ->findBy([
                'status' => Plugin::STATUS_ENABLED,
                'type' => Plugin::TYPE_PAYMENT_GATEWAY,
            ], ['code' => 'ASC']);
    }
}
