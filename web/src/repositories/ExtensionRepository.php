<?php

/**
 * Database access for the Extensions page.
 * Tables: sys_users (extensions are users), pbx_permission_groups, pbx_boss_secretary_groups.
 * Used by ExtensionController.
 */
class ExtensionRepository extends BaseRepository
{
    protected static string $table = 'sys_users';

    /**
     * $resellerId scopes the list to one tenant: a reseller admin sees only
     * their own extensions. NULL (the main admin) sees everyone, as before.
     * $onlyUserId scopes it to one user (billing roles: a billing user sees
     * only their own extension row). NULL sees everyone.
     */
    public static function allWithExtension(?int $resellerId = null, ?int $onlyUserId = null): array
    {
        $sql = "SELECT u.id, u.username, u.full_name, u.email, u.extension, u.sip_password, u.sip_auth_digest, u.sip_send_pai,
                    u.extension_type, u.outbound_group, u.cid_internal, u.cid_external, u.is_active, u.role,
                    u.permission_group_id, u.boss_secretary_group_id, u.boss_secretary_role,
                    u.voicemail_enabled, u.voicemail_pin, u.voicemail_email, u.voicemail_email_notify, u.voicemail_attach_audio,
                    u.vm_on_noanswer, u.vm_on_busy, u.vm_on_unavail, u.vm_always,
                    u.pickup_group, u.pbx_language, u.record_policy, u.dnd_enabled, u.may_block_callers, u.call_forward_number, u.cf_busy_number, u.cf_noanswer_number, u.cf_noanswer_timeout,
                    u.followme_numbers, u.followme_mode, u.followme_ring_time, u.followme_confirm,
                    pg.group_name AS permission_group_name,
                    bsg.group_name AS boss_secretary_group_name
             FROM sys_users u
             LEFT JOIN pbx_permission_groups pg ON u.permission_group_id = pg.id
             LEFT JOIN pbx_boss_secretary_groups bsg ON u.boss_secretary_group_id = bsg.id
             WHERE u.extension IS NOT NULL AND u.extension != '' AND COALESCE(u.extension_type, 'sip') <> 'fax'";
        $params = [];
        if ($resellerId !== null) {
            $sql .= ' AND u.reseller_id = ?';
            $params[] = $resellerId;
        }
        if ($onlyUserId !== null) {
            $sql .= ' AND u.id = ?';
            $params[] = $onlyUserId;
        }
        $sql .= ' ORDER BY u.extension ASC';
        if ($params !== []) {
            $stmt = static::db()->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll();
        } else {
            $rows = static::db()->query($sql)->fetchAll();
        }
        // Outgoing numbers ticked per extension (pbx_user_caller_ids), for the edit form.
        $byUser = [];
        try {
            foreach (static::db()->query('SELECT user_id, number FROM pbx_user_caller_ids ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $byUser[(int) $r['user_id']][] = (string) $r['number'];
            }
        } catch (\Throwable $e) {
            // before the migration
        }
        foreach ($rows as &$row) {
            $row['caller_ids'] = $byUser[(int) $row['id']] ?? [];
        }
        unset($row);
        return $rows;
    }

    public static function livePjsipStatuses(): array
    {
        return AsteriskHelper::getPJSIPStatuses();
    }
}
