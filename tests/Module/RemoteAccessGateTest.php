<?php

declare(strict_types=1);

namespace App\Tests\Module;

use App\Entity\Plugin;
use App\Entity\VpnPanel;
use App\Entity\VpnService;
use App\Module\Application\DriverDisabledException;
use App\Module\Application\ModuleAllowList;
use App\Module\Application\ModuleState;
use App\Module\Application\RemoteAccessGate;
use App\Module\Application\VpnProviderResolver;
use App\Plugin\PluginRegistry;
use App\Provisioning\Domain\SanaeiIntegrationMode;
use App\Provisioning\Infrastructure\Sanaei3xui\Modern\Http\ModernPanelHttpClient;
use App\Provisioning\Infrastructure\Sanaei3xui\Modern\Http\PanelApiException;
use App\Provisioning\Infrastructure\Sanaei3xui\Modern\Http\PanelFailure;
use App\Provisioning\Infrastructure\Sanaei3xui\Sanaei3xuiApiClient;
use App\Provisioning\Infrastructure\VpnPanelDriverRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PM3b-2a (docs/design/product-modules.md 4.6): RemoteAccessGate answers from ModuleState only, names the panel's
 * driver by its type (a legacy 3x-ui panel also by the legacy driver), and its refusal is a panel failure every caller
 * already handles (NOT_CONFIGURED: not counted against the panel). None of the four transports and lookups can be
 * built without it.
 */
final class RemoteAccessGateTest extends TestCase
{
    /** @var array<string, Plugin> */
    private array $rows = [];

    public function testEverythingEnabledWithoutRowsIsOpen(): void
    {
        $gate = $this->gate();

        self::assertTrue($gate->isOpen($this->panel('sanaei_3xui', true)));
        self::assertTrue($gate->isOpen($this->panel('sanaei_3xui', false)));
        self::assertTrue($gate->isOpen($this->panel('dummy')));
        $gate->assertOpen($this->panel('sanaei_3xui', true));
    }

    /**
     * @return iterable<string, array{array<string, string>, string, bool, string|null}>
     */
    public static function states(): iterable
    {
        yield 'module disabled closes every panel' => [['vpn' => Plugin::STATUS_DISABLED], 'sanaei_3xui', true, 'module_disabled'];
        yield 'module disabled closes the dummy panel too' => [['vpn' => Plugin::STATUS_DISABLED], 'dummy', true, 'module_disabled'];
        yield 'sanaei driver disabled closes a modern panel' => [['sanaei_3xui' => Plugin::STATUS_DISABLED], 'sanaei_3xui', true, 'driver_disabled'];
        yield 'sanaei driver disabled closes a legacy panel' => [['sanaei_3xui' => Plugin::STATUS_DISABLED], 'sanaei_3xui', false, 'driver_disabled'];
        yield 'legacy driver disabled closes a legacy panel' => [['sanaei_3xui_legacy' => Plugin::STATUS_DISABLED], 'sanaei_3xui', false, 'driver_disabled'];
        yield 'legacy driver disabled leaves a modern panel open' => [['sanaei_3xui_legacy' => Plugin::STATUS_DISABLED], 'sanaei_3xui', true, null];
        yield 'sanaei driver disabled leaves the dummy panel open' => [['sanaei_3xui' => Plugin::STATUS_DISABLED], 'dummy', true, null];
        yield 'an unknown type without a row is closed' => [[], 'no_such_driver', true, 'driver_disabled'];
    }

    /**
     * @param array<string, string> $statuses
     */
    #[DataProvider('states')]
    public function testClosedBecause(array $statuses, string $type, bool $modern, ?string $reason): void
    {
        foreach ($statuses as $code => $status) {
            $this->row($code, $status);
        }
        $gate = $this->gate();
        $panel = $this->panel($type, $modern);

        self::assertSame($reason, $gate->closedBecause($panel));
        self::assertSame(null === $reason, $gate->isOpen($panel));
        if (null === $reason) {
            $gate->assertOpen($panel);

            return;
        }
        try {
            $gate->assertOpen($panel);
            self::fail('expected a refusal');
        } catch (DriverDisabledException $e) {
            self::assertSame($reason, $e->reason);
            self::assertSame(77, $e->panelId);
            self::assertSame(DriverDisabledException::MESSAGE, $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{array<string, string>, string|null, bool, string|null}>
     */
    public static function serviceStates(): iterable
    {
        yield 'everything enabled' => [[], 'sanaei_3xui', true, null];
        yield 'module disabled' => [['vpn' => Plugin::STATUS_DISABLED], 'sanaei_3xui', true, 'module_disabled'];
        yield 'module disabled, no panel' => [['vpn' => Plugin::STATUS_DISABLED], null, true, 'module_disabled'];
        yield 'no panel, module enabled' => [['sanaei_3xui' => Plugin::STATUS_DISABLED], null, true, null];
        yield 'driver disabled' => [['sanaei_3xui' => Plugin::STATUS_DISABLED], 'sanaei_3xui', true, 'driver_disabled'];
        yield 'legacy driver disabled, legacy panel' => [['sanaei_3xui_legacy' => Plugin::STATUS_DISABLED], 'sanaei_3xui', false, 'driver_disabled'];
        yield 'legacy driver disabled, modern panel' => [['sanaei_3xui_legacy' => Plugin::STATUS_DISABLED], 'sanaei_3xui', true, null];
        yield 'package driver disabled' => [['package_driver' => Plugin::STATUS_DISABLED], 'package_driver', true, 'driver_disabled'];
        // A type no driver serves is missing, not disabled: the jobs keep their "no driver" failure for it.
        yield 'a type without a driver' => [[], 'no_such_driver', true, null];
    }

    /**
     * PM3b-2b: the jobs ask per service.
     *
     * @param array<string, string> $statuses
     */
    #[DataProvider('serviceStates')]
    public function testClosedForService(array $statuses, ?string $type, bool $modern, ?string $reason): void
    {
        foreach ($statuses as $code => $status) {
            $this->row($code, $status);
        }
        $service = new VpnService();
        if (null !== $type) {
            $service->setPanel($this->panel($type, $modern));
        }

        self::assertSame($reason, $this->gate()->closedForService($service));
    }

    public function testClosedPanelIdsFollowTheJobRules(): void
    {
        $panels = [
            $this->panel('sanaei_3xui', true, 1),
            $this->panel('sanaei_3xui', false, 2),
            $this->panel('dummy', true, 3),
            $this->panel('no_such_driver', true, 4),
        ];
        self::assertSame([], $this->gate()->closedPanelIds($panels), 'everything enabled');

        $this->row('sanaei_3xui_legacy', Plugin::STATUS_DISABLED);
        self::assertSame([2], $this->gate()->closedPanelIds($panels), 'the legacy driver closes the legacy panel only; a type without a driver is not closed');

        $this->row('sanaei_3xui', Plugin::STATUS_DISABLED);
        self::assertSame([1, 2], $this->gate()->closedPanelIds($panels));

        $this->row('vpn', Plugin::STATUS_DISABLED);
        self::assertNull($this->gate()->closedPanelIds($panels), 'module disabled: every service is closed');
    }

    public function testTheRefusalIsAPanelFailureThatDoesNotCountAgainstThePanel(): void
    {
        $e = new DriverDisabledException(1);

        self::assertInstanceOf(PanelApiException::class, $e);
        self::assertInstanceOf(\RuntimeException::class, $e);
        self::assertSame(PanelFailure::NOT_CONFIGURED, $e->failure);
        self::assertNull($e->httpStatus);
    }

    public function testAPackageDriverFollowsItsRow(): void
    {
        $this->row('package_driver', Plugin::STATUS_ENABLED);
        self::assertTrue($this->gate()->isOpen($this->panel('package_driver')));

        $this->rows['package_driver']->setStatus(Plugin::STATUS_DISABLED);
        self::assertFalse($this->gate()->isOpen($this->panel('package_driver')));
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function gatedClasses(): iterable
    {
        yield 'ModernPanelHttpClient' => [ModernPanelHttpClient::class];
        yield 'Sanaei3xuiApiClient' => [Sanaei3xuiApiClient::class];
        yield 'VpnPanelDriverRegistry' => [VpnPanelDriverRegistry::class];
        yield 'VpnProviderResolver' => [VpnProviderResolver::class];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('gatedClasses')]
    public function testCannotBeConstructedWithoutTheGate(string $class): void
    {
        $constructor = (new \ReflectionClass($class))->getConstructor();
        self::assertNotNull($constructor);
        $gates = array_values(array_filter($constructor->getParameters(), static function (\ReflectionParameter $p): bool {
            $type = $p->getType();

            return $type instanceof \ReflectionNamedType && RemoteAccessGate::class === $type->getName();
        }));

        self::assertCount(1, $gates, $class.' takes the gate');
        $type = $gates[0]->getType();
        self::assertInstanceOf(\ReflectionNamedType::class, $type);
        self::assertFalse($type->allowsNull(), $class.': the gate is not nullable');
        self::assertFalse($gates[0]->isOptional(), $class.': the gate has no default');
        self::assertFalse($gates[0]->isDefaultValueAvailable());
    }

    private function gate(): RemoteAccessGate
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturnCallback(fn (array $criteria): ?Plugin => $this->rows[$criteria['code']] ?? null);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        return new RemoteAccessGate(new ModuleState(new PluginRegistry($em), new ModuleAllowList('vpn')));
    }

    private function row(string $code, string $status): void
    {
        $type = 'vpn' === $code ? Plugin::TYPE_PRODUCT_MODULE : Plugin::TYPE_VPN_DRIVER;
        $this->rows[$code] = (new Plugin())->setCode($code)->setType($type)->setStatus($status)
            ->setSource('package_driver' === $code ? Plugin::SOURCE_PACKAGE : Plugin::SOURCE_CORE);
    }

    private function panel(string $type, bool $modern = true, int $id = 77): VpnPanel
    {
        $panel = (new VpnPanel())->setType($type)->setTitle('gate')
            ->setIntegrationMode($modern ? SanaeiIntegrationMode::MODERN : SanaeiIntegrationMode::LEGACY);
        (new \ReflectionProperty($panel, 'id'))->setValue($panel, $id);

        return $panel;
    }
}
