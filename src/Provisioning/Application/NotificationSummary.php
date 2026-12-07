<?php

declare(strict_types=1);

namespace App\Provisioning\Application;

final class NotificationSummary
{
    public function __construct(
        public readonly int $checked,
        public readonly int $sent,
        public readonly int $skipped,
        public readonly int $failed,
        // Not sent because the bot cannot reach the recipient (blocked, chat not found...): recorded, never retried, not a failure.
        public readonly int $undeliverable = 0,
        // PM3b-2b: services left alone (no message) because their panel's module or driver is disabled.
        public readonly int $driverUnavailable = 0,
    ) {
    }

    public function merge(NotificationSummary $other): self
    {
        return new self(
            checked: $this->checked + $other->checked,
            sent: $this->sent + $other->sent,
            skipped: $this->skipped + $other->skipped,
            failed: $this->failed + $other->failed,
            undeliverable: $this->undeliverable + $other->undeliverable,
            // The three notification tasks look at the same services: the largest count, not their sum.
            driverUnavailable: max($this->driverUnavailable, $other->driverUnavailable),
        );
    }
}
