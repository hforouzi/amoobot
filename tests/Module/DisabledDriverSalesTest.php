<?php

declare(strict_types=1);

namespace App\Tests\Module;

use App\Entity\Order;
use App\Entity\OrderDraft;
use App\Entity\Plan;
use App\Entity\Plugin;
use App\Entity\Reseller;
use App\Entity\StorePaymentMethod;
use App\Entity\TrialPlan;
use App\Entity\User;
use App\Entity\VpnInbound;
use App\Entity\VpnPanel;
use App\Entity\VpnService;
use App\MiniApp\Checkout\CheckoutFailure;
use App\MiniApp\Checkout\MiniAppCheckout;
use App\Module\Application\ModuleState;
use App\Payment\Application\Settlement\SettlementOutcome;
use App\Provisioning\Domain\SanaeiIntegrationMode;
use App\Reseller\Domain\ResellerException;
use App\Shop\Application\Checkout\NewServiceCheckout;
use App\Shop\Application\Checkout\PaymentStart;
use App\Shop\Application\Checkout\PaymentStarter;
use App\Shop\Application\Checkout\PlanCatalog;
use App\Shop\Application\Checkout\TrialCheckout;
use App\Shop\Application\TrialClaimResult;
use App\Shop\Domain\OrderStatus;
use App\Shop\Domain\OrderType;
use App\Tests\Support\BotAdminTestTrait;
use App\Tests\Support\Fake3xui\Fake3xuiPanel;
use App\Tests\Support\IntegrationTestCase;
use App\Tests\Support\MiniAppTestTrait;
use App\Tests\Support\ResellerFixtures;
use App\Wallet\Application\WalletPayment;
use App\Wallet\Domain\WalletException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PM3b-3a (docs/design/product-modules.md 4.6): while the sanaei_3xui driver, or the vpn module, is disabled, nothing is
 * sold on the (fake modern 3x-ui) panel. Its plan is absent from the bot's, the Mini App's and the resellers' lists, its
 * trial plan from the trial lists; buying it (draft confirmation, gateway / card payment start, wallet payment, reseller
 * purchase, trial claim) and renewing or adding traffic to a service on it (bot, Mini App, reseller, payment of an order
 * created before) are refused before any payment: no Payment row, no wallet ledger entry, no new order, no request to
 * the panel. The plan on an open panel (the test driver) is still sold while only the driver is disabled; enabled
 * again, everything is sold as before.
 */
final class DisabledDriverSalesTest extends IntegrationTestCase
{
    use BotAdminTestTrait;
    use MiniAppTestTrait;
    use ResellerFixtures;

    private const CODES = ['vpn' => Plugin::TYPE_PRODUCT_MODULE, 'sanaei_3xui' => Plugin::TYPE_VPN_DRIVER];
    private const RENEW_TEXT = 'امکان تمدید این سرویس وجود ندارد.';
    private const ADD_TRAFFIC_TEXT = 'امکان خرید حجم اضافه برای این سرویس وجود ندارد.';

    /** @var list<array<string, mixed>> the plugin rows as they were before the test */
    private array $pluginRows = [];
    private Fake3xuiPanel $fake;
    private VpnInbound $closedInbound;
    private Plan $closed;
    private TrialPlan $closedTrial;
    private TrialPlan $openTrial;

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
        $this->setUpReseller();
        $this->setting('traffic_addon.price_per_gb', '3000');
        $this->fake = new Fake3xuiPanel();
        $this->http->on('panel.example.test', $this->fake);
        $panel = (new VpnPanel())->setType('sanaei_3xui')->setTitle('DE-1')->setBaseUrl(Fake3xuiPanel::ORIGIN.'/secret/')->setPlainApiToken(Fake3xuiPanel::TOKEN)
            ->recordProbe(SanaeiIntegrationMode::MODERN, 'ok', new \DateTimeImmutable());
        $this->closedInbound = (new VpnInbound())->setPanel($panel)->setRemoteInboundId('1')->setTitle('reality')->setProtocol('vless');
        $this->em->persist($panel);
        $this->em->persist($this->closedInbound);
        $this->em->flush();
        $this->closed = $this->createPlan(200000, $this->closedInbound)->setTitle('Closed');
        $this->closedTrial = $this->trial('closed trial', $this->closedInbound, 1);
        $this->openTrial = $this->trial('open trial', $this->inbound, 2);
        $this->em->flush();
        $this->switchTo(Plugin::STATUS_ENABLED);
    }

    protected function tearDown(): void
    {
        $db = $this->em->getConnection();
        $db->executeStatement('DELETE FROM trial_claim');
        $db->executeStatement('DELETE FROM trial_plan');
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
    public function testTheListsLeaveOutThePlanAndTheTrialOnTheClosedPanel(string $code): void
    {
        $closedId = (int) $this->closed->getId();
        $openId = (int) $this->plan->getId();
        self::assertSame([$openId, $closedId], $this->catalogIds(), 'everything enabled: both sold');

        $this->switchTo(Plugin::STATUS_DISABLED, $code);
        $open = 'sanaei_3xui' === $code ? [$openId] : [];

        self::assertSame($open, $this->catalogIds(), 'bot and Mini App lists (PlanCatalog::forSale)');
        self::assertNull(self::getContainer()->get(PlanCatalog::class)->findForSale($closedId));
        self::assertSame([] !== $open, null !== self::getContainer()->get(PlanCatalog::class)->findForSale($openId), 'the open panel\'s plan');

        $this->http->reset();
        $this->pressButton(self::CUSTOMER, 'buy_service');
        $markup = $this->botMarkup();
        self::assertStringNotContainsString('select_plan:'.$closedId.'"', $markup, 'bot plan list');
        if ([] !== $open) {
            self::assertStringContainsString('select_plan:'.$openId.'"', $markup);
        } else {
            self::assertTrue($this->sentTextContains($this->botText('plan.list_empty')), 'bot: no plan on sale');
        }

        $this->startMiniAppClient();
        $html = $this->appGet('/app/view/shop', $this->authenticate(self::CUSTOMER));
        self::assertStringNotContainsString('/app/view/shop/plans/'.$closedId.'"', $html, 'Mini App plan list');
        self::assertSame([] !== $open, str_contains($html, '/app/view/shop/plans/'.$openId.'"'));

        $offers = array_map(static fn (array $o): ?int => $o['plan']->getId(), $this->checkout()->newServiceOffers($this->user)['offers']);
        self::assertSame($open, $offers, 'reseller offers');

        $trials = array_map(static fn (TrialPlan $t): ?int => $t->getId(), self::getContainer()->get(TrialCheckout::class)->activePlans());
        self::assertSame([] !== $open ? [$this->openTrial->getId()] : [], $trials, 'trial lists (bot, Mini App)');

        self::assertSame([], $this->fake->requestLines(), 'nothing sent to the panel');

        $this->switchTo(Plugin::STATUS_ENABLED);
        self::assertSame([$openId, $closedId], $this->catalogIds(), 'enabled again: sold again');
        self::assertCount(2, self::getContainer()->get(TrialCheckout::class)->activePlans());
    }

    #[DataProvider('disabled')]
    public function testEveryNewPurchaseOfThePlanIsRefusedBeforePayment(string $code): void
    {
        $closedId = (int) $this->closed->getId();
        $draft = self::getContainer()->get(NewServiceCheckout::class)->startDraft($this->user, $this->closed, 'test', false)
            ->setFinalUsername('closed1')->setCalculatedAmount(200000)->setFinalAmount(200000);
        $this->em->flush();
        $order = $this->createOrder($this->user, $this->closed, amount: 200000);
        [, , , $confirmation] = $this->checkout()->quoteNewService($this->user, $closedId);
        $this->fund(1000000);
        $this->switchTo(Plugin::STATUS_DISABLED, $code);
        $before = $this->ledger();
        $draft = $this->em->find(OrderDraft::class, $draft->getId()) ?? self::fail('draft');
        $order = $this->em->find(Order::class, $order->getId()) ?? self::fail('order');

        try {
            self::getContainer()->get(MiniAppCheckout::class)->plan($closedId);
            self::fail('the Mini App checkout took a plan on a closed panel');
        } catch (CheckoutFailure $e) {
            self::assertSame('plan_unavailable', $e->error);
        }
        self::assertNull(self::getContainer()->get(NewServiceCheckout::class)->createOrderFromDraft($draft), 'draft confirmation');
        self::assertSame(PaymentStart::KIND_PLAN_INACTIVE, self::getContainer()->get(PaymentStarter::class)->start($order, $this->card())->kind, 'gateway / card payment start');
        $this->assertWalletRefuses($order);
        try {
            $this->checkout()->buyNewService($this->user, $closedId, $confirmation);
            self::fail('a reseller bought a plan on a closed panel');
        } catch (ResellerException $e) {
            self::assertSame('plan_unavailable', $e->error);
        }
        $this->em->clear();
        $result = self::getContainer()->get(TrialCheckout::class)->claim(
            $this->user->getTelegramAccount() ?? self::fail('account'),
            $this->em->find(TrialPlan::class, $this->closedTrial->getId()) ?? self::fail('trial'),
        );
        self::assertSame(TrialClaimResult::STATUS_INACTIVE, $result->status, 'trial claim');

        self::assertSame($before, $this->ledger(), 'no Payment row, no wallet entry, no new order or claim');
        self::assertSame(OrderStatus::WAITING_PAYMENT, $this->em->getConnection()->fetchOne('SELECT status FROM `order` WHERE id = ?', [$order->getId()]));
        self::assertSame([], $this->fake->requestLines(), 'nothing sent to the panel');

        if ('sanaei_3xui' === $code) {
            // The open panel's plan in the same install: sold as before.
            self::assertSame(SettlementOutcome::CONFIRMED, $this->buy()->outcome, 'reseller purchase on the open panel');
        }

        $this->switchTo(Plugin::STATUS_ENABLED);
        $order = $this->em->find(Order::class, $order->getId()) ?? self::fail('order');
        self::assertNotSame(PaymentStart::KIND_PLAN_INACTIVE, self::getContainer()->get(PaymentStarter::class)->start($order, $this->card())->kind, 'enabled again: paid');
        self::assertSame(SettlementOutcome::CONFIRMED, $this->buy($closedId)->outcome, 'enabled again: a reseller buys it');
    }

    #[DataProvider('disabled')]
    public function testRenewalsAndExtraTrafficOfAServiceOnTheClosedPanelAreRefusedBeforePayment(string $code): void
    {
        $service = $this->serviceOn($this->closed, $this->closedInbound);
        $serviceId = (int) $service->getId();
        $renewal = $this->createOrder($this->user, $this->closed, OrderType::RENEWAL, 200000, $service);
        $addTraffic = $this->createOrder($this->user, $this->closed, OrderType::ADD_TRAFFIC, 30000, $service);
        [, , , $renewConfirmation] = $this->checkout()->quoteRenewal($this->user, $serviceId);
        [, , , $trafficConfirmation] = $this->checkout()->quoteAddTraffic($this->user, $serviceId, 10);
        $this->fund(1000000);
        $openService = $this->serviceOn($this->plan, $this->inbound, 2);
        $this->switchTo(Plugin::STATUS_DISABLED, $code);
        $before = $this->ledger();

        // Bot: refused before a draft is written.
        $this->http->reset();
        $this->pressButton(self::CUSTOMER, 'service_renew:'.$serviceId);
        $this->pressButton(self::CUSTOMER, 'renewal_confirm:'.$serviceId);
        self::assertTrue($this->sentTextContains(self::RENEW_TEXT), 'bot renewal');
        $this->pressButton(self::CUSTOMER, 'service_add_traffic_order:'.$serviceId);
        self::assertTrue($this->sentTextContains(self::ADD_TRAFFIC_TEXT), 'bot extra traffic');

        // Mini App.
        $miniApp = self::getContainer()->get(MiniAppCheckout::class);
        foreach ([
            'renewal_unavailable' => fn (): Order => $miniApp->renewal($this->user, $serviceId, null),
            'add_traffic_unavailable' => fn (): Order => $miniApp->addTraffic($this->user, $serviceId, 10, null),
        ] as $error => $attempt) {
            try {
                $attempt();
                self::fail('the Mini App created '.$error);
            } catch (CheckoutFailure $e) {
                self::assertSame($error, $e->error);
            }
        }

        // Orders created before the panel closed: not paid.
        foreach ([$renewal, $addTraffic] as $order) {
            $order = $this->em->find(Order::class, $order->getId()) ?? self::fail('order');
            self::assertSame(PaymentStart::KIND_PLAN_INACTIVE, self::getContainer()->get(PaymentStarter::class)->start($order, $this->card())->kind, $order->getType().': payment start');
            $this->assertWalletRefuses($order);
        }

        // Reseller.
        foreach ([
            fn () => $this->checkout()->renew($this->user, $serviceId, $renewConfirmation),
            fn () => $this->checkout()->addTraffic($this->user, $serviceId, 10, $trafficConfirmation),
            fn () => $this->checkout()->quoteRenewal($this->user, $serviceId),
            fn () => $this->checkout()->quoteAddTraffic($this->user, $serviceId, 10),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('a reseller renewed or topped up a service on a closed panel');
            } catch (ResellerException $e) {
                self::assertSame('sales_closed', $e->error);
            }
        }

        self::assertSame($before, $this->ledger(), 'no draft, order, Payment row or wallet entry');
        self::assertSame([], $this->fake->requestLines(), 'nothing sent to the panel');

        if ('sanaei_3xui' === $code) {
            $order = $miniApp->renewal($this->user, (int) $openService->getId(), null);
            self::assertSame(OrderStatus::WAITING_PAYMENT, $order->getStatus(), 'the open panel\'s service is renewed as before');
        }

        $this->switchTo(Plugin::STATUS_ENABLED);
        self::assertSame(OrderType::RENEWAL, $miniApp->renewal($this->user, $serviceId, null)->getType(), 'enabled again: renewed');
        $renewal = $this->em->find(Order::class, $renewal->getId()) ?? self::fail('order');
        self::assertNotSame(PaymentStart::KIND_PLAN_INACTIVE, self::getContainer()->get(PaymentStarter::class)->start($renewal, $this->card())->kind);
    }

    private function assertWalletRefuses(Order $order): void
    {
        try {
            self::getContainer()->get(WalletPayment::class)->pay($order);
            self::fail('the wallet paid '.$order->getType().' on a closed panel');
        } catch (WalletException $e) {
            self::assertSame('plan_unavailable', $e->error);
        }
    }

    /** @return list<int|null> */
    private function catalogIds(): array
    {
        $this->em->clear();

        return array_map(static fn (Plan $p): ?int => $p->getId(), self::getContainer()->get(PlanCatalog::class)->forSale());
    }

    /**
     * Rows a refused purchase must not leave behind.
     *
     * @return array<string, int>
     */
    private function ledger(): array
    {
        $counts = [];
        foreach (['payment', 'wallet_transaction', '`order`', 'order_draft', 'trial_claim', 'vpn_service'] as $table) {
            $counts[$table] = $this->sqlInt('SELECT COUNT(*) FROM '.$table);
        }
        $counts['balance'] = $this->balance();

        return $counts;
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

    /** A live service of the customer on this plan's inbound, sold by the customer as a reseller, with its paid order. */
    private function serviceOn(Plan $plan, VpnInbound $inbound, int $n = 1): VpnService
    {
        $service = $this->createActiveService($this->user, $inbound)->setUsername('svc_'.$n)->setRemoteId('svc_'.$n)->setSoldByReseller($this->reseller);
        $service->setOrder($this->createOrder($this->user, $plan));
        $this->em->flush();
        $this->em->getConnection()->executeStatement('UPDATE `order` SET status = ? WHERE id = ?', [OrderStatus::PROVISIONED, $service->getOrder()?->getId()]);
        $this->em->refresh($service->getOrder() ?? self::fail('order'));

        return $service;
    }

    private function trial(string $title, VpnInbound $inbound, int $sort): TrialPlan
    {
        $trial = (new TrialPlan())->setTitle($title)->setIsActive(true)->setDurationDays(1)->setTrafficGb(1)->setInbound($inbound)->setMaxClaimsPerUser(1)->setSortOrder($sort);
        $this->em->persist($trial);

        return $trial;
    }

    private function card(): StorePaymentMethod
    {
        return $this->em->find(StorePaymentMethod::class, $this->methods['manual_card']->getId()) ?? self::fail('method');
    }

    private function switchTo(string $status, ?string $code = null): void
    {
        $codes = null === $code ? array_keys(self::CODES) : [$code];
        $this->em->getConnection()->executeStatement(
            sprintf('UPDATE plugin SET status = ? WHERE code IN (%s)', implode(', ', array_fill(0, count($codes), '?'))),
            [$status, ...$codes],
        );
        // The plugin rows as the database has them now (ModuleState reads them through Doctrine), then this test's
        // entities again (managed, for the orders it creates).
        $this->em->clear();
        self::getContainer()->get(ModuleState::class)->reset();
        $this->user = $this->em->find(User::class, $this->user->getId()) ?? self::fail('user');
        $this->reseller = $this->em->find(Reseller::class, $this->reseller->getId()) ?? self::fail('reseller');
        $this->plan = $this->em->find(Plan::class, $this->plan->getId()) ?? self::fail('plan');
        $this->inbound = $this->em->find(VpnInbound::class, $this->inbound->getId()) ?? self::fail('inbound');
        $this->closed = $this->em->find(Plan::class, $this->closed->getId()) ?? self::fail('closed plan');
        $this->closedInbound = $this->em->find(VpnInbound::class, $this->closedInbound->getId()) ?? self::fail('closed inbound');
    }
}
