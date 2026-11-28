#!/usr/bin/env bash
#
# How far this fork has drifted from upstream, and whether the next sync is safe to attempt.
#
# Reports only. Nothing here writes to the repository, changes a branch, or fetches anything
# but upstream's history, so it is safe to run at any time, including on a dirty tree.
#
# The base it measures from is the merge base with upstream, computed live rather than read
# from UPSTREAM.md: a stale line in a document should not be able to make a sync look smaller
# than it is. UPSTREAM.md records the base a human moved; this reports the one git can prove.
#
# Usage: bash scripts/upstream-check.sh
#
set -uo pipefail

UPSTREAM_URL="https://github.com/mahirgul/aipbx"
UPSTREAM_BRANCH="main"
REMOTE="upstream"

cd "$(dirname "$0")/.." || exit 1

say() { printf '%s\n' "$*"; }
hr() { printf '%s\n' "------------------------------------------------------------"; }

# ---------------------------------------------------------------- the remote
if ! git remote get-url "$REMOTE" >/dev/null 2>&1; then
    say "Adding the '$REMOTE' remote ($UPSTREAM_URL)."
    git remote add "$REMOTE" "$UPSTREAM_URL" || exit 1
fi

say "Fetching $REMOTE ..."
if ! git fetch --quiet "$REMOTE" 2>/dev/null; then
    say "FAILED to fetch $REMOTE. Nothing below would be true, so stopping here."
    exit 1
fi

# A shallow clone has no fork point to find, and would report a merge base of nothing.
if [ "$(git rev-parse --is-shallow-repository)" = "true" ]; then
    say "This clone is shallow, so the fork point cannot be found."
    say "Run: git fetch --unshallow origin"
    exit 1
fi

UP="$REMOTE/$UPSTREAM_BRANCH"
BASE=$(git merge-base HEAD "$UP" 2>/dev/null)
if [ -z "$BASE" ]; then
    say "No merge base with $UP: the two repositories share no history."
    say "Upstream changes would have to be read and ported by hand, not merged."
    exit 1
fi

# ---------------------------------------------------------------- divergence
hr
say "Fork:     $(cat VERSION 2>/dev/null || echo '?')  ($(git rev-parse --abbrev-ref HEAD))"
say "Upstream: $(git describe --tags --abbrev=0 "$UP" 2>/dev/null || echo '?')  ($UP)"
say ""
say "Merge base: $(git log -1 --format='%h %ad %s' --date=short "$BASE")"
say ""
say "Commits since the base:  upstream $(git rev-list --count HEAD.."$UP"), fork $(git rev-list --count "$UP"..HEAD)"

# Language files are excluded: they are large, deliberately incomplete here, and their churn
# drowns out everything that needs a decision.
UPF=$(mktemp); MYF=$(mktemp)
trap 'rm -f "$UPF" "$MYF"' EXIT
git diff --name-only "$BASE" "$UP" | grep -v '^web/lang/' | sort > "$UPF"
git diff --name-only "$BASE" HEAD  | grep -v '^web/lang/' | sort > "$MYF"
say "Files changed (excluding web/lang): upstream $(wc -l < "$UPF"), fork $(wc -l < "$MYF"), both $(comm -12 "$UPF" "$MYF" | wc -l)"

# ---------------------------------------------------------------- the hazards
hr
say "Files BOTH sides changed, in the areas where a merge can break a custom feature:"
comm -12 "$UPF" "$MYF" \
    | grep -E 'auth\.php|^web/src/|^web/db/|composer\.(json|lock)|^scripts/install/|^web/routes|^web/bin/|^web/tests/' \
    | sed 's/^/  /' || say "  (none)"

# Phinx keys a migration by its id. Two different migrations sharing one id is the one
# failure that cannot be unwound once it has run on a live box.
hr
say "Migration id collisions (same id, different migration):"
UPM=$(mktemp); MYM=$(mktemp)
trap 'rm -f "$UPF" "$MYF" "$UPM" "$MYM"' EXIT
git ls-tree -r --name-only "$UP" web/db/migrations/ | grep '\.php$' | xargs -r -n1 basename | sort > "$UPM"
git ls-tree -r --name-only HEAD  web/db/migrations/ | grep '\.php$' | xargs -r -n1 basename | sort > "$MYM"

collisions=0
while read -r id; do
    u=$(grep "^${id}_" "$UPM" || true)
    m=$(grep "^${id}_" "$MYM" || true)
    if [ -n "$u" ] && [ -n "$m" ] && [ "$u" != "$m" ]; then
        say "  COLLISION $id"
        say "    upstream: $u"
        say "    fork:     $m"
        collisions=$((collisions + 1))
    fi
done < <(cat "$UPM" "$MYM" | sed 's/_.*//' | sort -u)
[ "$collisions" -eq 0 ] && say "  none — no upstream migration lands on an id this fork has spent"

# Same id, same name, different SQL: taking upstream's copy changes the file but not any
# database that has already run it. The fix is a new migration, never an edit to an old one.
hr
say "Shared migrations whose content has drifted (resolve with a NEW migration, never an edit):"
drift=0
while read -r name; do
    if grep -qx "$name" "$UPM" && grep -qx "$name" "$MYM"; then
        if ! git diff --quiet HEAD "$UP" -- "web/db/migrations/$name" 2>/dev/null; then
            say "  $name"
            drift=$((drift + 1))
        fi
    fi
done < <(cat "$UPM" "$MYM" | sort -u)
[ "$drift" -eq 0 ] && say "  none"

if ! git diff --quiet HEAD "$UP" -- web/db/migrations/baseline_schema.sql 2>/dev/null; then
    say "  baseline_schema.sql also differs"
fi

hr
say "Counts: upstream $(wc -l < "$UPM") migrations, fork $(wc -l < "$MYM")."
say "Read UPSTREAM.md before merging anything. Work on a branch; never merge upstream onto main."
