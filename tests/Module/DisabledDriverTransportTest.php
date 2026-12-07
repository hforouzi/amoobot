<?php

declare(strict_types=1);

namespace App\Tests\Module;

use App\Entity\Payment;
use App\Entity\Plan;
use App\Entity\Plugin;
use App\Entity\VpnService;
use App\Entity\VpnServiceInbound;
use App\Module\Application\ModuleState;
use App\Payment\Application\Settlement\PaymentSettlementService;
use App\Payment\Application\Settlement\SettlementOutcome;
use App\Payment\Domain\PaymentStatus;
use App\Plugin\PluginRegistry;
use App\Provisioning\Application\InboundAttachRetry;
use App\Provisioning\Application\InboundMovePlanner;
use App\Provisioning\Application\InboundMoveScope;
use App\Provisioning\Application\ServiceAdministration;
use App\Provisioning\Application\ServiceAdminOutcome;
use App\Provisioning\Application\ServiceInboundAttacher;
use App\Provisioning\Domain\VpnServiceStatus;
use App\Shop\Application\MultiInboundSettings;
use App\Tests\Shop\InboundMove\InboundMoveFixtures;
use App\Tests\Support\IntegrationTestCase;
use App\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * PM3b-2a (docs/design/product-modules.md 4.6): while the sanaei_3xui driver, or the vpn module, is disabled, nothing
 * reaches the (fake modern 3x-ui) panel through provisioning, an admin's extend and suspend, the attach retry and the
 * inbound moves; no local row changes; the attach-inbounds and inbound-moves jobs succeed with their skip line. A
 * refusal in the middle of an attach retry or a move leaves the rows exactly as they were. Enabled again, everything
 * works as before.
 */
final class DisabledDriverTransportTest extends IntegrationTestCase
{
    use InboundMoveFixtures;

    private const CODES = ['vpn' => Plugin::TYPE_PRODUCT_MODULE, 'sanaei_3xui' => Plugin::TYPE_VPN_DRIVER];

    /** @var list<array<string, mixed>> the plugin rows as they were before the test */
    private array $pluginRows = [];
    private RecordingLogger $logger;
    private Plan $silver;

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->em->getConnection();
        $this->em->getConnection()->executeStatement('DELETE FROM admin_user');
        $this->pluginRows = $db->fetchAllAssociative('SELECT * FROM plugin WHERE code IN (?, ?)', array_keys(self::CODES));
        foreach (self::CODES as $code => $type) {
            if (false === $db->fetchOne('SELECT id FROM plugin WHERE code = ?', [$code])) {
                $db->executeStatement(
                    "INSERT INTO plugin (code, type, name, version, status, source, path, manifest, installed_at, enabled_at, created_at) VALUES (?, ?, '{}', 'core', 'enabled', 'core', '', '{}', NOW(), NOW(), NOW())",
                    [$code, $type],
                );
            }
        }
        $this->setUpMove();
        $this->setting(MultiInboundSettings::ENABLED, '1', 'boolean');
        $this->silver = $this->createPlan(90000, $this->de)->setTitle('Silver');
        $this->em->flush();
        $this->switchTo(Plugin::STATUS_ENABLED);
        $this->logger = self::getContainer()->get(RecordingLogger::class);
    }

    protected function tearDown(): void
    {
        $db = $this->em->getConnection();
        $db->executeStatement('DELETE FROM plugin WHERE code IN (?, ?)', array_keys(self::CODES));
        foreach ($this->pluginRows as $row) {
            $db->insert('plugin', $row);
        }
        self::getContainer()->get(ModuleState::class)->reset();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function disabled(): iterable
    {
        yield 'driver disabled' => ['sanaei_3xui'];
        yield 'module disabled' => ['vpn'];
    }

    #[DataProvider('disabled')]
    public function testProvisioningSendsNothingAndCreatesNoService(string $code): void
    {
        $order = $this->createOrder($this->createUser('8940101'), $this->managed($this->silver));
        $payment = $this->createPayment($order, null, PaymentStatus::SUBMITTED);
        $this->switchTo(Plugin::STATUS_DISABLED, $code);
        $this->fake->requests = [];

        $this->em->clear();
        $result = self::getContainer()->get(PaymentSettlementService::class)->approveByAdmin($this->em->find(Payment::class, $payment->getId()) ?? self::fail('payment'), 1, null, 'test');

        self::assertSame(SettlementOutcome::PROVISIONING_FAILED, $result->outcome, 'the existing failure path: kept for an admin retry');
        self::assertSame([], $this->requestLog(), 'nothing sent to the panel');
        self::assertFalse($this->em->getConnection()->fetchOne('SELECT id FROM vpn_service WHERE order_id = ?', [$order->getId()]), 'no service row');

        $this->switchTo(Plugin::STATUS_ENABLED);
        $this->em->clear();
        $retried = self::getContainer()->get(PaymentSettlementService::class)->retryProvisioning($this->em->find(Payment::class, $payment->getId()) ?? self::fail('payment'), 1, null, 'test');
        self::assertSame(SettlementOutcome::CONFIRMED, $retried->outcome, 'enabled again: the admin retry provisions');
        self::assertNotSame([], $this->requestLog());
    }

    #[DataProvider('disabled')]
    public function testExtendAndSuspendSendNothingAndChangeNothing(string $code): void
    {
        $service = $this->planService($this->silver, $this->de, n: 3);
        $id = (int) $service->getId();
        $before = $this->serviceRow($id);
        $this->switchTo(Plugin::STATUS_DISABLED, $code);
        $this->fake->requests = [];
        $admin = self::getContainer()->get(ServiceAdministration::class);

        self::assertSame(ServiceAdminOutcome::PANEL_FAILED, $admin->extend($this->service($id), 10));
        self::assertSame(ServiceAdminOutcome::PANEL_FAILED, $admin->suspend($this->service($id)));
        self::assertSame(ServiceAdminOutcome::PANEL_FAILED, $admin->addTraffic($this->service($id), 5));

        self::assertSame([], $this->requestLog(), 'nothing sent to the panel');
        $this->em->clear();
        self::assertSame($before, $this->serviceRow($id), 'the row is as it was');

        $this->switchTo(Plugin::STATUS_ENABLED);
        self::assertSame(ServiceAdminOutcome::DONE, $admin->suspend($this->service($id)), 'enabled again: works');
        self::assertSame(VpnServiceStatus::SUSPENDED, $this->serviceRow($id)['status']);
        self::assertFalse($this->fake->clients['tg_p1_3']['enable']);
    }

    #[DataProvider('disabled')]
    public function testTheAttachRetrySendsNothingAndTheJobSkipsWithALine(string $code): void
    {
        $id = $this->serviceWithAFailedInbound(4);
        $before = $this->inboundRows($id);
        $this->switchTo(Plugin::STATUS_DISABLED, $code);
        $this->fake->requests = [];

        [$exit, $output] = $this->job('attach-inbounds');

        self::assertSame(Command::SUCCESS, $exit, $output);
        self::assertConsoleContains('attach-inbounds: 1 service(s) skipped, their panel\'s module or driver is disabled', $output);
        self::assertSame([], $this->requestLog(), 'nothing sent to the panel');
        self::assertSame($before, $this->inboundRows($id), 'no attempt used, not even stamped as checked');
        self::assertSame([['service_id' => $id, 'reason' => 'vpn' === $code ? 'module_disabled' : 'driver_disabled']], $this->skipLines('scheduled_inbound_attach_skipped'));
        $summary = $this->summary('attach_inbounds');
        self::assertSame(1, $summary['driver_disabled']);
        self::assertSame(0, $summary['panel_failures'], 'not counted as a panel failure');

        // The direct command and the admin's "Retry attach" say so too, and change nothing.
        $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('app:services:attach-inbounds'));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertConsoleContains('1 service(s) skipped: their panel\'s module or driver is disabled', $tester->getDisplay());
        $this->em->clear();
        self::assertSame(InboundAttachRetry::DRIVER_DISABLED, self::getContainer()->get(ServiceInboundAttacher::class)->retry($this->service($id), 'admin_retry_attach')->outcome);
        self::assertSame([], $this->requestLog());
        self::assertSame($before, $this->inboundRows($id));

        $this->switchTo(Plugin::STATUS_ENABLED);
        [$exit, $output] = $this->job('attach-inbounds');
        self::assertSame(Command::SUCCESS, $exit, $output);
        self::assertSame([VpnServiceInbound::STATUS_ATTACHED], array_column($this->inboundRows($id), 'status'), 'enabled again: attached');
        self::assertSame([1, 2], $this->fake->clients['tg_p1_4']['inboundIds']);
    }

    #[DataProvider('disabled')]
    public function testTheInboundMovesJobSendsNothingAndSkipsWithALine(string $code): void
    {
        $service = $this->movableService(1);
        $runId = $this->plannedRun();
        $before = $this->everything();
        $this->switchTo(Plugin::STATUS_DISABLED, $code);
        $this->fake->requests = [];

        [$exit, $output] = $this->job('inbound-moves');

        self::assertSame(Command::SUCCESS, $exit, $output);
        self::assertConsoleContains('inbound-moves: 1 run(s) or move(s) skipped, their panel\'s module or driver is disabled', $output);
        self::assertSame([], $this->requestLog(), 'nothing sent to the panel');
        self::assertSame($before, $this->everything(), 'run, moves, services and inbound rows as they were');
        self::assertSame([['run_id' => $runId, 'reason' => 'vpn' === $code ? 'module_disabled' : 'driver_disabled']], $this->skipLines('inbound_move_run_skipped'));

        // By hand: refused with the reason, nothing changed.
        [$exit, $output] = $this->command(['--resume' => (string) $runId]);
        self::assertNotSame(Command::SUCCESS, $exit);
        self::assertConsoleContains('the VPN module or the driver of its panel is disabled', $output);
        self::assertSame([], $this->requestLog());
        self::assertSame($before, $this->everything());

        $this->switchTo(Plugin::STATUS_ENABLED);
        [$exit, $output] = $this->job('inbound-moves');
        self::assertSame(Command::SUCCESS, $exit, $output);
        self::assertSame('switched', $this->moves()[0]['state'], 'enabled again: moved');
        self::assertSame((string) $this->nl->getId(), (string) $this->serviceRow((int) $service->getId())['inbound_id']);
    }

    public function testARefusalDuringTheAttachRetryLeavesTheRowsAsTheyWere(): void
    {
        $id = $this->serviceWithAFailedInbound(5);
        $before = $this->inboundRows($id);
        $this->closeOnFirstRequest();

        $this->em->clear();
        $retry = self::getContainer()->get(ServiceInboundAttacher::class)->retry($this->service($id), 'admin_retry_attach');

        self::assertSame(InboundAttachRetry::DRIVER_DISABLED, $retry->outcome);
        self::assertCount(1, $this->requestLog(), 'only the request already on its way when the gate closed');
        self::assertStringStartsWith('GET ', $this->requestLog()[0], 'nothing written on the panel');
        self::assertSame($before, $this->inboundRows($id), 'no status change, no attempt counted');
        self::assertSame([1], $this->fake->clients['tg_p1_5']['inboundIds']);
    }

    public function testARefusalDuringAMoveLeavesTheRowsAsTheyWere(): void
    {
        $this->movableService(1);
        $this->plannedRun();
        $before = $this->everything();
        $this->closeOnFirstRequest();

        [$exit, $output] = $this->job('inbound-moves');

        self::assertSame(Command::SUCCESS, $exit, $output);
        self::assertCount(1, $this->requestLog(), 'only the request already on its way when the gate closed');
        self::assertStringStartsWith('GET ', $this->requestLog()[0], 'nothing written on the panel');
        $after = $this->everything();
        self::assertSame($before['moves'], $after['moves'], 'no state change, no attempt counted');
        self::assertSame($before['services'], $after['services']);
        self::assertSame($before['rows'], $after['rows']);
        self::assertSame([1], $this->fake->clients['tg_p1_1']['inboundIds']);
        $restored = $this->skipLines('inbound_move_restored');
        self::assertCount(1, $restored, 'the claim was taken, then put back');
        self::assertTrue($restored[0]['restored']);
        self::assertSame([['move_id' => (int) $before['moves'][0]['id'], 'service_id' => (int) $before['moves'][0]['service_id'], 'reason' => 'driver_disabled']], $this->skipLines('inbound_move_skipped'));
    }

    /**
     * A service of Silver on DE-1 whose additional inbound NL-2 failed to attach and is due for a retry; the admins were
     * told when it failed (as the attach pass after the sale does), so the run's alert pass has nothing new to say.
     */
    private function serviceWithAFailedInbound(int $n): int
    {
        $service = $this->planService($this->silver, $this->de, n: $n);
        $this->em->getConnection()->insert('vpn_service_inbound', [
            'service_id' => $service->getId(), 'inbound_id' => $this->nl->getId(), 'remote_inbound_id' => '2', 'status' => VpnServiceInbound::STATUS_FAILED,
            'attempts' => 1, 'last_error' => 'the panel did not attach it', 'updated_at' => '2026-01-01 00:00:00', 'next_attempt_at' => '2000-01-01 00:00:00', 'reattach_count' => 0,
            'alert_state' => 'failed', 'alerted_at' => '2026-01-01 00:00:00',
        ]);

        return (int) $service->getId();
    }

    /** The plugin row of $code (all of them without one) gets $status; ModuleState reads the rows again. */
    private function switchTo(string $status, ?string $code = null): void
    {
        $codes = null === $code ? array_keys(self::CODES) : [$code];
        $this->em->getConnection()->executeStatement(
            sprintf('UPDATE plugin SET status = ? WHERE code IN (%s)', implode(', ', array_fill(0, count($codes), '?'))),
            [$status, ...$codes],
        );
        $this->em->clear();
        self::getContainer()->get(ModuleState::class)->reset();
    }

    /** The driver is disabled while the first panel request is on its way (as another request would do it). */
    private function closeOnFirstRequest(): void
    {
        $this->em->clear();
        self::getContainer()->get(ModuleState::class)->reset();
        $this->fake->requests = [];
        $closed = false;
        $this->fake->onRequest = static function (string $when) use (&$closed): void {
            if ('after' !== $when || $closed) {
                return;
            }
            $closed = true;
            // The row ModuleState holds: closed at once, as after a reset in a new request.
            (self::getContainer()->get(PluginRegistry::class)->findByCode('sanaei_3xui') ?? self::fail('row'))->setStatus(Plugin::STATUS_DISABLED);
        };
    }

    private function plannedRun(): int
    {
        $this->em->clear();
        $created = self::getContainer()->get(InboundMovePlanner::class)->create($this->managed($this->gold), new InboundMoveScope());
        self::assertIsArray($created, is_string($created) ? $created : '');
        $this->fake->requests = [];

        return $created[0];
    }

    /**
     * @return array{int, string}
     */
    private function job(string $only): array
    {
        $this->em->clear();
        $this->logger->records = [];
        $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('app:automation:run'));
        $code = $tester->execute(['--only' => $only]);
        $this->em->clear();

        return [$code, $tester->getDisplay()];
    }

    private function service(int $id): VpnService
    {
        return $this->em->find(VpnService::class, $id) ?? self::fail('service');
    }

    /** @return list<array<string, mixed>> */
    private function inboundRows(int $serviceId): array
    {
        return $this->em->getConnection()->fetchAllAssociative('SELECT * FROM vpn_service_inbound WHERE service_id = ? ORDER BY id', [$serviceId]);
    }

    /** @return array<string, mixed> */
    private function everything(): array
    {
        $db = $this->em->getConnection();

        return [
            'runs' => $db->fetchAllAssociative('SELECT * FROM inbound_move_run ORDER BY id'),
            'moves' => $db->fetchAllAssociative('SELECT * FROM service_inbound_move ORDER BY id'),
            'services' => $db->fetchAllAssociative('SELECT * FROM vpn_service ORDER BY id'),
            'rows' => $db->fetchAllAssociative('SELECT * FROM vpn_service_inbound ORDER BY id'),
            'audit' => $db->fetchAllAssociative('SELECT * FROM admin_audit_log ORDER BY id'),
        ];
    }

    /** @return list<string> read through a method: PHPStan keeps the type of a property a test just assigned */
    private function requestLog(): array
    {
        return $this->fake->requestLines();
    }

    /**
     * @return list<array<string, mixed>> the context of each $message line, without the panel id
     */
    private function skipLines(string $message): array
    {
        $lines = [];
        foreach ($this->logger->records as $record) {
            if ($message === $record['message']) {
                $context = $record['context'];
                unset($context['panel_id']);
                $lines[] = $context;
            }
        }

        return $lines;
    }

    /** @return array<string, mixed> */
    private function summary(string $task): array
    {
        foreach ($this->logger->records as $record) {
            if ('automation_task_completed' === $record['message'] && $task === ($record['context']['task'] ?? null)) {
                return $record['context']['summary'];
            }
        }
        self::fail('no summary for '.$task);
    }
}
