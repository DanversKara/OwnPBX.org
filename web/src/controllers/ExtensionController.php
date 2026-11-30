<?php
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../services/DialPermissionService.php';
require_once __DIR__ . '/../services/BossSecretaryService.php';

/**
 * Extensions page (/extensions).
 * Renders templates/views/extensions/index.php with assets/js/extensions.js.
 * Logic: BossSecretaryService, DialPermissionService, ExtensionRepository, ExtensionService.
 * POST actions: remove_extension, save_extension, sync_all_extensions, toggle_status.
 * Admins only.
 */
class ExtensionController extends BaseController
{
    public static function index(): void
    {
        static::requireRole('admin');

        $notices = static::handlePost([
            'save_extension' => fn() => ExtensionService::saveExtension($_POST),
            'toggle_status' => fn() => PBXHelper::toggleStatus('sys_users', $_POST['user_id'] ?? 0, static::csrfToken()),
            'remove_extension' => fn() => ExtensionService::removeExtension($_POST['user_id'] ?? 0, static::csrfToken()),
            // Billing roles (Layer 1): syncing every extension is an admin job, never a billing user's.
            'sync_all_extensions' => function () {
                if (BillingRoleBridge::isBillingScoped()) {
                    return ['success' => false, 'error' => t('billing_role.err_not_yours')];
                }
                return ExtensionService::syncAll(static::csrfToken());
            },
        ]);

        // Tenant scope (Reseller plugin v1): a reseller admin sees only their own extensions;
        // the main admin (no tenant) sees everyone, as before.
        // Billing roles (Layer 1): a billing user sees only their own extension row.
        $extensions = ExtensionRepository::allWithExtension(ResellerBridge::viewerTenantId(), BillingRoleBridge::isBillingScoped() ? BillingRoleBridge::scopedUserId() : null);
        $sipOptions = ExtensionSipOptions::allStored();
        foreach ($extensions as &$extensionRow) {
            $extensionRow['sip_options'] = $sipOptions[(string) ($extensionRow['extension'] ?? '')] ?? [];
        }
        unset($extensionRow);
        $pjsip_statuses = ExtensionRepository::livePjsipStatuses();
        $permission_groups = DialPermissionService::getGroups();
        $boss_secretary_groups = BossSecretaryService::getGroups();

        $page_title = t('extensions.title');
        require_once __DIR__ . '/../internal_numbers.php';
        static::renderPage('extensions/index', [
            'extensions' => $extensions,
            'next_extension' => nextFreeExtension(),
            'pjsip_statuses' => $pjsip_statuses,
            'permission_groups' => $permission_groups,
            'boss_secretary_groups' => $boss_secretary_groups,
            'caller_id_dids' => (function () {
                require_once dirname(__DIR__) . '/services/CallerIdService.php';
                return CallerIdService::allDids();
            })(),
        ], ['title' => $page_title] + $notices);
    }
}
