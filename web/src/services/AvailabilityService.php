<?php

declare(strict_types=1);

/**
 * Whether a person is taking push-to-talk and chat right now.
 *
 * NOT the same thing as the extension's dnd_enabled, and deliberately so. That one is
 * telephony: it stops the handset ringing. This one is presence: it stops push-to-talk
 * audio playing out loud and shows the person as unavailable to everyone else.
 *
 * Keeping them apart costs a little clarity in the UI and buys something worth more. A
 * walkie-talkie button that also silenced incoming calls would make someone miss a call they
 * needed to take, having pressed something that looked like it only concerned the radio. On
 * a phone system, a control that quietly stops calls arriving has to be the control that
 * says it stops calls arriving. The app shows both, named for what each does.
 *
 * Do-not-disturb here never drops a transmission. The clip is still stored and still counts
 * as unread, so it appears in "what did I miss" when the person comes back - which is the
 * behaviour people expect from a walkie-talkie app and the reason the clips are saved at all.
 * DND decides whether it interrupts them now, not whether it reaches them.
 */
final class AvailabilityService
{
    public const ONLINE = 'online';
    public const DND = 'dnd';

    /** Deliberately a short list that can grow; see the migration's note on the column. */
    public const STATES = [self::ONLINE, self::DND];

    /**
     * What this user has set. Anything unrecognised - a value from a newer release after a
     * downgrade, say - reads as online, because the failure that hides a person from their
     * team is worse than the one that shows them as available when they are not.
     */
    public static function forUser(int $userId): string
    {
        if ($userId <= 0) {
            return self::ONLINE;
        }
        try {
            $stmt = getDB()->prepare('SELECT availability FROM sys_users WHERE id = ?');
            $stmt->execute([$userId]);
            $value = (string) ($stmt->fetchColumn() ?: '');
        } catch (\Throwable $e) {
            return self::ONLINE;
        }
        return in_array($value, self::STATES, true) ? $value : self::ONLINE;
    }

    /** The same, by extension, for the presence list the chat hub and the app render. */
    public static function forExtension(string $extension): string
    {
        $extension = trim($extension);
        if ($extension === '') {
            return self::ONLINE;
        }
        try {
            $stmt = getDB()->prepare('SELECT availability FROM sys_users WHERE extension = ? LIMIT 1');
            $stmt->execute([$extension]);
            $value = (string) ($stmt->fetchColumn() ?: '');
        } catch (\Throwable $e) {
            return self::ONLINE;
        }
        return in_array($value, self::STATES, true) ? $value : self::ONLINE;
    }

    /**
     * Set it. Returns the state actually stored, which is what the caller should echo back:
     * an unknown value is refused rather than written, so a buggy or hostile client cannot
     * park someone in a state nothing else understands.
     */
    public static function set(int $userId, string $state): string
    {
        if ($userId <= 0) {
            return self::ONLINE;
        }
        $state = strtolower(trim($state));
        if (!in_array($state, self::STATES, true)) {
            throw new \InvalidArgumentException('Unknown availability state.');
        }
        $stmt = getDB()->prepare('UPDATE sys_users SET availability = ? WHERE id = ?');
        $stmt->execute([$state, $userId]);
        return $state;
    }

    /**
     * Availability for a set of extensions in one query, for the roster.
     *
     * The roster is drawn every time a channel opens and can hold every extension on the
     * box, so this is one statement rather than one per person. Extensions with no row come
     * back online, so the caller can map over its own list without checking for gaps.
     *
     * @param list<string> $extensions
     * @return array<string, string>
     */
    public static function forExtensions(array $extensions): array
    {
        $extensions = array_values(array_unique(array_filter(array_map('trim', $extensions), static fn($e) => $e !== '')));
        if ($extensions === []) {
            return [];
        }
        $out = array_fill_keys($extensions, self::ONLINE);
        try {
            $in = implode(',', array_fill(0, count($extensions), '?'));
            $stmt = getDB()->prepare("SELECT extension, availability FROM sys_users WHERE extension IN ({$in})");
            $stmt->execute($extensions);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
                $ext = (string) ($row['extension'] ?? '');
                $value = (string) ($row['availability'] ?? '');
                if ($ext !== '' && in_array($value, self::STATES, true)) {
                    $out[$ext] = $value;
                }
            }
        } catch (\Throwable $e) {
            return $out;   // the roster still renders, everyone shown as available
        }
        return $out;
    }
}
