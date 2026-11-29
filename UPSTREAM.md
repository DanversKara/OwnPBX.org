# Upstream

This fork tracks **https://github.com/mahirgul/aipbx**, branch `main`.

Not to be confused with the plugins repository: `plugins.OwnPBX.org` tracks
`mahirgul/aipbx-plugins` and records its own base in its own `UPSTREAM.md`, with
`scripts/upstream-check.sh` there. The two are separate lineages and separate syncs.

## Recorded base

| | |
|---|---|
| Merge base | `de5179d78b1ea352c6eb601e42c60ac918629e68` |
| Base date | 2026-11-11 |
| Base commit | `fix(installer): handle absent keys in env_get safely under pipefail` |
| Surveyed | 2026-11-29, fork at 1.75.100, upstream at v1.82.6 |
| Last sync | 2026-11-29, PR #4 — **cherry-picks only, base deliberately not advanced** |

**Move the base line above whenever upstream work is merged in**, to the upstream commit
that was merged. Everything below was true at the survey date and is the starting point for
the next sync, not a permanent description.

### Why the base line did not move on 2026-11-29

The 2026-11-29 sync took six upstream commits by `git cherry-pick -x`. It did **not** merge
upstream up to any point, so there is no "upstream commit that was merged" to move the base
to, and `git merge-base` still reports `de5179d7`.

Advancing the line to the newest commit picked (`b50035e2`, 2026-11-14) would have been a
false record with a concrete cost: the next sync measures divergence from this line, so it
would have silently dropped every upstream commit between 2026-11-11 and 2026-11-14 that was
*not* taken — around forty, none of them reviewed — out of the next review's scope. Under
SECURITY-DEVELOPMENT.md §10 that is a suppressed finding, so the base stays where git says it
is and the ledger below records what was actually taken.

Move the base line only on a sync that merges a contiguous range. Until then, the ledger is
the record, and the next sync should still start from `de5179d7`.

### Cherry-picked from upstream (not reflected in the merge base)

Each carries `(cherry picked from commit ...)` from `-x`, so `git log --grep` finds them.

| Upstream commit | What | Taken |
|---|---|---|
| `2887c3fa` | fix(security): Codex audit findings, DDL isolation under systemd-run | 2026-11-29 |
| `89418481` | fix(security): reserved DB user, atomic write, no truncate-in-place fallback | 2026-11-29 |
| `dd834544` | fix(privacy): recording switch, retention/erasure cover the voicemail spool, sender addresses checked, upload errors shown, waiting phones capped | 2026-11-29 |
| `7a49d00e` | fix(roles): Fax Settings listed under Fax in the roles matrix | 2026-11-29 |
| `3337e0b0` | fix(roles): role list fits — duplicate `#` column gone | 2026-11-29 |
| `b50035e2` | refactor(portal): sign-in check, alerts and SSO-only moved to a Sign-in page under Security | 2026-11-29 |

Two fork-side commits complete the above and have no upstream equivalent: the dialplan half of
the recording switch (see below) and the sign-in page's language keys for the other 22
languages.

### Deferred, with the reason — not a standing decision

**`280aebbd` fix(privacy): queue survey callers cleared with call data.** Not applicable yet,
rather than declined. Its retention and erasure hunks scrub `queue_survey_results`, a table
this fork does not have: it is created by upstream's `20261119180000_add_queue_levels_and_survey.php`,
part of the queue levels and survey feature, which has not been taken. The statements are
inside `try/catch`, so they would be silent no-ops, but upstream's own test for them inserts
into that table and would fail.

Its other half is worse than inert: `web/api/voicemail_ai.php` would call
`VoicemailAiService::forNewest($mailbox, $jobId)`, and this fork's `forNewest()` takes one
argument — the second comes from `c41a0d7c` (modular AI), also not taken. That is an
`ArgumentCountError` at run time, in the path that produces voicemail transcripts.

Take this commit if and when the queue survey feature is taken, and only together with it.

## Where the two stood at the survey

Both sides move fast. In the seventeen days after the base, upstream made 158 commits and
this fork 184. Upstream's version numbers run ahead (1.82.x against our 1.75.x); they are
not a measure of how far behind the fork is, and they are not worth chasing.

Outside `web/lang/`, upstream had touched 864 files, the fork 558, and **226 the same files**.
That overlap is the work of a sync, and it is where custom features get reverted by accident.

## Migrations

| | |
|---|---|
| Upstream | 169 |
| This fork | 136 |
| Shared ancestry | 107 |
| Fork's own | 29 |
| Upstream's new | 62 |

**No ID collisions.** Every shared migration id carries the same filename on both sides, so
no upstream migration is about to land on an id this fork has already spent. Check this again
before every sync — a collision is the one failure that cannot be unwound after it has run on
a live box, because Phinx records an id as done and will not revisit it.

**Six shared migrations have drifted in content**, along with `baseline_schema.sql`:

- `20261016090000_add_config_version_to_pbx_phones.php`
- `20261021200000_fix_dialplan_rule_defaults.php`
- `20261024090000_create_sys_notices.php`
- `20261024091000_retire_signaling_capture_plugin.php`
- `20261026130000_add_firmware_to_pbx_phones.php`
- `20261102160000_create_advanced_pjsip_tables.php`

These are the quiet hazard. Phinx keys a migration by its id, so where the same id holds
different SQL on each side, whichever version ran first is the schema a box actually has —
and taking upstream's copy changes the file without changing any database that already ran
it. Resolve drift by writing a NEW migration with a NEW id that brings the schema to where it
should be. Do not edit a migration that has already run anywhere.

## What the fork must not lose

Features that live only here, and that an upstream merge can silently undo:

- Business cards, including the locked-down public `/card/<token>` page and its vCard
- Web widgets with per-tenant ownership, and the toll-fraud limits on a plan subscriber
- The billing plugin unlocking modules by plan, and `BillingRoleBridge` row ownership
- RBAC's admin-only circuit breaker. **Three lists must agree**:
  `auth.php::adminOnlyModuleKeys()`, `RoleRepository::adminOnlyModules()`, `RbacTest::LOCKED`.
  Both sides have edited `auth.php`, `RbacTest.php` and `RoleMatrixTest.php` since the base,
  so a merge here can take two of the three lists and leave the fork inconsistent. CI catches
  it, but only after the merge is already tangled; check the three together, by hand, first.
  Upstream has also edited `WebWidgetTest.php`, which now covers per-tenant ownership that
  upstream does not have
- OpenBAO sealing, the admin PIN and its lockout
- SMS, including the emergency seal-by-text command
- Guest mode, invites, per-user call blocking with `*86`, emergency lockdown

Upstream has its own versions of some of this ground — it added guest accounts and inbound
blacklist ownership after the base. Where both have built the same thing, compare behaviour
before assuming either side's code is the one to keep.

Leave alone, because things outside this repository depend on them: `/opt/aipbx`, the
`aipbx-*` program names, the encryption key label, the `aipbx://` link the phone app opens,
and the webhook headers.

## Standing decisions: upstream work this fork does not take

Decided by the owner. They are settled, not open questions, and a later sync does not reopen
them. If upstream keeps developing either one, that is not a reason to revisit it.

**The LDAP directory server** (`chat/ldap.go` and its `go-ldap`, `gldap`, `go-asn1-ber` and
NTLM dependencies). Declined 2026-11-29. Two reasons, the first sufficient on its own:
`loadLdapEntries()` selects every active user on the box — extension, full name, email — with
no owner or tenant filter, so enabling it would publish every tenant's user list to anyone who
can bind. That contradicts the per-tenant ownership the rest of this fork is built on. Second,
it listens on `:389` unencrypted on all interfaces by default, with LDAPS only where an
`ldap.crt`/`ldap.key` pair happens to exist, so bind passwords — the same ones as portal
accounts — cross the network in the clear. The feature's purpose is desk-phone address books.
If that is ever wanted here, build a per-tenant directory scoped the way everything else is,
over LDAPS only; do not merge the flat one.

**Cloud speech to text.** Declined 2026-11-29. Upstream dropped `vosk` and `ctranslate2` from
`ai/requirements.txt` and moved speech to text and the language models to cloud services,
which sends call audio off the box. Local transcription stays. Keep `ai/` on this fork's
footing and do not let a dependency-tidying commit carry this in by the side door.

## The admin-only lists have diverged, and the two sides' are not interchangeable

Reviewed 2026-11-29. Checked by hand because the addendum names `auth.php`, `RbacTest.php`,
`RoleMatrixTest.php` and `WebWidgetTest.php` as the places a merge weakens a control without
removing a line. **None of upstream's versions was taken.** This fork's three lists were
verified to agree exactly, at 26 entries each, after everything this sync took.

The structures no longer match. This fork extracted the list into
`auth.php::adminOnlyModuleKeys()`; upstream still holds it inline as an `in_array($module_key,
[...])`, now 34 entries, and has renamed several module keys (`ai_models` → `ai_local`,
`assistant` → `ai_assistant`, and others). So the two lists cannot be compared line by line,
and a merge of upstream's `auth.php` cannot be a textual one.

Taking upstream's list wholesale would **unlock four modules that are deliberately locked
here**: `ai_apps`, `ai_models`, `assistant` and `asterisk_settings`. The last of those is a
fork security fix in its own right — "Put PBX Settings under the admin-only circuit breaker"
(`6c5276ef`), completed by `6134a107`, which added it to the third list. Undoing it is worse
than a plain regression, because of the rule in the addendum: **de-breakering a module
activates any stale `sys_role_permissions` rows for it.** Unlocking `asterisk_settings` on a
box that once had rows for it grants access silently, with nothing in the diff that looks like
a grant.

In the other direction upstream locks twelve modules this fork does not, including
`web_widgets`. That one is intentional here: a billing plan may grant widgets (`717fd2b2`,
`edf3b6fe`). Taking upstream's entry would not weaken security, but it would break the
plan-subscriber widget feature.

So: when the AI and PBX-settings modules are eventually synced, map the renames first, then
change all three lists together, then run `php bin/smoke.php --only=rbac`. Never copy
upstream's `in_array` line into `adminOnlyModuleKeys()`.

## The root install scripts: reviewed 2026-11-29, none taken

`scripts/install/*` runs as root on a real box, so SECURITY-DEVELOPMENT.md's addendum names it
for review in every sync. Nine scripts (not eight) are changed on both sides at the 2026-11-29
survey: `03-packages`, `04-directories`, `05-environment`, `06-mariadb`, `07-certificates`,
`08-webservers`, `09-asterisk`, `11-ai`, `14-summary`. All nine upstream diffs were read by
hand. **None was taken**, and `05-environment` keeps the form already on this branch.

No backdoor, exfiltration or obfuscation was found in any of them. There is no new apt
repository, no added signing key, no `curl | sh`, and nothing that downloads and executes an
artifact; every package named comes from Ubuntu's own archive. The reasons for not taking them
are blast radius and two concrete conflicts with decisions already made:

**`11-ai` is disqualifying on its own.** It enforces the declined cloud speech-to-text
architecture destructively on a live box:

```
rm -rf /var/lib/aipbx-ai/models/whisper-* /var/lib/aipbx-ai/models/vosk-* /var/lib/aipbx-ai/models/e5-* \
    /var/lib/aipbx-ai/hf /var/lib/aipbx-ai/cache
```

followed by a loop that deletes **every** model directory whose `manifest.json` is not
`"engine": "piper"` — i.e. every speech-to-text and sentence-meaning model, keeping only TTS
voices. Its own comment says "Speech to text and language models are cloud only". Running it
here would delete the local transcription models this fork deliberately keeps, with no prompt
and no backup. This is the "side door" the standing decision warns about, arriving as an
installer step rather than as a dependency edit.

The same script also generates an ARI user (`openssl rand -hex 24` under `umask 077`, then
`chmod 640 root:asterisk`, passed to systemd by `LoadCredential` — that handling is sound) but
writes it into `/etc/asterisk/ari.conf` as `password_format = plain` with `cat >>`, and flips
`enabled = no` to `enabled = yes` with `sed -i`. That last line opens Asterisk's ARI REST
interface, a §7 network-surface change, and the append is not idempotent if the guard is ever
edited. Not a reason on its own, but it needs its own decision rather than arriving inside a
sync.

**`03-packages` adds packages for features this fork has declined or retired.** The
apt-healing half (`apt_heal`, `apt_wait_lock`) is genuinely useful and reads clean: it only
*reads* `/proc/locks`, waits on a bounded timer, never kills a running apt or dpkg, and uses
`--force-confdef --force-confold`, which keeps an admin's existing config files. Worth taking
later on its own. The package list is the problem:

- `php-ldap` — the LDAP surface, declined by standing decision.
- `tcpdump` — for "Problem recording", which captures RTP audio. This fork *retired* signaling
  capture (`20261024091000_retire_signaling_capture_plugin.php`). Installing a packet sniffer
  on a PBX for a feature that is not shipped is attack surface for nothing, which is §1.
- `libsox-fmt-all` — widens the set of formats decoded from untrusted audio uploads. Legitimate
  purpose, but it is a decoder surface increase and belongs in its own change.
- `php-pgsql`, `python3-pymysql` — external database connections; defensible, not urgent.

**The rest, in one line each.** `06-mariadb` is the most takeable: its DB username validation
and reserved-user rejection are the same control as `89418481`, already on this branch, and the
rest is connection and packet-size tuning. `09-asterisk` widens group permissions (`chmod 2775`
on the MOH directories, `664` on their files and on `codecs.conf`) so the portal can upload
hold music — consistent with how `sounds/custom` already works here, but it adds one more
root-owned Asterisk config the web group can rewrite. `04-directories`, `07-certificates` and
`08-webservers` are directory, PEM-assembly and systemd-unit changes with no finding.
`14-summary` prints `ADMIN_PASS`, `DB_PASS`, `MIGRATOR_PASS`, `AMI_PASS` and now two example
account passwords to the installer's terminal; that pattern predates the diff, but §8 says not
to print complete secrets, and taking this hunk would add to what is printed.

Nothing here is urgent. Take them one script at a time, each with its own reasoning, never as
part of a bulk sync — and never `11-ai` as upstream wrote it.

## Syncing

A sync brings in third-party code at scale, so it is a supply-chain event and
[SECURITY-DEVELOPMENT.md](SECURITY-DEVELOPMENT.md) governs it — in particular §3's dependency
and backdoor checks, and §13's final report. Read it first; its addendum lists what to review
in an upstream merge specifically.

1. `bash scripts/upstream-check.sh` — reports the current divergence and re-runs the
   collision and drift checks above.
2. Classify upstream's changes by subsystem: take, adapt, or skip, with a reason each.
   File-by-file reading does not survive 800 files; subsystems do.
3. Do the work on a branch and open a PR. Never merge upstream straight onto `main`: another
   agent (Muse) pushes here too, and a fork-wide merge is not something a person can undo
   from the app.
4. Verify before asking for review: `php -l` on what changed, `php bin/lint_lang.php`,
   `php bin/smoke.php` one group at a time (`--only=` takes a single group; a comma-separated
   list matches nothing, checks nothing, and still prints `CLEAN`), and the unit tests.
5. Move the base line in this file to the upstream commit merged, in the same PR.

One trap: once the `upstream` remote exists, `gh` may resolve commands against *upstream*
rather than this fork, and answer that access is not enabled. Pass the repository explicitly —
`gh run list -R DanversKara/OwnPBX.org` — rather than concluding anything from that refusal.

Translations are deliberately incomplete and are left as they are. Taking upstream's new keys
for languages they have filled in is fine; bulk-translating is not.
