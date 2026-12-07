<?php

declare(strict_types=1);

namespace App\Tests\Module;

use App\Entity\Plugin;
use App\Entity\VpnInbound;
use App\Entity\VpnPanel;
use App\Entity\VpnService;
use App\Module\Application\ModuleState;
use App\Provisioning\Domain\SanaeiIntegrationMode;
use App\Provisioning\Infrastructure\Sanaei3xui\Sanaei3xuiRemoteIdParser;
use App\Reseller\Application\ServiceOwnership;
use App\Reseller\Domain\ClaimException;
use App\Tests\Support\BotAdminTestTrait;
use App\Tests\Support\ClaimFixtures;
use App\Tests\Support\Fake3xui\Fake3xuiPanel;
use App\Tests\Support\IntegrationTestCase;

/**
 * PM3b-4 (the PM3b-2a report's open caller): "reset my links" of a claimed service whose panel's driver is disabled is
 * refused before the transaction and the daily limit (ServiceOwnership::resetProblem()): the button is not offered,
 * a stale confirm answers with the existing "nothing was changed, try later" text, nothing is written, no reset is
 * counted and nothing reaches the panel. Enabled again, the reset works (the limit of 3 a day was never used).
 */
final class DisabledDriverResetLinksTest extends IntegrationTestCase
{
    use BotAdminTestTrait;
    use ClaimFixtures;

    private const CLAIMER = '8711';
    private const UUID = '11111111-2222-4333-8444-555555555556';
    private const SUB_ID = 'claimsub01234568';

    /** @var list<array<string, mixed>> */
    private array $pluginRows = [];
    private Fake3xuiPanel $fake;

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->em->getConnection();
        $this->pluginRows = $db->fetchAllAssociative("SELECT * FROM plugin WHERE code = 'sanaei_3xui'");
        if ([] === $this->pluginRows) {
            $db->executeStatement("INSERT INTO plugin (code, type, name, version, status, source, path, manifest, installed_at, enabled_at, created_at) VALUES ('sanaei_3xui', ?, '{}', 'core', 'enabled', 'core', '', '{}', NOW(), NOW(), NOW())", [Plugin::TYPE_VPN_DRIVER]);
        }
        $this->setUpClaims();
        $this->createUser(self::CLAIMER);
        $this->claimWith($this->makeLink()->token, self::CLAIMER);

        $this->fake = new Fake3xuiPanel();
        $this->http->on('panel.example.test', $this->fake);
        $panel = (new VpnPanel())->setType('sanaei_3xui')->setTitle('modern')->setBaseUrl(Fake3xuiPanel::ORIGIN.'/secret/')->setPlainApiToken(Fake3xuiPanel::TOKEN)
            ->recordProbe(SanaeiIntegrationMode::MODERN, 'ok', new \DateTimeImmutable());
        $inbound = (new VpnInbound())->setPanel($panel)->setRemoteInboundId('1')->setTitle('ws')->setProtocol('vless')
            ->setHost('origin.example.com')->setPort(443)->setNetwork('tcp')->setSecurity('none');
        $this->em->persist($panel);
        $this->em->persist($inbound);
        $email = 'tg_claim_'.$this->sold->getId();
        $this->fake->clients[$email] = [
            'email' => $email, 'id' => self::UUID, 'subId' => self::SUB_ID, 'flow' => '', 'totalGB' => 0, 'expiryTime' => 0, 'limitIp' => 0,
            'limitHwid' => 0, 'tgId' => 0, 'comment' => '', 'enable' => true, 'group' => '', 'reset' => 0, 'inboundIds' => [1], 'dbId' => 1,
        ];
        $this->em->flush();
        $sold = $this->em->find(VpnService::class, $this->sold->getId()) ?? self::fail('service gone');
        $sold->setPanel($panel)->setInbound($inbound)
            ->setRemoteId((new Sanaei3xuiRemoteIdParser())->format($panel->getId(), $inbound->getId(), '1', self::UUID, $email, self::SUB_ID))
            ->setClientUuid(self::UUID)->setClientEmail($email)->setSubId(self::SUB_ID);
        $this->em->flush();
        $this->sold = $sold;
    }

    protected function tearDown(): void
    {
        $this->tearDownClaims();
        $db = $this->em->getConnection();
        $db->executeStatement("DELETE FROM plugin WHERE code = 'sanaei_3xui'");
        foreach ($this->pluginRows as $row) {
            $db->insert('plugin', $row);
        }
        self::getContainer()->get(ModuleState::class)->reset();
        parent::tearDown();
    }

    public function testAClosedPanelRefusesTheResetBeforeAnythingIsWrittenOrCounted(): void
    {
        $id = (int) $this->sold->getId();
        $nonce = $this->nonce();
        self::assertTrue($this->ownership()->canResetLinks($this->claimer(self::CLAIMER), $this->service()), 'offered while open');

        $this->switchDriver(Plugin::STATUS_DISABLED);
        $row = $this->row('vpn_service', $id);
        $lines = $this->fake->requestLines();
        self::assertFalse($this->ownership()->canResetLinks($this->claimer(self::CLAIMER), $this->service()), 'not offered');
        // More tries than the daily limit (3): each one refused the same way, none counted.
        for ($i = 0; $i < 5; ++$i) {
            try {
                $this->ownership()->resetConnectionLinks($this->claimer(self::CLAIMER), $id, $nonce);
                self::fail('refused');
            } catch (ClaimException $e) {
                self::assertSame(ClaimException::RESET_FAILED, $e->error, 'the "nothing was changed, try later" answer');
            }
        }
        // A stale confirm in the bot: the popup, no error.
        $this->resetHttp();
        $this->pressButton(self::CLAIMER, 'cl_rst_ok:'.$id.':'.$nonce);
        self::assertSame($row, $this->row('vpn_service', $id), 'nothing written');
        self::assertSame($lines, $this->fake->requestLines(), 'nothing sent to the panel');

        $this->switchDriver(Plugin::STATUS_ENABLED);
        $this->http->on('panel.example.test', $this->fake);
        [$outcome] = $this->ownership()->resetConnectionLinks($this->claimer(self::CLAIMER), $id, $this->nonce());
        self::assertSame(ServiceOwnership::RESET_DONE, $outcome, 'enabled again: the limit was never used');
    }

    private function switchDriver(string $status): void
    {
        $this->em->getConnection()->executeStatement("UPDATE plugin SET status = ? WHERE code = 'sanaei_3xui'", [$status]);
        $this->em->clear();
        self::getContainer()->get(ModuleState::class)->reset();
    }

    private function service(): VpnService
    {
        $this->em->clear();

        return $this->em->find(VpnService::class, $this->sold->getId()) ?? self::fail('service gone');
    }

    private function ownership(): ServiceOwnership
    {
        return self::getContainer()->get(ServiceOwnership::class);
    }

    private function nonce(): string
    {
        return $this->ownership()->resetNonce($this->service());
    }
}
