<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Application\ModuleAllowList;
use App\Module\Application\ModuleState;
use App\Module\Application\RemoteAccessGate;
use App\Plugin\PluginRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;

/**
 * PM3b-2a: a RemoteAccessGate for tests built without the container, as on an install without plugin rows (missing
 * built-in rows count as enabled): open for the built-in drivers, as production is today.
 *
 * @mixin \PHPUnit\Framework\TestCase
 */
trait OpenRemoteAccessGate
{
    /**
     * @param list<string> $packageDrivers fake driver codes of the test that are enabled too (as if they had a row)
     */
    protected function openGate(array $packageDrivers = []): RemoteAccessGate
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturn(null);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        return new RemoteAccessGate(new ModuleState(new PluginRegistry($em), new ModuleAllowList('vpn'), [...ModuleState::BUILT_IN_VPN_DRIVERS, ...$packageDrivers]));
    }
}
