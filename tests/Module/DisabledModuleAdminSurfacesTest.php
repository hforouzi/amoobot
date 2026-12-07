<?php

declare(strict_types=1);

namespace App\Tests\Module;

use App\Admin\Security\AdminClosedPanelListener;
use App\Admin\Security\AdminModuleGate;
use App\Admin\UI\Shell\AdminUiMode;
use App\Bot\Application\BotContentRegistry;
use App\Entity\AdminUser;
use App\Entity\BotButtonLabel;
use App\Entity\BotMessageTemplate;
use App\Entity\Plan;
use App\Entity\Plugin;
use App\Entity\User;
use App\Entity\VpnInbound;
use App\Entity\VpnPanel;
use App\Module\Application\ModuleState;
use App\Provisioning\Domain\SanaeiIntegrationMode;
use App\Tests\Support\Fake3xui\Fake3xuiPanel;
use App\Tests\Support\IntegrationTestCase;
use EasyCorp\Bundle\EasyAdminBundle\Config\Option\EA;
use App\Provisioning\Application\ModernModeGuard;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * PM3b-4 (docs/design/product-modules.md 4.6 "Admin sees", 4.7 Web menu, Web pages, Plans, Settings, Dashboard, Texts):
 *
 * - vpn module disabled: the VPN entries (VPN services, VPN panels, Apps, panel setup) are gone from both admin
 *   layouts, every route of their controllers answers 404 (AdminPermissionListener, AdminModuleGate), the plan form,
 *   the settings, the dashboard and Bot Texts leave the VPN parts out, and the plugins page stays, to enable it again.
 * - a driver disabled (module on): the pages work from the stored data; each action that would call the panel answers
 *   with one "panel unavailable: its driver is disabled" flash (AdminClosedPanelListener), writes nothing and sends no
 *   request; the dashboard says how many active services are not enforced.
 *
 * Everything enabled is today's production: the existing snapshot tests (ClassicShellSnapshotTest,
 * ClassicServicesSnapshotTest) and the role crawl (ModernShellTest, MenuStructureTest) cover it unchanged.
 */
final class DisabledModuleAdminSurfacesTest extends IntegrationTestCase
{
    private const CODES = ['vpn' => Plugin::TYPE_PRODUCT_MODULE, 'sanaei_3xui' => Plugin::TYPE_VPN_DRIVER];
    private const VPN_PATHS = ['/admin/vpn-service', '/admin/vpn-panel', '/admin/vpn-inbound', '/admin/apps', '/admin/panel-setup', '/admin/trial-plan', '/admin/trial-claim'];

    /** @var list<array<string, mixed>> */
    private array $pluginRows = [];
    private Fake3xuiPanel $fake;
    private KernelBrowser $client;
    private User $customer;
    private int $panelId;
    private int $inboundId;
    private int $closedId;
    private int $openId;
    private int $planId;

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
        $db->executeStatement('DELETE FROM admin_user');
        $db->executeStatement("DELETE FROM setting WHERE key_name IN ('admin.ui.layout', 'traffic_addon.enabled', 'traffic_addon.min_gb', 'traffic_addon.max_gb', 'traffic_addon.price_per_gb')");
        $this->fake = new Fake3xuiPanel();
        $this->http->on('panel.example.test', $this->fake);
        $panel = (new VpnPanel())->setType('sanaei_3xui')->setTitle('DE-1')->setBaseUrl(Fake3xuiPanel::ORIGIN.'/secret/')->setPlainApiToken(Fake3xuiPanel::TOKEN)
            ->recordProbe(SanaeiIntegrationMode::MODERN, 'ok', new \DateTimeImmutable());
        $inbound = (new VpnInbound())->setPanel($panel)->setRemoteInboundId('1')->setTitle('reality')->setProtocol('vless');
        $this->em->persist($panel);
        $this->em->persist($inbound);
        $this->customer = $this->createUser('7931');
        $this->closedId = (int) $this->createActiveService($this->customer, $inbound)->setUsername('closed_svc')->setRemoteId('closed_svc')->getId();
        $this->openId = (int) $this->createActiveService($this->customer, $this->createTestInbound())->setUsername('open_svc')->setRemoteId('open_svc')->getId();
        $plan = $this->createPlan(150000, $inbound)->setPricePerGb(3000)->setMinTrafficGb(10)->setMaxTrafficGb(200);
        $this->em->flush();
        $this->panelId = (int) $panel->getId();
        $this->inboundId = (int) $inbound->getId();
        $this->planId = (int) $plan->getId();
        $this->switchTo(Plugin::STATUS_ENABLED);

        $admin = (new AdminUser())->setEmail('pm3b4-super@shop.test')->setPassword('unused')->setRoles([AdminUser::ROLE_SUPER_ADMIN])->setIsActive(true);
        $this->em->persist($admin);
        $this->em->flush();
        $this->client = new KernelBrowser(self::$kernel);
        $this->client->disableReboot();
        $this->client->loginUser($admin, 'main');
    }

    protected function tearDown(): void
    {
        $db = $this->em->getConnection();
        $db->executeStatement('DELETE FROM plugin WHERE code IN (?, ?)', array_keys(self::CODES));
        foreach ($this->pluginRows as $row) {
            $db->insert('plugin', $row);
        }
        $db->executeStatement("DELETE FROM setting WHERE key_name = 'admin.ui.layout'");
        self::getContainer()->get(ModuleState::class)->reset();
        self::getContainer()->get(AdminUiMode::class)->reset();
        parent::tearDown();
    }

    public function testModuleOffTheVpnEntriesAreGoneFromBothMenusAndEveryLinkLeftOpens(): void
    {
        foreach (['classic', 'modern'] as $layout) {
            $this->setLayout($layout);
            $this->switchTo(Plugin::STATUS_ENABLED);
            $on = $this->menuLinks();
            foreach ('classic' === $layout ? ['/admin/vpn-service', '/admin/plugin'] : ['/admin/vpn-service'] as $path) {
                self::assertNotEmpty(array_filter($on, static fn (string $href): bool => str_starts_with($href, $path)), $layout.': '.$path.' while enabled');
            }
            if ('classic' === $layout) {
                self::assertNotEmpty(array_filter($on, static fn (string $href): bool => str_starts_with($href, '/admin/vpn-panel')), 'classic VPN panels');
                self::assertNotEmpty(array_filter($on, static fn (string $href): bool => str_starts_with($href, '/admin/apps')), 'classic Apps');
            }

            $this->switchTo(Plugin::STATUS_DISABLED, 'vpn');
            $off = $this->menuLinks();
            foreach ($off as $href) {
                foreach (self::VPN_PATHS as $path) {
                    self::assertStringStartsNotWith($path, $href, $layout.' menu');
                }
            }
            self::assertNotEmpty(array_filter($off, static fn (string $href): bool => str_starts_with($href, '/admin/plugin') || str_starts_with($href, '/admin/settings')), $layout.': the plugins page stays reachable');
            if ('modern' === $layout) {
                self::assertStringNotContainsString('data-admin-section="services"', $this->html(), 'no Services section');
                // The Settings section's tabs: the plugins page, not the VPN panels.
                $this->client->request('GET', '/admin/settings');
                $tabs = $this->sectionTabs();
                self::assertContains('/admin/plugin', $tabs);
                self::assertNotContains('/admin/vpn-panel', $tabs);
            }
            // Every link the menu still shows opens, and so does every section tab (modern) of the pages it opens.
            foreach ($off as $href) {
                self::assertSame(200, $this->statusOf($href), $layout.' '.$href);
                // No link on the page leads to a VPN page (they answer 404 now).
                $links = (new Crawler($this->html(), 'http://localhost'))->filter('a[href]')->each(static fn (Crawler $a): string => (string) parse_url((string) $a->attr('href'), PHP_URL_PATH));
                foreach ($links as $link) {
                    foreach (self::VPN_PATHS as $path) {
                        self::assertStringStartsNotWith($path, $link, $layout.' link on '.$href);
                    }
                }
                foreach ($this->sectionTabs() as $tab) {
                    foreach (self::VPN_PATHS as $path) {
                        self::assertStringStartsNotWith($path, $tab, $layout.' tab on '.$href);
                    }
                }
            }
            self::assertSame(200, $this->statusOf('/admin/plugin'), $layout.': plugins page');
            self::assertSame([], $this->fake->requestLines());
        }
    }

    public function testModuleOffEveryRouteOfAVpnPageIs404AndThePluginsPageEnablesItAgain(): void
    {
        $this->switchTo(Plugin::STATUS_DISABLED, 'vpn');
        $rows = $this->rows();
        $routes = $this->vpnRoutes();
        self::assertGreaterThan(40, count($routes), 'every route of the VPN controllers');
        foreach ($routes as $name => [$url, $methods]) {
            foreach ($methods as $method) {
                $this->client->request($method, $url);
                self::assertSame(404, $this->client->getResponse()->getStatusCode(), $method.' '.$name.' '.$url);
            }
        }
        $this->client->request('GET', '/admin/settings?tab=plans');
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'the plans settings tab');
        $this->client->request('POST', '/admin/settings?tab=plans', ['plans_multi_inbound_enabled' => '1']);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        self::assertSame([], $this->fake->requestLines(), 'nothing sent to the panel');
        self::assertSame($rows, $this->rows(), 'nothing written');

        // The plugins page: the vpn row can be enabled again.
        $vpn = (int) $this->em->getConnection()->fetchOne("SELECT id FROM plugin WHERE code = 'vpn'");
        self::assertSame(200, $this->statusOf('/admin/plugin'));
        self::assertStringContainsString('/admin/plugins/'.$vpn.'/enable', $this->html());
        $form = $this->client->request('GET', '/admin/plugins/'.$vpn.'/enable')->filter('form[method="post"]')->first()->form();
        $this->client->submit($form);
        self::assertTrue($this->client->getResponse()->isRedirect(), 'enabled');
        self::assertSame(Plugin::STATUS_ENABLED, $this->em->getConnection()->fetchOne("SELECT status FROM plugin WHERE code = 'vpn'"));
        self::getContainer()->get(ModuleState::class)->reset();
        foreach (['/admin/vpn-service', '/admin/vpn-panel', '/admin/panel-setup/new', '/admin/settings?tab=plans'] as $url) {
            self::assertSame(200, $this->statusOf($url), $url.' back');
        }
    }

    public function testModuleOffThePlanFormSettingsDashboardAndBotTextsLeaveTheVpnPartsOut(): void
    {
        $this->setSetting('traffic_addon.enabled', 'true', 'boolean');
        $this->setSetting('traffic_addon.min_gb', '5', 'number');
        $this->switchTo(Plugin::STATUS_DISABLED, 'vpn');
        $db = $this->em->getConnection();

        // Plans: no inbound, per-GB or trial fields and links; saving keeps the stored values.
        $crawler = $this->client->request('GET', '/admin/plan/new');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter('[name="Plan[price]"]'));
        foreach (['inbound', 'pricePerGb', 'minTrafficGb', 'maxTrafficGb', 'additionalInboundList'] as $field) {
            self::assertCount(0, $crawler->filter('[name^="Plan['.$field.']"]'), $field);
        }
        $this->client->request('GET', '/admin/plan');
        self::assertStringNotContainsString('/admin/trial-plan', $this->html());
        self::assertStringNotContainsString('/admin/trial-claim', $this->html());
        $form = $this->client->request('GET', '/admin/plan/'.$this->planId.'/edit')->filter('form[name="Plan"]')->form();
        $form['Plan[title]'] = 'Renamed';
        $this->client->submit($form);
        $plan = $db->fetchAssociative('SELECT * FROM plan WHERE id = ?', [$this->planId]);
        self::assertSame('Renamed', $plan['title']);
        self::assertSame($this->inboundId, (int) $plan['inbound_id'], 'the inbound stays');
        self::assertSame(3000, (int) $plan['price_per_gb']);
        self::assertSame(10, (int) $plan['min_traffic_gb']);
        $this->client->request('GET', '/admin/plans/bulk-adjust-prices');
        self::assertStringNotContainsString('value="pricePerGb"', $this->html());

        // Settings: no "plans" tab, no traffic add-on; saving the sales tab keeps the traffic add-on as stored.
        $crawler = $this->client->request('GET', '/admin/settings?tab=sales');
        self::assertStringNotContainsString('tab=plans', $this->html());
        foreach (['traffic_addon_enabled', 'traffic_addon_min_gb', 'sales_add_traffic_enabled'] as $field) {
            self::assertCount(0, $crawler->filter('[name="'.$field.'"]'), $field);
        }
        $this->client->submit($crawler->filter('form.admin-settings-form')->form());
        self::assertSame('true', $db->fetchOne("SELECT value FROM setting WHERE key_name = 'traffic_addon.enabled'"));
        self::assertSame('5', $db->fetchOne("SELECT value FROM setting WHERE key_name = 'traffic_addon.min_gb'"));

        // Dashboard, both layouts: no services or panels sections, one warning naming every active service.
        foreach (['classic', 'modern'] as $layout) {
            $this->setLayout($layout);
            $crawler = $this->client->request('GET', '/admin');
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $layout);
            $warning = $crawler->filter('[data-closed-services]');
            self::assertCount(1, $warning, $layout);
            self::assertSame('2', $warning->attr('data-closed-services'), $layout.': both active services');
            self::assertSame('module', $warning->attr('data-closed-reason'));
            self::assertStringContainsString($this->trans('dashboard.closed.module_off', ['%count%' => 2]), $warning->text(null, true), $layout);
            self::assertCount(0, $crawler->filter('#main-content a[href^="/admin/vpn-service"], .content a[href^="/admin/vpn-service"]'), $layout.': no service cards');
            self::assertCount(0, $crawler->filter('[data-card="panel"], [data-card="services"]'), $layout);
        }

        // Bot Texts: the VPN-only templates and buttons are not listed, and their pages are 404.
        $hidden = $this->text(BotMessageTemplate::class, 'downloads.list');
        $this->text(BotMessageTemplate::class, 'bot.welcome');
        $this->text(BotButtonLabel::class, 'button.main.downloads');
        $this->text(BotButtonLabel::class, 'button.main.support');
        $this->switchTo(Plugin::STATUS_DISABLED, 'vpn');
        $this->client->request('GET', '/admin/bot-texts/messages');
        self::assertStringContainsString('bot.welcome', $this->html());
        self::assertStringNotContainsString('downloads.list', $this->html());
        $this->client->request('GET', '/admin/bot-texts/buttons');
        self::assertStringContainsString('button.main.support', $this->html());
        self::assertStringNotContainsString('button.main.downloads', $this->html());
        $this->client->request('GET', '/admin/bot-texts/messages/'.$hidden.'/edit');
        self::assertSame(404, $this->client->getResponse()->getStatusCode());
        $this->client->request('GET', '/admin/bot-texts/messages?filters[category][comparison]=%3D&filters[category][value]=guide');
        self::assertStringNotContainsString('guide.', $this->html(), 'no guide texts');
        self::assertSame([], $this->fake->requestLines());

        // Enabled again: everything is back.
        $this->switchTo(Plugin::STATUS_ENABLED);
        $this->client->request('GET', '/admin/bot-texts/messages');
        self::assertStringContainsString('downloads.list', $this->html());
        $crawler = $this->client->request('GET', '/admin/plan/new');
        self::assertCount(1, $crawler->filter('[name="Plan[pricePerGb]"]'));
        $crawler = $this->client->request('GET', '/admin/settings?tab=sales');
        self::assertCount(1, $crawler->filter('[name="traffic_addon_min_gb"]'));
        $this->client->request('GET', '/admin');
        self::assertStringNotContainsString('data-closed-services', $this->html());
    }

    public function testDriverOffEachPanelActionAnswersWithTheFlashAndWritesNothing(): void
    {
        $this->switchTo(Plugin::STATUS_DISABLED, 'sanaei_3xui');
        $rows = $this->rows();
        $flash = $this->trans(AdminClosedPanelListener::FLASH);
        $actions = [
            '/admin/vpn-service/'.$this->closedId.'/action/suspend',
            '/admin/vpn-service/'.$this->closedId.'/action/extend',
            '/admin/vpn-service/'.$this->closedId.'/action/resend',
            '/admin/vpn-service/'.$this->closedId.'/regenerate-config',
            '/admin/vpn-service/'.$this->closedId.'/retry-attach',
            '/admin/vpn-service/'.$this->closedId.'/retry-move',
            '/admin/vpn-service/'.$this->closedId.'/delete-on-panel',
            '/admin/vpn-panel/'.$this->panelId.'/sync-inbounds',
            '/admin/vpn-inbound/'.$this->inboundId.'/test-create-client',
            '/admin/vpn-inbound/'.$this->inboundId.'/resync',
            '/admin/vpn-inbound/'.$this->inboundId.'/sync-access-metadata',
            '/admin/vpn-inbound/'.$this->inboundId.'/regenerate-service-configs',
            '/admin/panel-setup/'.$this->panelId.'/edit',
            '/admin/panel-setup/'.$this->panelId.'/test',
            '/admin/panel-setup/'.$this->panelId.'/inbounds',
            '/admin/panel-setup/'.$this->panelId.'/plans',
        ];
        $router = self::getContainer()->get(RouterInterface::class);
        $tried = array_values(array_unique(array_map(static fn (string $url): string => (string) $router->matchRequest(Request::create($url, 'POST'))['_route'], $actions)));
        self::assertEqualsCanonicalizing(AdminClosedPanelListener::routes(), $tried, 'each gated route is tried');
        foreach ($actions as $url) {
            $this->client->request('POST', $url, ['amount' => '7', '_token' => 'x', '_key' => 'x', '_signature' => 'x', 'save' => '1'], [], ['HTTP_REFERER' => 'http://localhost/admin/vpn-service/'.$this->closedId]);
            self::assertTrue($this->client->getResponse()->isRedirect(), $url.': redirected back, not an error page');
            $this->client->followRedirect();
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $url);
            self::assertSame(1, substr_count($this->html(), $flash), $url.': the one flash');
        }
        self::assertSame([], $this->fake->requestLines(), 'zero requests to the panel');
        self::assertSame($rows, $this->rows(), 'nothing written (rows, audit log, idempotency)');

        // The pages still work from the stored data, in both layouts.
        foreach (['classic', 'modern'] as $layout) {
            $this->setLayout($layout);
            $urls = ['/admin/vpn-service/'.$this->closedId, '/admin/vpn-service', '/admin/vpn-panel/'.$this->panelId, '/admin/panel-setup/'.$this->panelId,
                '/admin/panel-setup/'.$this->panelId.'/edit', '/admin/panel-setup/'.$this->panelId.'/inbounds', '/admin/vpn-panel/'.$this->panelId.'/sync-inbounds',
                '/admin/vpn-service/'.$this->closedId.'/action/suspend', '/admin/plan/'.$this->planId.'/edit'];
            if ('modern' === $layout) {
                $urls[] = '/admin/vpn-service/'.$this->closedId.'/panel';
            }
            foreach ($urls as $url) {
                self::assertSame(200, $this->statusOf($url), $layout.' '.$url);
            }

            // One warning: the active service on the closed panel, not the one on the open panel.
            $warning = $this->client->request('GET', '/admin')->filter('[data-closed-services]');
            self::assertCount(1, $warning, $layout);
            self::assertSame('1', $warning->attr('data-closed-services'), $layout);
            self::assertSame('driver', $warning->attr('data-closed-reason'));
            self::assertStringContainsString($this->trans('dashboard.closed.driver_off', ['%count%' => 1]), $warning->text(null, true));
        }
        self::assertSame([], $this->fake->requestLines(), 'the pages call nothing');

        // The service on the open panel is not stopped by the gate (its controller answers: 403 without a token).
        $this->client->request('POST', '/admin/vpn-service/'.$this->openId.'/action/suspend');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        // Enabled again: no warning, the action reaches its controller.
        $this->switchTo(Plugin::STATUS_ENABLED);
        $this->client->request('GET', '/admin');
        self::assertStringNotContainsString('data-closed-services', $this->html());
        $this->client->request('POST', '/admin/vpn-service/'.$this->closedId.'/action/suspend');
        self::assertSame(403, $this->client->getResponse()->getStatusCode(), 'the controller\'s own CSRF check');
    }

    /** The other callers the PM3b-2a report named: a plain refusal, not an error page or a command error. */
    public function testDriverOffTheModeGuardAndTheTestClientCommandRefuseWithAMessage(): void
    {
        $this->switchTo(Plugin::STATUS_DISABLED, 'sanaei_3xui');
        $guard = self::getContainer()->get(ModernModeGuard::class);
        $panel = $this->em->find(VpnPanel::class, $this->panelId) ?? self::fail('panel');
        self::assertTrue($guard->usedByActivePlan($panel));
        self::assertSame('panel_connection.guard.driver_disabled', $guard->refusal($panel, SanaeiIntegrationMode::MODERN)['key'] ?? null);

        $tester = new CommandTester((new Application(self::$kernel))->find('app:panel:test-create-client'));
        self::assertSame(1, $tester->execute(['inboundId' => (string) $this->inboundId]));
        self::assertStringContainsString('its driver is disabled', $tester->getDisplay());
        self::assertSame([], $this->fake->requestLines());
    }

    public function testEveryVpnOnlyTextIsAKnownText(): void
    {
        $registry = self::getContainer()->get(BotContentRegistry::class);
        foreach (['fa', 'en'] as $locale) {
            foreach ($registry->moduleMessageKeys(AdminModuleGate::VPN) as $key) {
                if (!str_starts_with($key, 'guide.')) {
                    self::assertArrayHasKey($key, $registry->messageTemplates($locale), $key);
                }
            }
            foreach ($registry->moduleButtonKeys(AdminModuleGate::VPN) as $key) {
                self::assertArrayHasKey($key, $registry->buttonLabels($locale), $key);
            }
        }
        // Every admin controller the gate names exists, and the plugins page is not one of them.
        foreach (AdminModuleGate::controllers() as $controller) {
            self::assertTrue(class_exists($controller), $controller);
        }
        self::assertNull(AdminModuleGate::moduleOf(\App\Admin\UI\Crud\PluginCrudController::class));
        self::assertNull(AdminModuleGate::moduleOf(\App\Admin\UI\DashboardController::class));
        self::assertNull(AdminModuleGate::moduleOf(\App\Admin\UI\SettingsAdminController::class));
    }

    /**
     * Every route of the VPN controllers, with real ids: name => [url, methods].
     *
     * @return array<string, array{string, list<string>}>
     */
    private function vpnRoutes(): array
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $routes = [];
        foreach ($router->getRouteCollection()->all() as $name => $route) {
            $crud = $route->getDefault(EA::CRUD_CONTROLLER_FQCN);
            $controller = is_string($crud) ? $crud : (string) $route->getDefault('_controller');
            if (null === AdminModuleGate::moduleOf($controller)) {
                continue;
            }
            $path = $route->getPath();
            $id = match (true) {
                str_contains($path, 'vpn-panel') || str_contains($path, 'panel-setup') => $this->panelId,
                str_contains($path, 'vpn-inbound') => $this->inboundId,
                str_contains($path, '/plan/') => $this->planId,
                default => $this->closedId,
            };
            $parameters = [];
            foreach ($route->compile()->getPathVariables() as $variable) {
                $requirement = $route->getRequirement($variable);
                $parameters[$variable] = match (true) {
                    in_array($variable, ['id', 'entityId'], true) => $id,
                    null !== $requirement && 1 === preg_match('/^[a-z_]+(\|[a-z_]+)*$/', $requirement) => explode('|', $requirement)[0],
                    default => 'suspend',
                };
            }
            $methods = $route->getMethods() ?: ['GET'];
            $routes[$name] = [$router->generate($name, $parameters), array_values(array_intersect($methods, ['GET', 'POST']))];
        }

        return $routes;
    }

    /** The links of the sidebar (both layouts). */
    private function menuLinks(): array
    {
        $crawler = $this->client->request('GET', '/admin');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        return array_values(array_filter($crawler->filter('#main-menu a')->each(static fn (Crawler $a): string => (string) parse_url((string) $a->attr('href'), PHP_URL_PATH)), static fn (string $href): bool => str_starts_with($href, '/admin') && !str_contains($href, 'logout')));
    }

    /** The section tabs (modern) and page tabs of the last page. */
    private function sectionTabs(): array
    {
        return (new Crawler($this->html(), 'http://localhost'))->filter('.admin-tabs a, nav[aria-label] a')->each(static fn (Crawler $a): string => (string) parse_url((string) $a->attr('href'), PHP_URL_PATH));
    }

    private function statusOf(string $url): int
    {
        $this->client->request('GET', $url);
        if ($this->client->getResponse()->isRedirect()) {
            $this->client->followRedirect();
        }

        return $this->client->getResponse()->getStatusCode();
    }

    private function html(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }

    /**
     * The rows an admin action could change (services, panels, inbounds, plans, audit log, idempotency, settings).
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function rows(): array
    {
        $db = $this->em->getConnection();
        $rows = [];
        foreach (['vpn_service', 'vpn_panel', 'vpn_inbound', 'vpn_service_inbound', 'plan', 'admin_audit_log', 'setting', 'inbound_move', 'checkout_idempotency'] as $table) {
            try {
                $rows[$table] = $db->fetchAllAssociative(sprintf('SELECT * FROM %s ORDER BY 1', $table));
            } catch (\Doctrine\DBAL\Exception\TableNotFoundException) {
                continue;
            }
        }

        return $rows;
    }

    /** The fa row of a text (a message template or a button label), made from its shipped default when missing. */
    private function text(string $entity, string $key): int
    {
        $row = $this->em->getRepository($entity)->findOneBy(['key' => $key, 'locale' => 'fa']);
        if (null === $row) {
            $registry = self::getContainer()->get(BotContentRegistry::class);
            if (BotMessageTemplate::class === $entity) {
                $template = $registry->messageTemplates('fa')[$key];
                $row = (new BotMessageTemplate())->setKey($key)->setLocale('fa')->setTitle($template['title'])->setBody($template['body'])
                    ->setCategory($template['category'])->setParseMode('html')->setIsActive(true)->setIsSystem(true);
            } else {
                $button = $registry->buttonLabels('fa')[$key];
                $row = (new BotButtonLabel())->setKey($key)->setLocale('fa')->setLabel($button['label'])->setButtonType($button['buttonType'])
                    ->setCategory($button['category'])->setIsActive(true)->setIsSystem(true);
            }
            $this->em->persist($row);
            $this->em->flush();
        }

        return (int) $row->getId();
    }

    /**
     * @param array<string, string|int> $parameters
     */
    private function trans(string $key, array $parameters = []): string
    {
        return htmlspecialchars(self::getContainer()->get(TranslatorInterface::class)->trans($key, $parameters, 'admin', 'fa'), ENT_QUOTES);
    }

    private function setLayout(string $value): void
    {
        $this->setSetting(AdminUiMode::SETTING, $value, 'string');
        self::getContainer()->get(AdminUiMode::class)->reset();
    }

    private function setSetting(string $key, string $value, string $type): void
    {
        $db = $this->em->getConnection();
        $db->executeStatement('DELETE FROM setting WHERE key_name = ?', [$key]);
        $db->executeStatement('INSERT INTO setting (key_name, value, type, created_at) VALUES (?, ?, ?, NOW())', [$key, $value, $type]);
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
