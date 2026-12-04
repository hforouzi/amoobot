<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Entity\AdminUser;
use App\Tests\Support\IntegrationTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class ClassicServicesSnapshotTest extends IntegrationTestCase
{
    public function testClassicServicesIndexAndDetail(): void
    {
        $this->em->getConnection()->executeStatement("DELETE FROM setting WHERE key_name = 'admin.ui.layout'");
        $this->em->getConnection()->executeStatement("DELETE FROM admin_user WHERE email = ?", ["ad4-snapshot@example.test"]);
        $admin = (new AdminUser())->setEmail('ad4-snapshot@example.test')->setPassword('unused')->setRoles([AdminUser::ROLE_SUPER_ADMIN])->setIsActive(true);
        $this->em->persist($admin);
        $service = $this->createActiveService($this->createUser('899001'));
        $this->em->flush();
        $client = new KernelBrowser(self::$kernel);
        $client->disableReboot();
        $client->loginUser($admin, 'main');
        foreach (['index' => '/admin/vpn-service', 'detail' => '/admin/vpn-service/'.$service->getId()] as $name => $path) {
            $client->request('GET', $path);
            self::assertSame(200, $client->getResponse()->getStatusCode());
            $html = (string) $client->getResponse()->getContent();
            $html = (string) preg_replace("~/admin/customer/[0-9]+~", "/admin/customer/USER_ID", $html);
            $parts = preg_split('~(<svg\b.*?</svg>)~s', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
            $html = implode('', array_map(static fn (string $part): string => str_starts_with($part, '<svg') ? $part : str_replace((string) $service->getId(), 'SERVICE_ID', $part), $parts ?: []));
            $html = (string) preg_replace('/(name="(?:[^\"]*token[^\"]*)"[^>]*value=")[^"]*/i', '$1TOKEN', $html);
            $html = (string) preg_replace('~([?&]token=)[^"&]+~', '$1TOKEN', $html);
            $html = (string) preg_replace('~ea_form_fieldset_[A-Z0-9]+~', 'ea_form_fieldset_RANDOM', $html);
            $html = (string) preg_replace('~http://localhost/s/[A-Za-z0-9_-]+~', 'http://localhost/s/TOKEN', $html);
            $html = (string) preg_replace('~<time\b[^>]*>.*?</time>~s', '<time>DATE</time>', $html);
            // The fixture service expires "now + 20 days": mask the absolute date, keep the stable "20 days left".
            $html = (string) preg_replace('~(<span class="admin-expiry"><bdi>)\d{4}-\d{2}-\d{2}(</bdi>)~', '$1DATE$2', $html);
            $file = __DIR__.'/fixtures/classic-services-'.$name.'.html';
            if ('1' === getenv('UPDATE_AD4_SNAPSHOTS')) {
                file_put_contents($file, base64_encode($html)."\n");
            }
            self::assertFileExists($file);
            self::assertSame(str_replace("\r\n", "\n", (string) base64_decode(trim((string) file_get_contents($file)), true)), str_replace("\r\n", "\n", $html));
        }
    }
}
