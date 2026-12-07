<?php

declare(strict_types=1);

namespace App\MiniApp\Navigation;

use App\Security\AdminPermission;

/**
 * The sections of this release: the customer's (with the shop, and orders under My services), and the admin entry
 * with its areas, each shown to the admins whose role has its permission. (A section without a route is listed as
 * "coming soon".)
 */
final class CoreSections implements MiniAppSectionProvider
{
    public function sections(): iterable
    {
        yield new MiniAppSection('home', 'nav.home', '🏠', 10, route: 'miniapp_home');
        // The shop (VPN plans and trials) and the client apps are the vpn module's (PM3b-3b).
        yield new MiniAppSection('shop', 'nav.shop', '🛒', 15, route: 'miniapp_shop', module: 'vpn');
        yield new MiniAppSection('services', 'nav.services_tab', '📦', 20, route: 'miniapp_services');
        yield new MiniAppSection('orders', 'nav.orders', '🧾', 25, parent: 'services', route: 'miniapp_orders');
        yield new MiniAppSection('apps', 'nav.apps', '📲', 30, route: 'miniapp_apps', module: 'vpn');
        yield new MiniAppSection('help', 'nav.help', '💬', 40, route: 'miniapp_help');

        yield new MiniAppSection('admin', 'nav.admin', '🛠', 90, MiniAppAudience::ADMIN, route: 'miniapp_admin');
        $areas = [
            ['admin.orders', '🧾', AdminPermission::ORDERS_VIEW, 'miniapp_admin_orders'],
            ['admin.payments', '💳', AdminPermission::PAYMENTS_VIEW, 'miniapp_admin_payments'],
            ['admin.customers', '👥', AdminPermission::CUSTOMERS_VIEW, 'miniapp_admin_customers'],
            ['admin.services', '📦', AdminPermission::SERVICES_VIEW, 'miniapp_admin_services'],
            ['admin.plans', '🏷', AdminPermission::PLANS_MANAGE, 'miniapp_admin_plans'],
            ['admin.discounts', '🎟', AdminPermission::DISCOUNTS_MANAGE, 'miniapp_admin_discounts'],
            ['admin.broadcast', '📣', AdminPermission::BROADCAST_SEND, 'miniapp_admin_broadcasts'],
            ['admin.apps', '📲', AdminPermission::APPS_MANAGE, 'miniapp_admin_apps'],
            ['admin.panels', '🖥', AdminPermission::PANELS_MANAGE, 'miniapp_admin_panels'],
            ['admin.settings', '⚙️', AdminPermission::SETTINGS_MANAGE, 'miniapp_admin_settings'],
            ['admin.logs', '📜', AdminPermission::LOGS_VIEW, 'miniapp_admin_logs'],
        ];
        foreach ($areas as $position => [$key, $icon, $permission, $route]) {
            yield new MiniAppSection($key, 'area.'.substr($key, 6), $icon, 10 * ($position + 1), MiniAppAudience::ADMIN, [$permission], parent: 'admin', route: $route);
        }
    }
}
