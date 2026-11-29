<?php
require_once __DIR__ . '/../helpers.php';

/**
 * Queues page (/queues).
 * Renders templates/views/queues/index.php with assets/js/queues.js.
 * Logic: QueueRepository, QueueService.
 * POST actions: delete_queue, save_queue, toggle_status.
 * Admins only.
 */
class QueueController extends BaseController
{
    public static function index(): void
    {
        static::requireRole('admin');

        $notices = static::handlePost([
            'save_queue' => fn() => QueueService::saveQueue($_POST),
            'toggle_status' => fn() => PBXHelper::toggleStatus('pbx_queues', $_POST['queue_id'] ?? 0, static::csrfToken()),
            'delete_queue' => fn() => QueueService::deleteQueue($_POST['queue_id'] ?? 0, static::csrfToken()),
        ]);

        // Billing roles (Layer 1): a billing user sees only their own
        // queues, and may only pick their own extension as agent/manager.
        $owner = BillingRoleBridge::listOwnerExtension();
        $queues = QueueRepository::allOrderedById($owner);
        $all_agents = QueueRepository::extensionAgents($owner);
        $queue_agents = QueueRepository::queueAgents($owner);
        $queue_managers = QueueRepository::queueManagers($owner);
        $legacy_agents = QueueRepository::assignedOutsideRole('members_json', QueueRepository::AGENT_ROLES, array_column($queues, 'id'));
        $legacy_managers = QueueRepository::assignedOutsideRole('supervisors_json', QueueRepository::MANAGER_ROLES, array_column($queues, 'id'));
        $moh_classes = QueueRepository::activeMohClasses();

        $page_title = t('queues.title');
        static::renderPage('queues/index', [
            'queues' => $queues,
            'all_agents' => $all_agents,
            'queue_agents' => $queue_agents,
            'queue_managers' => $queue_managers,
            'legacy_agents' => $legacy_agents,
            'legacy_managers' => $legacy_managers,
            'moh_classes' => $moh_classes,
            'announcements' => IvrRepository::activeAnnouncements(),
            'survey_stats' => QueueService::surveyStats(30),
        ], ['title' => $page_title] + $notices);
    }
}
