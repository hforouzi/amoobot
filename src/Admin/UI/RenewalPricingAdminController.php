<?php

declare(strict_types=1);

namespace App\Admin\UI;

use App\Admin\Security\AdminModuleGate;
use App\Shop\Application\PlanPriceAdjustmentService;
use App\Security\AdminAuditLogger;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Bulk plan price adjustment (linked from the plans list). The renewal pricing and automation settings that used to
 * live here are tabs of SettingsAdminController now; their old URLs redirect there (LegacyAdminRoutes).
 */
#[Route('/admin')]
final class RenewalPricingAdminController extends AbstractController
{
    use TranslatedFlashes;

    public const CSRF = 'bulk_plan_price_adjustment';

    public function __construct(
        private readonly PlanPriceAdjustmentService $planPriceAdjustmentService,
        private readonly AdminModuleGate $modules,
    ) {
    }

    #[Route('/plans/bulk-adjust-prices', name: 'admin_bulk_plan_price_adjustment', methods: ['GET', 'POST'])]
    public function bulkPlanPriceAdjustment(Request $request, AdminAuditLogger $auditLogger): Response
    {
        $input = [
            'adjustmentType' => (string) $request->request->get('adjustmentType', 'percent'),
            'value' => trim((string) $request->request->get('value', '')),
            'direction' => (string) $request->request->get('direction', 'increase'),
            'field' => (string) $request->request->get('field', 'price'),
        ];
        $changes = [];

        if ($request->isMethod('POST') && !$this->isCsrfTokenValid(self::CSRF, (string) $request->request->get('_token'))) {
            $this->flash('danger', 'flash.csrf_expired');
        } elseif ($request->isMethod('POST')) {
            $direction = $input['direction'];
            $field = $input['field'];
            $value = $input['value'];
            $adjustmentType = $input['adjustmentType'];
            $percent = null;
            $amount = null;

            // PM3b-4: no per-GB target while the vpn module is off (the page does not offer it then).
            $fields = $this->modules->moduleEnabled(AdminModuleGate::VPN) ? ['price', 'pricePerGb', 'pricePerDay', 'all'] : ['price', 'pricePerDay', 'all'];
            if (!in_array($direction, ['increase', 'decrease'], true) || !in_array($field, $fields, true)) {
                $this->flash('danger', 'flash.bulk_price.invalid');
            } elseif (!is_numeric($value) || (float) $value < 0) {
                $this->flash('danger', 'flash.bulk_price.positive');
            } else {
                if ('amount' === $adjustmentType) {
                    $amount = (int) floor((float) $value);
                } else {
                    $percent = (float) $value;
                }

                $preview = $this->planPriceAdjustmentService->preview($direction, $field, $percent, $amount);
                $changes = $preview['changes'];
                if (!in_array('pricePerGb', $fields, true)) {
                    // "all" is the price and the price per day then: the per-GB prices stay as they are.
                    $changes = array_values(array_filter($changes, static fn (array $change): bool => 'pricePerGb' !== $change['field']));
                }

                if ('apply' === (string) $request->request->get('mode', 'preview')) {
                    if (!$request->request->has('confirm_apply')) {
                        $this->flash('warning', 'flash.bulk_price.confirm');
                    } else {
                        $applied = $this->planPriceAdjustmentService->apply($changes);
                        $auditLogger->record('plan.bulk_price_adjust', 'Plan', null, ['direction' => $direction, 'field' => $field, 'percent' => $percent, 'amount' => $amount, 'applied' => $applied]);
                        $this->flash('success', 'flash.bulk_price.applied', ['%count%' => $applied]);
                        $changes = [];
                    }
                }
            }
        }

        return $this->render('admin/bulk_plan_price_adjustment.html.twig', [
            'input' => $input,
            'changes' => $changes,
            'csrf' => self::CSRF,
        ]);
    }
}
