<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Entity\AdminUser;
use App\Tests\Support\IntegrationTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class ModernServicesTest extends IntegrationTestCase
{
    public function testListAndPanelForSupportAndAdmin(): void
    {
        $this->em->getConnection()->executeStatement("DELETE FROM setting WHERE key_name = 'admin.ui.layout'");
        $this->em->getConnection()->executeStatement("INSERT INTO setting (key_name, value, type, created_at) VALUES ('admin.ui.layout', 'modern', 'string', NOW())");
        $this->em->getConnection()->executeStatement("DELETE FROM admin_user WHERE email IN ('ad4-support@example.test', 'ad4-admin@example.test')");
        $support = (new AdminUser())->setEmail('ad4-support@example.test')->setPassword('unused')->setRoles([AdminUser::ROLE_SUPPORT])->setIsActive(true);
        $admin = (new AdminUser())->setEmail('ad4-admin@example.test')->setPassword('unused')->setRoles([AdminUser::ROLE_SUPER_ADMIN])->setIsActive(true);
        $this->em->persist($support); $this->em->persist($admin);
        $service = $this->createActiveService($this->createUser('899002'))->setSubscriptionUrl('https://example.com/sub/example');
        $this->em->flush();
        $client = new KernelBrowser(self::$kernel); $client->disableReboot();
        $client->loginUser($support, 'main');
        $client->request('GET', '/admin/vpn-service');
        if (getenv('AD4_CAPTURE')) { file_put_contents(sys_get_temp_dir().'/ad4-list.html', (string) $client->getResponse()->getContent()); }
        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertStringContainsString('/admin/vpn-service/'.$service->getId().'"', (string) $client->getResponse()->getContent());
        $client->request('GET', '/admin/vpn-service/'.$service->getId().'/panel');
        self::assertSame(200, $client->getResponse()->getStatusCode());
        $html = (string) $client->getResponse()->getContent();
        if (getenv('AD4_CAPTURE')) { file_put_contents(sys_get_temp_dir().'/ad4-support.html', $html); }
        self::assertStringNotContainsString('example.com/sub/example', $html);
        self::assertStringContainsString('/action/resend', $html);
        self::assertStringNotContainsString('/action/suspend', $html);
        self::assertSame(1, substr_count($html, '<a '));
        self::assertStringNotContainsString('<img ', $html);
        self::assertStringNotContainsString('data-ad4-more', $html);
        self::assertStringNotContainsString('data-ad4-danger', $html);
        $client->loginUser($admin, 'main');
        $client->request('GET', '/admin/vpn-service/'.$service->getId().'/panel');
        self::assertSame(200, $client->getResponse()->getStatusCode());
        if (getenv('AD4_CAPTURE')) { file_put_contents(sys_get_temp_dir().'/ad4-admin.html', (string) $client->getResponse()->getContent()); }
        self::assertStringContainsString('data-ad4-more', (string) $client->getResponse()->getContent());
        self::assertStringContainsString('example.com/sub/example', (string) $client->getResponse()->getContent());
        self::assertStringContainsString('data:image/svg+xml;base64,', (string) $client->getResponse()->getContent());
    }

    public function testInvalidAccessLinkDoesNotWriteOrNotify(): void
    {
        $db = $this->em->getConnection();
        $db->executeStatement("DELETE FROM setting WHERE key_name = 'admin.ui.layout'");
        $db->executeStatement("INSERT INTO setting (key_name, value, type, created_at) VALUES ('admin.ui.layout', 'modern', 'string', NOW())");
        $db->executeStatement("DELETE FROM admin_user WHERE email = 'ad4-readonly@example.test'");
        $admin = (new AdminUser())->setEmail('ad4-readonly@example.test')->setPassword('unused')->setRoles([AdminUser::ROLE_SUPER_ADMIN])->setIsActive(true);
        $this->em->persist($admin);
        $service = $this->createActiveService($this->createUser('899005'))->setSubscriptionUrl('http://127.0.0.1/private');
        $this->em->flush();
        $client = new KernelBrowser(self::$kernel); $client->disableReboot(); $client->loginUser($admin, 'main');
        $client->request('GET', '/admin/vpn-service/'.$service->getId().'/panel');
        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('127.0.0.1/private', (string) $client->getResponse()->getContent());
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM service_notification_log WHERE service_id = ?', [$service->getId()]));
        self::assertSame([], $this->http->requests());
    }
    public function testPanelRequiresServicesView(): void
    {
        $db = $this->em->getConnection();
        $db->executeStatement("DELETE FROM setting WHERE key_name = 'admin.ui.layout'");
        $db->executeStatement("INSERT INTO setting (key_name, value, type, created_at) VALUES ('admin.ui.layout', 'modern', 'string', NOW())");
        $db->executeStatement("DELETE FROM admin_user WHERE email = 'ad4-no-permission@example.test'");
        $admin = (new AdminUser())->setEmail('ad4-no-permission@example.test')->setPassword('unused')->setRoles([AdminUser::ROLE_ADMIN])->setIsActive(true);
        $this->em->persist($admin); $this->em->flush();
        $db->executeStatement('UPDATE admin_user SET roles = ? WHERE id = ?', ['["ROLE_NONE"]', $admin->getId()]);
        $this->em->refresh($admin);
        $service = $this->createActiveService($this->createUser('899004'));
        $client = new KernelBrowser(self::$kernel); $client->disableReboot(); $client->loginUser($admin, 'main');
        $client->request('GET', '/admin/vpn-service/'.$service->getId().'/panel');
        self::assertSame(403, $client->getResponse()->getStatusCode());
    }
    public function testTabsFiltersAndQueryBudget(): void
    {
        $db = $this->em->getConnection();
        $db->executeStatement("DELETE FROM setting WHERE key_name = 'admin.ui.layout'");
        $db->executeStatement("INSERT INTO setting (key_name, value, type, created_at) VALUES ('admin.ui.layout', 'modern', 'string', NOW())");
        $db->executeStatement("DELETE FROM admin_user WHERE email = 'ad4-query@example.test'");
        $admin = (new AdminUser())->setEmail('ad4-query@example.test')->setPassword('unused')->setRoles([AdminUser::ROLE_SUPER_ADMIN])->setIsActive(true);
        $this->em->persist($admin);
        $user = $this->createUser('899003');
        $user->setName('Unique Query Customer');
        $user->getTelegramAccount()->setUsername('uniquequery');
        $inbound = $this->createTestInbound(); $otherInbound = $this->createTestInbound();
        $plan = $this->createPlan(1000, $inbound); $otherPlan = $this->createPlan(2000, $otherInbound);
        $reseller = new \App\Entity\Reseller($user); $this->em->persist($reseller);
        $one = $this->createActiveService($user, $inbound)->setOrder($this->createOrder($user, $plan))->setSoldByReseller($reseller)->setExpiresAt(new \DateTimeImmutable('+2 days'));
        $two = $this->createActiveService($user, $otherInbound)->setOrder($this->createOrder($user, $otherPlan))->setStatus('expired');
        $this->em->persist(new \App\Entity\VpnServiceInbound($one, $inbound, new \DateTimeImmutable()));
        $three = $this->createActiveService($user, $inbound)->setOrder($this->createOrder($user, $plan))->setStatus('provisioning_failed');
        $four = $this->createActiveService($user, $inbound)->setOrder($this->createOrder($user, $plan))->setStatus('suspended');
        $run = new \App\Entity\InboundMoveRun($plan, 'primary', $inbound, [], 0, false, null, new \DateTimeImmutable());
        $this->em->persist($run);
        $move = new \App\Entity\ServiceInboundMove($run, $four, $inbound, $inbound, new \DateTimeImmutable());
        $move->setState('failed', new \DateTimeImmutable()); $this->em->persist($move);
        $this->em->flush();
        $client = new KernelBrowser(self::$kernel); $client->disableReboot(); $client->loginUser($admin, 'main');
        $counter = self::getContainer()->get(\App\Tests\Support\QueryCounter::class);
        $counter->start(); $client->request('GET', '/admin/vpn-service');
        if (getenv('AD4_CAPTURE')) { file_put_contents(sys_get_temp_dir().'/ad4-list.html', (string) $client->getResponse()->getContent()); } $count = $counter->stop();
        self::assertSame(200, $client->getResponse()->getStatusCode());
        if (getenv('AD4_CAPTURE')) { file_put_contents(sys_get_temp_dir().'/ad4-query-count.txt', (string) $count); }
        self::assertLessThanOrEqual(25, $count, 'Full services index query budget');
        foreach ([
            '?tab=active' => [$one->getId()],
            '?tab=expired' => [$two->getId()],
            '?tab=expiring' => [$one->getId()],
            '?tab=suspended' => [$four->getId()],
            '?tab=needs_attention' => [$one->getId(), $three->getId(), $four->getId()],
            '?plan='.$plan->getId() => [$one->getId(), $three->getId(), $four->getId()],
            '?panel='.$otherInbound->getPanel()->getId() => [$two->getId()],
            '?reseller='.$reseller->getId() => [$one->getId()],
            '?query='.$one->getId() => [$one->getId()],
            '?query=uniquequery' => [$one->getId(), $two->getId(), $three->getId(), $four->getId()],
        ] as $query => $expected) {
            $crawler = $client->request('GET', '/admin/vpn-service'.$query);
            self::assertSame(200, $client->getResponse()->getStatusCode(), $query);
            $ids = $crawler->filter('tr[data-id]')->each(static fn ($node): int => (int) $node->attr('data-id'));
            sort($ids); sort($expected);
            self::assertSame($expected, $ids, $query);
        }
        $user = $this->em->find(\App\Entity\User::class, $user->getId());
        $inbound = $this->em->find(\App\Entity\VpnInbound::class, $inbound->getId());
        $plan = $this->em->find(\App\Entity\Plan::class, $plan->getId());
        self::assertInstanceOf(\App\Entity\User::class, $user);
        self::assertInstanceOf(\App\Entity\VpnInbound::class, $inbound);
        self::assertInstanceOf(\App\Entity\Plan::class, $plan);
        for ($i = 0; $i < 25; ++$i) {
            $this->createActiveService($user, $inbound)->setOrder($this->createOrder($user, $plan));
        }
        $this->em->flush();
        $counter->start(); $client->request('GET', '/admin/vpn-service'); $largerCount = $counter->stop();
        self::assertSame(200, $client->getResponse()->getStatusCode());
        if (getenv('AD4_CAPTURE')) { file_put_contents(sys_get_temp_dir().'/ad4-full-query-count.txt', (string) $largerCount); }
        self::assertLessThanOrEqual(25, $largerCount, 'Index query budget with a full page');
    }
    protected function tearDown(): void
    {
        $this->em->getConnection()->executeStatement("DELETE FROM setting WHERE key_name = 'admin.ui.layout'");
        parent::tearDown();
    }
}
