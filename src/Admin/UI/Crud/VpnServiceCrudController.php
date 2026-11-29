<?php

declare(strict_types=1);

namespace App\Admin\UI\Crud;

use App\Admin\Application\ServiceTabs;
use App\Admin\UI\Shell\AdminUiMode;
use App\Admin\UI\ServiceInboundsController;
use App\Admin\UI\SubscriptionPageLinkController;
use App\Admin\UI\Support\AdminFormat;
use App\Entity\VpnService;
use App\Entity\VpnServiceInbound;
use App\Provisioning\Application\FinalConfigLinkProvider;
use App\Provisioning\Application\InboundMoveOverview;
use App\Provisioning\Application\ServiceInboundCounts;
use App\Provisioning\Domain\VpnServiceStatus;
use App\Security\AdminPermission;
use App\Shop\Application\Catalog\PlanInboundDrift;
use App\Shop\Application\InboundMoveSettings;
use App\Shop\Application\MultiInboundSettings;
use App\Subscription\Application\SubscriptionPageUrl;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * VPN services, with tabs (?tab=): all, active, expiring within 3 days, expired, suspended (the dashboard links here).
 */
class VpnServiceCrudController extends AbstractCrudController
{
    public const TABS = ServiceTabs::TABS;
    public const EXPIRING_DAYS = ServiceTabs::EXPIRING_DAYS;

    public function __construct(
        private readonly FinalConfigLinkProvider $finalConfigLinkProvider,
        private readonly AdminFormat $format,
        private readonly EntityManagerInterface $entityManager,
        private readonly RequestStack $requestStack,
        private readonly ClockInterface $clock,
        private readonly SubscriptionPageUrl $pageUrl,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly MultiInboundSettings $multiInbound,
        private readonly TranslatorInterface $translator,
        private readonly ServiceInboundCounts $inboundCounts,
        private readonly PlanInboundDrift $inboundDrift,
        private readonly InboundMoveOverview $moveOverview,
        private readonly InboundMoveSettings $moveSettings,
        private readonly AdminUiMode $uiMode,
    ) {
    }

    /** ?inbounds=not_connected: only services with an additional inbound not attached (switch on). */
    public const FILTER_NOT_CONNECTED = 'not_connected';
    /** ?moves=moving|failed: services whose latest inbound move is on its way, or failed (docs/design/plan-inbound-change.md 5.6). */
    public const FILTER_MOVES = ['moving' => 'service.tabs.moves_moving', 'failed' => 'service.tabs.moves_failed'];

    /** @var array{int, array<int, int>}|null the current request's id and ServiceInboundCounts::notConnectedByService() */
    private ?array $notConnected = null;

    public static function getEntityFqcn(): string
    {
        return VpnService::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        if ($this->uiMode->isModern()) {
            return $crud->setDefaultSort(['id' => 'DESC'])
                ->setSearchFields(['id', 'username', 'user.name', 'user.telegramAccount.username'])
                ->overrideTemplate('crud/index', 'admin/modern/service/index.html.twig');
        }
        return $crud
            ->setDefaultSort(['id' => 'DESC'])
            ->overrideTemplate('crud/index', 'admin/crud/index_tabs.html.twig');
    }

    public function configureResponseParameters(KeyValueStore $responseParameters): KeyValueStore
    {
        if (Crud::PAGE_INDEX === $responseParameters->get('pageName')) {
            $counts = self::countByTab($this->entityManager, $this->clock->now());
            $active = $this->currentTab();
            $tabs = [];
            $notConnected = $this->notConnectedFilter();
            $moves = $this->movesFilter();
            foreach (self::TABS as $tab) {
                $tabs[] = ['key' => $tab, 'label' => 'service.tabs.'.$tab, 'url' => $this->generateUrl('admin_vpn_service_index', 'all' === $tab ? [] : ['tab' => $tab]), 'active' => !$notConnected && null === $moves && $tab === $active, 'count' => $counts[$tab]];
            }
            if ($this->uiMode->isModern()) {
                $qb = $this->entityManager->createQueryBuilder()->select('COUNT(entity.id)')->from(VpnService::class, 'entity');
                ServiceTabs::apply($qb, 'entity', 'all', $this->clock->now());
                $this->applyNeedsAttention($qb);
                $tabs[] = ['key' => 'needs_attention', 'label' => 'ad4.needs_attention', 'url' => $this->generateUrl('admin_vpn_service_index', ['tab' => 'needs_attention']), 'active' => 'needs_attention' === $active, 'count' => (int) $qb->getQuery()->getSingleScalarResult()];
                $responseParameters->set('ad4_filter_options', [
                    'plan' => $this->entityManager->createQuery('SELECT p.id, p.title AS name FROM App\\Entity\\Plan p ORDER BY p.title')->getArrayResult(),
                    'panel' => $this->entityManager->createQuery('SELECT p.id, p.title AS name FROM App\\Entity\\VpnPanel p ORDER BY p.title')->getArrayResult(),
                    'reseller' => $this->entityManager->createQuery('SELECT r.id, COALESCE(r.displayName, u.name) AS name FROM App\\Entity\\Reseller r JOIN r.user u ORDER BY name')->getArrayResult(),
                ]);
            }
            // Inbound moves (switch on, or a filter link followed): one query for both counts.
            if ($this->moveSettings->enabled() || null !== $moves) {
                $moveCounts = $this->moveOverview->listCounts();
                foreach (self::FILTER_MOVES as $filter => $label) {
                    $tabs[] = ['key' => 'moves_'.$filter, 'label' => $label, 'url' => $this->generateUrl('admin_vpn_service_index', ['moves' => $filter]), 'active' => $filter === $moves, 'count' => $moveCounts[$filter]];
                }
            }
            if ($this->multiInbound->enabled()) {
                $tabs[] = ['key' => 'inbounds_not_connected', 'label' => 'service.tabs.inbounds_not_connected', 'url' => $this->generateUrl('admin_vpn_service_index', ['inbounds' => self::FILTER_NOT_CONNECTED]), 'active' => $notConnected, 'count' => count($this->notConnectedServices())];
            }
            $responseParameters->set('admin_tabs', $tabs);
        }

        return $responseParameters;
    }

    /**
     * Services per tab (deleted services are never listed), in one query.
     *
     * @return array<string, int>
     */
    public static function countByTab(EntityManagerInterface $entityManager, \DateTimeImmutable $now): array
    {
        return ServiceTabs::countByTab($entityManager, $now);
    }

    public function configureActions(Actions $actions): Actions
    {
        $regenerateConfig = Action::new('regenerateConfig', 'action.regenerate_config')
            ->linkToUrl(fn (VpnService $service): string => $this->generateUrl('admin_vpn_service_regenerate_config', ['id' => $service->getId()]))
            ->setCssClass('btn btn-info');

        // A POST with a CSRF token; the old link of the customer's subscription page stops working.
        $rotatePageLink = Action::new('rotatePageLink', 'action.rotate_page_link', 'fa fa-refresh')
            ->linkToUrl(fn (VpnService $service): string => $this->generateUrl('admin_vpn_service_rotate_page_link', [
                'id' => $service->getId(),
                'token' => $this->csrfTokenManager->getToken(SubscriptionPageLinkController::CSRF_ID.'-'.$service->getId())->getValue(),
            ]))
            ->renderAsForm()
            ->askConfirmation('action.rotate_page_link_confirm')
            ->setCssClass('btn btn-warning');

        // Claim links and the owner history (ClaimAdminController, SERVICES_VIEW; its writes need SERVICES_MANAGE).
        $claims = Action::new('claims', 'action.claims_history', 'fa fa-gift')
            ->linkToRoute('admin_claims_service', fn (VpnService $service): array => ['id' => $service->getId()])
            ->setCssClass('btn btn-secondary');

        // Plans with several inbounds (switch on): attach the failed additional inbounds to the existing client.
        $retryAttach = Action::new('retryAttach', 'action.retry_attach', 'fa fa-link')
            ->linkToUrl(fn (VpnService $service): string => $this->generateUrl('admin_vpn_service_retry_attach', [
                'id' => $service->getId(),
                'token' => $this->csrfTokenManager->getToken(ServiceInboundsController::CSRF_ID.'-'.$service->getId())->getValue(),
            ]))
            ->renderAsForm()
            ->displayIf(fn (VpnService $service): bool => [] !== array_filter($this->inboundRowsOf($service), static fn (VpnServiceInbound $r): bool => VpnServiceInbound::STATUS_ATTACHED !== $r->getStatus() && VpnServiceInbound::STATUS_DETACHED !== $r->getStatus()))
            ->setCssClass('btn btn-warning');

        // ServiceDeleteController: on the panel first, through ServiceAdministration.
        $deleteOnPanel = Action::new('deleteOnPanel', 'action.delete_on_panel', 'fa fa-trash')
            ->linkToUrl(fn (VpnService $service): string => $this->generateUrl('admin_vpn_service_delete_on_panel', ['id' => $service->getId()]))
            ->displayIf(static fn (VpnService $service): bool => VpnServiceStatus::DELETED !== $service->getStatus())
            ->setCssClass('btn btn-danger');

        return $actions
            // A row made or removed here would not exist, or would stay, on the panel. Nothing in the form is editable
            // (configureFields()), so the edit page only shows it.
            ->disable(Action::NEW, Action::DELETE, Action::BATCH_DELETE, Action::SAVE_AND_RETURN, Action::SAVE_AND_CONTINUE)
            ->add(Action::INDEX, $regenerateConfig)
            // The detail page holds the actions below and the inbound blocks (configureFields()).
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_EDIT, Action::DETAIL)
            ->add(Action::DETAIL, $regenerateConfig)
            ->add(Action::DETAIL, $rotatePageLink)
            ->add(Action::DETAIL, $retryAttach)
            ->add(Action::DETAIL, $claims)
            ->add(Action::DETAIL, $deleteOnPanel)
            // ServiceInboundsController (SERVICES_MANAGE).
            ->setPermission('retryAttach', AdminPermission::SERVICES_MANAGE->value)
            // Its route lives in VpnPanelInboundActionsController (AdminCrudPermissions::ROUTES).
            ->setPermission('regenerateConfig', AdminPermission::SERVICES_ASSIST->value)
            ->setPermission('deleteOnPanel', AdminPermission::SERVICES_DELETE->value)
            // SubscriptionPageLinkController (SERVICES_MANAGE).
            ->setPermission('rotatePageLink', AdminPermission::SERVICES_MANAGE->value)
            ->setPermission('claims', AdminPermission::SERVICES_VIEW->value);
    }

    /** By customer: the Customers page links each customer's services here. */
    public function configureFilters(Filters $filters): Filters
    {
        return $filters->add(EntityFilter::new('user'));
    }

    /**
     * The list: who, what, where, state, until when, how much is used, how fresh that is. Everything else (remote id,
     * username, links, raw byte counters, sync times) is on the detail page.
     */
    public function configureFields(string $pageName): iterable
    {
        $f = $this->format;

        return [
            IdField::new('id')->onlyOnIndex(),
            AssociationField::new('user', 'field.customer')->setDisabled(),
            AdminFormat::field('plan', static fn (mixed $v, ?VpnService $s): string => null === ($plan = $s?->getOrder()?->getPlan()) ? AdminFormat::NONE : AdminFormat::e($plan->getTitle()))->onlyOnIndex(),
            AssociationField::new('order')->hideOnIndex()->setDisabled(),
            AssociationField::new('panel')->setDisabled(),
            // The service's product module (PM2a): on the detail page only, never edited here (the list's columns are pinned).
            TextField::new('productType', 'field.type')->onlyOnDetail(),
            AssociationField::new('inbound')->hideOnIndex()->setDisabled(),
            ...$this->inboundNoticeField($pageName),
            ...$this->inboundMoveField($pageName),
            ...$this->inboundRowsField(),
            TextField::new('status')->setTemplatePath($this->uiMode->isModern() && Crud::PAGE_INDEX === $pageName ? 'admin/modern/service/_status.html.twig' : AdminFormat::TEMPLATE)->formatValue(fn (mixed $v, ?VpnService $s = null): string => $f->status($v).$this->notConnectedBadge($s))->setDisabled(),
            DateTimeField::new('expiresAt')->setTemplatePath(AdminFormat::TEMPLATE)->formatValue(fn (mixed $v): string => $f->expiry($v))->setDisabled(),
            AdminFormat::field('traffic', static fn (mixed $v, ?VpnService $s): string => null === $s ? '' : $f->traffic($s->getTrafficUsedBytes(), $s->getTrafficLimitBytes()))->setTemplatePath($this->uiMode->isModern() ? 'admin/modern/service/_usage.html.twig' : AdminFormat::TEMPLATE)->onlyOnIndex(),
            DateTimeField::new('lastUsageSyncedAt')->hideOnForm()->setTemplatePath(AdminFormat::TEMPLATE)->formatValue(fn (mixed $v): string => $f->relative($v)),

            // Detail page and form. Every field of the form is disabled (Symfony ignores what is posted for it): each one
            // mirrors the panel or is ownership or money, and saving writes the row only. Suspend, delete and renewals go
            // through ServiceAdministration, a change of owner through ServiceOwnership.
            TextField::new('remoteId')->hideOnIndex()->setTemplatePath(AdminFormat::TEMPLATE)->formatValue(fn (mixed $v): string => $f->copyable($v))->setDisabled(),
            TextField::new('username')->hideOnIndex()->setTemplatePath(AdminFormat::TEMPLATE)->formatValue(fn (mixed $v): string => $f->copyable($v))->setDisabled(),
            TextField::new('clientUuid')->hideOnIndex()->setTemplatePath(AdminFormat::TEMPLATE)->formatValue(fn (mixed $v): string => $f->copyable($v))->setDisabled(),
            TextField::new('clientEmail')->hideOnIndex()->setDisabled(),
            TextField::new('subId')->hideOnIndex()->setDisabled(),
            IntegerField::new('ipLimit')->hideOnIndex()->setDisabled(),
            TextareaField::new('subscriptionUrl')->hideOnIndex()->setDisabled(),
            // The customer's public page (/s/{token}); "New subscription page link" replaces it.
            AdminFormat::field('subscriptionPage', fn (mixed $v, ?VpnService $s): string => null === $s ? '' : $f->copyable($this->pageUrl->forAdmin($s), 64), 'field.subscription_page')->onlyOnDetail(),
            TextareaField::new('configText')
                ->formatValue(function (mixed $value, ?VpnService $service): string {
                    if (!$service instanceof VpnService) {
                        return (string) $value;
                    }

                    $finalLinks = $this->finalConfigLinkProvider->getFinalLinksForService($service, 'admin_vpn_service_crud');

                    return [] !== $finalLinks ? implode("\n", $finalLinks) : (string) $value;
                })
                ->hideOnIndex()
                ->setDisabled(),
            DateTimeField::new('startsAt')->hideOnIndex()->setDisabled(),
            IntegerField::new('trafficLimitGb')->hideOnIndex()->setDisabled(),
            IntegerField::new('trafficUsedGb')->hideOnIndex()->setDisabled(),
            IntegerField::new('trafficLimitBytes')->hideOnIndex()->setDisabled(),
            IntegerField::new('trafficUsedBytes')->hideOnIndex()->setDisabled(),
            DateTimeField::new('lastStatusCheckedAt')->hideOnForm()->hideOnIndex(),
            DateTimeField::new('lastAccessInfoSyncedAt')->hideOnForm()->hideOnIndex(),
            DateTimeField::new('createdAt')->hideOnForm()->hideOnIndex(),
            DateTimeField::new('updatedAt')->hideOnForm()->hideOnIndex(),
        ];
    }

    public function createIndexQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
    {
        $queryBuilder = parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters);
        // The list's customer, plan and panel columns, in the same query (no query per row).
        $queryBuilder
            ->leftJoin('entity.user', 'listUser')->addSelect('listUser')
            ->leftJoin('entity.order', 'listOrder')->addSelect('listOrder')
            ->leftJoin('listOrder.plan', 'listPlan')->addSelect('listPlan')
            ->leftJoin('entity.panel', 'listPanel')->addSelect('listPanel');

        if ($this->uiMode->isModern()) {
            $request = $this->requestStack->getCurrentRequest();
            foreach (['plan' => 'listPlan.id', 'panel' => 'listPanel.id', 'reseller' => 'IDENTITY(entity.soldByReseller)'] as $key => $expression) {
                $value = $request?->query->get($key);
                if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
                    $queryBuilder->andWhere($expression.' = :ad4_'.$key)->setParameter('ad4_'.$key, (int) $value);
                }
            }
            if ('needs_attention' === $this->currentTab()) {
                $this->applyNeedsAttention($queryBuilder);
            }
        }

        if ($this->notConnectedFilter()) {
            $queryBuilder
                ->andWhere(sprintf('EXISTS (SELECT listInbound.id FROM %s listInbound WHERE listInbound.service = entity AND listInbound.status IN (:listInboundStatuses))', VpnServiceInbound::class))
                ->setParameter('listInboundStatuses', ServiceInboundCounts::NOT_CONNECTED);
        }
        $moves = $this->movesFilter();
        if (null !== $moves) {
            // In the list's own query (one query per page): the service's latest move, on its way or failed.
            $queryBuilder->andWhere(InboundMoveOverview::listFilterDql($moves, 'entity'));
        }

        $day = (string) $this->requestStack->getCurrentRequest()?->query->get('dashboard_day', '');
        $localDay = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone(\App\Admin\UI\Dashboard\AdminCalendar::TIMEZONE));
        if (false !== $localDay && $localDay->format('Y-m-d') === $day) {
            $from = $localDay->setTimezone(new \DateTimeZone('UTC'));
            return ServiceTabs::apply($queryBuilder, 'entity', 'all', $this->clock->now())
                ->andWhere('entity.status = :dashboardActive AND entity.expiresAt >= :dashboardFrom AND entity.expiresAt < :dashboardTo')
                ->setParameter('dashboardActive', 'active')->setParameter('dashboardFrom', $from)->setParameter('dashboardTo', $from->modify('+1 day'))->orderBy('entity.expiresAt', 'ASC');
        }
        return ServiceTabs::apply($queryBuilder, 'entity', $this->notConnectedFilter() || null !== $moves ? 'all' : $this->currentTab(), $this->clock->now());
    }

    /**
     * On the detail page of a service whose plan now sells another inbound: it stays on its own, it is not moved
     * (docs/design/plan-inbound-change.md 3.3 (d)). One query; nothing shown otherwise.
     *
     * @return list<Field>
     */
    private function inboundNoticeField(string $pageName): array
    {
        $service = Crud::PAGE_DETAIL === $pageName ? $this->getContext()?->getEntity()->getInstance() : null;
        $notice = $service instanceof VpnService ? $this->inboundDrift->ofService($service) : null;
        if (null === $notice) {
            return [];
        }
        $text = $this->inboundDrift->serviceText('plan_inbound_drift.service_apply', $notice);

        // Not a mapped property (EasyAdmin would replace the field by its own association field, unformatted); escaped.
        return [AdminFormat::field('inboundNotice', static fn (): string => '<span class="text-warning" data-inbound-notice>⚠ '.AdminFormat::e($text).'</span>', 'field.inbound_notice')->onlyOnDetail()];
    }

    /**
     * "Inbound move #run: A → B, state, attempts, next try, last error (masked), old inbound removed at / due at" on the
     * detail page of a service that was in a move (docs/design/plan-inbound-change.md 5.6, P7), with "Retry now" for a
     * failed move it would not refuse (SERVICES_MANAGE, ServiceInboundsController). An add or a remove reads "Inbound added:
     * C" or "Inbound removed: D" instead of "A → B" (docs/design/plan-inbound-add-remove.md 9.1). One query; nothing shown
     * otherwise. Escaped.
     *
     * @return list<Field>
     */
    private function inboundMoveField(string $pageName): array
    {
        $service = Crud::PAGE_DETAIL === $pageName ? $this->getContext()?->getEntity()->getInstance() : null;
        $move = $service instanceof VpnService && null !== $service->getId() ? $this->moveOverview->serviceMove((int) $service->getId()) : null;
        if (null === $move) {
            return [];
        }
        $t = fn (string $key, array $parameters = []): string => AdminFormat::e($this->translator->trans($key, $parameters, 'admin'));
        $id = (int) $service->getId();
        $html = sprintf(
            '<div data-inbound-move="%d" data-move-state="%s" data-move-kind="%s"><strong>%s</strong> %s · %s · %s',
            $move['run_id'],
            AdminFormat::e($move['state']),
            AdminFormat::e($move['kind']),
            $t('inbound_move.service.title', ['%run%' => $move['run_id']]),
            null === $move['line']
                ? sprintf('<bdi>%s</bdi> → <bdi>%s</bdi>', AdminFormat::e($move['from']), AdminFormat::e($move['to']))
                : sprintf('<span data-move-line>%s <bdi>%s</bdi></span>', $t($move['line']), AdminFormat::e($move['inbound'])),
            $t($move['state_label']),
            $t('service_inbounds.attempts', ['%count%' => $move['attempts']]),
        );
        if (null !== $move['skip_reason']) {
            $html .= ' · '.$t('inbound_move.skip.'.$move['skip_reason']);
        }
        if ('failed' === $move['state']) {
            $html .= ' · <span data-move-next>'.($move['given_up'] ? $t('inbound_move.service.given_up') : $t('inbound_move.service.next_try', ['%at%' => (string) $move['next_attempt_at']])).'</span>';
        }
        if (null !== $move['last_error']) {
            $html .= ' · <span dir="ltr" data-move-error>'.AdminFormat::e($move['last_error']).'</span>';
        }
        if ('primary' !== $move['kind']) {
            if ('remove' === $move['kind'] && 'done' === $move['state'] && null !== $move['detached_at']) {
                $html .= ' · '.$t('inbound_move.service.removed_at_remove', ['%at%' => $move['detached_at']]);
            } elseif ('remove' === $move['kind'] && 'planned' === $move['state'] && null !== $move['detach_after']) {
                $html .= ' · '.$t('inbound_move.service.due_at_remove', ['%at%' => $move['detach_after']]);
            }
        } elseif (null !== $move['detached_at']) {
            $html .= ' · '.$t('inbound_move.service.removed_at', ['%at%' => $move['detached_at']]);
        } elseif (null !== $move['detach_after'] && in_array($move['state'], ['switched', 'detaching', 'failed'], true)) {
            $html .= ' · '.$t('inbound_move.service.due_at', ['%at%' => $move['detach_after']]);
        } elseif ('switched' === $move['state']) {
            $html .= ' · '.$t('inbound_move.service.kept');
        }
        if ($move['retryable'] && $this->moveSettings->enabled() && $this->isGranted(AdminPermission::SERVICES_MANAGE->value)) {
            $html .= sprintf(
                '<form method="post" action="%s" class="d-inline ms-2" data-move-retry><input type="hidden" name="_token" value="%s"><button type="submit" class="btn btn-sm btn-warning">%s</button></form>',
                AdminFormat::e($this->generateUrl('admin_vpn_service_retry_move', ['id' => $id])),
                AdminFormat::e($this->csrfTokenManager->getToken(ServiceInboundsController::CSRF_MOVE.'-'.$id)->getValue()),
                $t('inbound_move.service.retry'),
            );
        }

        return [AdminFormat::field('inboundMove', static fn (): string => $html.'</div>', 'field.inbound_move')->onlyOnDetail()];
    }

    /**
     * "Additional inbounds" on the detail page: each row's inbound, state, attempts and last error. Only while
     * plans.multi_inbound_enabled is on (with it off the page is exactly as before).
     *
     * @return list<Field>
     */
    private function inboundRowsField(): array
    {
        if (!$this->multiInbound->enabled()) {
            return [];
        }
        $t = fn (string $key, array $parameters = []): string => AdminFormat::e($this->translator->trans($key, $parameters, 'admin'));

        return [AdminFormat::field('additionalInbounds', function (mixed $v, ?VpnService $service) use ($t): string {
            $rows = null === $service ? [] : $this->inboundRowsOf($service);
            if ([] === $rows) {
                return AdminFormat::NONE;
            }
            $lines = array_map(fn (VpnServiceInbound $row): string => sprintf(
                '<li data-service-inbound="%s">#%d %s · %s · %s%s%s</li>',
                AdminFormat::e($row->getStatus()),
                (int) $row->getInbound()->getId(),
                AdminFormat::e($row->getInbound()->getTitle()),
                $t('service_inbounds.status.'.$row->getStatus()),
                $t('service_inbounds.attempts', ['%count%' => $row->getAttempts()]),
                $this->nextAttempt($row, $t),
                // Masked again on display: rows written before M2c may hold the client's email (F9).
                null === $row->getLastError() ? '' : ' · <span dir="ltr">'.AdminFormat::e(VpnServiceInbound::safeError($row->getLastError())).'</span>',
            ), $rows);

            return '<ul class="list-unstyled mb-0">'.implode('', $lines).'</ul>';
        }, 'field.additional_inbounds')->onlyOnDetail()];
    }

    /**
     * A failed row: when the scheduled retry tries it again, or that it does not any more (attempts used up, retry
     * off). Any admin may still press "Retry attach".
     *
     * @param \Closure(string, array<string, mixed>=): string $t
     */
    private function nextAttempt(VpnServiceInbound $row, \Closure $t): string
    {
        if (VpnServiceInbound::STATUS_FAILED !== $row->getStatus()) {
            return '';
        }
        $next = $row->getNextAttemptAt();

        return ' · <span data-next-attempt>'.match (true) {
            !$this->multiInbound->attachRetryEnabled() => $t('service_inbounds.retry_off'),
            $row->getAttempts() >= $this->multiInbound->maxAttempts() => $t('service_inbounds.given_up'),
            null === $next || $next <= $this->clock->now() => $t('service_inbounds.next_run'),
            default => $t('service_inbounds.next_attempt', ['%at%' => $next->format('Y-m-d H:i')]),
        }.'</span>';
    }

    /** The list's status column: how many additional inbounds are not attached (switch on; one query per page). */
    private function notConnectedBadge(?VpnService $service): string
    {
        $count = null === $service ? 0 : ($this->notConnectedServices()[(int) $service->getId()] ?? 0);

        return 0 === $count ? '' : sprintf(' <span class="badge badge-warning" data-inbounds-not-connected="%d">%s</span>', $count, AdminFormat::e($this->translator->trans('service_inbounds.not_connected_badge', ['%count%' => $count], 'admin')));
    }

    /**
     * @return array<int, int>
     */
    private function notConnectedServices(): array
    {
        // Remembered for the current request only: the controller outlives a request in long-running workers.
        $request = spl_object_id($this->requestStack->getCurrentRequest() ?? $this);
        if (null === $this->notConnected || $this->notConnected[0] !== $request) {
            $this->notConnected = [$request, $this->inboundCounts->notConnectedByService()];
        }

        return $this->notConnected[1];
    }

    /** The ?moves= filter of the list (moving|failed), or null. */
    private function movesFilter(): ?string
    {
        $moves = (string) $this->requestStack->getCurrentRequest()?->query->get('moves', '');

        return array_key_exists($moves, self::FILTER_MOVES) ? $moves : null;
    }

    private function notConnectedFilter(): bool
    {
        return $this->multiInbound->enabled() && self::FILTER_NOT_CONNECTED === $this->requestStack->getCurrentRequest()?->query->get('inbounds');
    }

    /**
     * @return list<VpnServiceInbound>
     */
    private function inboundRowsOf(VpnService $service): array
    {
        $id = (int) $service->getId();
        if (!$this->multiInbound->enabled() || 0 === $id) {
            return [];
        }

        // Not remembered: the controller outlives a request in long-running workers (two small queries per detail page).
        return $this->entityManager->getRepository(VpnServiceInbound::class)->findBy(['service' => $service], ['id' => 'ASC']);
    }

    private function currentTab(): string
    {
        $allowed = $this->uiMode->isModern() ? [...ServiceTabs::TABS, 'needs_attention'] : ServiceTabs::TABS;
        return ServiceTabs::normalize((string) $this->requestStack->getCurrentRequest()?->query->get('tab', 'all'), $allowed);
    }

    private function applyNeedsAttention(QueryBuilder $queryBuilder): void
    {
        $queryBuilder->andWhere(sprintf("(entity.status = 'provisioning_failed' OR %s OR EXISTS (SELECT attentionInbound.id FROM %s attentionInbound WHERE attentionInbound.service = entity AND attentionInbound.status IN (:attentionStatuses)))", InboundMoveOverview::listFilterDql('failed', 'entity'), VpnServiceInbound::class))
            ->setParameter('attentionStatuses', ServiceInboundCounts::NOT_CONNECTED);
    }
}
