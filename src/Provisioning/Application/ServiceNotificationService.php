<?php

declare(strict_types=1);

namespace App\Provisioning\Application;

use App\Bot\Application\BotTextResolver;
use App\Bot\Infrastructure\TelegramApiClient;
use App\Bot\Infrastructure\TelegramApiRejected;
use App\Entity\ServiceNotificationLog;
use App\Entity\TelegramAccount;
use App\Entity\VpnService;
use App\Module\Application\ClosedPanelFilter;
use App\Module\Application\RemoteAccessGate;
use App\Module\Application\UnknownProductTypeGuard;
use App\Provisioning\Domain\VpnServiceStatus;
use App\Shared\Infrastructure\SafeErrorLog;
use App\Shared\Infrastructure\SettingValueProvider;
use Doctrine\ORM\EntityManagerInterface;

final class ServiceNotificationService
{
    /** PM3b-2b: services the last loadServices() left out because their module or driver is disabled. */
    private int $driverUnavailable = 0;

    private const SETTING_EXPIRY_DAYS = 'service.notify.expiry_days';
    private const SETTING_TRAFFIC_THRESHOLDS = 'service.notify.traffic_thresholds';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TelegramApiClient $telegramApiClient,
        private readonly BotTextResolver $botTextResolver,
        private readonly SettingValueProvider $settingValueProvider,
        private readonly UnknownProductTypeGuard $unknownTypes,
        private readonly RemoteAccessGate $gate,
        private readonly ClosedPanelFilter $closedPanels,
        private readonly string $serviceNotifyExpiryDays = '3,1',
        private readonly string $serviceNotifyTrafficThresholds = '50,80,95,100',
    ) {
    }

    public function sendExpiryWarnings(): NotificationSummary
    {
        return $this->sendExpiryWarningsWithOptions();
    }

    public function sendTrafficWarnings(): NotificationSummary
    {
        return $this->sendTrafficWarningsWithOptions();
    }

    public function sendExpiredNotifications(): NotificationSummary
    {
        return $this->sendExpiredNotificationsWithOptions();
    }

    public function sendExpiryWarningsWithOptions(bool $dryRun = false, int $limit = 100): NotificationSummary
    {
        $services = $this->loadServices($limit);
        $thresholds = $this->resolveThresholds(self::SETTING_EXPIRY_DAYS, $this->serviceNotifyExpiryDays, [3, 1], true);
        $now = new \DateTimeImmutable();

        $checked = 0;
        $sent = 0;
        $skipped = 0;
        $failed = 0;
        $undeliverable = 0;

        foreach ($services as $service) {
            ++$checked;

            $daysLeft = $this->expiryDaysLeft($service, $now);
            $expiresAt = $service->getExpiresAt();
            if (null === $daysLeft || !$expiresAt instanceof \DateTimeImmutable) {
                ++$skipped;
                continue;
            }

            $matched = false;
            foreach ($thresholds as $days) {
                if ($daysLeft > $days) {
                    continue;
                }

                $matched = true;
                $result = $this->dispatchNotification(
                    $service,
                    'expiry_warning',
                    sprintf('expiry_%d_days', $days),
                    $this->botTextResolver->message('service.expiring', [
                        'service' => [
                            'id' => (int) ($service->getId() ?? 0),
                            'expiresAt' => $expiresAt->format('Y-m-d H:i:s'),
                            'daysLeft' => $daysLeft,
                        ],
                    ]),
                    [
                        'thresholdDays' => $days,
                        'daysLeft' => $daysLeft,
                        'expiresAt' => $expiresAt->format('Y-m-d H:i:s'),
                    ],
                    $dryRun,
                    [
                        'inline_keyboard' => [
                            [[
                                'text' => '📦 مشاهده سرویس',
                                'callback_data' => 'service_view:'.((int) $service->getId()),
                            ]],
                        ],
                    ]
                );

                $this->applyResultCounters($result, $sent, $skipped, $failed, $undeliverable);
            }

            if (!$matched) {
                ++$skipped;
            }
        }

        return new NotificationSummary($checked, $sent, $skipped, $failed, $undeliverable, $this->driverUnavailable);
    }

    public function sendTrafficWarningsWithOptions(bool $dryRun = false, int $limit = 100): NotificationSummary
    {
        $services = $this->loadServices($limit);
        $thresholds = $this->resolveThresholds(self::SETTING_TRAFFIC_THRESHOLDS, $this->serviceNotifyTrafficThresholds, [50,80, 95, 100], false);

        $checked = 0;
        $sent = 0;
        $skipped = 0;
        $failed = 0;
        $undeliverable = 0;

        foreach ($services as $service) {
            ++$checked;

            $usagePercent = $this->trafficUsagePercent($service);
            if (null === $usagePercent) {
                ++$skipped;
                continue;
            }
            $limitGb = $service->getTrafficLimitGb();
            $usedGb = $service->getTrafficUsedGb();

            $matched = false;
            foreach ($thresholds as $threshold) {
                if ($usagePercent < $threshold) {
                    continue;
                }

                $matched = true;
                $type = $threshold >= 100 ? 'traffic_exhausted' : 'traffic_warning';
                $keyName = sprintf('traffic_%d', $threshold);

                $result = $this->dispatchNotification(
                    $service,
                    $type,
                    $keyName,
                    $threshold >= 100
                        ? $this->botTextResolver->message('service.traffic_exhausted', [
                            'service' => ['id' => (int) ($service->getId() ?? 0), 'trafficUsedPercent' => round($usagePercent, 2)],
                        ])
                        : $this->botTextResolver->message('service.traffic_low', [
                            'service' => ['id' => (int) ($service->getId() ?? 0), 'trafficUsedPercent' => round($usagePercent, 2)],
                        ]),
                    [
                        'thresholdPercent' => $threshold,
                        'usagePercent' => round($usagePercent, 2),
                        'trafficUsedGb' => $usedGb,
                        'trafficLimitGb' => $limitGb,
                    ],
                    $dryRun,
                    [
                        'inline_keyboard' => [[
                            [
                                'text' => '📦 مشاهده سرویس',
                                'callback_data' => 'service_view:'.((int) $service->getId()),
                            ],
                        ]],
                    ]
                );

                $this->applyResultCounters($result, $sent, $skipped, $failed, $undeliverable);
            }

            if (!$matched) {
                ++$skipped;
            }
        }

        return new NotificationSummary($checked, $sent, $skipped, $failed, $undeliverable, $this->driverUnavailable);
    }

    public function sendExpiredNotificationsWithOptions(bool $dryRun = false, int $limit = 100): NotificationSummary
    {
        $services = $this->loadServices($limit);
        $now = new \DateTimeImmutable();

        $checked = 0;
        $sent = 0;
        $skipped = 0;
        $failed = 0;
        $undeliverable = 0;

        foreach ($services as $service) {
            ++$checked;

            if (!$this->isExpiredForNotice($service, $now)) {
                ++$skipped;
                continue;
            }

            $result = $this->dispatchNotification(
                $service,
                'expired',
                'expired',
                $this->botTextResolver->message('service.expired', [
                    'service' => [
                        'id' => (int) ($service->getId() ?? 0),
                        'expiresAt' => $service->getExpiresAt()?->format('Y-m-d H:i:s') ?? '',
                    ],
                ]),
                [
                    'status' => $service->getStatus(),
                    'expiresAt' => $service->getExpiresAt()?->format('Y-m-d H:i:s'),
                ],
                $dryRun,
                [
                    'inline_keyboard' => [[
                        [
                            'text' => '📦 مشاهده سرویس',
                            'callback_data' => 'service_view:'.((int) $service->getId()),
                        ],
                    ]],
                ]
            );

            $this->applyResultCounters($result, $sent, $skipped, $failed, $undeliverable);
        }

        return new NotificationSummary($checked, $sent, $skipped, $failed, $undeliverable, $this->driverUnavailable);
    }

    /**
     * Records the notices the service's state would trigger now as already sent, without sending anything (the same
     * rules as the three send runs). For a service created from a client already on a panel (app:panel:import-clients):
     * one already expired, close to expiry or low on traffic is not messaged by the next run, so an import does not
     * message every returning customer at once; thresholds reached later still notify. Persisted, not flushed.
     *
     * @return int how many notices were recorded
     */
    public function markCurrentStateNotified(VpnService $service, string $source): int
    {
        $now = new \DateTimeImmutable();
        $keys = [];
        $daysLeft = $this->expiryDaysLeft($service, $now);
        if (null !== $daysLeft) {
            foreach ($this->resolveThresholds(self::SETTING_EXPIRY_DAYS, $this->serviceNotifyExpiryDays, [3, 1], true) as $days) {
                if ($daysLeft <= $days) {
                    $keys[] = ['expiry_warning', sprintf('expiry_%d_days', $days)];
                }
            }
        }
        $usagePercent = $this->trafficUsagePercent($service);
        if (null !== $usagePercent) {
            foreach ($this->resolveThresholds(self::SETTING_TRAFFIC_THRESHOLDS, $this->serviceNotifyTrafficThresholds, [50, 80, 95, 100], false) as $threshold) {
                if ($usagePercent >= $threshold) {
                    $keys[] = [$threshold >= 100 ? 'traffic_exhausted' : 'traffic_warning', sprintf('traffic_%d', $threshold)];
                }
            }
        }
        if ($this->isExpiredForNotice($service, $now)) {
            $keys[] = ['expired', 'expired'];
        }

        foreach ($keys as [$type, $keyName]) {
            $this->entityManager->persist((new ServiceNotificationLog())
                ->setService($service)
                ->setUser($service->getUser())
                ->setType($type)
                ->setKeyName($keyName)
                ->setSentAt($now)
                ->setPayload(['source' => $source, 'sent' => false]));
        }

        return count($keys);
    }

    /** Whole days until expiry (rounded up) of an active service that expires later; null when no expiry warning applies. */
    private function expiryDaysLeft(VpnService $service, \DateTimeImmutable $now): ?int
    {
        $expiresAt = $service->getExpiresAt();
        if (VpnServiceStatus::ACTIVE !== $service->getStatus() || !$expiresAt instanceof \DateTimeImmutable || $expiresAt <= $now) {
            return null;
        }

        return (int) ceil(($expiresAt->getTimestamp() - $now->getTimestamp()) / 86400);
    }

    /** Used traffic in percent of the limit; null for a deleted service or one without a limit or usage. */
    private function trafficUsagePercent(VpnService $service): ?float
    {
        $limitGb = $service->getTrafficLimitGb();
        $usedGb = $service->getTrafficUsedGb();
        if (VpnServiceStatus::DELETED === $service->getStatus() || null === $limitGb || $limitGb <= 0 || null === $usedGb || $usedGb < 0) {
            return null;
        }

        return ((float) $usedGb / (float) $limitGb) * 100;
    }

    private function isExpiredForNotice(VpnService $service, \DateTimeImmutable $now): bool
    {
        if (VpnServiceStatus::DELETED === $service->getStatus()) {
            return false;
        }

        return VpnServiceStatus::EXPIRED === $service->getStatus() || ($service->getExpiresAt() instanceof \DateTimeImmutable && $service->getExpiresAt() < $now);
    }

    /**
     * The services the three notification tasks look at. PM2a: a service of a type without a module is dropped here
     * (fail closed: no message), logged once per run by UnknownProductTypeGuard, and not counted. PM3b-2b (design
     * 4.6): so is one whose panel's module or driver is disabled (no message, no log row), counted in
     * $driverUnavailable for the summary of the task that loaded them.
     *
     * @return list<VpnService>
     */
    private function loadServices(int $limit): array
    {
        $query = $this->entityManager->getRepository(VpnService::class)
            ->createQueryBuilder('service')
            ->orderBy('service.id', 'DESC');

        if ($limit > 0) {
            $query->setMaxResults($limit);
        }

        $closed = $this->closedPanels->closedPanelIds();
        $this->driverUnavailable = $this->closedPanels->countClosed($query, 'service', 'service.panel', $closed);
        /** @var list<VpnService> $services */
        $services = $this->closedPanels->restrict($query, 'service.panel', $closed) ? $query->getQuery()->getResult() : [];

        $kept = [];
        foreach ($services as $service) {
            if ($this->unknownTypes->skips($service)) {
                continue;
            }
            if (null !== $this->gate->closedForService($service)) {
                ++$this->driverUnavailable;
                continue;
            }
            $kept[] = $service;
        }

        return $kept;
    }

    private function dispatchNotification(
        VpnService $service,
        string $type,
        string $keyName,
        string $text,
        array $payload,
        bool $dryRun,
        ?array $replyMarkup = null
    ): string {
        $existing = $this->entityManager->getRepository(ServiceNotificationLog::class)->findOneBy([
            'service' => $service,
            'type' => $type,
            'keyName' => $keyName,
        ]);

        if ($existing instanceof ServiceNotificationLog) {
            return 'skipped';
        }

        $account = $service->getUser()->getTelegramAccount();
        if (!$account instanceof TelegramAccount) {
            return 'skipped';
        }

        if ($dryRun) {
            return 'sent';
        }

        $result = 'sent';
        try {
            $this->telegramApiClient->sendMessageStrict($account->getTelegramId(), $text, $replyMarkup);
        } catch (\Throwable $e) {
            if (!$e instanceof TelegramApiRejected || !$e->isRecipientUnreachable()) {
                $this->log(sprintf(
                    'send_failed service_id=%d type="%s" key="%s" message="%s"',
                    (int) ($service->getId() ?? 0),
                    $type,
                    $keyName,
                    $this->sanitizeError($e->getMessage())
                ));

                return 'failed';
            }

            // The bot cannot reach this user (blocked, chat gone): sending again will not help, so the notice is recorded
            // below as handled, with the reason, and never retried.
            $reason = $this->undeliverableReason($e);
            $payload['undeliverable'] = $reason;
            $result = 'undeliverable';
            $this->log(sprintf('undeliverable service_id=%d type=%s key=%s reason=%s', (int) ($service->getId() ?? 0), $type, $keyName, $reason));
        }

        try {
            $log = (new ServiceNotificationLog())
                ->setService($service)
                ->setUser($service->getUser())
                ->setType($type)
                ->setKeyName($keyName)
                ->setSentAt(new \DateTimeImmutable())
                ->setPayload($payload);

            $this->entityManager->persist($log);
            $this->entityManager->flush();
        } catch (\Throwable $e) {
            $this->log(sprintf(
                'save_failed service_id=%d type="%s" key="%s" message="%s"',
                (int) ($service->getId() ?? 0),
                $type,
                $keyName,
                $this->sanitizeError($e->getMessage())
            ));

            return 'failed';
        }

        return $result;
    }

    /** A short reason for an unreachable recipient, for the log row and the log line (never the chat id). */
    private function undeliverableReason(TelegramApiRejected $e): string
    {
        $description = strtolower($e->description);

        return match (true) {
            str_contains($description, 'blocked') => 'blocked',
            str_contains($description, 'deactivated') => 'deactivated',
            str_contains($description, "can't initiate") => 'cant_initiate',
            str_contains($description, 'chat not found') => 'chat_not_found',
            str_contains($description, 'user not found') => 'user_not_found',
            str_contains($description, 'peer_id_invalid') => 'peer_id_invalid',
            403 === $e->errorCode => 'forbidden',
            default => 'unreachable',
        };
    }

    /**
     * @return list<int>
     */
    private function resolveThresholds(string $settingKey, string $fallback, array $default, bool $desc): array
    {
        $raw = $this->settingValueProvider->get($settingKey, $fallback);
        if (null === $raw || '' === trim($raw)) {
            return $default;
        }

        $parsed = [];
        foreach (explode(',', $raw) as $item) {
            $value = (int) trim($item);
            if ($value <= 0) {
                continue;
            }
            $parsed[] = $value;
        }

        if ([] === $parsed) {
            return $default;
        }

        $parsed = array_values(array_unique($parsed));
        if ($desc) {
            rsort($parsed);
        } else {
            sort($parsed);
        }

        return $parsed;
    }

    private function buildTrafficMessage(int $threshold): string
    {
        return match ($threshold) {
            50 => '⚠️ شما 5۰٪ حجم سرویس خود را مصرف کردهاید.',
            80 => '⚠️ شما ۸۰٪ حجم سرویس خود را مصرف کردهاید.',
            95 => '⚠️ حجم سرویس شما تقریباً رو به پایان است.',
            100 => '🔴 حجم سرویس شما به پایان رسیده است.',
            default => sprintf('⚠️ مصرف حجم سرویس شما به %d%% رسیده است.', $threshold),
        };
    }

    private function applyResultCounters(string $result, int &$sent, int &$skipped, int &$failed, int &$undeliverable): void
    {
        if ('sent' === $result) {
            ++$sent;
            return;
        }

        if ('undeliverable' === $result) {
            ++$undeliverable;
            return;
        }

        if ('failed' === $result) {
            ++$failed;
            return;
        }

        ++$skipped;
    }

    private function sanitizeError(string $message): string
    {
        $safe = trim($message);
        $safe = preg_replace('/https?:\/\/\S+/i', '[url-redacted]', $safe) ?? $safe;
        $safe = preg_replace('/\s+/', ' ', $safe) ?? $safe;

        return mb_substr($safe, 0, 300);
    }

    private function log(string $message): void
    {
        SafeErrorLog::write('[ServiceNotificationService] '.$message);
    }
}
