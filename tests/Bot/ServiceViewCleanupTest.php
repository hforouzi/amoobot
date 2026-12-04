<?php

declare(strict_types=1);

namespace App\Tests\Bot;

use App\Entity\BotMessageTemplate;
use App\Entity\Order;
use App\Entity\Payment;
use App\Payment\Application\Settlement\PaymentSettlementService;
use App\Provisioning\Application\ServiceNotificationService;
use App\Tests\Support\BotAdminTestTrait;
use App\Tests\Support\CustomerViewFixtures;
use App\Tests\Support\IntegrationTestCase;

/**
 * The customer's "View service" in the bot: only the card (no config dump), the card and the access messages from bot
 * templates an admin can edit (service.detail, service.delivery.*), and the expiry warning with the days left. The
 * configs still go out after a purchase and on "Resend config". Server state is covered by MultiInboundVisibilityTest.
 */
final class ServiceViewCleanupTest extends IntegrationTestCase
{
    use BotAdminTestTrait;
    use CustomerViewFixtures;

    private const TEMPLATE_KEYS = ['service.detail', 'service.delivery.headline', 'service.expiring'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerView();
        $this->deleteTemplates();
    }

    protected function tearDown(): void
    {
        $this->deleteTemplates();
        $this->tearDownCustomerView();
        parent::tearDown();
    }

    public function testViewServiceSendsOnlyTheCard(): void
    {
        $service = $this->stateService('active');
        $this->http->reset();

        $this->pressButton(self::VIEW_CUSTOMER, 'service_view:'.$service->getId());

        $texts = $this->customerTexts();
        self::assertCount(1, $texts, 'exactly one message: the card');
        self::assertStringStartsWith('سرویس #'.$service->getId()."\nوضعیت: 🟢 فعال\n", $texts[0]);
        self::assertStringContainsString("\nلینک اشتراک: https://sub.shop-edge.com:2096/sub/subactive", $texts[0]);
        self::assertStringNotContainsString('vless://', $texts[0]);
        self::assertStringNotContainsString('آخرین بروزرسانی مصرف', $texts[0], 'no usage sync yet: the line is left out');

        // After "refresh usage" too: the card only.
        $this->http->reset();
        $this->pressButton(self::VIEW_CUSTOMER, 'service_sync_usage:'.$service->getId());
        foreach ($this->customerTexts() as $text) {
            self::assertStringNotContainsString('vless://', $text);
            self::assertStringNotContainsString('✅ سرویس شما آماده شد', $text);
        }
    }

    public function testResendConfigStillSendsTheConfigs(): void
    {
        $service = $this->stateService('active');
        $this->http->reset();

        $this->pressButton(self::VIEW_CUSTOMER, 'service_resend_config:'.$service->getId());

        $all = implode("\n", $this->customerTexts());
        self::assertStringStartsWith('✅ سرویس شما آماده شد', $this->customerTexts()[0]);
        self::assertStringContainsString('<code>vless://5e1c0a7e-0000-4000-8000-000000000001@de1.shop-edge.com:443', $all);
        self::assertStringContainsString('">کانفیگ ۱</a>', $all);
    }

    public function testThePurchaseDeliveryStillSendsTheConfigs(): void
    {
        $order = $this->createOrder($this->viewCustomer, $this->viewPlan);
        $payment = $this->createPayment($order);
        $this->http->reset();

        $result = self::getContainer()->get(PaymentSettlementService::class)->approveByAdmin($payment, null, null, 'test');
        self::assertTrue($result->isConfirmed(), $result->customerMessage());
        $this->em->clear();
        self::assertNotNull($this->em->find(Order::class, $order->getId()));

        $all = implode("\n", $this->customerTexts());
        self::assertStringContainsString("✅ سرویس شما آماده شد\n\nنام سرویس:", $all);
        self::assertStringContainsString('⚙️ کانفیگ‌ها:', $all);
        self::assertStringContainsString('<code>vless://', $all);
        self::assertInstanceOf(Payment::class, $this->em->find(Payment::class, $payment->getId()));
    }

    public function testAnAdminEditedCardIsUsedAndEmptyLinesAreLeftOut(): void
    {
        $service = $this->stateService('active');
        $this->template('service.detail', "کارت من #{{ service.id }} ({{ service.status }})\nآخرین همگام‌سازی: {{ service.lastSyncAt }}\n\nاشتراک: {{ service.subscriptionUrl }}\n{{ bot.brandName }}");
        $this->http->reset();

        $this->pressButton(self::VIEW_CUSTOMER, 'service_view:'.$service->getId());

        $texts = $this->customerTexts();
        self::assertCount(1, $texts);
        self::assertSame('کارت من #'.$service->getId()." (🟢 فعال)\n\nاشتراک: https://sub.shop-edge.com:2096/sub/subactive\nAmoobot", $texts[0], 'blank lines the admin wrote stay; a line with only empty values goes');
    }

    public function testAnAdminEditedDeliveryHeadlineIsUsedAndEscaped(): void
    {
        $service = $this->stateService('active');
        $this->template('service.delivery.headline', 'سرویس <b>آماده</b> است');
        $this->http->reset();

        $this->pressButton(self::VIEW_CUSTOMER, 'service_resend_config:'.$service->getId());

        self::assertStringStartsWith("سرویس &lt;b&gt;آماده&lt;/b&gt; است\n\nنام سرویس:", $this->customerTexts()[0]);
    }

    public function testTheExpiryWarningSaysHowManyDaysAreLeft(): void
    {
        $service = $this->stateService('near_expiry'); // 2.5 days left: the 3-day warning
        $this->http->reset();

        self::getContainer()->get(ServiceNotificationService::class)->sendExpiryWarnings();

        $texts = $this->customerTexts();
        self::assertCount(1, $texts);
        self::assertStringStartsWith("⏳ فقط 3 روز تا پایان سرویس شما باقی مانده.\nشناسه سرویس: ".$service->getId()."\nتاریخ انقضا: ", $texts[0]);
    }

    public function testAnAdminEditedExpiryWarningWithoutThePlaceholderStillGoesOut(): void
    {
        $this->stateService('near_expiry');
        $this->template('service.expiring', 'سرویس شما به‌زودی تمام می‌شود.');
        $this->http->reset();

        self::getContainer()->get(ServiceNotificationService::class)->sendExpiryWarnings();

        self::assertSame(['سرویس شما به‌زودی تمام می‌شود.'], $this->customerTexts());
    }

    /**
     * The texts the bot sent to the customer's chat since the last reset.
     *
     * @return list<string>
     */
    private function customerTexts(): array
    {
        $texts = [];
        foreach ($this->http->requests('/sendMessage') as $request) {
            $body = $request['options']['body'] ?? $request['options']['json'] ?? null;
            if (is_string($body)) {
                $decoded = json_decode($body, true);
                if (!is_array($decoded)) {
                    parse_str($body, $decoded);
                }
                $body = $decoded;
            }
            if (is_array($body) && self::VIEW_CUSTOMER === (string) ($body['chat_id'] ?? '') && isset($body['text'])) {
                $texts[] = (string) $body['text'];
            }
        }

        return $texts;
    }

    private function template(string $key, string $body): void
    {
        $this->em->persist((new BotMessageTemplate())->setKey($key)->setLocale('fa')->setTitle($key)->setBody($body)
            ->setParseMode('html')->setCategory('services')->setIsActive(true)->setIsSystem(false));
        $this->em->flush();
    }

    private function deleteTemplates(): void
    {
        if (isset($this->em) && $this->em->isOpen()) {
            $this->em->getConnection()->executeStatement(
                'DELETE FROM bot_message_template WHERE template_key IN (?, ?, ?)',
                self::TEMPLATE_KEYS
            );
        }
    }
}
