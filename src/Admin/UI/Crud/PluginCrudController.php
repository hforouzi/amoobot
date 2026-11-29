<?php

declare(strict_types=1);

namespace App\Admin\UI\Crud;

use App\Admin\UI\ConfirmPages;
use App\Admin\UI\TranslatedFlashes;
use App\Admin\Security\AdminCrudPermissions;
use App\Admin\UI\DashboardController;
use App\Admin\UI\Support\AdminJsonFormatter;
use App\Admin\UI\Support\AdminStatusBadge;
use App\Entity\Plugin;
use App\Module\Application\DisableImpact;
use App\MiniApp\Admin\AdminText;
use App\Plugin\PluginDoctorDispatcher;
use App\Plugin\PluginEnableRefused;
use App\Plugin\PluginManager;
use App\Security\AdminAuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGeneratorInterface;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotNull;
final class PluginCrudController extends AbstractCrudController
{
    use ConfirmPages;
    use TranslatedFlashes;

    public const CSRF_PREFIX = 'plugin_action_';

    public function __construct(
        private readonly PluginManager $pluginManager,
        private readonly PluginDoctorDispatcher $pluginDoctor,
        private readonly AdminUrlGeneratorInterface $adminUrlGenerator,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public static function getEntityFqcn(): string
    {
        return Plugin::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('plugin.singular')
            ->setEntityLabelInPlural('plugin.plural')
            ->setEntityPermission(AdminCrudPermissions::view(self::class))
            ->setDefaultSort(['installedAt' => 'DESC', 'id' => 'DESC'])
            ->setSearchFields(['code', 'type', 'version', 'mainClass', 'path']);
    }

    public function configureActions(Actions $actions): Actions
    {
        $upload = Action::new('uploadPlugin', 'plugin.upload_action', 'fa fa-upload')
            ->createAsGlobalAction()
            ->linkToRoute('admin_plugins_upload');

        $enable = Action::new('enablePlugin', 'plugin.enable', 'fa fa-toggle-on')
            ->linkToUrl(fn (Plugin $plugin): string => $this->generateUrl('admin_plugins_enable', ['id' => $plugin->getId()]))
            ->displayIf(fn (Plugin $plugin): bool => Plugin::STATUS_ENABLED !== $plugin->getStatus());

        $disable = Action::new('disablePlugin', 'plugin.disable', 'fa fa-toggle-off')
            ->linkToUrl(fn (Plugin $plugin): string => $this->generateUrl('admin_plugins_disable', ['id' => $plugin->getId()]))
            ->displayIf(fn (Plugin $plugin): bool => Plugin::STATUS_ENABLED === $plugin->getStatus());

        return $actions
            ->remove(Crud::PAGE_INDEX, Action::NEW)
            ->remove(Crud::PAGE_INDEX, Action::EDIT)
            ->remove(Crud::PAGE_INDEX, Action::DELETE)
            ->remove(Crud::PAGE_DETAIL, Action::EDIT)
            ->remove(Crud::PAGE_DETAIL, Action::DELETE)
            ->add(Crud::PAGE_INDEX, $upload)
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_INDEX, $enable)
            ->add(Crud::PAGE_INDEX, $disable)
            ->add(Crud::PAGE_DETAIL, $enable)
            ->add(Crud::PAGE_DETAIL, $disable);
    }

    public function configureFields(string $pageName): iterable
    {
        return [
            IdField::new('id')->onlyOnIndex(),
            TextField::new('code', 'plugin.code'),
            TextField::new('type', 'plugin.type'),
            TextField::new('displayName', 'plugin.name')
                ->formatValue(fn (mixed $value, Plugin $plugin): string => $plugin->getDisplayName($this->getContext()?->getRequest()->getLocale() ?? 'en')),
            TextareaField::new('descriptionText', 'plugin.description')
                ->formatValue(fn (mixed $value, Plugin $plugin): string => $plugin->getDescriptionText($this->getContext()?->getRequest()->getLocale() ?? 'en'))
                ->hideOnIndex()
                ->hideOnForm(),
            TextField::new('version', 'plugin.version'),
            TextField::new('status', 'plugin.status')
                ->formatValue(static fn (mixed $value): string => AdminStatusBadge::html($value))
                ->renderAsHtml(),
            TextField::new('permissionsSummary', 'plugin.permissions')
                ->onlyOnIndex(),
            TextField::new('path', 'plugin.path')->hideOnIndex(),
            TextField::new('mainClass', 'plugin.main_class')
                ->formatValue(function (mixed $value, Plugin $plugin): string {
                    $doctor = $this->pluginDoctor->inspect($plugin);

                    return sprintf(
                        '%s<br><span class="text-muted">Doctor: %s | Interface: %s | Config schema: %s</span>',
                        htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                        $doctor->ok() ? 'OK' : 'ERROR',
                        $doctor->implementsInterface ? 'yes' : 'no',
                        $doctor->configSchemaValid ? 'yes' : 'no'
                    );
                })
                ->renderAsHtml()
                ->hideOnIndex(),
            TextField::new('permissionsBadges', 'plugin.permissions')
                ->renderAsHtml()
                ->onlyOnDetail()
                ->hideOnForm(),
            TextareaField::new('manifestJson', 'plugin.manifest')
                ->formatValue(static fn (mixed $value): string => AdminJsonFormatter::toPrettyHtml($value))
                ->renderAsHtml()
                ->onlyOnDetail()
                ->hideOnForm(),
            TextareaField::new('errorMessage', 'plugin.error_message')
                ->formatValue(function (mixed $value, Plugin $plugin): string {
                    $doctor = $this->pluginDoctor->inspect($plugin);
                    $errors = [] === $doctor->errors ? '-' : implode("\n", $doctor->errors);

                    return trim((string) $value."\n".$errors);
                })
                ->hideOnIndex(),
            DateTimeField::new('installedAt', 'plugin.installed_at'),
            DateTimeField::new('enabledAt', 'plugin.enabled_at'),
            DateTimeField::new('disabledAt', 'plugin.disabled_at')->hideOnIndex(),
            DateTimeField::new('createdAt', 'common.created_at')->hideOnIndex(),
            DateTimeField::new('updatedAt', 'common.updated_at')->hideOnIndex(),
        ];
    }

    #[Route('/admin/plugins/upload', name: 'admin_plugins_upload', methods: ['GET', 'POST'])]
    public function upload(Request $request, AdminAuditLogger $auditLogger): Response
    {
        $form = $this->createFormBuilder(null, [
            'translation_domain' => 'admin',
        ])
            ->add('pluginZip', FileType::class, [
                'label' => 'plugin.zip_file',
                'mapped' => false,
                'constraints' => [
                    new NotNull(message: 'Choose a plugin ZIP file.'),
                    new File(maxSize: '10M'),
                ],
                'attr' => ['accept' => '.zip,application/zip'],
            ])
            ->getForm();

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $file = $form->get('pluginZip')->getData();
            if ($file instanceof UploadedFile) {
                $result = $this->pluginManager->installFromZip($file, fromWeb: true);
                if ($result->success && null !== $result->plugin) {
                    $auditLogger->record('plugin.install', 'Plugin', $result->plugin->getId(), ['code' => $result->plugin->getCode(), 'version' => $result->plugin->getVersion()]);
                    $this->flash('success', 'flash.plugin.installed');

                    return $this->redirect($this->pluginDetailUrl($result->plugin));
                }

                $this->flash('danger', 'flash.plugin.install_failed', ['%error%' => $result->error ?? '']);
            }
        }

        return $this->render('admin/plugin/upload.html.twig', [
            'form' => $form,
            'listUrl' => $this->pluginListUrl(),
        ]);
    }

    #[Route('/admin/plugins/{id}/enable', name: 'admin_plugins_enable', methods: ['GET', 'POST'])]
    public function enable(Plugin $plugin, Request $request, AdminAuditLogger $auditLogger): Response
    {
        $csrf = self::CSRF_PREFIX.'enable_'.$plugin->getId();
        if (!$request->isMethod('POST')) {
            return $this->confirmPlugin($plugin, 'enable', $csrf);
        }
        if (!$this->isCsrfTokenValid($csrf, (string) $request->request->get('_token'))) {
            return $this->invalidToken();
        }

        try {
            $this->pluginManager->enable($plugin);
        } catch (PluginEnableRefused $refused) {
            $this->flash('danger', 'inbound_move.flash.refused', ['%reason%' => $refused->getMessage()]);

            return $this->redirect($this->pluginDetailUrl($plugin));
        }
        $auditLogger->record('plugin.enable', 'Plugin', $plugin->getId(), ['code' => $plugin->getCode()]);
        $this->flash('success', 'flash.plugin.enabled');

        return $this->redirect($this->pluginListUrl());
    }

    #[Route('/admin/plugins/{id}/disable', name: 'admin_plugins_disable', methods: ['GET', 'POST'])]
    public function disable(Plugin $plugin, Request $request, AdminAuditLogger $auditLogger, DisableImpact $impact): Response
    {
        $csrf = self::CSRF_PREFIX.'disable_'.$plugin->getId();
        $counts = $impact->forPlugin($plugin);
        if (!$request->isMethod('POST')) {
            if (('vpn' === $plugin->getCode() && Plugin::TYPE_PRODUCT_MODULE === $plugin->getType()) || ('sanaei_3xui' === $plugin->getCode() && Plugin::TYPE_VPN_DRIVER === $plugin->getType())) {
                return $this->confirmProtectedDisable($plugin, $csrf, $counts);
            }
            if (null !== $plugin->module()) {
                return $this->confirmPage('action_confirm.plugin_disable.title', [
                    ['action_confirm.plugin_disable.body', ['%plugin%' => $plugin->getCode(), '%version%' => $plugin->getVersion()]],
                    ['action_confirm.module_disable.foundation'],
                ], $csrf, 'plugin.disable', $this->pluginListUrl(), 'warning');
            }
            return $this->confirmPlugin($plugin, 'disable', $csrf);
        }
        if (!$this->isCsrfTokenValid($csrf, (string) $request->request->get('_token'))) {
            return $this->invalidToken();
        }

        if ($counts['confirmation'] && trim(AdminText::latinDigits((string) $request->request->get('confirmName'))) !== (string) ($counts['services'] + $counts['plans'])) {
            return $this->confirmProtectedDisable($plugin, $csrf, $counts, true);
        }

        $this->pluginManager->disable($plugin);
        $auditLogger->record('plugin.disable', 'Plugin', $plugin->getId(), ['code' => $plugin->getCode()]);
        $this->flash('success', 'flash.plugin.disabled');

        return $this->redirect($this->pluginListUrl());
    }

    /** @param array{services: int, plans: int, onlyModule: bool, confirmation: bool} $counts */
    private function confirmProtectedDisable(Plugin $plugin, string $csrf, array $counts, bool $mismatch = false): Response
    {
        $lines = [
            ['action_confirm.module_disable.counts', ['%plugin%' => $plugin->getCode(), '%services%' => $counts['services'], '%plans%' => $counts['plans']]],
            ['action_confirm.module_disable.foundation'],
        ];
        if ($counts['onlyModule']) {
            $lines[] = ['action_confirm.module_disable.only_module'];
        }
        if ($mismatch) {
            $lines[] = ['action_confirm.module_disable.mismatch'];
        }

        return $this->confirmPage('action_confirm.module_disable.title', $lines, $csrf, 'plugin.disable', $this->pluginListUrl(), 'warning', typedName: $counts['confirmation'] ? (string) ($counts['services'] + $counts['plans']) : null);
    }

    private function confirmPlugin(Plugin $plugin, string $action, string $csrf): Response
    {
        return $this->confirmPage(
            'action_confirm.plugin_'.$action.'.title',
            [['action_confirm.plugin_'.$action.'.body', ['%plugin%' => $plugin->getCode(), '%version%' => $plugin->getVersion()]]],
            $csrf,
            'plugin.'.$action,
            $this->pluginListUrl(),
            'enable' === $action ? 'primary' : 'warning',
        );
    }

    private function invalidToken(): Response
    {
        $this->flash('danger', 'flash.csrf_expired');

        return $this->redirect($this->pluginListUrl());
    }

    public function persistEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        throw $this->createAccessDeniedException('Plugins must be installed from ZIP packages.');
    }

    public function updateEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        throw $this->createAccessDeniedException('Plugins cannot be edited manually in this phase.');
    }

    private function pluginListUrl(): string
    {
        return $this->adminUrlGenerator
            ->unsetAll()
            ->setDashboard(DashboardController::class)
            ->setController(self::class)
            ->setAction(Action::INDEX)
            ->generateUrl();
    }

    private function pluginDetailUrl(Plugin $plugin): string
    {
        return $this->adminUrlGenerator
            ->unsetAll()
            ->setDashboard(DashboardController::class)
            ->setController(self::class)
            ->setAction(Action::DETAIL)
            ->setEntityId($plugin->getId())
            ->generateUrl();
    }
}
