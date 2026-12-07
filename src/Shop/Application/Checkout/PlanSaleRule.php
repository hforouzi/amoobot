<?php

declare(strict_types=1);

namespace App\Shop\Application\Checkout;

use App\Entity\Order;
use App\Entity\Plan;
use App\Entity\TrialPlan;
use App\Entity\VpnInbound;
use App\Entity\VpnService;
use App\Module\Application\RemoteAccessGate;
use App\Module\Application\VpnPanelCapabilities;
use App\Shop\Application\Catalog\TrialBackingPlans;
use App\Shop\Application\MultiInboundSettings;
use App\Shop\Domain\MultiInboundSale;
use App\Shop\Domain\OrderType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Whether a plan is sold, at every decision point (docs/design/multi-inbound-plans.md 4, D3; M2c F1). The rule itself
 * is MultiInboundSale::blocker(); this class feeds it plans.multi_inbound_enabled (read at most once per call, and only
 * when a plan has additional inbounds) and, for an order, the inbounds it was created with.
 *
 * - isSellable() / sellable(): listed and chosen (PlanCatalog: bot, Mini App, resellers);
 * - acceptsOrders(): a chosen plan becomes an order (draft confirmation, the bot's custom-draft payment);
 * - acceptsTrial(): a trial is claimed (TrialAccountService): its backing plan keeps one inbound (M2d B5);
 * - acceptsPayment(): an order is paid (PaymentStarter, WalletPayment): by its snapshot (Order::planInboundSnapshot()),
 *   or the live plan for an order without one. Renewals and add-traffic orders are not decided here: they only change
 *   the existing client (one email, all its inbounds), whatever the switch.
 *
 * A plan without additional inbounds is sold exactly as before.
 *
 * A trial's backing plan (TrialBackingPlans) is never sold, listed, ordered or paid as a new service, even when its row
 * is active and priced (activated by SQL, say): only acceptsTrial() takes it.
 *
 * PM3b-3a (docs/design/product-modules.md 4.6): nothing is sold on a closed panel (RemoteAccessGate::closedForPanel():
 * the vpn module disabled, or the driver of the panel of the plan's primary or any additional inbound disabled). Every
 * method above says no for such a plan, before any payment; offersTrial() leaves such a trial out of the lists, and
 * acceptsServiceOrder() / acceptsPayment() refuse renewals and add-traffic orders of a service on a closed panel. An
 * order already paid is not decided here (its settlement meets the transport gate). With everything enabled, nothing
 * changes.
 */
final class PlanSaleRule
{
    public function __construct(
        private readonly MultiInboundSettings $settings,
        private readonly EntityManagerInterface $entityManager,
        private readonly TrialBackingPlans $trialBacking,
        private readonly VpnPanelCapabilities $capabilities,
        private readonly RemoteAccessGate $gate,
    ) {
    }

    public function isSellable(Plan $plan): bool
    {
        return $plan->isAvailableForSale($this->switch(), $this->capabilities->forPanel(...)) && !$this->trialBacking->isBacking($plan) && $this->panelsOpen($plan);
    }

    /**
     * @param list<Plan> $plans
     *
     * @return list<Plan>
     */
    public function sellable(array $plans): array
    {
        $switch = $this->switch();
        $plans = array_values(array_filter($plans, fn (Plan $plan): bool => $plan->isAvailableForSale($switch, $this->capabilities->forPanel(...)) && $this->panelsOpen($plan)));
        // One query for the whole list.
        $backing = $this->trialBacking->backingAmong(array_values(array_filter(array_map(static fn (Plan $plan): ?int => $plan->getId(), $plans))));

        return [] === $backing ? $plans : array_values(array_filter($plans, static fn (Plan $plan): bool => !in_array($plan->getId(), $backing, true)));
    }

    /** A chosen plan may still become an order: active, and the multi-inbound rule holds. */
    public function acceptsOrders(Plan $plan): bool
    {
        return $plan->isActive() && null === $plan->multiInboundSaleBlocker($this->switch(), $this->capabilities->forPanel(...)) && !$this->trialBacking->isBacking($plan)
            && $this->panelsOpen($plan);
    }

    /**
     * A trial may be claimed on this backing plan (TrialPlan::getBackingPlan()): trial plans keep one inbound, so one with
     * additional inbounds (written before M2d, around the save rule) is never provisioned, whatever the switch.
     */
    public function acceptsTrial(Plan $backingPlan): bool
    {
        return !$backingPlan->hasAdditionalInbounds() && $this->panelsOpen($backingPlan);
    }

    /** PM3b-3a: a trial plan is listed (bot, Mini App) only while its inbound's panel is open. */
    public function offersTrial(TrialPlan $trialPlan): bool
    {
        return null === $this->gate->closedForPanel($trialPlan->getInbound()?->getPanel());
    }

    /**
     * PM3b-3a: a renewal or add-traffic order may be created and paid for this service: its panel is open (the vpn module
     * and the panel's driver enabled; RemoteAccessGate::closedForService()).
     */
    public function acceptsServiceOrder(VpnService $service): bool
    {
        return null === $this->gate->closedForService($service);
    }

    /**
     * An order may be paid now: for a new service, its plan is active and the multi-inbound rule holds for the inbounds
     * the order was created with (an inbound of the snapshot deleted since blocks it), and their panels are open. A
     * renewal or add-traffic order: its service's panel is open (acceptsServiceOrder()). Other order types: always.
     */
    public function acceptsPayment(Order $order): bool
    {
        if (in_array($order->getType(), [OrderType::RENEWAL, OrderType::ADD_TRAFFIC], true)) {
            $service = $order->getTargetService();

            return !$service instanceof VpnService || $this->acceptsServiceOrder($service);
        }
        if (OrderType::NEW_SERVICE !== $order->getType()) {
            return true;
        }
        $plan = $order->requirePlan();
        if (!$plan->isActive() || $this->trialBacking->isBacking($plan)) {
            return false;
        }
        $snapshot = $order->planInboundSnapshot();
        if (null === $snapshot) {
            return null === $plan->multiInboundSaleBlocker($this->switch(), $this->capabilities->forPanel(...)) && $this->panelsOpen($plan);
        }
        if ([] === $snapshot['additional']) {
            $primary = $plan->getInbound();
            if (null !== $snapshot['primary'] && $primary?->getId() !== $snapshot['primary']) {
                // The plan's inbound changed since the order was created: the snapshot's (when it still exists) decides.
                $primary = $this->entityManager->getRepository(VpnInbound::class)->find($snapshot['primary']) ?? $primary;
            }

            return $this->inboundsOpen($primary, []);
        }
        $repository = $this->entityManager->getRepository(VpnInbound::class);
        $additional = [];
        foreach ($snapshot['additional'] as $id) {
            $additional[] = $repository->find($id) ?? null;
        }
        $primary = null === $snapshot['primary'] ? null : $repository->find($snapshot['primary']);
        if (in_array(null, $additional, true) || !$primary instanceof VpnInbound) {
            return false;
        }

        /** @var list<VpnInbound> $additional */
        return null === MultiInboundSale::blocker($primary, $additional, $this->switch(), $this->capabilities->forPanel(...))
            && $this->inboundsOpen($primary, $additional);
    }

    /** PM3b-3a: the panels of the plan's primary inbound and of every additional inbound are open. */
    private function panelsOpen(Plan $plan): bool
    {
        return $this->inboundsOpen($plan->getInbound(), $plan->hasAdditionalInbounds() ? $plan->getAdditionalInbounds() : []);
    }

    /**
     * Without a primary inbound only the vpn module decides (RemoteAccessGate::closedForPanel(null)).
     *
     * @param list<VpnInbound> $additional
     */
    private function inboundsOpen(?VpnInbound $primary, array $additional): bool
    {
        if (null !== $this->gate->closedForPanel($primary?->getPanel())) {
            return false;
        }
        foreach ($additional as $inbound) {
            if (null !== $this->gate->closedForPanel($inbound->getPanel())) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return \Closure(): bool the switch, read on first use and remembered by this closure only
     */
    private function switch(): \Closure
    {
        $value = null;

        return function () use (&$value): bool {
            return $value ??= $this->settings->enabled();
        };
    }
}
