<?php

declare(strict_types=1);

namespace App\Bot\Application;

use App\MiniApp\Guide\GuideTextRules;

final class BotContentRegistry
{
    /**
     * The texts of the Mini App guide (guide.<topic>.title / .body, category "guide"). Unlike the messages below they
     * are not seeded: the shipped default (translations/bot.*.yaml) applies until an admin customizes one in Bot
     * Content, so a seed on deploy never freezes an old default into the database.
     *
     * @return list<string>
     */
    public function guideKeys(): array
    {
        return GuideTextRules::keys();
    }

    public const DEFAULT_LOCALE = 'fa';

    /**
     * PM3b-4 (docs/design/product-modules.md 4.7, "Texts"): the texts that only a product module uses, per module. Bot
     * Texts leaves them out while the module is disabled (they stay in the database, unchanged). Every other text is
     * shared (welcome, orders, payments, the service list and card, renewals, admin texts). The guide's texts
     * (guideKeys()) are the vpn module's too: the Mini App guide is its section (PM3b-3b).
     */
    public const MODULE_MESSAGE_KEYS = [
        'vpn' => [
            'service.delivery.headline',
            'service.delivery.name_label',
            'service.delivery.subscription_label',
            'service.delivery.subscription_open',
            'service.delivery.copy_label',
            'service.delivery.configs_label',
            'service.delivery.config_link',
            'service.delivery.no_access',
            'service.traffic_low',
            'service.traffic_exhausted',
            'service.add_traffic_done',
            'service.configs',
            'service.subscription_link_missing',
            'downloads.list',
            'downloads.empty',
        ],
    ];

    /** Button labels only a product module uses, per module (see MODULE_MESSAGE_KEYS). */
    public const MODULE_BUTTON_KEYS = [
        'vpn' => [
            'button.main.trial_account',
            'button.main.downloads',
            'button.service.add_traffic',
            'button.service.configs',
            'button.service.page',
            'button.service.qr',
            'button.service.refresh_usage',
            'button.service.subscription',
        ],
    ];

    /**
     * The message template keys of a module (its own texts and, for vpn, the guide's).
     *
     * @return list<string>
     */
    public function moduleMessageKeys(string $module): array
    {
        $keys = self::MODULE_MESSAGE_KEYS[$module] ?? [];

        return 'vpn' === $module ? [...$keys, ...$this->guideKeys()] : $keys;
    }

    /**
     * @return list<string>
     */
    public function moduleButtonKeys(string $module): array
    {
        return self::MODULE_BUTTON_KEYS[$module] ?? [];
    }

    /**
     * @return array<string, array{title:string, body:string, category:string, variables?:list<string>}>
     */
    public function messageTemplates(string $locale = self::DEFAULT_LOCALE): array
    {
        if ('en' === $locale) {
            return $this->englishMessages();
        }

        return $this->persianMessages();
    }

    /**
     * @return array<string, array{label:string, buttonType:string, category:string}>
     */
    public function buttonLabels(string $locale = self::DEFAULT_LOCALE): array
    {
        if ('en' === $locale) {
            return $this->englishButtons();
        }

        return $this->persianButtons();
    }

    public function emergencyMessage(string $key, string $locale = self::DEFAULT_LOCALE): string
    {
        $messages = $this->messageTemplates($locale);

        return $messages[$key]['body'] ?? $key;
    }

    public function emergencyButton(string $key, string $locale = self::DEFAULT_LOCALE): string
    {
        $buttons = $this->buttonLabels($locale);

        return $buttons[$key]['label'] ?? $key;
    }

    /**
     * @return list<string>
     */
    public function requiredMessageKeys(): array
    {
        return array_keys($this->persianMessages());
    }

    /**
     * @return list<string>
     */
    public function requiredButtonKeys(): array
    {
        return array_keys($this->persianButtons());
    }

    /**
     * @return list<string>
     */
    public function replyButtonKeys(): array
    {
        return [
            'button.main.buy_service',
            'button.main.my_services',
            'button.main.support',
            'button.main.downloads',
            'button.main.miniapp',
            'button.main.track_order',
            'button.main.wallet',
            'button.main.reseller',
            'button.main.continue_order',
            'button.main.cancel_incomplete_order',
            'button.main.admin',
        ];
    }

    /**
     * @return array<string, array{title:string, body:string, category:string, variables?:list<string>}>
     */
    private function persianMessages(): array
    {
        return [
            'bot.welcome' => ['title' => 'Welcome', 'body' => "خوش آمدید 🌟\nاز منوی زیر می‌توانید سرویس خریداری کنید یا سرویس‌های خود را ببینید.", 'category' => 'general'],
            'bot.main_menu' => ['title' => 'Main menu', 'body' => 'منوی اصلی:', 'category' => 'general'],
            'bot.unknown_message' => ['title' => 'Unknown message', 'body' => 'دستور نامعتبر است. لطفا از منو استفاده کنید.', 'category' => 'general'],
            'bot.error' => ['title' => 'Generic error', 'body' => 'خطایی رخ داد. لطفاً دوباره تلاش کنید.', 'category' => 'general'],
            'bot.back' => ['title' => 'Back', 'body' => 'بازگشت', 'category' => 'general'],
            'bot.cancelled' => ['title' => 'Cancelled', 'body' => 'عملیات لغو شد.', 'category' => 'general'],
            'bot.support' => ['title' => 'Support', 'body' => 'برای پشتیبانی با ادمین در ارتباط باشید.', 'category' => 'general'],
            'sales.disabled' => ['title' => 'Sales disabled', 'body' => '{{ sales.disabledMessage }}', 'category' => 'sales', 'variables' => ['sales.disabledMessage']],
            'plan.list_empty' => ['title' => 'No plans', 'body' => 'در حال حاضر پلن فعالی موجود نیست.', 'category' => 'plans'],
            'plan.select' => ['title' => 'Select plan', 'body' => 'لطفا یک پلن را انتخاب کنید:', 'category' => 'plans'],
            'plan.invalid' => ['title' => 'Invalid plan', 'body' => 'پلن انتخاب شده معتبر نیست.', 'category' => 'plans'],
            'order.summary' => ['title' => 'Order summary', 'body' => "خلاصه سفارش #{{ order.id }}\nکد پیگیری: {{ order.trackingCode }}\nپلن: {{ plan.title }}\nمبلغ نهایی: {{ payment.amount }} تومان", 'category' => 'orders', 'variables' => ['order.id', 'order.trackingCode', 'plan.title', 'payment.amount']],
            'order.summary_after_discount' => ['title' => 'Order summary after discount', 'body' => "خلاصه سفارش:\nنام اکانت: {{ order.accountName }}\nپلن: {{ plan.title }}\nحجم: {{ order.volume }}\nمدت: {{ order.duration }}\nکد پیگیری: {{ order.trackingCode }}\n\n{{ payment.amountBlock }}", 'category' => 'orders', 'variables' => ['order.accountName', 'plan.title', 'order.volume', 'order.duration', 'order.trackingCode', 'payment.amountBlock']],
            'order.created' => ['title' => 'Order created', 'body' => 'سفارش شما ثبت شد.', 'category' => 'orders'],
            'order.tracking' => ['title' => 'Order tracking', 'body' => 'سفارش‌های اخیر شما:', 'category' => 'orders'],
            'order.not_found' => ['title' => 'Order not found', 'body' => 'سفارش معتبر نیست.', 'category' => 'orders'],
            'order.incomplete_found' => ['title' => 'Incomplete order found', 'body' => 'شما یک سفارش ناتمام دارید.', 'category' => 'orders'],
            'order.incomplete_cancelled' => ['title' => 'Incomplete order cancelled', 'body' => 'سفارش ناتمام حذف شد.', 'category' => 'orders'],
            'order.expired' => ['title' => 'Order expired', 'body' => 'این سفارش منقضی شده است.', 'category' => 'orders'],
            'order.waiting_payment' => ['title' => 'Order waiting payment', 'body' => 'این سفارش در انتظار پرداخت است.', 'category' => 'orders'],
            'payment.no_methods' => ['title' => 'No payment methods', 'body' => 'در حال حاضر روش پرداخت فعالی وجود ندارد.', 'category' => 'payments'],
            'payment.method_select' => ['title' => 'Select payment method', 'body' => 'روش پرداخت را انتخاب کنید:', 'category' => 'payments'],
            'payment.created' => ['title' => 'Payment created', 'body' => 'پرداخت ایجاد شد.', 'category' => 'payments'],
            'payment.check_pending' => ['title' => 'Payment pending', 'body' => 'پرداخت هنوز تایید نشده است. پس از پرداخت چند دقیقه صبر کنید و دوباره بررسی کنید.', 'category' => 'payments'],
            'payment.confirmed' => ['title' => 'Payment confirmed', 'body' => '✅ پرداخت شما تایید شد.', 'category' => 'payments'],
            'payment.rejected' => ['title' => 'Payment rejected', 'body' => '❌ پرداخت شما رد شد. لطفا مجدد رسید معتبر ارسال کنید یا با پشتیبانی تماس بگیرید.', 'category' => 'payments'],
            'payment.rejected_refunded' => ['title' => 'Payment rejected and refunded', 'body' => '↩️ این پرداخت (برای مثال پرداخت تکراری) رد شد و مبلغ آن به شما بازگردانده شد. سفارش و سرویس شما تغییری نکرده است.', 'category' => 'payments'],
            'payment.failed' => ['title' => 'Payment failed', 'body' => 'پرداخت ناموفق بود.', 'category' => 'payments'],
            'payment.under_review' => ['title' => 'Payment under review', 'body' => '⏳ پرداخت شما ثبت شد و برای بررسی به پشتیبانی ارسال شد (مبلغ یا ارز پرداختی با سفارش مطابقت نداشت). نتیجه به شما اطلاع داده می‌شود.', 'category' => 'payments'],
            'payment.under_review_late' => ['title' => 'Payment received after cancel/expiry', 'body' => '⏳ پرداخت شما پس از لغو یا پایان مهلت سفارش دریافت شد. پرداخت از بین نرفته و برای بررسی به پشتیبانی ارسال شد؛ نتیجه به شما اطلاع داده می‌شود.', 'category' => 'payments'],
            'payment.provisioning_delayed' => ['title' => 'Payment received, service delayed', 'body' => '✅ پرداخت شما دریافت شد، اما ساخت سرویس با خطا مواجه شد. پشتیبانی مطلع شده و سرویس شما به‌زودی آماده می‌شود؛ نیازی به پرداخت مجدد نیست.', 'category' => 'payments'],
            'payment.expired' => ['title' => 'Payment expired', 'body' => 'مهلت پرداخت به پایان رسیده است.', 'category' => 'payments'],
            'payment.receipt_request' => ['title' => 'Receipt request', 'body' => 'لطفاً رسید پرداخت را ارسال کنید.', 'category' => 'payments'],
            'payment.receipt_received' => ['title' => 'Receipt received', 'body' => 'اطلاعات پرداخت شما ثبت شد و پس از بررسی تایید می‌شود.', 'category' => 'payments'],
            'payment.receipt_waiting_admin' => ['title' => 'Receipt waiting admin', 'body' => 'رسید شما ارسال شده و منتظر تایید ادمین است.', 'category' => 'payments'],
            'payment.manual_card.instructions' => ['title' => 'Manual card payment instructions', 'body' => "کد پیگیری سفارش شما:\n{{ order.trackingCode }}\n\nشناسه سرویس: {{ order.serviceId }}\nمبلغ پایه: {{ order.baseAmount }} تومان\nتخفیف سراسری: {{ order.globalDiscount }} تومان\nکد تخفیف: {{ order.discountCode }} ({{ order.discountAmount }} تومان)\nمبلغ نهایی: {{ order.finalAmount }} تومان\n\nشماره کارت:\n{{ payment.cardNumber }}\n\nبه نام:\n{{ payment.cardHolder }}\n\n{{ payment.extraInstructions }}\n\nبرای ارسال رسید روی «{{ button.confirmAndSendReceipt }}» بزنید.", 'category' => 'payments', 'variables' => ['order.trackingCode', 'order.serviceId', 'order.baseAmount', 'order.globalDiscount', 'order.discountCode', 'order.discountAmount', 'order.finalAmount', 'payment.cardNumber', 'payment.cardHolder', 'payment.extraInstructions', 'button.confirmAndSendReceipt']],
            'payment.manual_card.plan_instructions' => ['title' => 'Manual card plan payment instructions', 'body' => "کد پیگیری سفارش شما:\n{{ order.trackingCode }}\n\nپلن: {{ plan.title }}\nمبلغ پایه: {{ order.baseAmount }} تومان\nتخفیف سراسری: {{ order.globalDiscount }} تومان\nکد تخفیف: {{ order.discountCode }} ({{ order.discountAmount }} تومان)\nمبلغ نهایی: {{ order.finalAmount }} تومان\n\nشماره کارت:\n{{ payment.cardNumber }}\n\nبه نام:\n{{ payment.cardHolder }}\n\n{{ payment.extraInstructions }}\n\nبرای ارسال رسید روی «{{ button.confirmAndSendReceipt }}» بزنید.", 'category' => 'payments', 'variables' => ['order.trackingCode', 'plan.title', 'order.baseAmount', 'order.globalDiscount', 'order.discountCode', 'order.discountAmount', 'order.finalAmount', 'payment.cardNumber', 'payment.cardHolder', 'payment.extraInstructions', 'button.confirmAndSendReceipt']],
            'payment.manual_card.custom_order_instructions' => ['title' => 'Manual card custom order payment instructions', 'body' => "کد پیگیری سفارش شما:\n{{ order.trackingCode }}\n\nپلن: {{ plan.title }}\nنام کاربری: {{ order.accountName }}\nحجم: {{ order.trafficGb }} گیگ\nمدت: {{ order.duration }}\nمبلغ پایه: {{ order.baseAmount }} تومان\nتخفیف سراسری: {{ order.globalDiscount }} تومان\nکد تخفیف: {{ order.discountCode }} ({{ order.discountAmount }} تومان)\nمبلغ نهایی: {{ order.finalAmount }} تومان\n\nشماره کارت:\n{{ payment.cardNumber }}\n\nبه نام:\n{{ payment.cardHolder }}\n\n{{ payment.extraInstructions }}\n\nبرای ارسال رسید روی «{{ button.confirmAndSendReceipt }}» بزنید.", 'category' => 'payments', 'variables' => ['order.trackingCode', 'plan.title', 'order.accountName', 'order.trafficGb', 'order.duration', 'order.baseAmount', 'order.globalDiscount', 'order.discountCode', 'order.discountAmount', 'order.finalAmount', 'payment.cardNumber', 'payment.cardHolder', 'payment.extraInstructions', 'button.confirmAndSendReceipt']],
            'payment.manual_card.incomplete_instructions' => ['title' => 'Manual card incomplete payment instructions', 'body' => "سفارش ناتمام شما:\nکد پیگیری: {{ order.trackingCode }}\nمبلغ: {{ order.finalAmount }} تومان\n\nشماره کارت:\n{{ payment.cardNumber }}\n\nبه نام:\n{{ payment.cardHolder }}\n\n{{ payment.extraInstructions }}\n\nبرای ارسال رسید روی «{{ button.confirmAndSendReceipt }}» بزنید.", 'category' => 'payments', 'variables' => ['order.trackingCode', 'order.finalAmount', 'payment.cardNumber', 'payment.cardHolder', 'payment.extraInstructions', 'button.confirmAndSendReceipt']],
            'payment.crypto_created' => ['title' => 'Crypto payment created', 'body' => 'پرداخت ارز دیجیتال ایجاد شد.', 'category' => 'payments'],
            'service.created' => ['title' => 'Service created', 'body' => 'سرویس شما با موفقیت ایجاد شد.', 'category' => 'services'],
            'service.list_empty' => ['title' => 'No services', 'body' => 'شما در حال حاضر سرویسی ندارید.', 'category' => 'services'],
            'service.detail' => ['title' => 'Service detail (customer card)', 'body' => "سرویس #{{ service.id }}\nوضعیت: {{ service.status }}\nسرور: {{ service.server }}\nکشور: {{ service.country }}\nپروتکل: {{ service.protocol }}\nشبکه: {{ service.network }}\nامنیت: {{ service.security }}\nتاریخ انقضا: {{ service.expiresAt }}\nحجم کل: {{ service.trafficTotal }}\nمصرف: {{ service.trafficUsed }}\nباقیمانده: {{ service.trafficRemaining }}\nآخرین بروزرسانی مصرف: {{ service.lastSyncAt }}\nمحدودیت IP: {{ service.ipLimit }}\nلینک اشتراک: {{ service.subscriptionUrl }}\n{{ service.linksNotice }}", 'category' => 'services', 'variables' => ['service.id', 'service.status', 'service.server', 'service.country', 'service.protocol', 'service.network', 'service.security', 'service.expiresAt', 'service.trafficTotal', 'service.trafficUsed', 'service.trafficRemaining', 'service.lastSyncAt', 'service.ipLimit', 'service.subscriptionUrl', 'service.linksNotice']],
            'service.expiring' => ['title' => 'Service expiring', 'body' => "⏳ فقط {{ service.daysLeft }} روز تا پایان سرویس شما باقی مانده.\nشناسه سرویس: {{ service.id }}\nتاریخ انقضا: {{ service.expiresAt }}", 'category' => 'services', 'variables' => ['service.id', 'service.expiresAt', 'service.daysLeft']],
            'service.delivery.headline' => ['title' => 'Access message: headline', 'body' => "✅ سرویس شما آماده شد", 'category' => 'services'],
            'service.delivery.name_label' => ['title' => 'Access message: service name label', 'body' => "نام سرویس:", 'category' => 'services'],
            'service.delivery.subscription_label' => ['title' => 'Access message: subscription link label', 'body' => "🔗 لینک اشتراک:", 'category' => 'services'],
            'service.delivery.subscription_open' => ['title' => 'Access message: open subscription link', 'body' => "باز کردن لینک اشتراک", 'category' => 'services'],
            'service.delivery.copy_label' => ['title' => 'Access message: copy label', 'body' => "برای کپی:", 'category' => 'services'],
            'service.delivery.configs_label' => ['title' => 'Access message: configs label', 'body' => "⚙️ کانفیگ‌ها:", 'category' => 'services'],
            'service.delivery.config_link' => ['title' => 'Access message: config link', 'body' => "کانفیگ {{ config.numberFa }}", 'category' => 'services', 'variables' => ['config.number', 'config.numberFa']],
            'service.delivery.no_access' => ['title' => 'Access message: no access link', 'body' => "سرویس ساخته شد، اما لینک دسترسی پیدا نشد. لطفاً با پشتیبانی تماس بگیرید.", 'category' => 'services'],
            'service.expired' => ['title' => 'Service expired', 'body' => "سرویس شما منقضی شده است.\nشناسه سرویس: {{ service.id }}", 'category' => 'services', 'variables' => ['service.id']],
            'service.traffic_low' => ['title' => 'Traffic low', 'body' => "حجم سرویس شما رو به اتمام است.\nمصرف: {{ service.trafficUsedPercent }}٪", 'category' => 'services', 'variables' => ['service.trafficUsedPercent']],
            'service.traffic_exhausted' => ['title' => 'Traffic exhausted', 'body' => 'حجم سرویس شما به پایان رسیده است.', 'category' => 'services'],
            'service.renewed' => ['title' => 'Service renewed', 'body' => '✅ سرویس شما با موفقیت تمدید شد.', 'category' => 'services'],
            'service.add_traffic_done' => ['title' => 'Traffic added', 'body' => '✅ حجم اضافه با موفقیت به سرویس شما اضافه شد.', 'category' => 'services'],
            'service.configs' => ['title' => 'Service configs', 'body' => "کانفیگهای سرویس #{{ service.id }}:\n{{ service.configs }}", 'category' => 'services', 'variables' => ['service.id', 'service.configs']],
            'service.subscription_link_missing' => ['title' => 'Missing subscription link', 'body' => 'لینک اشتراک برای این سرویس موجود نیست.', 'category' => 'services'],
            'downloads.list' => ['title' => 'App downloads', 'body' => "📥 برنامه‌های اتصال\nبرنامه مناسب دستگاه خود را دانلود و نصب کنید، سپس لینک اشتراک را در آن اضافه کنید.", 'category' => 'services'],
            'downloads.empty' => ['title' => 'No app downloads', 'body' => 'در حال حاضر فایلی برای دانلود موجود نیست.', 'category' => 'services'],
            'miniapp.open' => ['title' => 'Open the app', 'body' => "📱 اپلیکیشن\nسرویس‌ها، وضعیت مصرف و برنامه‌های اتصال را در اپ ببینید. دکمه زیر را بزنید.", 'category' => 'general'],
            'discount.ask' => ['title' => 'Ask discount', 'body' => 'در صورت داشتن کد تخفیف، آن را وارد کنید.', 'category' => 'discounts'],
            'discount.applied' => ['title' => 'Discount applied', 'body' => "✅ کد تخفیف اعمال شد.\n\nکد تخفیف: {{ discount.code }} ({{ discount.amount }} تومان)", 'category' => 'discounts', 'variables' => ['discount.code', 'discount.amount']],
            'discount.invalid' => ['title' => 'Discount invalid', 'body' => "❌ کد تخفیف معتبر نیست یا قابل استفاده نمی‌باشد.\n{{ discount.reason }}", 'category' => 'discounts', 'variables' => ['discount.reason']],
            'discount.skipped' => ['title' => 'Discount skipped', 'body' => 'بدون کد تخفیف ادامه می‌دهید.', 'category' => 'discounts'],
            'admin.payment_submitted' => ['title' => 'Admin payment submitted', 'body' => "پرداخت جدید ثبت شد\n\nPayment ID: {{ payment.id }}\nOrder ID: {{ order.id }}\nUser: {{ user.name }}\nAmount: {{ payment.amount }} تومان", 'category' => 'admin', 'variables' => ['payment.id', 'order.id', 'user.name', 'payment.amount']],
            'admin.payment_confirmed' => ['title' => 'Admin payment confirmed', 'body' => '✅ پرداخت تایید شد.', 'category' => 'admin'],
            'admin.payment_rejected' => ['title' => 'Admin payment rejected', 'body' => '❌ پرداخت رد شد.', 'category' => 'admin'],
            'admin.order_created' => ['title' => 'Admin order created', 'body' => 'سفارش جدید ثبت شد.', 'category' => 'admin'],
            'admin.unauthorized' => ['title' => 'Admin unauthorized', 'body' => 'Unauthorized', 'category' => 'admin'],
        ] + Admin\AdminBotTexts::messages() + \App\Wallet\UI\WalletBotTexts::messages();
    }

    private function englishMessages(): array
    {
        $messages = $this->persianMessages();
        $overrides = [
            'bot.welcome' => 'Welcome. Use the menu below to buy a service or view your services.',
            'bot.main_menu' => 'Main menu:',
            'bot.unknown_message' => 'Invalid command. Please use the menu.',
            'bot.error' => 'An error occurred. Please try again.',
            'bot.back' => 'Back',
            'bot.cancelled' => 'Cancelled.',
            'bot.support' => 'Contact admin for support.',
            'sales.disabled' => 'Sales are currently disabled. Please try again later.',
            'payment.no_methods' => 'No active payment method is available right now.',
            'payment.confirmed' => '✅ Your payment was confirmed.',
            'payment.rejected' => '❌ Your payment was rejected. Please send a valid receipt again or contact support.',
            'payment.receipt_received' => 'Your payment information was submitted and will be reviewed.',
            'service.list_empty' => 'You do not have any services yet.',
            'service.renewed' => '✅ Your service was renewed successfully.',
            'service.add_traffic_done' => '✅ Extra traffic was added to your service.',
            'service.detail' => "Service #{{ service.id }}\nStatus: {{ service.status }}\nServer: {{ service.server }}\nCountry: {{ service.country }}\nProtocol: {{ service.protocol }}\nNetwork: {{ service.network }}\nSecurity: {{ service.security }}\nExpires at: {{ service.expiresAt }}\nTotal traffic: {{ service.trafficTotal }}\nUsed: {{ service.trafficUsed }}\nRemaining: {{ service.trafficRemaining }}\nLast usage update: {{ service.lastSyncAt }}\nIP limit: {{ service.ipLimit }}\nSubscription link: {{ service.subscriptionUrl }}\n{{ service.linksNotice }}",
            'service.expiring' => "⏳ Only {{ service.daysLeft }} days left on your service.\nService ID: {{ service.id }}\nExpires at: {{ service.expiresAt }}",
            'service.delivery.headline' => "✅ Your service is ready",
            'service.delivery.name_label' => "Service name:",
            'service.delivery.subscription_label' => "🔗 Subscription link:",
            'service.delivery.subscription_open' => "Open the subscription link",
            'service.delivery.copy_label' => "To copy:",
            'service.delivery.configs_label' => "⚙️ Configs:",
            'service.delivery.config_link' => "Config {{ config.number }}",
            'service.delivery.no_access' => "The service was created, but no access link was found. Please contact support.",
            'downloads.list' => "📥 Connection apps\nDownload and install the app for your device, then add your subscription link in it.",
            'downloads.empty' => 'There is nothing to download right now.',
            'miniapp.open' => "📱 App\nSee your services, usage and connection apps in the app. Tap the button below.",
        ];
        foreach ($overrides as $key => $body) {
            if (isset($messages[$key])) {
                $messages[$key]['body'] = $body;
            }
        }

        return $messages;
    }

    private function persianButtons(): array
    {
        return [
            'button.main.buy_service' => ['label' => '🛒 خرید سرویس', 'buttonType' => 'reply_keyboard', 'category' => 'main'],
            'button.main.trial_account' => ['label' => '🎁 اکانت تست', 'buttonType' => 'reply_keyboard', 'category' => 'main'],
            'button.main.my_services' => ['label' => '📦 سرویسهای من', 'buttonType' => 'reply_keyboard', 'category' => 'main'],
            'button.main.support' => ['label' => '🎧 پشتیبانی', 'buttonType' => 'reply_keyboard', 'category' => 'main'],
            'button.main.downloads' => ['label' => '📥 دانلود برنامه‌ها', 'buttonType' => 'reply_keyboard', 'category' => 'main'],
            'button.main.miniapp' => ['label' => '📱 اپلیکیشن', 'buttonType' => 'reply_keyboard', 'category' => 'main'],
            'button.main.track_order' => ['label' => '🔎 پیگیری سفارش', 'buttonType' => 'reply_keyboard', 'category' => 'main'],
            'button.main.continue_order' => ['label' => '▶️ ادامه سفارش قبلی', 'buttonType' => 'reply_keyboard', 'category' => 'main'],
            'button.main.cancel_incomplete_order' => ['label' => '🗑 حذف سفارش ناتمام', 'buttonType' => 'reply_keyboard', 'category' => 'main'],
            'button.main.admin' => ['label' => '🛠 مدیریت', 'buttonType' => 'reply_keyboard', 'category' => 'main'],
            'button.common.back' => ['label' => '🔙 بازگشت', 'buttonType' => 'inline', 'category' => 'common'],
            'button.common.back_to_main_menu' => ['label' => 'بازگشت به منوی اصلی', 'buttonType' => 'inline', 'category' => 'common'],
            'button.common.cancel' => ['label' => '❌ انصراف', 'buttonType' => 'inline', 'category' => 'common'],
            'button.common.confirm' => ['label' => '✅ تایید', 'buttonType' => 'inline', 'category' => 'common'],
            'button.common.close' => ['label' => '❌ بستن', 'buttonType' => 'inline', 'category' => 'common'],
            'button.admin.management' => ['label' => 'مدیریت', 'buttonType' => 'inline', 'category' => 'admin'],
            'button.admin.store_management' => ['label' => 'مدیریت فروشگاه', 'buttonType' => 'inline', 'category' => 'admin'],
            'button.admin.payments' => ['label' => 'مدیریت پرداخت‌ها', 'buttonType' => 'inline', 'category' => 'admin'],
            'button.admin.services' => ['label' => 'مدیریت سرویس‌ها', 'buttonType' => 'inline', 'category' => 'admin'],
            'button.admin.users' => ['label' => 'مدیریت کاربران', 'buttonType' => 'inline', 'category' => 'admin'],
            'button.admin.store.settings' => ['label' => 'تنظیمات فروشگاه', 'buttonType' => 'inline', 'category' => 'admin_store'],
            'button.admin.store.plans' => ['label' => 'پلن‌ها', 'buttonType' => 'inline', 'category' => 'admin_store'],
            'button.admin.store.discounts' => ['label' => 'کدهای تخفیف', 'buttonType' => 'inline', 'category' => 'admin_store'],
            'button.admin.store.payment_methods' => ['label' => 'روش‌های پرداخت', 'buttonType' => 'inline', 'category' => 'admin_store'],
            'button.admin.store.payment_gateways' => ['label' => 'درگاه‌های پرداخت', 'buttonType' => 'inline', 'category' => 'admin_store'],
            'button.admin.store.orders' => ['label' => 'سفارش‌ها', 'buttonType' => 'inline', 'category' => 'admin_store'],
            'button.admin.back_to_management' => ['label' => 'بازگشت به مدیریت', 'buttonType' => 'inline', 'category' => 'admin'],
            'button.payment.check' => ['label' => '🔄 بررسی پرداخت', 'buttonType' => 'inline', 'category' => 'payment'],
            'button.payment.cancel' => ['label' => '❌ انصراف سفارش', 'buttonType' => 'inline', 'category' => 'payment'],
            'button.payment.upload_receipt' => ['label' => '✅ تایید و ارسال رسید', 'buttonType' => 'inline', 'category' => 'payment'],
            'button.confirm_and_send_receipt' => ['label' => '✅ تایید و ارسال رسید', 'buttonType' => 'inline', 'category' => 'payment'],
            'button.payment.open_url' => ['label' => 'پرداخت آنلاین', 'buttonType' => 'inline', 'category' => 'payment'],
            'button.payment.manual_card' => ['label' => '💳 کارت به کارت', 'buttonType' => 'inline', 'category' => 'payment'],
            'button.payment.online' => ['label' => '🌐 پرداخت آنلاین', 'buttonType' => 'inline', 'category' => 'payment'],
            'button.order.track' => ['label' => 'پیگیری سفارش', 'buttonType' => 'inline', 'category' => 'order'],
            'button.order.resume' => ['label' => 'ادامه پرداخت', 'buttonType' => 'inline', 'category' => 'order'],
            'button.order.cancel' => ['label' => '❌ انصراف', 'buttonType' => 'inline', 'category' => 'order'],
            'button.order.confirm' => ['label' => '✅ تایید سفارش', 'buttonType' => 'inline', 'category' => 'order'],
            'button.service.subscription' => ['label' => '🔗 لینک اشتراک', 'buttonType' => 'inline', 'category' => 'service'],
            'button.service.qr' => ['label' => '📷 QR لینک اشتراک', 'buttonType' => 'inline', 'category' => 'service'],
            'button.service.configs' => ['label' => '📨 ارسال مجدد کانفیگ', 'buttonType' => 'inline', 'category' => 'service'],
            'button.service.view' => ['label' => 'مشاهده سرویس', 'buttonType' => 'inline', 'category' => 'service'],
            'button.service.renew' => ['label' => '🔄 تمدید سرویس', 'buttonType' => 'inline', 'category' => 'service'],
            'button.service.add_traffic' => ['label' => '➕ خرید حجم اضافه', 'buttonType' => 'inline', 'category' => 'service'],
            'button.service.refresh_usage' => ['label' => '🔄 بروزرسانی مصرف', 'buttonType' => 'inline', 'category' => 'service'],
            'button.service.page' => ['label' => '🌐 صفحه اشتراک', 'buttonType' => 'inline', 'category' => 'service'],
            'button.service.miniapp' => ['label' => '📱 مشاهده در اپ', 'buttonType' => 'inline', 'category' => 'service'],
            'button.miniapp.open' => ['label' => '📱 باز کردن اپ', 'buttonType' => 'inline', 'category' => 'main'],
            'button.support.message' => ['label' => '💬 پیام به پشتیبانی', 'buttonType' => 'inline', 'category' => 'main'],
            'button.miniapp.menu' => ['label' => 'اپلیکیشن', 'buttonType' => 'inline', 'category' => 'main'],
        ] + Admin\AdminBotTexts::buttons() + \App\Wallet\UI\WalletBotTexts::buttons();
    }

    private function englishButtons(): array
    {
        $buttons = $this->persianButtons();
        $labels = [
            'button.main.buy_service' => '🛒 Buy service',
            'button.main.trial_account' => '🎁 Trial account',
            'button.main.my_services' => '📦 My services',
            'button.main.support' => '🎧 Support',
            'button.main.downloads' => '📥 Download apps',
            'button.main.miniapp' => '📱 App',
            'button.main.track_order' => '🔎 Track order',
            'button.main.continue_order' => '▶️ Continue order',
            'button.main.cancel_incomplete_order' => '🗑 Delete incomplete order',
            'button.main.admin' => '🛠 Admin',
            'button.common.back' => '🔙 Back',
            'button.common.back_to_main_menu' => 'Back to main menu',
            'button.common.cancel' => '❌ Cancel',
            'button.common.confirm' => '✅ Confirm',
            'button.common.close' => '❌ Close',
            'button.admin.management' => 'Admin',
            'button.admin.store_management' => 'Store management',
            'button.admin.payments' => 'Payment management',
            'button.admin.services' => 'Service management',
            'button.admin.users' => 'User management',
            'button.admin.store.settings' => 'Store settings',
            'button.admin.store.plans' => 'Plans',
            'button.admin.store.discounts' => 'Discount codes',
            'button.admin.store.payment_methods' => 'Payment methods',
            'button.admin.store.payment_gateways' => 'Payment gateways',
            'button.admin.store.orders' => 'Orders',
            'button.admin.back_to_management' => 'Back to admin',
            'button.payment.check' => '🔄 Check payment',
            'button.payment.cancel' => '❌ Cancel order',
            'button.payment.upload_receipt' => '✅ Confirm and send receipt',
            'button.confirm_and_send_receipt' => '✅ Confirm and send receipt',
            'button.payment.open_url' => 'Pay online',
            'button.payment.manual_card' => '💳 Card transfer',
            'button.payment.online' => '🌐 Online payment',
            'button.order.track' => 'Track order',
            'button.order.resume' => 'Continue payment',
            'button.order.cancel' => '❌ Cancel',
            'button.order.confirm' => '✅ Confirm order',
            'button.service.subscription' => '🔗 Subscription link',
            'button.service.qr' => '📷 Subscription QR',
            'button.service.configs' => '📨 Resend config',
            'button.service.view' => 'View service',
            'button.service.renew' => '🔄 Renew service',
            'button.service.add_traffic' => '➕ Buy extra traffic',
            'button.service.refresh_usage' => '🔄 Refresh usage',
            'button.service.page' => '🌐 Open subscription page',
            'button.service.miniapp' => '📱 View in the app',
            'button.miniapp.open' => '📱 Open app',
            'button.support.message' => '💬 Message support',
            'button.miniapp.menu' => 'App',
        ];
        foreach ($labels as $key => $label) {
            $buttons[$key]['label'] = $label;
        }

        return $buttons;
    }
}
