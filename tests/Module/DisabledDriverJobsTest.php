<?php

declare(strict_types=1);

namespace App\Tests\Module;

use App\Entity\Plan;
use App\Entity\Plugin;
use App\Module\Application\ModuleState;
use App\Payment\Application\PaymentDeliveryLog;
use App\Payment\Application\Settlement\PaymentSettlementService;
use App\Payment\Domain\PaymentStatus;
use App\Provisioning\Domain\VpnServiceStatus;
use App\Shop\Application\MultiInboundSettings;
use App\Tests\Shop\InboundMove\InboundMoveFixtures;
use App\Tests\Support\IntegrationTestCase;
use App\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * PM3b-2b (docs/design/product-modules.md 4.6): while the sanaei_3xui driver, or the vpn module, is disabled, the jobs
 * of app:automation:run (sync, expiry, suspend, notifications, orders) leave the services on the (fake modern 3x-ui)
 * panel alone before any read or write: no panel request, no row or date changed, no customer message, no notice row.
 * Each job exits 0 with one note line and driver_unavailable in its summary. Enabled again, the same run handles them
 * as before. The claims job has its own test (Reseller\Claim\DisabledDriverClaimsTest).
 */
final class DisabledDriverJobsTest extends IntegrationTestCase
{
    use InboundMoveFixtures;

    private const CODES = ['vpn' => Plugin::TYPE_PRODUCT_MODULE, 'sanaei_3xui' => Plugin::TYPE_VPN_DRIVER];

    /** @var list<array<string, mixed>> the plugin rows as they were before the test */
    private array $pluginRows = [];
    private RecordingLogger $logger;
    private Plan $silver;
    private bool $telegramDown = false;
    /** How many HTTP requests (panel and Telegram) had been made when the state was frozen. */
    private int $mark = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->em->getConnection();
        $db->executeStatement("DELETE FROM setting WHERE key_name LIKE 'automation.%'");
        $this->pluginRows = $db->fetchAllAssociative('SELECT * FROM plugin WHERE code IN (?, ?)', array_keys(self::CODES));
        foreach (self::CODES as $code => $type) {
            if (false === $db->fetchOne('SELECT id FROM plugin WHERE code = ?', [$code])) {
                $db->executeStatement(
                    "INSERT INTO plugin (code, type, name, version, status, source, path, manifest, installed_at, enabled_at, created_at) VALUES (?, ?, '{}', 'core', 'enabled', 'core', '', '{}', NOW(), NOW(), NOW())",
                    [$code, $type],
                );
            }
        }
        $this->setUpMove(false);
        $this->setting(MultiInboundSettings::ENABLED, '1', 'boolean');
        $this->silver = $this->createPlan(90000, $this->de)->setTitle('Silver');
        $this->em->flush();
        $this->switchTo(Plugin::STATUS_ENABLED);
        $this->logger = self::getContainer()->get(RecordingLogger::class);
        $this->http->on('/sendMessage', fn (): MockResponse => $this->telegramDown
            ? new MockResponse('{"ok":false,"error_code":429,"description":"Too Many Requests: retry after 5"}', ['response_headers' => ['content-type' => 'application/json']])
            : new MockResponse('{"ok":true,"result":{"message_id":1}}', ['response_headers' => ['content-type' => 'application/json']]));
    }

    protected function tearDown(): void
    {
        $db = $this->em->getConnection();
        $db->executeStatement("DELETE FROM setting WHERE key_name LIKE 'automation.%'");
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
    public function testSyncLeavesTheServiceAlone(string $code): void
    {
        $id = $this->activeService(1);
        $before = $this->frozen($id, $code);

        $display = $this->expectSkipped('sync', 'sync', 'sync_usage', $code);

        $this->assertUntouched($id, $before);
        self::assertConsoleNotContains('failed: 1', $display);

        $this->switchTo(Plugin::STATUS_ENABLED);
        $this->runJob('sync');
        self::assertNotSame([], $this->requestLog(), 'enabled again: the panel is asked');
        self::assertNotNull($this->serviceRow($id)['last_usage_synced_at']);
        self::assertArrayNotHasKey('driver_unavailable', $this->summary('sync_usage'));
    }

    #[DataProvider('disabled')]
    public function testExpiryLeavesAnExpiredServiceActive(string $code): void
    {
        $id = $this->activeService(2, expiresAt: '-2 days');
        $before = $this->frozen($id, $code);

        $this->expectSkipped('expiry', 'expiry', 'check_expiry', $code);

        $this->assertUntouched($id, $before);
        self::assertSame(VpnServiceStatus::ACTIVE, $this->serviceRow($id)['status']);

        $this->switchTo(Plugin::STATUS_ENABLED);
        $this->runJob('expiry');
        self::assertSame(VpnServiceStatus::EXPIRED, $this->serviceRow($id)['status'], 'enabled again: expired as usual');
        self::assertArrayNotHasKey('driver_unavailable', $this->summary('check_expiry'));
    }

    #[DataProvider('disabled')]
    public function testSuspendOfAnExpiredServiceLeavesItAlone(string $code): void
    {
        $this->setting('automation.auto_suspend_expired_enabled', '1');
        $id = $this->activeService(3, expiresAt: '-2 days');
        $before = $this->frozen($id, $code);

        $this->expectSkipped('suspend', 'suspend (expired)', 'auto_suspend_expired', $code);

        $this->assertUntouched($id, $before);
        self::assertSame(['checked' => 0, 'suspended' => 0, 'failed' => 0, 'skipped' => 0, 'driver_unavailable' => 1], $this->summary('auto_suspend_expired'), 'not a failure, not checked');
        self::assertTrue($this->fake->clients['tg_p1_3']['enable']);

        $this->switchTo(Plugin::STATUS_ENABLED);
        $this->runJob('suspend');
        self::assertSame(VpnServiceStatus::SUSPENDED, $this->serviceRow($id)['status'], 'enabled again: suspended');
        self::assertFalse($this->fake->clients['tg_p1_3']['enable']);
    }

    #[DataProvider('disabled')]
    public function testSuspendOfATrafficExhaustedServiceLeavesItAlone(string $code): void
    {
        $this->setting('automation.auto_suspend_traffic_exhausted_enabled', '1');
        $id = $this->activeService(4, usedGb: 60);
        $before = $this->frozen($id, $code);

        $this->expectSkipped('suspend', 'suspend (traffic)', 'auto_suspend_traffic_exhausted', $code);

        $this->assertUntouched($id, $before);
        self::assertSame(['checked' => 0, 'suspended' => 0, 'failed' => 0, 'skipped' => 0, 'driver_unavailable' => 1], $this->summary('auto_suspend_traffic_exhausted'));

        $this->switchTo(Plugin::STATUS_ENABLED);
        $this->runJob('suspend');
        self::assertSame(VpnServiceStatus::SUSPENDED, $this->serviceRow($id)['status'], 'enabled again: suspended');
    }

    #[DataProvider('disabled')]
    public function testNotificationsSendNothing(string $code): void
    {
        // 82% of 50 GB used: a traffic_80 notice is due.
        $id = $this->activeService(5, usedGb: 41);
        $before = $this->frozen($id, $code);

        $this->expectSkipped('notifications', 'notifications', 'send_notifications', $code);

        $this->assertUntouched($id, $before);

        $this->switchTo(Plugin::STATUS_ENABLED);
        $this->runJob('notifications');
        self::assertCount(1, $this->telegramSinceMark(), 'enabled again: the customer is warned');
        self::assertSame(1, $this->noticeRows($id));
    }

    #[DataProvider('disabled')]
    public function testOrdersLeaveAMissingDeliveryDue(string $code): void
    {
        $id = $this->sold();
        self::assertSame(PaymentDeliveryLog::PENDING, $this->delivery($id));
        $orderBefore = $this->orderRows();
        $before = $this->frozen($id, $code);

        $this->expectSkipped('orders', 'orders (missing deliveries)', 'resend_missing_deliveries', $code);

        $this->assertUntouched($id, $before);
        self::assertSame(PaymentDeliveryLog::PENDING, $this->delivery($id), 'still due, not abandoned');
        self::assertSame($orderBefore, $this->orderRows(), 'the order and its payment as they were');

        $this->switchTo(Plugin::STATUS_ENABLED);
        $this->runJob('orders');
        self::assertSame(PaymentDeliveryLog::SENT, $this->delivery($id), 'enabled again: delivered');
        self::assertCount(1, $this->telegramSinceMark());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function batches(): iterable
    {
        yield 'sync' => ['sync', 'sync_usage'];
        yield 'expiry' => ['expiry', 'check_expiry'];
        yield 'suspend (expired)' => ['suspend', 'auto_suspend_expired'];
        yield 'suspend (traffic)' => ['suspend', 'auto_suspend_traffic_exhausted'];
        yield 'notifications' => ['notifications', 'send_notifications'];
    }

    /**
     * No starvation: 3 services on the closed (fake 3x-ui) panel, newer than the 2 on an open panel (the test driver),
     * so a batch of 2 ordered by id DESC would hold closed ones only. The query leaves them out before its LIMIT: the
     * 2 open ones are handled in one run, and the 3 are counted.
     */
    #[DataProvider('batches')]
    public function testABatchFullOfClosedServicesDoesNotStarveTheOpenOnes(string $only, string $task): void
    {
        if ('auto_suspend_expired' === $task) {
            $this->setting('automation.auto_suspend_expired_enabled', '1');
        }
        if ('auto_suspend_traffic_exhausted' === $task) {
            $this->setting('automation.auto_suspend_traffic_exhausted_enabled', '1');
        }
        $expiresAt = in_array($task, ['check_expiry', 'auto_suspend_expired'], true) ? new \DateTimeImmutable('-2 days') : null;
        $usedGb = match ($task) {
            'auto_suspend_traffic_exhausted' => 60,
            'send_notifications' => 41,
            default => 0,
        };
        $open = [];
        foreach (['8940301', '8940302'] as $telegramId) {
            $service = $this->createActiveService($this->createUser($telegramId), $this->createTestInbound())
                ->setTrafficUsedGb($usedGb)->setTrafficUsedBytes($usedGb * 1073741824);
            if (null !== $expiresAt) {
                $service->setExpiresAt($expiresAt);
            }
            $this->em->flush();
            $open[] = (int) $service->getId();
        }
        $closed = [];
        foreach ([11, 12, 13] as $n) {
            $closed[] = $this->activeService($n, expiresAt: $expiresAt?->format('Y-m-d H:i:s'), usedGb: $usedGb);
        }
        self::assertGreaterThan(max($open), min($closed), 'the closed ones come first in id DESC');
        $closedBefore = array_map($this->serviceRow(...), $closed);
        $this->switchTo(Plugin::STATUS_DISABLED, 'sanaei_3xui');
        $this->fake->requests = [];
        $this->mark = count($this->http->requests());

        $tester = $this->runJob($only, 2);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(3, $this->summary($task)['driver_unavailable'] ?? null, 'the 3 left out are counted');
        self::assertSame([], $this->requestLog(), 'nothing sent to the closed panel');
        self::assertSame($closedBefore, array_map($this->serviceRow(...), $closed), 'the closed ones as they were');
        foreach ($open as $id) {
            $row = $this->serviceRow($id);
            match ($task) {
                'sync_usage' => self::assertNotNull($row['last_usage_synced_at'], 'open service synced'),
                'check_expiry' => self::assertSame(VpnServiceStatus::EXPIRED, $row['status'], 'open service expired'),
                'auto_suspend_expired', 'auto_suspend_traffic_exhausted' => self::assertSame(VpnServiceStatus::SUSPENDED, $row['status'], 'open service suspended'),
                default => self::assertSame(1, $this->noticeRows($id), 'open service warned'),
            };
        }
        if ('send_notifications' === $task) {
            self::assertCount(2, $this->telegramSinceMark());
        }
    }

    /**
     * Disables $code and takes the state the job must leave as it is: the service row, every notice row, and nothing
     * recorded yet on the panel or Telegram.
     *
     * @return array{array<string, mixed>, list<array<string, mixed>>}
     */
    private function frozen(int $id, string $code): array
    {
        $this->switchTo(Plugin::STATUS_DISABLED, $code);
        $this->fake->requests = [];
        $this->mark = count($this->http->requests());

        return [$this->serviceRow($id), $this->noticeLog()];
    }

    /**
     * @param array{array<string, mixed>, list<array<string, mixed>>} $before
     */
    private function assertUntouched(int $id, array $before): void
    {
        self::assertSame([], $this->requestLog(), 'nothing sent to the panel');
        self::assertSame($before[0], $this->serviceRow($id), 'the service row and its dates as they were');
        self::assertSame($before[1], $this->noticeLog(), 'no notice row');
        self::assertSame([], $this->sentSinceMark(), 'no request at all: no customer message, nothing to the panel');
        self::assertSame([], $this->failureLines(), 'no failure logged');
    }

    private function expectSkipped(string $only, string $label, string $task, string $code): string
    {
        $tester = $this->runJob($only);
        $display = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $display);
        // SymfonyStyle wraps a note at 120 columns and starts each further line with "!".
        $note = (string) preg_replace('/\R\s*!\s+/', ' ', $display);
        self::assertConsoleContains($label.': 1 service(s) skipped, their panel\'s module or driver is disabled (nothing read or changed).', $note);
        self::assertSame(1, $this->summary($task)['driver_unavailable'] ?? null, $code.': counted as driver_unavailable');

        return $display;
    }

    /** An active service on DE-1 with its client on the fake (50 GB, 20 days left unless $expiresAt says otherwise). */
    private function activeService(int $n, ?string $expiresAt = null, int $usedGb = 0): int
    {
        $service = $this->planService($this->silver, $this->de, n: $n)
            ->setTrafficUsedGb($usedGb)
            ->setTrafficUsedBytes($usedGb * 1073741824);
        if (null !== $expiresAt) {
            $service->setExpiresAt(new \DateTimeImmutable($expiresAt));
        }
        $this->em->flush();

        return (int) $service->getId();
    }

    /** A new service sold and settled while Telegram is down: its delivery message is still due. */
    private function sold(): int
    {
        $this->telegramDown = true;
        $order = $this->createOrder($this->createUser('8940201'), $this->managed($this->silver));
        $payment = $this->createPayment($order, null, PaymentStatus::SUBMITTED);
        self::assertSame('confirmed', self::getContainer()->get(PaymentSettlementService::class)->approveByAdmin($payment, 1, null, 'test')->outcome->value);
        $this->telegramDown = false;

        return (int) $this->em->getConnection()->fetchOne('SELECT id FROM vpn_service WHERE order_id = ?', [$order->getId()]);
    }

    private function runJob(string $only, ?int $limit = null): CommandTester
    {
        $this->em->clear();
        self::getContainer()->get(ModuleState::class)->reset();
        $this->logger->records = [];
        $tester = new CommandTester((new Application(self::$kernel))->find('app:automation:run'));
        $tester->execute(['--only' => $only] + (null === $limit ? [] : ['--limit' => (string) $limit]));
        $this->em->clear();

        return $tester;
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

    /** @return list<string> */
    private function failureLines(): array
    {
        $lines = [];
        foreach ($this->logger->records as $record) {
            if (in_array($record['level'], ['error', 'critical', 'alert', 'emergency'], true) || str_contains($record['message'], 'failed') || str_contains($record['message'], 'degraded')) {
                $lines[] = $record['message'];
            }
        }

        return $lines;
    }

    /** @return list<array<string, mixed>> */
    private function sentSinceMark(): array
    {
        return array_slice($this->http->requests(), $this->mark);
    }

    /** @return list<array<string, mixed>> */
    private function telegramSinceMark(): array
    {
        return array_values(array_filter($this->sentSinceMark(), static fn (array $r): bool => str_contains((string) $r['url'], '/sendMessage')));
    }

    /** @return list<string> */
    private function requestLog(): array
    {
        return $this->fake->requestLines();
    }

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

    /** @return list<array<string, mixed>> */
    private function noticeLog(): array
    {
        return $this->em->getConnection()->fetchAllAssociative('SELECT * FROM service_notification_log ORDER BY id');
    }

    private function noticeRows(int $serviceId): int
    {
        return (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM service_notification_log WHERE service_id = ? AND type NOT LIKE 'delivery\\_%'", [$serviceId]);
    }

    private function delivery(int $serviceId): ?string
    {
        $type = $this->em->getConnection()->fetchOne("SELECT type FROM service_notification_log WHERE service_id = ? AND type LIKE 'delivery\\_%' AND type <> ?", [$serviceId, PaymentDeliveryLog::FOLLOW_UP]);

        return false === $type ? null : (string) $type;
    }

    /** @return list<array<string, mixed>> */
    private function orderRows(): array
    {
        $db = $this->em->getConnection();

        return [...$db->fetchAllAssociative('SELECT * FROM `order` ORDER BY id'), ...$db->fetchAllAssociative('SELECT * FROM payment ORDER BY id')];
    }
}
