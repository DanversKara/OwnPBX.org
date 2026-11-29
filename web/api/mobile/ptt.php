<?php

/**
 * Push to talk: the handset's channels, who is on them, and what was missed.
 *
 * The transmissions themselves do not come through here. A clip is uploaded and delivered by
 * the chat service, as an ordinary message with msg_type 'ptt' - so it inherits delivery,
 * push, retention and read state instead of growing a second copy of each. This endpoint
 * answers the three questions the chat socket cannot: which conversations are channels, who
 * is available, and how much was missed while the app was closed.
 *
 * GET  /api/mobile/ptt.php            channels, roster availability, unread counts
 * POST /api/mobile/ptt.php            {"availability":"online"|"dnd"}
 */

require_once __DIR__ . '/auth_helper.php';
mobileApiStart('GET, POST, OPTIONS');

require_once __DIR__ . '/../../src/services/AvailabilityService.php';

$user = requireMobileAuth();
$userId = (int) ($user['id'] ?? 0);
$extension = trim((string) ($user['extension'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = mobileInput();
    $wanted = (string) ($input['availability'] ?? $_POST['availability'] ?? '');
    try {
        $state = AvailabilityService::set($userId, $wanted);
    } catch (\InvalidArgumentException $e) {
        mobileError(t('ptt.err_unknown_availability'), 400);
    }
    mobileJson(['success' => true, 'availability' => $state]);
}

/*
 * A channel is a conversation this person belongs to that is marked is_ptt. Membership is
 * the existing chat membership, so a channel cannot leak to someone not already in the
 * conversation, and the join is on chat_participants rather than a role check for the same
 * reason: one membership model, not two that can disagree.
 */
$channels = [];
$roster = [];
$missedTotal = 0;

try {
    $db = getDB();
    $stmt = $db->prepare(
        'SELECT c.id, c.title, p.last_read_message_id, p.is_muted
           FROM chat_conversations c
           JOIN chat_participants p ON p.conversation_id = c.id
          WHERE p.extension = ? AND c.is_ptt = 1 AND p.left_at IS NULL
          ORDER BY c.id ASC'
    );
    $stmt->execute([$extension]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    foreach ($rows as $row) {
        $conversationId = (int) $row['id'];
        $lastRead = (int) ($row['last_read_message_id'] ?? 0);

        // Missed = unread PTT clips, the same marker the text side uses. Counting here
        // rather than trusting a client-side tally keeps "what did I miss" honest across
        // a reinstall or a second device.
        $missedStmt = $db->prepare(
            'SELECT COUNT(*) FROM chat_messages
              WHERE conversation_id = ? AND id > ? AND msg_type = ? AND sender_ext <> ?'
        );
        $missedStmt->execute([$conversationId, $lastRead, 'ptt', $extension]);
        $missed = (int) $missedStmt->fetchColumn();
        $missedTotal += $missed;

        /*
         * Members with their names, so the handset's roster reads as people rather than
         * extension numbers. LEFT JOIN, not JOIN: a participant whose user row has gone
         * must still appear on the channel - dropping them would quietly shrink the roster
         * and make the list disagree with who actually receives a transmission.
         */
        $memberStmt = $db->prepare(
            'SELECT p.extension, COALESCE(NULLIF(u.full_name, \'\'), u.username, p.extension) AS name
               FROM chat_participants p
               LEFT JOIN sys_users u ON u.extension = p.extension
              WHERE p.conversation_id = ? AND p.left_at IS NULL'
        );
        $memberStmt->execute([$conversationId]);
        $members = [];
        $memberNames = [];
        foreach ($memberStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $member) {
            $ext = (string) ($member['extension'] ?? '');
            if ($ext === '') {
                continue;
            }
            $members[] = $ext;
            $memberNames[$ext] = (string) ($member['name'] ?? $ext);
        }

        $channels[] = [
            'id' => $conversationId,
            'title' => (string) ($row['title'] ?? ''),
            'muted' => !empty($row['is_muted']),
            'missed' => $missed,
            'members' => $members,
            'member_names' => $memberNames,
        ];
        foreach ($members as $member) {
            $roster[$member] = true;
        }
    }
} catch (\Throwable $e) {
    // A box whose chat tables are not migrated yet answers "no channels" rather than 500:
    // the handset's PTT tab then shows its empty state, and the rest of the app is unharmed.
    $channels = [];
    $roster = [];
    $missedTotal = 0;
}

mobileJson([
    'success' => true,
    'availability' => AvailabilityService::forUser($userId),
    'channels' => $channels,
    'availability_by_extension' => AvailabilityService::forExtensions(array_keys($roster)),
    'missed_total' => $missedTotal,
    'server_time' => time(),
]);
