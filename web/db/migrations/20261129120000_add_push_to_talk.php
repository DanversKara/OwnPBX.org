<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Push to talk: channels, clip length, and an availability flag.
 *
 * Nothing new is invented for the messages themselves. A transmission is an ordinary row in
 * chat_messages with msg_type 'ptt' and an audio attachment, so it inherits delivery, the
 * FCM push, deletion, retention and - the part that matters for "what did I miss" -
 * chat_participants.last_read_message_id. Missed transmissions are simply the unread ones,
 * and no second notion of read state is introduced to drift out of step with the first.
 *
 * Three small additions:
 *
 * is_ptt marks a conversation as a channel rather than a chat. The same conversation can hold
 * both: a channel is a chat whose members also talk by voice, which is how it behaves on the
 * handset and saves a parallel membership model that would then need its own permissions.
 *
 * duration_ms is stored rather than measured at playback, so a list of missed transmissions
 * can show lengths without fetching every clip. Null for every non-PTT row and for a clip
 * whose length the sender did not report.
 *
 * availability is on sys_users, not on a PTT table: do-not-disturb is a property of the
 * person, not of one feature, and the chat hub already broadcasts presence that this extends.
 * Deliberately a string rather than a boolean - 'online' and 'dnd' today, with room for
 * 'away' or 'busy' later without another migration.
 */
final class AddPushToTalk extends AbstractMigration
{
    public function up(): void
    {
        $conversations = $this->table('chat_conversations');
        if (!$conversations->hasColumn('is_ptt')) {
            $conversations
                ->addColumn('is_ptt', 'integer', [
                    'limit' => 1,
                    'default' => 0,
                    'null' => false,
                    'comment' => '1 = a push-to-talk channel, not only a text conversation',
                ])
                ->update();
        }

        $messages = $this->table('chat_messages');
        if (!$messages->hasColumn('duration_ms')) {
            $messages
                ->addColumn('duration_ms', 'integer', [
                    'default' => null,
                    'null' => true,
                    'comment' => 'Length of a voice or PTT clip in milliseconds; null otherwise',
                ])
                ->update();
        }

        $users = $this->table('sys_users');
        if (!$users->hasColumn('availability')) {
            $users
                ->addColumn('availability', 'string', [
                    'limit' => 16,
                    'default' => 'online',
                    'null' => false,
                    'comment' => "'online' or 'dnd'; room for 'away' and 'busy' later",
                ])
                ->update();
        }
    }

    public function down(): void
    {
        // Dropping these would destroy which conversations are channels and who is on
        // do-not-disturb, so down() only removes what up() can be sure it added. Each guard
        // is checked because an operator may have rolled forward and back more than once.
        $conversations = $this->table('chat_conversations');
        if ($conversations->hasColumn('is_ptt')) {
            $conversations->removeColumn('is_ptt')->update();
        }

        $messages = $this->table('chat_messages');
        if ($messages->hasColumn('duration_ms')) {
            $messages->removeColumn('duration_ms')->update();
        }

        $users = $this->table('sys_users');
        if ($users->hasColumn('availability')) {
            $users->removeColumn('availability')->update();
        }
    }
}
