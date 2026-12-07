<?php

declare(strict_types=1);

namespace App\Tests\Module;

use App\Entity\AppDownload;
use App\Entity\TrialPlan;
use App\Tests\Support\BotAdminTestTrait;
use App\Tests\Support\CustomerViewFixtures;
use App\Tests\Support\CustomerViewSnapshot;
use App\Tests\Support\GuideClientAppFixtures;
use App\Tests\Support\IntegrationTestCase;
use App\Tests\Support\MiniAppTestTrait;

/**
 * PM3b-3b: the customer surfaces that the vpn module's entries live on, recorded with everything enabled (today's
 * production) before the module gating was added, so the gating is proven to change none of them while the module and
 * its drivers are on: the bot's /start (main reply keyboard) and downloads answer, and the Mini App's bottom
 * navigation, home (with and without a service), apps and help pages. The service, services and subscription views
 * already have their own golden files (MiniAppCustomerViewSnapshotTest, CustomerViewBotSnapshotTest,
 * SubscriptionPageSnapshotTest).
 */
final class CustomerSurfacesSnapshotTest extends IntegrationTestCase
{
    use BotAdminTestTrait;
    use CustomerViewFixtures;
    use GuideClientAppFixtures;
    use MiniAppTestTrait;

    private const LOCALES = ['fa' => '', 'en' => '?lang=en'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerView();
        $this->em->getConnection()->executeStatement('DELETE FROM trial_plan');
        $trial = (new TrialPlan())->setTitle('Trial 1 day')->setIsActive(true)->setDurationDays(1)->setTrafficGb(1)->setInbound($this->viewInbound)->setMaxClaimsPerUser(1);
        $this->em->persist($trial);
        $app = $this->addClientApp('Hiddify', ['android', 'ios'], 1, 'https://play.example.com/hiddify');
        $download = $this->addDownload($app, 'android', 'https://dl.example.com/hiddify.apk');
        $this->opaque['/d/'.$download->getId()] = '/d/DOWNLOAD';
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $this->restoreClientApps();
        if (isset($this->em) && $this->em->isOpen()) {
            $this->em->getConnection()->executeStatement('DELETE FROM trial_plan');
        }
        $this->tearDownCustomerView();
        parent::tearDown();
    }

    public function testTheBotsMainMenuAndDownloads(): void
    {
        $this->stateService('active');
        $this->http->reset();

        $this->sendText(self::VIEW_CUSTOMER, '/start');
        $this->sendText(self::VIEW_CUSTOMER, $this->botButton('button.main.downloads'));

        CustomerViewSnapshot::assertTranscript('surfaces-bot-start-downloads', $this->transcript(), $this->now, $this->serviceNames);
    }

    public function testTheMiniAppsNavigationHomeAppsAndHelp(): void
    {
        $this->stateService('active');
        $this->startMiniAppClient();
        // A customer without a service: the home's "get a service" links.
        $this->snapshotPages('surfaces-home-empty', '/app/view/home', $this->authenticate('7399', 'Nima'));

        $session = $this->authenticate(self::VIEW_CUSTOMER, 'Sara');
        $this->snapshotPages('surfaces-nav', '/app/view/nav', $session);
        $this->snapshotPages('surfaces-home', '/app/view/home', $session);
        $this->snapshotPages('surfaces-apps', '/app/view/apps', $session, 'platform=android');
        $this->snapshotPages('surfaces-help', '/app/view/help', $session, 'platform=android');
    }

    /**
     * @param array{token: string, csrf: string} $session
     */
    private function snapshotPages(string $name, string $path, array $session, string $query = ''): void
    {
        foreach (self::LOCALES as $locale => $lang) {
            $url = $path.('' === $query ? $lang : '?'.$query.('' === $lang ? '' : '&lang=en'));
            $html = $this->appGet($url, $session);
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $url);
            CustomerViewSnapshot::assertMatches('MiniApp', $name.'.'.$locale.'.html', CustomerViewSnapshot::normalize($html, $this->now, $this->opaque, $this->serviceNames, $this->expiries()));
        }
    }
}
