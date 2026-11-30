<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Entity\AdminUser;
use App\Tests\Support\IntegrationTestCase;
use App\Tests\Support\SpyProductModule;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class ServiceActionsWebTest extends IntegrationTestCase
{
    public function testPermissionsGetCsrfAndIdempotency(): void
    {
        $spy = SpyProductModule::install(self::getContainer());
        $support = (new AdminUser())->setEmail('ad5-support-'.bin2hex(random_bytes(4)).'@example.test')->setPassword('unused')->setRoles([AdminUser::ROLE_SUPPORT]);
        $admin = (new AdminUser())->setEmail('ad5-admin-'.bin2hex(random_bytes(4)).'@example.test')->setPassword('unused')->setRoles([AdminUser::ROLE_SUPER_ADMIN]);
        $this->em->persist($support); $this->em->persist($admin);
        $service = $this->createActiveService($this->createUser(), $this->createTestInbound());
        $this->em->flush();
        $client = new KernelBrowser(self::$kernel); $client->disableReboot();
        $base = '/admin/vpn-service/'.$service->getId().'/action/';
        $client->loginUser($support, 'main');
        foreach (['suspend', 'activate', 'reset_usage', 'extend', 'add_traffic'] as $action) {
            $client->request('GET', $base.$action);
            self::assertSame(403, $client->getResponse()->getStatusCode(), $action);
            $client->request('POST', $base.$action);
            self::assertTrue($client->getResponse()->isForbidden(), $action);
        }
        $client->request('GET', $base.'resend');
        self::assertSame(200, $client->getResponse()->getStatusCode());
        $client->loginUser($admin, 'main');
        foreach (['suspend', 'activate', 'reset_usage', 'extend?amount=7', 'add_traffic?amount=10', 'resend'] as $action) {
            $client->request('GET', $base.$action);
            self::assertSame(200, $client->getResponse()->getStatusCode(), $action);
        }
        self::assertSame([], $spy->methods());
        $client->request('POST', $base.'suspend', ['_key' => str_repeat('a', 32)]);
        self::assertSame(403, $client->getResponse()->getStatusCode());
        $crawler = $client->request('GET', $base.'suspend?modal=1');
        $token = $crawler->filter('input[name="_token"]')->attr('value');
        $key = $crawler->filter('input[name="_key"]')->attr('value');
        $signature = $crawler->filter('input[name="_signature"]')->attr('value');
        $client->request('POST', $base.'suspend', ['_token' => $token, '_key' => $key, '_signature' => $signature]);
        self::assertTrue($client->getResponse()->isRedirect());
        $client->request('POST', $base.'suspend', ['_token' => $token, '_key' => $key, '_signature' => $signature]);
        self::assertTrue($client->getResponse()->isRedirect());
        self::assertSame(['suspend'], $spy->methods());
        $rows = $this->em->getConnection()->fetchAllAssociative("SELECT details FROM admin_audit_log WHERE action = 'service.suspend' AND target_id = ?", [(string) $service->getId()]);
        self::assertCount(1, $rows);
        self::assertSame('done', json_decode((string) $rows[0]['details'], true)['outcome']);
        self::assertSame([], $this->http->requests(), 'Suspend sends no customer message, as in the bot admin path.');
        $crawler = $client->request('GET', $base.'activate?modal=1');
        $client->request('POST', $base.'activate', [
            '_token' => $crawler->filter('input[name="_token"]')->attr('value'),
            '_key' => $crawler->filter('input[name="_key"]')->attr('value'),
            '_signature' => $crawler->filter('input[name="_signature"]')->attr('value'),
        ]);
        self::assertSame(['suspend', 'resume'], $spy->methods());
        self::assertSame([], $this->http->requests(), 'Activate sends no customer message, as in the bot admin path.');
    }
    public function testAmountsAndPanelFailureAreAudited(): void
    {
        $admin = (new AdminUser())->setEmail('ad5-amount-'.bin2hex(random_bytes(4)).'@example.test')->setPassword('unused')->setRoles([AdminUser::ROLE_SUPER_ADMIN]);
        $this->em->persist($admin);
        $service = $this->createActiveService($this->createUser());
        $this->em->flush();
        $client = new KernelBrowser(self::$kernel); $client->disableReboot(); $client->loginUser($admin, 'main');
        $base = '/admin/vpn-service/'.$service->getId().'/action/';
        foreach (['extend' => '۳۰', 'add_traffic' => '۱۰'] as $action => $amount) {
            $crawler = $client->request('GET', $base.$action.'?amount='.urlencode($amount));
            self::assertSame(200, $client->getResponse()->getStatusCode());
            $token = $crawler->filter('input[name="_token"]')->attr('value');
            $key = $crawler->filter('input[name="_key"]')->attr('value');
            $params = ['_token' => $token, '_key' => $key, '_signature' => $crawler->filter('input[name="_signature"]')->attr('value'), 'amount' => $amount];
            $client->request('POST', $base.$action, $params);
            $client->request('POST', $base.$action, $params);
            self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM admin_audit_log WHERE action = ? AND target_id = ?', ['service.'.$action, (string) $service->getId()]));
        }
        $panel = (new \App\Entity\VpnPanel())->setType('sanaei_3xui')->setTitle('Unavailable')->setBaseUrl('https://panel.invalid:2053/secret-path');
        $service = $this->em->find(\App\Entity\VpnService::class, $service->getId());
        self::assertInstanceOf(\App\Entity\VpnService::class, $service);
        $this->em->persist($panel); $service->setPanel($panel); $this->em->flush();
        $before = $this->row('vpn_service', (int) $service->getId());
        $crawler = $client->request('GET', $base.'extend?amount=7');
        $client->request('POST', $base.'extend', ['_token' => $crawler->filter('input[name="_token"]')->attr('value'), '_key' => $crawler->filter('input[name="_key"]')->attr('value'), '_signature' => $crawler->filter('input[name="_signature"]')->attr('value'), 'amount' => '7']);
        $after = $this->row('vpn_service', (int) $service->getId());
        self::assertSame($before['expires_at'], $after['expires_at']);
        $details = $this->em->getConnection()->fetchOne("SELECT details FROM admin_audit_log WHERE action = 'service.extend' AND target_id = ? ORDER BY id DESC LIMIT 1", [(string) $service->getId()]);
        self::assertSame('panel_failed', json_decode((string) $details, true)['outcome']);
    }
    public function testEveryActionRequiresCsrfAndGetDoesNotChangeTheService(): void
    {
        $admin = (new AdminUser())->setEmail('ad5-matrix-'.bin2hex(random_bytes(4)).'@example.test')->setPassword('unused')->setRoles([AdminUser::ROLE_ADMIN]);
        $this->em->persist($admin);
        $service = $this->createActiveService($this->createUser());
        $this->em->flush();
        $before = $this->row('vpn_service', (int) $service->getId());
        $client = new KernelBrowser(self::$kernel); $client->disableReboot(); $client->loginUser($admin, 'main');
        foreach (['suspend', 'activate', 'reset_usage', 'extend', 'add_traffic', 'resend'] as $action) {
            $url = '/admin/vpn-service/'.$service->getId().'/action/'.$action;
            $client->request('GET', $url.('?'.(in_array($action, ['extend', 'add_traffic'], true) ? 'amount=7' : 'modal=1')));
            self::assertSame(200, $client->getResponse()->getStatusCode(), $action);
            $client->request('POST', $url, ['amount' => '7']);
            self::assertSame(403, $client->getResponse()->getStatusCode(), $action);
        }
        self::assertSame($before, $this->row('vpn_service', (int) $service->getId()));
        self::assertSame([], $this->http->requests());
    }
    public function testEachActionIsAuditedOnceOnDoublePost(): void
    {
        $admin = (new AdminUser())->setEmail('ad5-once-'.bin2hex(random_bytes(4)).'@example.test')->setPassword('unused')->setRoles([AdminUser::ROLE_SUPER_ADMIN]);
        $this->em->persist($admin); $this->em->flush();
        $client = new KernelBrowser(self::$kernel); $client->disableReboot(); $client->loginUser($admin, 'main');
        foreach (['suspend', 'activate', 'reset_usage', 'extend', 'add_traffic', 'resend'] as $action) {
            $service = $this->createActiveService($this->createUser());
            if ('activate' === $action) { $service->setStatus('suspended'); }
            $this->em->flush();
            $id = (int) $service->getId();
            $url = '/admin/vpn-service/'.$id.'/action/'.$action;
            $amountAction = in_array($action, ['extend', 'add_traffic'], true);
            $crawler = $client->request('GET', $url.($amountAction ? '?amount=7' : ''));
            $params = [
                '_token' => $crawler->filter('input[name="_token"]')->attr('value'),
                '_key' => $crawler->filter('input[name="_key"]')->attr('value'),
                '_signature' => $crawler->filter('input[name="_signature"]')->attr('value'),
            ];
            if ($amountAction) { $params['amount'] = '7'; }
            $client->request('POST', $url, $params);
            self::assertTrue($client->getResponse()->isRedirect(), $action);
            $client->request('POST', $url, $params);
            self::assertTrue($client->getResponse()->isRedirect(), $action);
            $rows = $this->em->getConnection()->fetchAllAssociative('SELECT details FROM admin_audit_log WHERE action = ? AND target_id = ?', ['service.'.$action, (string) $id]);
            self::assertCount(1, $rows, $action);
            $details = json_decode((string) $rows[0]['details'], true);
            self::assertArrayHasKey('outcome', $details);
            self::assertSame('web', $details['source']);
        }
    }
    public function testThrownActionIsRedactedInLogAndAudited(): void
    {
        $module = $this->createMock(\App\Module\Domain\ProductModuleInterface::class);
        $module->method('type')->willReturn('vpn');
        $module->method('suspend')->willThrowException(new \RuntimeException('panel failed password=private-password https://example.test/s/private-subscription-token'));
        self::getContainer()->set(\App\Module\Application\ProductModuleRegistry::class, new \App\Module\Application\ProductModuleRegistry([$module]));
        $admin = (new AdminUser())->setEmail('ad5-throw-'.bin2hex(random_bytes(4)).'@example.test')->setPassword('unused')->setRoles([AdminUser::ROLE_SUPER_ADMIN]);
        $this->em->persist($admin);
        $service = $this->createActiveService($this->createUser());
        $this->em->flush();
        $id = (int) $service->getId();
        $client = new KernelBrowser(self::$kernel); $client->disableReboot(); $client->loginUser($admin, 'main');
        $url = '/admin/vpn-service/'.$id.'/action/suspend';
        $crawler = $client->request('GET', $url);
        $params = [
            '_token' => $crawler->filter('input[name="_token"]')->attr('value'),
            '_key' => $crawler->filter('input[name="_key"]')->attr('value'),
            '_signature' => $crawler->filter('input[name="_signature"]')->attr('value'),
        ];
        $log = tempnam(sys_get_temp_dir(), 'ad5-log-');
        self::assertIsString($log);
        $previous = ini_get('error_log');
        ini_set('error_log', $log);
        try {
            $client->request('POST', $url, $params);
            self::assertTrue($client->getResponse()->isRedirect());
            $text = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }
        self::assertStringContainsString('class=RuntimeException', $text);
        self::assertStringContainsString('service_id='.$id, $text);
        self::assertStringContainsString('action=suspend', $text);
        self::assertStringContainsString('admin_id='.$admin->getId(), $text);
        self::assertStringContainsString('panel failed', $text);
        self::assertStringNotContainsString('private-password', $text);
        self::assertStringNotContainsString('private-subscription-token', $text);
        self::assertStringNotContainsString('https://example.test/s/', $text);
        $details = $this->em->getConnection()->fetchOne("SELECT details FROM admin_audit_log WHERE action = 'service.suspend' AND target_id = ? ORDER BY id DESC LIMIT 1", [(string) $id]);
        self::assertIsString($details);
        $data = json_decode($details, true);
        self::assertSame('panel_failed', $data['outcome']);
        self::assertSame('RuntimeException', $data['error']);
        self::assertStringNotContainsString('private-password', $details);
        self::assertStringNotContainsString('private-subscription-token', $details);
    }
}
