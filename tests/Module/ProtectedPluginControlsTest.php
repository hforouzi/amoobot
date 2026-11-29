<?php

declare(strict_types=1);

namespace App\Tests\Module;

use App\Entity\AdminUser;
use App\Entity\Plugin;
use App\Entity\VpnPanel;
use App\Entity\VpnService;
use App\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Translation\TranslatableMessage;

final class ProtectedPluginControlsTest extends IntegrationTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->em->getConnection();
        $db->executeStatement('DELETE FROM admin_audit_log');
        $db->executeStatement('DELETE FROM admin_user');
        $db->executeStatement('DELETE FROM plugin');
        $panel = (new VpnPanel())->setType('sanaei_3xui')->setTitle('Panel');
        $service = (new VpnService())->setUser($this->createUser())->setPanel($panel);
        $this->em->persist($panel);
        $this->em->persist($service);
        $this->em->flush();
        $admin = (new AdminUser())->setEmail('pm3b@example.test')->setPassword('unused')->setRoles([AdminUser::ROLE_SUPER_ADMIN])->setIsActive(true);
        $this->em->persist($admin);
        $this->em->flush();
        $this->client = new KernelBrowser(self::$kernel);
        $this->client->disableReboot();
        $this->client->loginUser($admin, 'main');
    }

    protected function tearDown(): void
    {
        if (isset($this->em) && $this->em->isOpen()) {
            $db = $this->em->getConnection();
            $db->executeStatement('DELETE FROM plugin');
            DriverPackageTest::seedCoreRows($db);
        }
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string}> */
    public static function protectedRows(): iterable
    {
        yield 'module' => ['vpn', Plugin::TYPE_PRODUCT_MODULE];
        yield 'driver' => ['sanaei_3xui', Plugin::TYPE_VPN_DRIVER];
    }

    #[DataProvider('protectedRows')]
    public function testWebConfirmationAndAudit(string $code, string $type): void
    {
        $plugin = $this->plugin($code, $type);
        $url = '/admin/plugins/'.$plugin->getId().'/disable';
        $page = $this->client->request('GET', $url);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('1', $page->filter('[data-action-confirm]')->text());
        $values = $page->filter('[data-action-confirm] form')->form()->getPhpValues();
        $this->client->request('POST', $url, ['confirmName' => '99'] + $values);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(Plugin::STATUS_ENABLED, $plugin->getStatus());
        self::assertSame(Plugin::STATUS_ENABLED, $this->em->getConnection()->fetchOne('SELECT status FROM plugin WHERE id = ?', [$plugin->getId()]));
        $this->client->request('POST', $url, ['confirmName' => '1'] + $values);
        $this->assertDisabledAfterWebPost($plugin);
        $audit = $this->em->getConnection()->fetchAssociative("SELECT * FROM admin_audit_log WHERE action = 'plugin.state_change' ORDER BY id DESC LIMIT 1");
        self::assertIsArray($audit);
        self::assertSame('web', $audit['source']);
        self::assertStringContainsString('disabled', (string) $audit['details']);
        $action = $this->em->getConnection()->fetchAssociative("SELECT * FROM admin_audit_log WHERE action = 'plugin.disable' ORDER BY id DESC LIMIT 1");
        self::assertIsArray($action);
        self::assertSame('web', $action['source']);
    }

    #[DataProvider('protectedRows')]
    public function testCliRequiresForceAndAuditsEnable(string $code, string $type): void
    {
        $plugin = $this->plugin($code, $type);
        $application = new Application(self::$kernel);
        $disable = new CommandTester($application->find('app:plugin:disable'));
        self::assertSame(1, $disable->execute(['code' => $code]));
        self::assertStringContainsString('1 active services', $disable->getDisplay());
        self::assertSame(Plugin::STATUS_ENABLED, $plugin->getStatus());
        self::assertSame(0, $disable->execute(['code' => $code, '--force' => true]));
        $enable = new CommandTester($application->find('app:plugin:enable'));
        self::assertSame(0, $enable->execute(['code' => $code]));
        self::assertSame(Plugin::STATUS_ENABLED, $plugin->getStatus());
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM admin_audit_log WHERE action = 'plugin.state_change'"));
    }

    public function testOnlyModuleNeedsConfirmationEvenWithNoActiveRows(): void
    {
        $this->em->getConnection()->executeStatement('DELETE FROM vpn_service');
        $plugin = $this->plugin('vpn', Plugin::TYPE_PRODUCT_MODULE);
        $url = '/admin/plugins/'.$plugin->getId().'/disable';
        $page = $this->client->request('GET', $url);
        $values = $page->filter('[data-action-confirm] form')->form()->getPhpValues();
        $this->client->request('POST', $url, ['confirmName' => '1'] + $values);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(Plugin::STATUS_ENABLED, $plugin->getStatus());
        self::assertSame(Plugin::STATUS_ENABLED, $this->em->getConnection()->fetchOne('SELECT status FROM plugin WHERE id = ?', [$plugin->getId()]));
        $this->client->request('POST', $url, ['confirmName' => '0'] + $values);
        $this->assertDisabledAfterWebPost($plugin);
    }

    public function testChangedCountRequiresFreshConfirmation(): void
    {
        $plugin = $this->plugin('vpn', Plugin::TYPE_PRODUCT_MODULE);
        $url = '/admin/plugins/'.$plugin->getId().'/disable';
        $page = $this->client->request('GET', $url);
        $values = $page->filter('[data-action-confirm] form')->form()->getPhpValues();
        $this->createPlan();
        $this->client->request('POST', $url, ['confirmName' => '1'] + $values);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(Plugin::STATUS_ENABLED, $plugin->getStatus());
        self::assertSame(Plugin::STATUS_ENABLED, $this->em->getConnection()->fetchOne('SELECT status FROM plugin WHERE id = ?', [$plugin->getId()]));
        $this->client->request('POST', $url, ['confirmName' => '2'] + $values);
        $this->assertDisabledAfterWebPost($plugin);
    }

    private function assertDisabledAfterWebPost(Plugin $plugin): void
    {
        self::assertTrue($this->client->getResponse()->isRedirect('http://localhost/admin/plugin'));
        $session = $this->client->getRequest()->getSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);
        $messages = $session->getFlashBag()->peek('success');
        self::assertCount(1, $messages);
        self::assertInstanceOf(TranslatableMessage::class, $messages[0]);
        self::assertSame('flash.plugin.disabled', $messages[0]->getMessage());
        $id = $plugin->getId();
        self::assertSame(Plugin::STATUS_DISABLED, $this->em->getConnection()->fetchOne('SELECT status FROM plugin WHERE id = ?', [$id]));
        // The browser resets Doctrine between requests, detaching the original test entity.
        $this->em->clear();
        $fresh = $this->em->find(Plugin::class, $id);
        self::assertInstanceOf(Plugin::class, $fresh);
        self::assertSame(Plugin::STATUS_DISABLED, $fresh->getStatus());
    }

    private function plugin(string $code, string $type): Plugin
    {
        $plugin = (new Plugin())->setCode($code)->setType($type)->setSource(Plugin::SOURCE_CORE)->setStatus(Plugin::STATUS_ENABLED);
        $this->em->persist($plugin);
        $this->em->flush();

        return $plugin;
    }
}
