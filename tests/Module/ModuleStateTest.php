<?php

declare(strict_types=1);

namespace App\Tests\Module;

use App\Entity\Plugin;
use App\Module\Application\ModuleAllowList;
use App\Module\Application\ModuleState;
use App\Plugin\PluginRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;

final class ModuleStateTest extends TestCase
{
    public function testRowsCeilingAndReset(): void
    {
        $vpn = (new Plugin())->setCode('vpn')->setType(Plugin::TYPE_PRODUCT_MODULE)->setStatus(Plugin::STATUS_ENABLED);
        $driver = (new Plugin())->setCode('sanaei_3xui')->setType(Plugin::TYPE_VPN_DRIVER)->setStatus(Plugin::STATUS_DISABLED);
        $package = (new Plugin())->setCode('package_driver')->setType(Plugin::TYPE_VPN_DRIVER)->setSource(Plugin::SOURCE_PACKAGE)->setStatus(Plugin::STATUS_ENABLED);
        $repo = $this->createStub(EntityRepository::class);
        $repo->method('findOneBy')->willReturnCallback(static fn (array $criteria): ?Plugin => match ($criteria['code']) {
            'vpn' => $vpn, 'sanaei_3xui' => $driver, 'package_driver' => $package, default => null,
        });
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);
        $state = new ModuleState(new PluginRegistry($em), new ModuleAllowList('vpn'));
        self::assertTrue($state->isEnabled('vpn'));
        self::assertFalse($state->isEnabled('server'));
        self::assertFalse($state->isDriverEnabled('vpn', 'sanaei_3xui'));
        self::assertTrue($state->isDriverEnabled('vpn', 'dummy'));
        self::assertTrue($state->isDriverEnabled('vpn', 'package_driver'));
        self::assertFalse($state->isDriverEnabled('vpn', 'unknown'));
        self::assertSame(['vpn'], $state->enabledModules());
        $vpn->setStatus(Plugin::STATUS_DISABLED);
        self::assertFalse($state->isEnabled('vpn'));
        self::assertFalse($state->isDriverEnabled('vpn', 'dummy'));
        $state->reset();
        self::assertFalse($state->isEnabled('vpn'));
    }

    public function testMissingCoreRowsAreEnabledOnlyWithinCeiling(): void
    {
        $repo = $this->createStub(EntityRepository::class);
        $repo->method('findOneBy')->willReturn(null);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);
        $state = new ModuleState(new PluginRegistry($em), new ModuleAllowList('vpn'));
        self::assertTrue($state->isEnabled('vpn'));
        self::assertTrue($state->isDriverEnabled('vpn', 'sanaei_3xui'));
        self::assertFalse($state->isEnabled('server'));
        $allowedServer = new ModuleState(new PluginRegistry($em), new ModuleAllowList('vpn,server'));
        self::assertTrue($allowedServer->isEnabled('server'));
    }
}
