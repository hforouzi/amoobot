<?php

declare(strict_types=1);

namespace App\Bot\Application;

use App\Entity\VpnService;
use App\Provisioning\Application\CustomerAccessGuard;
use App\Provisioning\Application\FinalConfigLinkProvider;
use App\Subscription\Application\LinksUpdatingNotice;

final class VpnAccessMessageFormatter
{
    private const MAX_MESSAGE_LENGTH = 3500;

    public function __construct(
        private readonly FinalConfigLinkProvider $finalConfigLinkProvider,
        private readonly CustomerAccessGuard $accessGuard,
        private readonly LinksUpdatingNotice $linksUpdatingNotice,
        private readonly BotTextResolver $texts,
    ) {
    }

    /**
     * The headline (null: the bot template service.delivery.headline) and the fixed texts (service.delivery.*) are
     * editable in Bot Content; they are sent as HTML, so they are escaped here.
     *
     * @return list<string>
     */
    public function formatServiceAccessMessages(VpnService $service, ?string $headline = null, string $sourceFlow = 'telegram_access_message'): array
    {
        $headline ??= $this->texts->message('service.delivery.headline');
        $subscriptionUrl = (string) $this->accessGuard->subscriptionUrl($service);
        $subscriptionWithheld = '' === $subscriptionUrl && '' !== trim((string) ($service->getSubscriptionUrl() ?? ''));
        $linkSet = $this->finalConfigLinkProvider->getFinalLinkSetForService($service, $sourceFlow);
        $configLinks = $this->accessGuard->configLinks($service, $linkSet->finalLinks);
        // The display guard (plan-inbound-change.md 5.5): the single configs are withheld while they may name an inbound
        // the service left; the customer is told so, next to the subscription URL when there is one.
        $updating = $linkSet->linksPending ? $this->html($this->linksUpdatingNotice->text()) : null;

        if ('' === $subscriptionUrl && [] === $configLinks) {
            if (null !== $updating) {
                return [$subscriptionWithheld ? CustomerAccessGuard::SUPPORT_NOTICE."\n\n⏳ ".$updating : '⏳ '.$updating];
            }

            return [$subscriptionWithheld ? CustomerAccessGuard::SUPPORT_NOTICE : $this->text('service.delivery.no_access')];
        }

        $header = [
            $this->html($headline),
            '',
            $this->text('service.delivery.name_label'),
            $this->code($this->serviceName($service)),
        ];

        if ('' !== $subscriptionUrl) {
            $header[] = '';
            $header[] = $this->text('service.delivery.subscription_label');
            $header[] = sprintf('<a href="%s">%s</a>', $this->attr($subscriptionUrl), $this->text('service.delivery.subscription_open'));
            $header[] = '';
            $header[] = $this->text('service.delivery.copy_label');
            $header[] = $this->code($subscriptionUrl);
        } elseif ($subscriptionWithheld) {
            $header[] = '';
            $header[] = '⚠️ '.$this->html(CustomerAccessGuard::SUPPORT_NOTICE);
        }
        if (null !== $updating) {
            $header[] = '';
            $header[] = '⏳ '.$updating;
        }

        if ([] === $configLinks) {
            return $this->splitMessage(implode("\n", $header));
        }

        $messages = [];
        $configsLabel = $this->text('service.delivery.configs_label');
        $current = implode("\n", [...$header, '', $configsLabel]);
        foreach ($configLinks as $index => $configUrl) {
            $block = sprintf(
                "%d. <a href=\"%s\">%s</a>\n%s",
                $index + 1,
                $this->attr($configUrl),
                $this->text('service.delivery.config_link', ['config' => ['number' => $index + 1, 'numberFa' => $this->persianNumber($index + 1)]]),
                $this->code($configUrl)
            );

            if (mb_strlen($current."\n\n".$block) > self::MAX_MESSAGE_LENGTH) {
                $messages[] = $current;
                $current = $configsLabel."\n\n".$block;
                continue;
            }

            $current .= "\n\n".$block;
        }

        $messages[] = $current;

        return $messages;
    }

    private function serviceName(VpnService $service): string
    {
        foreach ([$service->getClientEmail(), $service->getUsername(), $service->getClientUuid(), $service->getRemoteId()] as $candidate) {
            $value = trim((string) $candidate);
            if ('' !== $value) {
                return $value;
            }
        }

        return sprintf('#%d', $service->getId() ?? 0);
    }

    /**
     * @return list<string>
     */
    private function splitMessage(string $message): array
    {
        $message = trim($message);
        if (mb_strlen($message) <= self::MAX_MESSAGE_LENGTH) {
            return [$message];
        }

        $chunks = [];
        $remaining = $message;
        while (mb_strlen($remaining) > self::MAX_MESSAGE_LENGTH) {
            $slice = mb_substr($remaining, 0, self::MAX_MESSAGE_LENGTH);
            $breakPos = mb_strrpos($slice, "\n\n");
            if (false === $breakPos || $breakPos < 1000) {
                $breakPos = mb_strrpos($slice, "\n");
            }
            if (false === $breakPos || $breakPos < 1000) {
                $breakPos = self::MAX_MESSAGE_LENGTH;
            }
            $chunks[] = trim(mb_substr($remaining, 0, (int) $breakPos));
            $remaining = trim(mb_substr($remaining, (int) $breakPos));
        }
        if ('' !== $remaining) {
            $chunks[] = $remaining;
        }

        return $chunks;
    }

    /**
     * A fixed text of the access message (bot template), escaped for HTML.
     *
     * @param array<string, mixed> $variables
     */
    private function text(string $key, array $variables = []): string
    {
        return $this->html($this->texts->message($key, $variables));
    }

    private function html(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function attr(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function code(string $value): string
    {
        return '<code>'.$this->html($value).'</code>';
    }

    private function persianNumber(int $number): string
    {
        return strtr((string) $number, [
            '0' => '۰',
            '1' => '۱',
            '2' => '۲',
            '3' => '۳',
            '4' => '۴',
            '5' => '۵',
            '6' => '۶',
            '7' => '۷',
            '8' => '۸',
            '9' => '۹',
        ]);
    }
}
