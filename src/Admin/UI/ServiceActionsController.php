<?php

declare(strict_types=1);

namespace App\Admin\UI;

use App\Admin\Application\ServiceActions;
use App\Entity\AdminUser;
use App\Entity\VpnService;
use App\MiniApp\Admin\AdminText;
use App\MiniApp\Checkout\CheckoutFailure;
use App\MiniApp\Checkout\CheckoutIdempotency;
use App\Provisioning\Application\ServiceAdministration;
use App\Provisioning\Application\ServiceAdminOutcome;
use App\Security\AdminAuditLogger;
use App\Security\AdminPermission;
use App\Shared\Domain\SecretRedactor;
use App\Shared\Infrastructure\SafeErrorLog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

final class ServiceActionsController extends AbstractController
{
    use TranslatedFlashes;

    private const ACTIONS = ['suspend', 'activate', 'reset_usage', 'extend', 'add_traffic', 'resend'];

    #[Route('/admin/vpn-service/{id}/action/{action}', name: 'admin_vpn_service_action', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function action(VpnService $service, string $action, Request $request, ServiceActions $actions, CheckoutIdempotency $idempotency, AdminAuditLogger $audit, #[Autowire(service: 'limiter.admin_web_action')] RateLimiterFactory $limiter, #[Autowire('%kernel.secret%')] string $secret): Response
    {
        if (!in_array($action, self::ACTIONS, true)) {
            throw $this->createNotFoundException();
        }
        $this->denyAccessUnlessGranted(('resend' === $action ? AdminPermission::SERVICES_ASSIST : AdminPermission::SERVICES_MANAGE)->value);
        $admin = $this->getUser();
        if (!$admin instanceof AdminUser || null === $admin->getId()) {
            throw $this->createAccessDeniedException();
        }
        $amountAction = in_array($action, ['extend', 'add_traffic'], true);
        $max = 'extend' === $action ? ServiceAdministration::MAX_DAYS : ServiceAdministration::MAX_TRAFFIC_GB;
        $amount = $amountAction ? AdminText::integer($request->isMethod('POST') ? $request->request->get('amount') : $request->query->get('amount')) : null;
        $validAmount = null !== $amount && $amount >= 1 && $amount <= $max;
        $csrf = 'vpn_service_action_'.$action.'_'.$service->getId();
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid($csrf, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $key = $request->request->getString('_key');
            $signature = hash_hmac('sha256', $admin->getId().':'.$service->getId().':'.$action.':'.($amount ?? '').':'.$key, $secret);
            if (!hash_equals($signature, $request->request->getString('_signature'))) {
                throw $this->createAccessDeniedException();
            }
            if ($amountAction && !$validAmount) {
                $this->flash('danger', 'ad5.invalid_amount');
                return $this->redirectToRoute('admin_vpn_service_action', ['id' => $service->getId(), 'action' => $action]);
            }
            if (!$limiter->create('admin:'.$admin->getId())->consume()->isAccepted()) {
                return new Response('Too many requests', Response::HTTP_TOO_MANY_REQUESTS);
            }
            try {
                $result = $idempotency->claimOnce($service->getUser(), $request->request->getString('_key'), 'web:'.$admin->getId().':'.$action.':'.$service->getId(), function () use ($service, $action, $amount, $actions, $audit, $admin): array {
                    $error = null;
                    try {
                        $outcome = match ($action) {
                            'suspend' => $actions->suspend($service),
                            'activate' => $actions->activate($service),
                            'reset_usage' => $actions->resetUsage($service),
                            'extend' => $actions->extend($service, (int) $amount),
                            'add_traffic' => $actions->addTraffic($service, (int) $amount),
                            'resend' => $actions->resend($service) ? ServiceAdminOutcome::DONE : ServiceAdminOutcome::NOT_ALLOWED,
                        };
                    } catch (\Throwable $exception) {
                        $error = (new \ReflectionClass($exception))->getShortName();
                        SafeErrorLog::write(sprintf('[ServiceActionsController] action_failed class=%s service_id=%d action=%s admin_id=%d message="%s"', $error, $service->getId(), $action, $admin->getId(), AdminText::safe(SecretRedactor::redactAccess($exception->getMessage())) ?? '[withheld]'));
                        $outcome = ServiceAdminOutcome::PANEL_FAILED;
                    }
                    $details = ['outcome' => $outcome->value, 'source' => 'web'];
                    if (null !== $error) { $details['error'] = $error; }
                    if ('extend' === $action) { $details['days'] = $amount; }
                    if ('add_traffic' === $action) { $details['gb'] = $amount; }
                    $audit->record('service.'.$action, 'VpnService', $service->getId(), $details);
                    return ['outcome' => $outcome->value];
                });
                $outcome = ServiceAdminOutcome::tryFrom((string) ($result['outcome'] ?? '')) ?? ServiceAdminOutcome::PANEL_FAILED;
                $this->flash($outcome->isDone() ? 'success' : (in_array($outcome, [ServiceAdminOutcome::ALREADY_ACTIVE, ServiceAdminOutcome::ALREADY_SUSPENDED, ServiceAdminOutcome::ALREADY_DELETED], true) ? 'info' : 'danger'), ('resend' === $action && $outcome->isDone() ? 'ad5.resend_requested' : 'ad5.outcome.'.$outcome->value), ['%panel%' => $service->getPanel()?->getTitle() ?? '-']);
            } catch (CheckoutFailure) {
                $this->flash('danger', 'ad5.retry_error');
            }
            return $this->redirectToRoute('admin_vpn_service_detail', ['entityId' => $service->getId()]);
        }
        $base = $service->getExpiresAt();
        $now = new \DateTimeImmutable();
        if (null === $base || $base < $now) { $base = $now; }
        $params = [
            '%panel%' => $service->getPanel()?->getTitle() ?? '-',
            '%customer%' => $service->getUser()->getName(),
            '%used%' => (string) ($service->getTrafficUsedGb() ?? 0),
            '%old%' => (string) ($service->getTrafficLimitGb() ?? 0),
            '%n%' => (string) ($amount ?? 0),
            '%new%' => (string) (($service->getTrafficLimitGb() ?? 0) + ($amount ?? 0)),
            '%date%' => $base->modify('+'.($amount ?? 0).' days')->format('Y-m-d H:i'),
        ];
        $key = bin2hex(random_bytes(24));
        $signature = hash_hmac('sha256', $admin->getId().':'.$service->getId().':'.$action.':'.($amount ?? '').':'.$key, $secret);
        $response = $this->render($request->query->getBoolean('modal') ? 'admin/modern/service/_action_confirm.html.twig' : 'admin/modern/service/action_confirm.html.twig', [
            'service' => $service, 'action' => $action, 'amountAction' => $amountAction, 'amount' => $amount,
            'validAmount' => $validAmount, 'max' => $max, 'presets' => 'extend' === $action ? [7, 30, 90] : [10, 50, 100],
            'params' => $params, 'csrf' => $csrf, 'key' => $key, 'signature' => $signature,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}
