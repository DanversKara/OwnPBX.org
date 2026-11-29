package main

import (
	"database/sql"
	"strings"
	"sync"
	"time"
)

// Whether a person is taking push-to-talk and chat right now.
//
// The same sys_users.availability column the portal and the mobile REST endpoint use, so
// the handset, the browser and this service never hold separate opinions about who is
// available. See web/src/services/AvailabilityService.php for why this is not the
// extension's dnd_enabled: that one is telephony and stops the handset ringing, this one is
// presence and stops a transmission playing out loud.

const (
	availabilityOnline = "online"
	availabilityDND    = "dnd"

	// Presence is broadcast to everyone on every connect, disconnect and tab switch, and
	// each broadcast asks for the sender's availability. Without a cache a busy room turns
	// that into a query per event per member. Short enough that a change made in the portal
	// rather than over this socket still shows up promptly.
	availabilityTTL = 15 * time.Second
)

type availabilityEntry struct {
	state string
	at    time.Time
}

var (
	availabilityMu    sync.RWMutex
	availabilityCache = map[string]availabilityEntry{}
)

// AvailabilityFor answers for one extension, from cache when it is fresh.
//
// Every failure answers "online". Someone wrongly shown as available is bothered by a
// transmission they did not want; someone wrongly shown as DND disappears from their team's
// roster and is quietly not contacted, which on a phone system is the worse of the two.
func AvailabilityFor(ext string) string {
	ext = strings.TrimSpace(ext)
	if ext == "" {
		return availabilityOnline
	}

	availabilityMu.RLock()
	entry, ok := availabilityCache[ext]
	availabilityMu.RUnlock()
	if ok && time.Since(entry.at) < availabilityTTL {
		return entry.state
	}

	state := availabilityOnline
	if db != nil {
		var value sql.NullString
		err := db.QueryRow(`SELECT availability FROM sys_users WHERE extension = ? LIMIT 1`, ext).Scan(&value)
		if err == nil && value.Valid {
			if v := strings.ToLower(strings.TrimSpace(value.String)); v == availabilityDND {
				state = availabilityDND
			}
		}
	}

	availabilityMu.Lock()
	availabilityCache[ext] = availabilityEntry{state: state, at: time.Now()}
	availabilityMu.Unlock()
	return state
}

// SaveAvailability stores a state and refreshes the cache in the same breath, so the
// broadcast that follows a change cannot carry the value it just replaced.
func SaveAvailability(ext, state string) error {
	ext = strings.TrimSpace(ext)
	state = strings.ToLower(strings.TrimSpace(state))
	if ext == "" {
		return nil
	}
	if state != availabilityOnline && state != availabilityDND {
		return nil
	}
	if db == nil {
		return nil
	}
	if _, err := db.Exec(`UPDATE sys_users SET availability = ? WHERE extension = ?`, state, ext); err != nil {
		return err
	}
	availabilityMu.Lock()
	availabilityCache[ext] = availabilityEntry{state: state, at: time.Now()}
	availabilityMu.Unlock()
	return nil
}

// SetMessageDuration records how long an audio or push-to-talk clip runs.
//
// Kept apart from SaveMessage rather than added to its argument list. The column is
// nullable and matters to two message types out of six, while SaveMessage is called from
// several places and from tests that pass its nine arguments positionally; widening it
// would have edited all of them to say "no duration" and made the next widening worse.
//
// A failure here is logged by the caller and nothing else: the transmission itself is
// already stored and playable, and the only loss is the length shown beside it in a list.
// Refusing to deliver a clip because its duration would not save would be the wrong trade.
func SetMessageDuration(messageID int64, durationMs int) error {
	if messageID <= 0 || durationMs <= 0 || db == nil {
		return nil
	}
	// A transmission runs for seconds, not hours. An absurd value is more likely a client
	// sending microseconds, or garbage, than a real clip, and it would render as a nonsense
	// length forever, so it is dropped rather than stored.
	const maxClipMs = 6 * 60 * 60 * 1000
	if durationMs > maxClipMs {
		return nil
	}
	_, err := db.Exec(`UPDATE chat_messages SET duration_ms = ? WHERE id = ?`, durationMs, messageID)
	return err
}

// AvailabilityForAll answers for a roster in one query.
//
// The snapshot sent on connect names every online extension, so the per-extension path
// would be one statement each. Extensions with no row, or that the query never reaches,
// come back online for the reason given above.
func AvailabilityForAll(exts []string) map[string]string {
	out := make(map[string]string, len(exts))
	for _, e := range exts {
		if e = strings.TrimSpace(e); e != "" {
			out[e] = availabilityOnline
		}
	}
	if len(out) == 0 || db == nil {
		return out
	}

	placeholders := make([]string, 0, len(out))
	args := make([]interface{}, 0, len(out))
	for ext := range out {
		placeholders = append(placeholders, "?")
		args = append(args, ext)
	}

	rows, err := db.Query(
		`SELECT extension, availability FROM sys_users WHERE extension IN (`+strings.Join(placeholders, ",")+`)`,
		args...,
	)
	if err != nil {
		return out
	}
	defer rows.Close()

	now := time.Now()
	availabilityMu.Lock()
	for rows.Next() {
		var ext string
		var value sql.NullString
		if err := rows.Scan(&ext, &value); err != nil {
			continue
		}
		state := availabilityOnline
		if value.Valid && strings.ToLower(strings.TrimSpace(value.String)) == availabilityDND {
			state = availabilityDND
		}
		out[ext] = state
		availabilityCache[ext] = availabilityEntry{state: state, at: now}
	}
	availabilityMu.Unlock()
	return out
}
