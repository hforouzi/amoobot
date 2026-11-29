<?php

declare(strict_types=1);

namespace App\Admin\UI;

use App\Admin\UI\Shell\AdminUiMode;
use App\Entity\VpnService;
use App\Module\Application\ProductModuleResolver;
use App\Security\AdminPermission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ServicePanelController extends AbstractController
{
    #[Route('/admin/vpn-service/{id}/panel', name: 'admin_vpn_service_panel', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function panel(VpnService $service, AdminUiMode $mode, ProductModuleResolver $modules): Response
    {
        if (!$mode->isModern()) {
            throw $this->createNotFoundException();
        }
        $this->denyAccessUnlessGranted(AdminPermission::SERVICES_VIEW->value);
        $view = $modules->forService($service)->customerView($service);
        $manage = $this->isGranted(AdminPermission::SERVICES_MANAGE->value);

        $response = $this->render('admin/modern/service/_modal.html.twig', [
            'service' => $service,
            'summary' => $view->summary(),
            'access' => $manage ? $view->adminAccess() : null,
            'manage' => $manage,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
