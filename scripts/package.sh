#!/usr/bin/env bash
# Builds the submission zip from the TRACKED files only, after the checks below. Nothing is built when a check fails.
#   scripts/package.sh                  final run: the working tree must be clean (everything committed)
#   ALLOW_DIRTY=1 scripts/package.sh    rehearsal: allowed on a dirty tree, and says so in every evidence file
# Checks: clean tree; no AI-attribution trailer in any commit message; no secret in the tracked files, the history
# or the zip (gitleaks, run through Docker); the exercise's own wording is not in the tracked files; the README matches
# the evidence (scripts/check-docs.sh). Output: dist/Camilo_Castro.zip (ignored by Git) and the evidence files in
# docs/evidence/ (history-trailers.txt, secret-scan.txt, zip-contents.txt, docs-consistency.txt).
set -euo pipefail
cd "$(dirname "$0")/.."

name=Camilo_Castro
ev=docs/evidence
stamp=$(date -u +%FT%TZ)
commit=$(git rev-parse --short HEAD)
dirty_note=""
fail() { echo "STOPPED: $*" >&2; exit 1; }

# 1. clean tree ----------------------------------------------------------------------------------------------
if [[ -n "$(git status --porcelain)" ]]; then
  if [[ "${ALLOW_DIRTY:-0}" != "1" ]]; then
    git status --short >&2
    fail "the working tree is not clean (files above). Commit first, or run ALLOW_DIRTY=1 for a rehearsal."
  fi
  dirty_note="REHEARSAL on a dirty tree (commit $commit plus uncommitted changes)"
fi
echo "== tree: ${dirty_note:-clean at commit $commit}"

# 2. attribution trailers in commit messages -----------------------------------------------------------------
pattern='co-authored-by|generated with|claude-session|noreply@anthropic'
{
  echo "# Commit messages checked for AI-attribution trailers - $stamp - ${dirty_note:-clean tree, commit $commit}"
  echo "Command: git log --format=%B | grep -iE '$pattern'"
  echo "Commits checked: $(git rev-list --count HEAD)"
} > "$ev/history-trailers.txt"
if git log --format=%B | grep -iE "$pattern" >> "$ev/history-trailers.txt"; then
  echo "Matches above." >> "$ev/history-trailers.txt"
  fail "a commit message carries an attribution line (see $ev/history-trailers.txt); rewrite the history before sharing"
fi
echo "No matches." >> "$ev/history-trailers.txt"
echo "== trailers: none"

# 3. the zip tree: tracked files, minus what a reviewer does not need ---------------------------------------------
# These stay in the repository (they are how the work was done and checked) but are not shipped: tool configuration,
# the tools' own templates, the delivery scripts and the evidence of the delivery checks themselves.
excluded=(
  .claude CLAUDE.md boost.json .mcp.json .kiro/settings
  scripts/package.sh scripts/check-docs.sh
  docs/evidence/clean-checkout.txt docs/evidence/docs-consistency-demo.txt docs/evidence/exercise-phrases-check.txt
  docs/evidence/ai-tool-files-review.md docs/evidence/zip-fresh-run.txt
)
pathspec=(.); for e in "${excluded[@]}"; do pathspec+=(":(exclude)$e"); done
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
mkdir -p "$work/$name" dist
git ls-files -z -- "${pathspec[@]}" | xargs -0 cp --parents -t "$work/$name"

# 4. secrets: tracked files, history, and later the zip -------------------------------------------------------------
gitleaks() { docker run --rm -v "$1":/repo zricethezav/gitleaks:latest detect "${@:2}" --source /repo --redact --no-banner 2>&1 | sed 's/\x1b\[[0-9;]*m//g'; }
{
  echo "# Secret scan, gitleaks (default rules, no allowance), through Docker - $stamp - ${dirty_note:-clean tree, commit $commit}"
  echo; echo "## Tracked files"; gitleaks "$work/$name" --no-git | tee "$work/tracked.out"
  echo; echo "## Git history"; gitleaks "$PWD" | tee "$work/history.out"
} > "$ev/secret-scan.txt"
grep -q "no leaks found" "$work/tracked.out" || fail "the scan found something in the tracked files (see $ev/secret-scan.txt)"
grep -q "no leaks found" "$work/history.out" || fail "the scan found something in the history (see $ev/secret-scan.txt); tell the engineer before anything is made public"
echo "== secrets: tracked files and history clean"

# 5. the exercise's wording ------------------------------------------------------------------------------------------
if [[ -f notes/exercise-phrases.txt ]]; then
  if git grep -n -i -F -f notes/exercise-phrases.txt -- . ':!notes' >/dev/null; then
    git grep -n -i -F -f notes/exercise-phrases.txt -- . ':!notes' | cut -c1-160 >&2
    fail "the exercise's own wording appears in a tracked file (above)"
  fi
  echo "== exercise wording: no match"
else
  echo "== exercise wording: not checked (notes/exercise-phrases.txt is absent)"
fi

# 6. README against the evidence -------------------------------------------------------------------------------------
{ echo "# scripts/check-docs.sh - $stamp - ${dirty_note:-clean tree, commit $commit}"; DOCS_ALLOW_PLACEHOLDERS=${ALLOW_DIRTY:-0} scripts/check-docs.sh; } > "$ev/docs-consistency.txt" 2>&1 \
  || { tail -15 "$ev/docs-consistency.txt" >&2; fail "the README does not match the evidence (see $ev/docs-consistency.txt)"; }
echo "== README: consistent with the evidence"

# 7. build, list, scan, checksum ---------------------------------------------------------------------------------------
rm -f "dist/$name.zip"
python3 - "$work" "$name" "$PWD/dist/$name.zip" <<'PY'
import os, sys, zipfile
root, name, out = sys.argv[1:4]
with zipfile.ZipFile(out, 'w', zipfile.ZIP_DEFLATED) as z:
    for base, dirs, files in os.walk(os.path.join(root, name)):
        dirs.sort()
        for f in sorted(files):
            p = os.path.join(base, f)
            info = zipfile.ZipInfo.from_file(p, os.path.relpath(p, root))
            info.date_time = (2026, 1, 1, 0, 0, 0)   # fixed, so two builds of the same files give the same zip
            info.compress_type = zipfile.ZIP_DEFLATED
            with open(p, 'rb') as fh:
                z.writestr(info, fh.read())
PY
unzip -Z1 "dist/$name.zip" | sort > "$work/list.txt"
{
  echo "# Contents of dist/$name.zip - $stamp - ${dirty_note:-clean tree, commit $commit}"
  echo "Files: $(wc -l < "$work/list.txt")   Size: $(du -h "dist/$name.zip" | cut -f1)   SHA-256: $(sha256sum "dist/$name.zip" | cut -d' ' -f1)"
  echo "Excluded because they are not tracked: vendor, node_modules, .env, notes/, caches, logs, dist/."
  echo "Excluded on purpose (tracked, not shipped): ${excluded[*]}"
  echo "Check that none of these is inside (each line is the number of matching entries):"
  for p in "/vendor/" "/node_modules/" "/.env$" "/notes/" "storage/logs/.*[.]log" "/.git/" "/.idea/"; do printf '  %-18s %s\n' "$p" "$(grep -cE "$p" "$work/list.txt" || true)"; done
  echo; echo "Entry list:"; cat "$work/list.txt"
} > "$ev/zip-contents.txt"
for f in README.md SETUP_INSTRUCTIONS.md AI.md composer.lock docker-compose.hub.yml .kiro/specs/setup/requirements.md; do
  grep -qE "^$name/$f$" "$work/list.txt" || fail "the zip does not contain $f"
done
for p in "/vendor/" "/node_modules/" "/.env$" "/notes/" "storage/logs/.*[.]log" "/.git/" "/[.]claude/" "/CLAUDE[.]md$" "/boost[.]json$" "/[.]mcp[.]json$" "/[.]kiro/settings/" "/scripts/(package|check-docs)[.]sh$"; do
  grep -qE "$p" "$work/list.txt" && fail "the zip contains an excluded path ($p)"
done
mkdir -p "$work/unzipped" && unzip -q "dist/$name.zip" -d "$work/unzipped"
{ echo; echo "## The zip itself"; gitleaks "$work/unzipped/$name" --no-git; } >> "$ev/secret-scan.txt"
tail -1 "$ev/secret-scan.txt" | grep -q "no leaks found" || fail "the scan found something in the zip (see $ev/secret-scan.txt)"
echo "== zip: $(sed -n 2p "$ev/zip-contents.txt")"
echo "Built dist/$name.zip${dirty_note:+  (REHEARSAL: not for sharing)}"
