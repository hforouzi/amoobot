<?php

declare(strict_types=1);

namespace App\Tests\Module;

use App\Bot\Application\ServiceManagementService;
use App\Entity\Plugin;
use App\Entity\User;
use App\Entity\VpnInbound;
use App\Entity\VpnPanel;
use App\Entity\VpnService;
use App\Module\Application\ModuleState;
use App\Provisioning\Domain\SanaeiIntegrationMode;
use App\Tests\Support\BotAdminTestTrait;
use App\Tests\Support\Fake3xui\Fake3xuiPanel;
use App\Tests\Support\GuideClientAppFixtures;
use App\Tests\Support\IntegrationTestCase;
use App\Tests\Support\MiniAppTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PM3b-3b (docs/design/product-modules.md 4.6 "Customer sees", 4.7 Bot, Mini App, Public): while the sanaei_3xui driver
 * is disabled, a service on the (fake modern 3x-ui) panel is still listed with its stored data, but nothing that needs
 * the panel is offered, and a stale button or a direct call answers with the existing "temporarily unavailable" text;
 * the service on the open panel (the test driver) next to it behaves as before. While the vpn module is disabled, its
 * entries (buy, trial, downloads, shop, client apps, guide, the subscription page and the actions) are gone, the
 * services are read-only, and /s/{token} and /d/{id} answer 404. No request reaches the panel, no row changes, nothing
 * answers 500; enabled again, everything is back.
 */
final class DisabledModuleCustomerSurfacesTest extends IntegrationTestCase
{
    use BotAdminTestTrait;
    use GuideClientAppFixtures;
    use MiniAppTestTrait;

    private const CODES = ['vpn' => Plugin::TYPE_PRODUCT_MODULE, 'sanaei_3xui' => Plugin::TYPE_VPN_DRIVER];
    private const CUSTOMER = '7921';
    private const ACTIONS = ['send-link', 'send-qr', 'resend-config', 'refresh'];
    private const CALLBACKS = ['service_subscription', 'service_subscription_qr', 'service_resend_config', 'service_sync_usage'];

    /** @var list<array<string, mixed>> the plugin rows as they were before the test */
    private array $pluginRows = [];
    private Fake3xuiPanel $fake;
    private User $customer;
    private int $closedId;
    private int $openId;
    private int $downloadId;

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
        $this->fake = new Fake3xuiPanel();
        $this->http->on('panel.example.test', $this->fake);
        $panel = (new VpnPanel())->setType('sanaei_3xui')->setTitle('DE-1')->setBaseUrl(Fake3xuiPanel::ORIGIN.'/secret/')->setPlainApiToken(Fake3xuiPanel::TOKEN)
            ->recordProbe(SanaeiIntegrationMode::MODERN, 'ok', new \DateTimeImmutable());
        $closedInbound = (new VpnInbound())->setPanel($panel)->setRemoteInboundId('1')->setTitle('reality')->setProtocol('vless');
        $this->em->persist($panel);
        $this->em->persist($closedInbound);
        $this->customer = $this->createUser(self::CUSTOMER);
        $this->closedId = (int) $this->createActiveService($this->customer, $closedInbound)->setUsername('closed_svc')->setRemoteId('closed_svc')->getId();
        $this->openId = (int) $this->createActiveService($this->customer, $this->createTestInbound())->setUsername('open_svc')->setRemoteId('open_svc')->getId();
        $app = $this->addClientApp('Hiddify', ['android', 'ios'], 1, 'https://play.example.com/hiddify');
        $this->downloadId = (int) $this->addDownload($app, 'android', 'https://dl.example.com/hiddify.apk')->getId();
        $this->em->flush();
        $this->switchTo(Plugin::STATUS_ENABLED);
        $this->startMiniAppClient();
    }

    protected function tearDown(): void
    {
        $this->restoreClientApps();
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
    public function testTheBotShowsTheServiceReadOnlyAndRefusesItsPanelActions(string $code): void
    {
        $rows = $this->serviceRows();
        $this->switchTo(Plugin::STATUS_DISABLED, $code);
        $lines = $this->fake->requestLines();
        $this->http->reset();

        $this->pressButton(self::CUSTOMER, 'my_services');
        $list = implode("\n", $this->sentCallbacks());
        self::assertStringContainsString('service_view:'.$this->closedId, $list, 'still listed');
        self::assertStringContainsString('service_view:'.$this->openId, $list);

        $this->http->reset();
        $this->pressButton(self::CUSTOMER, 'service_view:'.$this->closedId);
        self::assertTrue($this->sentTextContains('#'.$this->closedId) && $this->sentTextContains('50.00 GB'), 'its stored data');
        $callbacks = $this->sentCallbacks();
        foreach ([...self::CALLBACKS, 'service_renew', 'service_add_traffic_order', 'cl_rst'] as $prefix) {
            self::assertNotContains($prefix.':'.$this->closedId, $callbacks, $prefix.' hidden');
        }
        self::assertContains('my_services', $callbacks, 'back');
        if ('vpn' === $code) {
            self::assertStringNotContainsString('"url"', $this->botMarkup(), 'no page link while the module is off');
        }

        foreach (self::CALLBACKS as $prefix) {
            $this->http->reset();
            $this->pressButton(self::CUSTOMER, $prefix.':'.$this->closedId);
            self::assertTrue($this->sentTextContains(ServiceManagementService::PANEL_UNAVAILABLE), $prefix.': the unavailable text');
        }

        self::assertSame($lines, $this->fake->requestLines(), 'nothing sent to the panel');
        self::assertSame($rows, $this->serviceRows(), 'rows unchanged');

        if ('sanaei_3xui' === $code) {
            // The service on the open panel next to it: everything as before.
            $this->http->reset();
            $this->pressButton(self::CUSTOMER, 'service_view:'.$this->openId);
            foreach (self::CALLBACKS as $prefix) {
                self::assertContains($prefix.':'.$this->openId, $this->sentCallbacks(), $prefix.' on the open panel');
            }
            $this->http->reset();
            $this->pressButton(self::CUSTOMER, 'service_subscription:'.$this->openId);
            self::assertFalse($this->sentTextContains(ServiceManagementService::PANEL_UNAVAILABLE), 'the open panel answers');
        }

        $this->switchTo(Plugin::STATUS_ENABLED);
        $this->http->reset();
        $this->pressButton(self::CUSTOMER, 'service_view:'.$this->closedId);
        foreach (self::CALLBACKS as $prefix) {
            self::assertContains($prefix.':'.$this->closedId, $this->sentCallbacks(), $prefix.' enabled again');
        }
    }

    public function testTheBotsMainMenuLosesTheVpnEntriesWhileTheModuleIsOff(): void
    {
        $lines = $this->fake->requestLines();
        $vpnButtons = [$this->botButton('button.main.buy_service'), $this->botButton('button.main.trial_account'), $this->botButton('button.main.downloads')];

        $this->switchTo(Plugin::STATUS_DISABLED, 'sanaei_3xui');
        self::assertSame($vpnButtons, array_values(array_intersect($vpnButtons, $this->replyButtons())), 'driver only: the menu as before');

        $this->switchTo(Plugin::STATUS_DISABLED, 'vpn');
        $buttons = $this->replyButtons();
        self::assertSame([], array_values(array_intersect($vpnButtons, $buttons)));
        self::assertContains($this->botButton('button.main.my_services'), $buttons);
        self::assertContains($this->botButton('button.main.support'), $buttons);

        $this->http->reset();
        $this->sendText(self::CUSTOMER, $this->botButton('button.main.downloads'));
        self::assertTrue($this->sentTextContains($this->botText('downloads.empty')), 'a stale downloads button');
        self::assertSame($lines, $this->fake->requestLines());

        $this->switchTo(Plugin::STATUS_ENABLED);
        self::assertSame($vpnButtons, array_values(array_intersect($vpnButtons, $this->replyButtons())), 'enabled again');
    }

    #[DataProvider('disabled')]
    public function testTheMiniAppShowsTheServiceReadOnlyAndRefusesItsPanelActions(string $code): void
    {
        $rows = $this->serviceRows();
        $session = $this->authenticate(self::CUSTOMER);
        $this->switchTo(Plugin::STATUS_DISABLED, $code);
        $lines = $this->fake->requestLines();

        $html = $this->appGet('/app/view/services', $session);
        self::assertSame(200, $this->httpStatus());
        self::assertStringContainsString('/app/view/services/'.$this->closedId.'"', $html, 'still listed');

        $html = $this->appGet('/app/view/services/'.$this->closedId, $session);
        self::assertSame(200, $this->httpStatus());
        self::assertStringNotContainsString('data-action=', $html, 'no action that needs the panel');
        self::assertStringNotContainsString('data-renew', $html);
        self::assertStringNotContainsString('data-add-traffic', $html);
        self::assertSame('vpn' !== $code, str_contains($html, 'data-subscription-view'), 'the subscription view only while the module is on');
        self::assertSame('vpn' !== $code, str_contains($html, 'data-main-button-href'));

        $this->appGet('/app/view/services/'.$this->closedId.'/subscription', $session);
        self::assertSame('vpn' === $code ? 404 : 200, $this->httpStatus(), 'the subscription view from stored data');

        foreach (self::ACTIONS as $action) {
            $this->appPost('/app/api/services/'.$this->closedId.'/'.$action, $session);
            self::assertSame('vpn' === $code ? 404 : 409, $this->httpStatus(), $action);
            if ('vpn' !== $code) {
                self::assertSame('بروزرسانی از پنل انجام نشد. کمی بعد دوباره تلاش کنید.', $this->json()['message'] ?? null, $action.': the unavailable text');
            }
        }
        self::assertSame([], $this->http->requests('/sendMessage'), 'nothing sent to the chat');
        self::assertSame($lines, $this->fake->requestLines(), 'nothing sent to the panel');
        self::assertSame($rows, $this->serviceRows(), 'rows unchanged');

        if ('sanaei_3xui' === $code) {
            $html = $this->appGet('/app/view/services/'.$this->openId, $session);
            foreach (self::ACTIONS as $action) {
                self::assertStringContainsString('/app/api/services/'.$this->openId.'/'.$action.'"', $html, $action.' on the open panel');
            }
            $this->appPost('/app/api/services/'.$this->openId.'/refresh', $session);
            self::assertSame(200, $this->httpStatus(), 'the open panel refreshes');
        }

        $this->switchTo(Plugin::STATUS_ENABLED);
        $html = $this->appGet('/app/view/services/'.$this->closedId, $session);
        foreach (self::ACTIONS as $action) {
            self::assertStringContainsString('/app/api/services/'.$this->closedId.'/'.$action.'"', $html, $action.' enabled again');
        }
    }

    public function testTheMiniAppLosesTheVpnSectionsWhileTheModuleIsOff(): void
    {
        $session = $this->authenticate(self::CUSTOMER);
        $lines = $this->fake->requestLines();
        $nav = $this->appGet('/app/view/nav', $session);
        self::assertStringContainsString('/app/view/shop"', $nav);
        self::assertStringContainsString('/app/view/apps"', $nav);

        $this->switchTo(Plugin::STATUS_DISABLED, 'vpn');
        $nav = $this->appGet('/app/view/nav', $session);
        self::assertSame(200, $this->httpStatus());
        self::assertStringNotContainsString('/app/view/shop"', $nav);
        self::assertStringNotContainsString('/app/view/apps"', $nav);
        self::assertStringContainsString('/app/view/services"', $nav);

        $home = $this->appGet('/app/view/home', $session);
        self::assertSame(200, $this->httpStatus());
        self::assertStringNotContainsString('/app/view/apps"', $home);
        self::assertStringNotContainsString('/app/view/shop"', $home);
        self::assertStringNotContainsString('data-guide-link', $home);

        $help = $this->appGet('/app/view/help', $session);
        self::assertSame(200, $this->httpStatus(), 'support stays');
        self::assertStringNotContainsString('/app/view/help/', $help, 'no guide topic');

        foreach (['/app/view/shop', '/app/view/apps', '/app/view/services/'.$this->openId.'/renew', '/app/view/services/'.$this->openId.'/add-traffic'] as $path) {
            $this->appGet($path, $session);
            self::assertSame(404, $this->httpStatus(), $path);
        }
        $this->appGet('/app/view/orders', $session);
        self::assertNotSame(404, $this->httpStatus(), 'the wallet is not the vpn module\'s');
        self::assertSame($lines, $this->fake->requestLines());

        $this->switchTo(Plugin::STATUS_ENABLED);
        $nav = $this->appGet('/app/view/nav', $session);
        self::assertStringContainsString('/app/view/shop"', $nav, 'enabled again');
        self::assertStringContainsString('/app/view/apps"', $nav);
        $this->appGet('/app/view/apps', $session);
        self::assertSame(200, $this->httpStatus());
    }

    public function testThePublicPagesAre404WhileTheModuleIsOffAndStoredDataWhileOnlyTheDriverIs(): void
    {
        $token = $this->service($this->closedId)->getPublicToken();
        $this->client->request('GET', '/s/'.$token);
        self::assertSame(200, $this->httpStatus());
        $this->client->request('GET', '/d/'.$this->downloadId);
        self::assertSame(302, $this->httpStatus());

        $this->switchTo(Plugin::STATUS_DISABLED, 'sanaei_3xui');
        $lines = $this->fake->requestLines();
        $this->client->request('GET', '/s/'.$token);
        self::assertSame(200, $this->httpStatus(), 'driver only: from stored data');
        self::assertStringContainsString('data-status="active"', (string) $this->client->getResponse()->getContent());
        self::assertSame($lines, $this->fake->requestLines(), 'nothing sent to the panel');

        $this->switchTo(Plugin::STATUS_DISABLED, 'vpn');
        foreach (['/s/'.$token, '/s/'.$this->service($this->openId)->getPublicToken(), '/d/'.$this->downloadId] as $path) {
            $this->client->request('GET', $path);
            self::assertSame(404, $this->httpStatus(), $path);
        }
        self::assertSame($lines, $this->fake->requestLines());

        $this->switchTo(Plugin::STATUS_ENABLED);
        $this->client->request('GET', '/s/'.$token);
        self::assertSame(200, $this->httpStatus(), 'enabled again');
        $this->client->request('GET', '/d/'.$this->downloadId);
        self::assertSame(302, $this->httpStatus());
    }

    /**
     * The reply keyboard's button texts of /start.
     *
     * @return list<string>
     */
    private function replyButtons(): array
    {
        $this->http->reset();
        $this->sendText(self::CUSTOMER, '/start');
        $buttons = [];
        foreach ($this->http->requests('/sendMessage') as $request) {
            $markup = $this->requestBody($request)['reply_markup'] ?? null;
            $markup = is_string($markup) ? json_decode($markup, true) : $markup;
            foreach (is_array($markup) ? $markup['keyboard'] ?? [] : [] as $row) {
                foreach ($row as $button) {
                    $buttons[] = (string) $button['text'];
                }
            }
        }

        return $buttons;
    }

    /** The reply markup of every bot message sent since the last reset, as one string. */
    private function botMarkup(): string
    {
        $markup = '';
        foreach ([...$this->http->requests('/sendMessage'), ...$this->http->requests('/editMessageText')] as $request) {
            $value = $this->requestBody($request)['reply_markup'] ?? '';
            $markup .= is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR);
        }

        return $markup;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serviceRows(): array
    {
        return $this->em->getConnection()->fetchAllAssociative('SELECT * FROM vpn_service ORDER BY id');
    }

    private function service(int $id): VpnService
    {
        return $this->em->find(VpnService::class, $id) ?? self::fail('service '.$id);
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
}
