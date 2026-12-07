<?php

declare(strict_types=1);

namespace App\Payment\Application;

use App\Entity\Payment;
use App\Entity\VpnService;
use App\Module\Application\ClosedPanelFilter;
use App\Module\Application\RemoteAccessGate;
use App\Module\Application\UnknownProductTypeGuard;
use App\Payment\Domain\PaymentStatus;
use App\Shared\Infrastructure\TransactionRollback;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The scheduled half of M2e E1 (app:automation:run --only=orders): a new service's delivery message that is still due
 * (its settlement's process died before or while sending it, or nothing reached the customer) is sent once, by
 * PaymentCustomerNotifier::resendMissing() (which claims it, so a concurrent retry never sends it twice, and abandons it
 * when the service changed owner, is not active, or the delivery is older than PaymentDeliveryLog::MAX_AGE). One whose
 * payment is no longer confirmed or whose service is gone is abandoned here. Only counts are logged. PM2a: one whose
 * service has a product type without a module is left alone and stays due (fail closed, UnknownProductTypeGuard).
 * PM3b-2b (design 4.6): so is one whose panel's module or driver is disabled (counted as driver_unavailable).
 */
final class MissingDeliveryResender
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PaymentDeliveryLog $deliveryLog,
        private readonly PaymentCustomerNotifier $customerNotifier,
        private readonly TransactionRollback $transactionRollback,
        private readonly UnknownProductTypeGuard $unknownTypes,
        private readonly RemoteAccessGate $gate,
        private readonly ClosedPanelFilter $closedPanels,
    ) {
    }

    /**
     * @return array{due: int, resent: int, abandoned: int, driver_unavailable?: int} driver_unavailable only when above 0
     */
    public function run(int $limit, bool $dryRun = false): array
    {
        $summary = ['due' => 0, 'resent' => 0, 'abandoned' => 0];
        // PM3b-2b (no starvation): the deliveries of services on closed panels are left out before the LIMIT.
        $closed = $this->closedPanels->closedPanelIds();
        $onClosed = $this->deliveryLog->dueOnClosedPanels($closed);
        if ($onClosed > 0) {
            $summary['driver_unavailable'] = $onClosed;
        }
        foreach ($this->deliveryLog->due($limit, $closed) as $row) {
            ++$summary['due'];
            // An open, empty entity manager for every delivery (review R3): a flush that failed for the previous one
            // (e.g. its bot message log) closed it.
            $this->transactionRollback->resetEntityManager();
            $payment = $this->entityManager->find(Payment::class, $row['payment_id']);
            $service = $this->entityManager->find(VpnService::class, $row['service_id']);
            if (!$payment instanceof Payment || !$service instanceof VpnService || PaymentStatus::CONFIRMED !== $payment->getStatus()) {
                if (!$dryRun) {
                    $this->deliveryLog->abandon($row['service_id'], $row['order_id'], $payment instanceof Payment && $service instanceof VpnService ? 'payment_not_confirmed' : 'service_missing');
                }
                ++$summary['abandoned'];
                continue;
            }
            if ($this->unknownTypes->skips($service)) {
                continue;
            }
            if (null !== $this->gate->closedForService($service)) {
                // Left due, untouched: sent by the first run after the module or driver is enabled again.
                $summary['driver_unavailable'] = ($summary['driver_unavailable'] ?? 0) + 1;
                continue;
            }
            if (!$dryRun) {
                $this->customerNotifier->resendMissing($payment, $service);
                $after = $this->deliveryLog->state($row['service_id'], $row['order_id']);
                $summary['resent'] += PaymentDeliveryLog::SENT === $after ? 1 : 0;
                $summary['abandoned'] += PaymentDeliveryLog::ABANDONED === $after ? 1 : 0;
            }
        }

        return $summary;
    }
}
