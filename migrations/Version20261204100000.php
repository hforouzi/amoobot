<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The customer's service card and the expiry warning are bot templates now (service.detail, service.expiring with
 * {{ service.daysLeft }}). A row that still holds the old shipped default (seeded, never edited) gets the new default
 * of its language; a row an admin changed is left as it is. The old service.detail default was a one-line heading,
 * which would replace the whole card.
 */
final class Version20261204100000 extends AbstractMigration
{
    private const OLD = [
        'service.detail' => [
            'جزئیات سرویس شما:',
            'Your service details:',
        ],
        'service.expiring' => [
            "⏳ سرویس شما به‌زودی منقضی می‌شود.\nشناسه سرویس: {{ service.id }}\nتاریخ انقضا: {{ service.expiresAt }}",
            "⏳ Your service expires soon.\nService ID: {{ service.id }}\nExpires at: {{ service.expiresAt }}",
        ],
    ];

    private const NEW = [
        'service.detail' => [
            'fa' => "سرویس #{{ service.id }}\nوضعیت: {{ service.status }}\nسرور: {{ service.server }}\nکشور: {{ service.country }}\nپروتکل: {{ service.protocol }}\nشبکه: {{ service.network }}\nامنیت: {{ service.security }}\nتاریخ انقضا: {{ service.expiresAt }}\nحجم کل: {{ service.trafficTotal }}\nمصرف: {{ service.trafficUsed }}\nباقیمانده: {{ service.trafficRemaining }}\nآخرین بروزرسانی مصرف: {{ service.lastSyncAt }}\nمحدودیت IP: {{ service.ipLimit }}\nلینک اشتراک: {{ service.subscriptionUrl }}\n{{ service.linksNotice }}",
            'en' => "Service #{{ service.id }}\nStatus: {{ service.status }}\nServer: {{ service.server }}\nCountry: {{ service.country }}\nProtocol: {{ service.protocol }}\nNetwork: {{ service.network }}\nSecurity: {{ service.security }}\nExpires at: {{ service.expiresAt }}\nTotal traffic: {{ service.trafficTotal }}\nUsed: {{ service.trafficUsed }}\nRemaining: {{ service.trafficRemaining }}\nLast usage update: {{ service.lastSyncAt }}\nIP limit: {{ service.ipLimit }}\nSubscription link: {{ service.subscriptionUrl }}\n{{ service.linksNotice }}",
        ],
        'service.expiring' => [
            'fa' => "⏳ فقط {{ service.daysLeft }} روز تا پایان سرویس شما باقی مانده.\nشناسه سرویس: {{ service.id }}\nتاریخ انقضا: {{ service.expiresAt }}",
            'en' => "⏳ Only {{ service.daysLeft }} days left on your service.\nService ID: {{ service.id }}\nExpires at: {{ service.expiresAt }}",
        ],
    ];

    private const VARIABLES = [
        'service.detail' => ['service.id', 'service.status', 'service.server', 'service.country', 'service.protocol', 'service.network', 'service.security', 'service.expiresAt', 'service.trafficTotal', 'service.trafficUsed', 'service.trafficRemaining', 'service.lastSyncAt', 'service.ipLimit', 'service.subscriptionUrl', 'service.linksNotice'],
        'service.expiring' => ['service.id', 'service.expiresAt', 'service.daysLeft'],
    ];

    public function getDescription(): string
    {
        return 'Bot templates service.detail (the customer card) and service.expiring (daysLeft): new defaults for unedited rows';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('bot_message_template')) {
            return;
        }

        foreach (self::NEW as $key => $bodies) {
            foreach ($bodies as $locale => $body) {
                $this->addSql(
                    'UPDATE bot_message_template SET body = ?, variables = ?, updated_at = NOW() WHERE template_key = ? AND locale = ? AND body IN (?, ?)',
                    [$body, json_encode(self::VARIABLES[$key], JSON_THROW_ON_ERROR), $key, $locale, self::OLD[$key][0], self::OLD[$key][1]]
                );
            }
        }
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable('bot_message_template')) {
            return;
        }

        foreach (self::NEW as $key => $bodies) {
            foreach ($bodies as $locale => $body) {
                $this->addSql(
                    'UPDATE bot_message_template SET body = ?, updated_at = NOW() WHERE template_key = ? AND locale = ? AND body = ?',
                    [self::OLD[$key]['en' === $locale ? 1 : 0], $key, $locale, $body]
                );
            }
        }
    }
}
