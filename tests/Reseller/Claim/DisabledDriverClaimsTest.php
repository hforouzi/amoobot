<?php

declare(strict_types=1);

namespace App\Tests\Reseller\Claim;

use App\Entity\Plugin;
use App\Entity\ServiceClaim;
use App\Module\Application\ModuleState;
use App\Tests\Support\ClaimFixtures;
use App\Tests\Support\ConsoleOutputAssertions;
use App\Tests\Support\IntegrationTestCase;
use App\Tests\Support\ProgrammableVpnPanelDriver;
use App\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * PM3b-2b (docs/design/product-modules.md 4.6): the claims job (app:automation:run --only=claims) does not try the
 * pending panel update of a claimed link while its service's panel driver (here the test driver) or the vpn module is
 * disabled: no panel call, the link row exactly as it was (no attempt used, back-off unchanged), exit 0 with the note
 * line and driver_unavailable in the summary. Enabled again, the update is made. Expiring old links needs no panel and
 * is not gated.
 */
final class DisabledDriverClaimsTest extends IntegrationTestCase
{
    use ClaimFixtures;
    use ConsoleOutputAssertions;

    private const CODES = ['vpn' => Plugin::TYPE_PRODUCT_MODULE, ProgrammableVpnPanelDriver::TYPE => Plugin::TYPE_VPN_DRIVER];

    /** @var list<array<string, mixed>> */
    private array $pluginRows = [];
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->em->getConnection();
        $this->pluginRows = $db->fetchAllAssociative('SELECT * FROM plugin WHERE code IN (?, ?)', array_keys(self::CODES));
        foreach (self::CODES as $code => $type) {
            if (false === $db->fetchOne('SELECT id FROM plugin WHERE code = ?', [$code])) {
                $db->executeStatement(
                    "INSERT INTO plugin (code, type, name, version, status, source, path, manifest, installed_at, enabled_at, created_at) VALUES (?, ?, '{}', 'core', 'enabled', 'core', '', '{}', NOW(), NOW(), NOW())",
                    [$code, $type],
                );
            }
        }
        $this->switchTo(Plugin::STATUS_ENABLED);
        $this->setUpClaims();
        $this->logger = self::getContainer()->get(RecordingLogger::class);
    }

    protected function tearDown(): void
    {
        $this->tearDownClaims();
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
        yield 'driver disabled' => [ProgrammableVpnPanelDriver::TYPE];
        yield 'module disabled' => ['vpn'];
    }

    #[DataProvider('disabled')]
    public function testAPendingPanelUpdateIsNotTriedAndRunsOnceEnabledAgain(string $code): void
    {
        $now = new \DateTimeImmutable('2026-11-01 10:00:00');
        Clock::set(new MockClock($now));
        $this->driver()->ownerUpdateFailures = 1;
        $link = $this->makeLink();
        $linkId = (int) $link->claim->getId();
        self::assertSame('claimed', $this->claimWith($link->token, '8701')[0]);
        $before = $this->row('service_claim', $linkId);
        self::assertSame(ServiceClaim::SYNC_PENDING, $before['panel_sync_status']);
        $service = $this->row('vpn_service', (int) $link->claim->getService()->getId());
        Clock::set(new MockClock($now->modify('+1 hour')));
        $this->switchTo(Plugin::STATUS_DISABLED, $code);
        $this->driver()->ownerUpdates = [];

        [$exit, $display] = $this->claimsJob();

        self::assertSame(Command::SUCCESS, $exit, $display);
        self::assertSame([], $this->driver()->ownerUpdates, 'no panel call');
        self::assertSame($before, $this->row('service_claim', $linkId), 'not tried: no attempt used, back-off unchanged');
        self::assertSame($service, $this->row('vpn_service', (int) $link->claim->getService()->getId()));
        self::assertConsoleContains('claims: 1 service(s) skipped, their panel\'s module or driver is disabled (nothing read or changed).', (string) preg_replace('/\R\s*!\s+/', ' ', $display));
        $summary = $this->summary();
        self::assertSame(1, $summary['driver_unavailable'] ?? null);
        self::assertSame(0, $summary['failed']);

        $this->switchTo(Plugin::STATUS_ENABLED);
        [$exit] = $this->claimsJob();
        self::assertSame(Command::SUCCESS, $exit);
        self::assertSame(ServiceClaim::SYNC_SYNCED, $this->row('service_claim', $linkId)['panel_sync_status'], 'enabled again: synced');
        self::assertSame([8701], array_map(static fn (array $update): int => (int) $update['telegramId'], $this->driver()->ownerUpdates));
        self::assertArrayNotHasKey('driver_unavailable', $this->summary());
    }

    #[DataProvider('disabled')]
    public function testExpiringAnOldLinkIsNotGated(string $code): void
    {
        $linkId = (int) $this->makeLink()->claim->getId();
        $this->em->getConnection()->executeStatement('UPDATE service_claim SET expires_at = ?', [(new \DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s')]);
        $this->switchTo(Plugin::STATUS_DISABLED, $code);

        [$exit] = $this->claimsJob();

        self::assertSame(Command::SUCCESS, $exit);
        self::assertSame('expired', $this->claimStatus($linkId), 'no panel involved: a link past its time is closed as before');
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

    /** @return array{int, string} */
    private function claimsJob(): array
    {
        $this->logger->records = [];
        $this->em->clear();
        self::getContainer()->get(ModuleState::class)->reset();
        $tester = new CommandTester((new Application(self::$kernel))->find('app:automation:run'));
        $code = $tester->execute(['--only' => 'claims']);
        $this->em->clear();

        return [$code, $tester->getDisplay()];
    }

    /** @return array<string, mixed> */
    private function summary(): array
    {
        foreach ($this->logger->records as $record) {
            if ('automation_task_completed' === $record['message'] && 'claims' === ($record['context']['task'] ?? null)) {
                return $record['context']['summary'];
            }
        }
        self::fail('no claims summary');
    }
}
