<?php

declare(strict_types=1);

namespace App\Command;

use App\Broadcast\BroadcastSender;
use App\Module\Application\ProductModuleResolver;
use App\Module\Application\UnknownProductTypeGuard;
use App\Module\Domain\ProductModuleInterface;
use App\Payment\Application\MissingDeliveryResender;
use App\Payment\Application\Reconcile\TetraminatorReconciler;
use App\Payment\Application\Reconcile\TetraminatorRunSummary;
use App\Payment\Application\StuckPaymentReminder;
use App\Provisioning\Application\AutomationSettingsProvider;
use App\Provisioning\Application\InboundAttachScheduler;
use App\Provisioning\Application\InboundMoveScheduler;
use App\Provisioning\Application\ServiceExpiryChecker;
use App\Provisioning\Application\ServiceNotificationService;
use App\Provisioning\Application\ServiceUsageSyncService;
use App\Provisioning\Application\VpnProductModule;
use App\Reseller\Application\ClaimMaintenance;
use App\Shared\Infrastructure\TransactionRollback;
use App\Shop\Application\IncompleteOrderExpiryService;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:automation:run', description: 'Run service lifecycle automation tasks in one safe command')]
final class AutomationRunCommand extends Command
{
    public function __construct(
        private readonly AutomationSettingsProvider $automationSettingsProvider,
        private readonly ServiceUsageSyncService $serviceUsageSyncService,
        private readonly ServiceExpiryChecker $serviceExpiryChecker,
        private readonly ProductModuleResolver $productModules,
        private readonly ServiceNotificationService $serviceNotificationService,
        private readonly IncompleteOrderExpiryService $incompleteOrderExpiryService,
        private readonly StuckPaymentReminder $stuckPaymentReminder,
        private readonly BroadcastSender $broadcastSender,
        private readonly LoggerInterface $logger,
        private readonly ClaimMaintenance $claimMaintenance,
        private readonly InboundAttachScheduler $inboundAttachScheduler,
        private readonly MissingDeliveryResender $missingDeliveryResender,
        private readonly TransactionRollback $transactionRollback,
        private readonly InboundMoveScheduler $inboundMoveScheduler,
        private readonly TetraminatorReconciler $tetraminatorReconciler,
        private readonly ClockInterface $clock,
        private readonly UnknownProductTypeGuard $unknownTypes,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show automation results without saving/sending')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Max services to process per task; falls back to automation.batch_limit', null)
            ->addOption('only', null, InputOption::VALUE_REQUIRED, 'Run only orders|sync|expiry|notifications|suspend|broadcasts|claims|attach-inbounds|inbound-moves|tetraminator|all ("all" leaves out tetraminator)', 'all');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $only = strtolower(trim((string) $input->getOption('only')));
        $onlyOptions = ['orders', 'sync', 'expiry', 'notifications', 'suspend', 'broadcasts', 'claims', 'attach-inbounds', 'inbound-moves', 'tetraminator', 'all'];

        if (!in_array($only, $onlyOptions, true)) {
            $io->error('--only option must be one of: orders, sync, expiry, notifications, suspend, broadcasts, claims, attach-inbounds, inbound-moves, tetraminator, all.');

            return Command::FAILURE;
        }

        // One "unknown_product_type" line per service and run, whichever jobs of this run meet it (PM2a).
        $this->unknownTypes->reset();

        $limitOption = $input->getOption('limit');
        $limit = null !== $limitOption ? max(1, (int) $limitOption) : $this->automationSettingsProvider->batchLimit();

        $checked = 0;
        $updated = 0;
        $suspended = 0;
        $notified = 0;
        $failed = 0;
        $skipped = 0;
        $broadcasts = 0;
        $undeliverable = 0;

        if ($this->shouldRun($only, 'orders')) {
            // Each task of the orders job on its own (M2e E1 review R3): a failure is logged and counted, never skips the
            // next task, and the next one starts with an open, empty entity manager (a failed flush closes it).
            try {
                if ($this->automationSettingsProvider->expireIncompleteOrdersEnabled()) {
                    $summary = $this->incompleteOrderExpiryService->expire($dryRun, null, $limit);
                    $updated += (int) $summary['draftsExpired'] + (int) $summary['ordersExpired'];
                    $this->logger->info('automation_task_completed', ['task' => 'expire_incomplete_orders', 'summary' => $summary]);
                } else {
                    $this->logger->info('automation_task_skipped_by_setting', ['task' => 'expire_incomplete_orders']);
                }
            } catch (\Throwable $e) {
                ++$failed;
                $this->logger->error('automation_task_failed', ['task' => 'expire_incomplete_orders', 'error' => $e->getMessage()]);
            }

            // Not behind a toggle: a payment waiting for an admin (money taken, nothing delivered) must not be forgotten.
            $this->transactionRollback->rollBack();
            $this->transactionRollback->resetEntityManager();
            try {
                $summary = $this->stuckPaymentReminder->remind($dryRun, $limit);
                $notified += $summary['reminded'];
                $this->logger->info('automation_task_completed', ['task' => 'remind_stuck_payments', 'summary' => $summary]);
            } catch (\Throwable $e) {
                ++$failed;
                $this->logger->error('automation_task_failed', ['task' => 'remind_stuck_payments', 'error' => $e->getMessage()]);
            }

            // Not behind a toggle either: a paid new service whose delivery message never went out (M2e E1).
            $this->transactionRollback->rollBack();
            $this->transactionRollback->resetEntityManager();
            try {
                $summary = $this->missingDeliveryResender->run($limit, $dryRun);
                $notified += $summary['resent'];
                $this->noteDriverUnavailable($io, 'orders (missing deliveries)', $summary['driver_unavailable'] ?? 0);
                $this->logger->info('automation_task_completed', ['task' => 'resend_missing_deliveries', 'summary' => $summary]);
            } catch (\Throwable $e) {
                ++$failed;
                $this->logger->error('automation_task_failed', ['task' => 'resend_missing_deliveries', 'error' => $e->getMessage()]);
            }
        }

        if ($this->shouldRun($only, 'sync')) {
            if ($this->automationSettingsProvider->syncUsageEnabled()) {
                $summary = $this->serviceUsageSyncService->syncActiveServices($limit, $dryRun);
                $checked += $summary->checked;
                $updated += $summary->updated;
                $failed += $summary->failed;
                $skipped += $summary->skipped;
                $this->noteDriverUnavailable($io, 'sync', $summary->driverUnavailable);
                $this->logger->info('automation_task_completed', ['task' => 'sync_usage', 'summary' => self::summaryOf($summary)]);
            } else {
                $this->logger->info('automation_task_skipped_by_setting', ['task' => 'sync_usage']);
            }
        }

        if ($this->shouldRun($only, 'expiry')) {
            if ($this->automationSettingsProvider->checkExpiryEnabled()) {
                $summary = $this->serviceExpiryChecker->checkAll($dryRun, $limit);
                $checked += $summary->checked;
                $updated += $summary->updated;
                $failed += $summary->failed;
                $skipped += $summary->skipped;
                $this->noteDriverUnavailable($io, 'expiry', $summary->driverUnavailable);
                $this->logger->info('automation_task_completed', ['task' => 'check_expiry', 'summary' => self::summaryOf($summary)]);
            } else {
                $this->logger->info('automation_task_skipped_by_setting', ['task' => 'check_expiry']);
            }
        }

        if ($this->shouldRun($only, 'suspend')) {
            // The 'vpn' module's job path (ServiceAutoSuspendService), until PM5a runs every enabled module's tasks. A
            // service of a type without a module is skipped there (PM2a, UnknownProductTypeGuard).
            if ($this->automationSettingsProvider->autoSuspendExpiredEnabled()) {
                $summary = $this->productModules->forType(VpnProductModule::TYPE)->runLifecycleTask(ProductModuleInterface::LIFECYCLE_EXPIRY, $limit, $dryRun);
                $checked += $summary->checked;
                $suspended += $summary->suspended;
                $failed += $summary->failed;
                $skipped += $summary->skipped;
                $this->noteDriverUnavailable($io, 'suspend (expired)', $summary->driverUnavailable);
                $this->logger->info('automation_task_completed', ['task' => 'auto_suspend_expired', 'summary' => self::summaryOf($summary)]);
            } else {
                $this->logger->info('automation_task_skipped_by_setting', ['task' => 'auto_suspend_expired']);
            }

            if ($this->automationSettingsProvider->autoSuspendTrafficExhaustedEnabled()) {
                $summary = $this->productModules->forType(VpnProductModule::TYPE)->runLifecycleTask(ProductModuleInterface::LIFECYCLE_TRAFFIC, $limit, $dryRun);
                $checked += $summary->checked;
                $suspended += $summary->suspended;
                $failed += $summary->failed;
                $skipped += $summary->skipped;
                $this->noteDriverUnavailable($io, 'suspend (traffic)', $summary->driverUnavailable);
                $this->logger->info('automation_task_completed', ['task' => 'auto_suspend_traffic_exhausted', 'summary' => self::summaryOf($summary)]);
            } else {
                $this->logger->info('automation_task_skipped_by_setting', ['task' => 'auto_suspend_traffic_exhausted']);
            }
        }

        if ($this->shouldRun($only, 'notifications')) {
            if ($this->automationSettingsProvider->sendNotificationsEnabled()) {
                $summary = $this->serviceNotificationService->sendExpiryWarningsWithOptions($dryRun, $limit)
                    ->merge($this->serviceNotificationService->sendTrafficWarningsWithOptions($dryRun, $limit))
                    ->merge($this->serviceNotificationService->sendExpiredNotificationsWithOptions($dryRun, $limit));
                $checked += $summary->checked;
                $notified += $summary->sent;
                $failed += $summary->failed;
                $skipped += $summary->skipped;
                $undeliverable += $summary->undeliverable;
                $this->noteDriverUnavailable($io, 'notifications', $summary->driverUnavailable);
                $this->logger->info('automation_task_completed', ['task' => 'send_notifications', 'summary' => self::summaryOf($summary)]);
            } else {
                $this->logger->info('automation_task_skipped_by_setting', ['task' => 'send_notifications']);
            }
        }

        if ($this->shouldRun($only, 'broadcasts')) {
            if ($this->automationSettingsProvider->broadcastsEnabled()) {
                $summary = $this->broadcastSender->runDue($limit, $dryRun);
                $broadcasts += $summary->broadcasts;
                $notified += $summary->sent;
                $failed += $summary->failed;
                $skipped += $summary->skipped;
                $this->logger->info('automation_task_completed', ['task' => 'broadcasts', 'summary' => $summary->toArray()]);
            } else {
                $this->logger->info('automation_task_skipped_by_setting', ['task' => 'broadcasts']);
            }
        }

        // Claim links (app:claims:expire): expire links past their time, retry pending panel updates. Not behind an
        // automation switch and run whatever reseller.claims_enabled says: it only tidies up (nothing when unused).
        if ($this->shouldRun($only, 'claims')) {
            try {
                $expired = $this->claimMaintenance->expire($limit, $dryRun);
                $sync = $this->claimMaintenance->retryPanelSync($limit, $dryRun);
                $updated += $expired + $sync['synced'];
                $this->noteDriverUnavailable($io, 'claims', $sync['driver_unavailable'] ?? 0);
                $this->logger->info('automation_task_completed', ['task' => 'claims', 'summary' => ['expired' => $expired] + $sync]);
            } catch (\Throwable $e) {
                ++$failed;
                $this->logger->error('automation_task_failed', ['task' => 'claims', 'error' => $e->getMessage()]);
            }
        }

        // Additional inbounds of multi-inbound plans (app:services:attach-inbounds): retry the failed ones that are due,
        // compare the others with the panel, alert. Gated by plans.multi_inbound_enabled and plans.attach_retry_enabled
        // (nothing at all while the switch is off), not by an automation toggle.
        if ($this->shouldRun($only, 'attach-inbounds')) {
            try {
                $run = $this->inboundAttachScheduler->run($limit, $dryRun);
                $checked += $run->services;
                $updated += $run->attached + $run->foundAttached;
                $notified += $run->alertsSent;
                $skipped += $run->skipped;
                if ($run->driverDisabled > 0) {
                    $io->note(sprintf('attach-inbounds: %d service(s) skipped, their panel\'s module or driver is disabled (nothing read or changed).', $run->driverDisabled));
                }
                $this->logger->info('automation_task_completed', ['task' => 'attach_inbounds', 'summary' => $run->toArray()]);
            } catch (\Throwable $e) {
                ++$failed;
                $this->logger->error('automation_task_failed', ['task' => 'attach_inbounds', 'error' => $e->getMessage()]);
            }
        }

        // Moving existing services to a plan's new inbound (app:plan:apply-inbounds): the open runs' due moves, retries and
        // retirements. Gated by plans.inbound_move_enabled (nothing at all while off), not by an automation toggle.
        // --limit does not apply: plans.inbound_move_batch_size and the task's time budget do.
        if ($this->shouldRun($only, 'inbound-moves')) {
            try {
                $run = $this->inboundMoveScheduler->run($dryRun);
                $checked += $dryRun ? $run->due : $run->moved + $run->retired + $run->failed + $run->skipped;
                $updated += $run->moved + $run->retired;
                $notified += $run->alertsSent;
                $skipped += $run->skipped;
                $failed += $run->errors;
                if ($run->driverDisabled > 0) {
                    $io->note(sprintf('inbound-moves: %d run(s) or move(s) skipped, their panel\'s module or driver is disabled (nothing read or changed).', $run->driverDisabled));
                }
                $this->logger->info('automation_task_completed', ['task' => 'inbound_moves', 'summary' => $run->toArray()]);
            } catch (\Throwable $e) {
                ++$failed;
                $this->logger->error('automation_task_failed', ['task' => 'inbound_moves', 'class' => $e::class]);
            }
        }

        // Tetraminator payments (design: docs/plugins/tetraminator-gateway/design.md, decision 4): ask about the due
        // ones, expire dead invoices. Only with --only=tetraminator, never in "all": its timer has a lock group of its
        // own (two runs must never ask the provider at once) and its exit code means "an admin is needed".
        // --limit does not apply: the task's own limits do (40 inquiries, 150 s, 3 errors in a row).
        if ('tetraminator' === $only) {
            try {
                $run = $this->tetraminatorReconciler->runDue($this->clock->now(), $dryRun);
                $checked += $run->due;
                $updated += $run->settled + $run->review + $run->expired;
                $skipped += $run->leftOver;
                if ($run->needsAttention()) {
                    ++$failed;
                }
                $this->logger->info('automation_task_completed', ['task' => 'tetraminator', 'summary' => $run->toArray()]);
                $this->reportTetraminator($io, $run);
            } catch (\Throwable $e) {
                ++$failed;
                $this->logger->error('automation_task_failed', ['task' => 'tetraminator', 'class' => $e::class]);
            }
        }

        $io->section('Summary');
        $io->listing([
            sprintf('checked: %d', $checked),
            sprintf('updated: %d', $updated),
            sprintf('suspended: %d', $suspended),
            sprintf('notified: %d', $notified),
            sprintf('broadcasts: %d', $broadcasts),
            sprintf('failed: %d', $failed),
            sprintf('skipped: %d', $skipped),
            sprintf('undeliverable: %d', $undeliverable),
        ]);

        if ($dryRun) {
            $io->note('Dry-run mode: no data was saved and no notifications were sent (counters show simulated actions).');
        }

        return $failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    private function reportTetraminator(SymfonyStyle $io, TetraminatorRunSummary $run): void
    {
        $io->section('Tetraminator');
        $io->listing([
            sprintf('due: %d of %d', $run->due, $run->candidates),
            sprintf('asked: %d', $run->asked),
            sprintf('settled: %d, review: %d', $run->settled, $run->review),
            sprintf('not paid: %d, expired: %d', $run->notPaid, $run->expired),
            sprintf('errors: %d', $run->verifyFailed + $run->errors),
            sprintf('left for the next run: %d', $run->leftOver),
        ]);
        if ($run->verifyFailed > 0) {
            $io->warning(sprintf('%d inquiries failed (network, 5xx); asked again next run.', $run->verifyFailed));
        }
        if ($run->accountRefused) {
            $io->error('Tetraminator refused the API key or the store (401/403). Check the gateway.');
        }
        if ($run->driverUnavailable) {
            $io->error('The Tetraminator driver is unavailable while payments are open. Check the plugin.');
        }
        if ($run->overdueUnanswered > 0) {
            $io->error(sprintf('%d open payments have no well-formed answer 1 h past their invoice.', $run->overdueUnanswered));
        }
    }

    private function shouldRun(string $only, string $task): bool
    {
        return 'all' === $only || $only === $task;
    }

    /**
     * PM3b-2b (design 4.6): one note per task that left services alone because their panel's module or driver is
     * disabled. They are not failures: the job exits 0 and its timer stays green.
     */
    private function noteDriverUnavailable(SymfonyStyle $io, string $task, int $count): void
    {
        if ($count > 0) {
            $io->note(sprintf('%s: %d service(s) skipped, their panel\'s module or driver is disabled (nothing read or changed).', $task, $count));
        }
    }

    /**
     * A task summary for the log: driver_unavailable only when some service was left alone, so the summaries of
     * today's runs stay as they were.
     *
     * @return array<string, mixed>
     */
    private static function summaryOf(object $summary): array
    {
        $array = get_object_vars($summary);
        $count = (int) ($array['driverUnavailable'] ?? 0);
        unset($array['driverUnavailable']);

        return $count > 0 ? $array + ['driver_unavailable' => $count] : $array;
    }
}
