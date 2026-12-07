<?php

declare(strict_types=1);

namespace App\Provisioning\Application;

final class ExpirySummary
{
    public function __construct(
        public readonly int $checked,
        public readonly int $updated,
        public readonly int $failed,
        public readonly int $skipped,
        // PM3b-2b: services left alone, before any read or write, because their panel's module or driver is disabled.
        public readonly int $driverUnavailable = 0,
    ) {
    }
}
