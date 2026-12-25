#!/usr/bin/env bash
# Arithmetic behind the "50 million jobs a day" section of the README.
# Every line says whether a number is MEASURED here (from the stored workload evidence or the running stack),
# DOCUMENTED (vendor documentation) or an ASSUMPTION. Nothing here measures 50 million jobs a day.
#   scripts/scaling-numbers.sh [docs/evidence/workload-after.json]
set -euo pipefail
cd "$(dirname "$0")/.."
file=${1:-docs/evidence/workload-after.json}

# RSS of a Horizon worker process, read from /proc in the running stack (empty when the stack is not running).
rss_kb=""
if docker compose ps --status running --services 2>/dev/null | grep -qx horizon; then
  rss_kb=$(docker compose exec -T horizon sh -c 'for p in /proc/[0-9]*; do case "$(tr "\0" " " < $p/cmdline 2>/dev/null)" in *horizon:work*) awk "/VmRSS/{print \$2; exit}" $p/status; break;; esac; done' 2>/dev/null || true)
fi

python3 - "$file" "${rss_kb:-}" <<'PY'
import json, sys

data = json.load(open(sys.argv[1]))
rss_kb = int(sys.argv[2]) if sys.argv[2].strip() else None
total, accounts = data['metrics']['total'], data['metrics']['accounts']
settings = data['header']['settings']

jobs_day = 50_000_000
per_s = jobs_day / 86_400
per_min = jobs_day / 1_440
peak_factor = 3  # ASSUMPTION

print(f"== Arrival rate (arithmetic)\n  {jobs_day:,} jobs a day = {per_s:,.1f} per second on average = {per_min:,.0f} per minute")
print(f"  peak factor {peak_factor}x (ASSUMPTION; the exercise says the average says nothing about peak): {per_s*peak_factor:,.0f} per second, {per_min*peak_factor:,.0f} per minute")

print("\n== Concurrent workers by Little's law: workers = arrival rate x time per job")
ok = accounts['acct_ok']
local = (ok['worker_busy_seconds'] / ok['upstream_attempts']) if ok['upstream_attempts'] else None
print(f"  time per job measured here (healthy account, simulated upstream, {file_name if (file_name:=sys.argv[1]) else ''}): {local:.3f} s")
print("  -> milliseconds because the upstream is simulated in the same application; it says NOTHING about the real upstream")
print(f"  {'time per job':>14} {'average':>10} {'peak ' + str(peak_factor) + 'x':>10}")
for w in (0.2, 0.5, 1.0, 2.0):
    print(f"  {w:>12.1f} s {per_s*w:>10,.0f} {per_s*w*peak_factor:>10,.0f}   (time per job is an ASSUMPTION)")
print(f"  {local:>12.3f} s {per_s*local:>10,.1f} {per_s*local*peak_factor:>10,.1f}   (measured here, simulated upstream)")
print("  The work waits on the network, so these are processes waiting, not CPU.")

print("\n== Memory of those worker processes")
ceiling_mb = 128  # config/horizon.php supervisor 'memory'
if rss_kb:
    print(f"  one idle Horizon worker, RSS read from /proc in the running stack: {rss_kb/1024:.0f} MB (MEASURED; under load it may be larger)")
    per_mb = rss_kb / 1024
else:
    print("  not measured (the stack was not running when this script ran)")
    per_mb = None
print(f"  configured restart ceiling per worker: {ceiling_mb} MB (config/horizon.php)")
for w in (0.5, 1.0):
    workers = per_s * w * peak_factor
    line = f"  {workers:>6,.0f} workers ({w} s, peak): at ceiling {workers*ceiling_mb/1024:,.0f} GB"
    if per_mb:
        line += f"; at the measured idle size {workers*per_mb/1024:,.0f} GB"
    print(line)
print("  -> many processes waiting on I/O is expensive; concurrent HTTP clients per process is a PROPOSAL (untested).")

print("\n== Upstream requests per minute against the shared limit per team/workspace (DOCUMENTED, docs.onlyfansapi.com, Rate Limits)")
plans = {'Free': 60, 'Basic': 1_000, 'Pro': 5_000}
for factor, label in ((1.0, 'one request per job'), (total['attempts_per_recorded_success'], 'with the retry amplification measured here')):
    rpm = per_min * factor
    print(f"  {label}: {rpm:,.0f} requests a minute at average, {rpm*peak_factor:,.0f} at peak")
    for name, limit in plans.items():
        print(f"    vs {name} plan ({limit:,}/min): {rpm/limit:,.1f}x at average, {rpm*peak_factor/limit:,.1f}x at peak")
print(f"  retry amplification measured here: {total['attempts_per_recorded_success']} upstream attempts per successful refresh in the burst workload (small, one run).")
print("  Cached profile responses (24 h) cost no credit but still count against the limit (DOCUMENTED); ?fresh=true skips the cache.")

print("\n== Dispatch side")
print(f"  at one refresh per job, the scheduler must find and dispatch about {per_min:,.0f} due profiles a minute ({per_s:,.0f} a second) -> an indexed 'due and not pending' selection in batches (PROPOSAL, untested)")

print("\n== Uniqueness locks in Redis (720 s lifetime, see RetryBudgets)")
print(f"  ceiling if every lock lived its whole 720 s: {per_s*720:,.0f} keys (arrival rate x lifetime)")
print(f"  steady state: a lock is released when its job finishes, so about the jobs in flight: {per_s*0.5:,.0f} running at 0.5 s per job plus the backlog; keys of killed jobs wait out the 720 s")
print("  held jobs keep their lock while they wait, so a throttled account's backlog keeps one key per job")

print("\n== Rotation of held attempts (a job put back while its account cools)")
burst = accounts['acct_burst']
window = total['drain_seconds']
rate = burst['held_attempts'] / (burst['jobs'] * window)
print(f"  MEASURED in one small run: {burst['held_attempts']} held attempts for {burst['jobs']} throttled jobs over {window:.1f} s = {rate:.3f} holds per waiting job per second")
for waiting in (1_000, 10_000):
    print(f"  ASSUMPTION (linear, not measured at scale): {waiting:,} jobs waiting on throttled accounts -> about {waiting*rate:,.0f} holds a second, each one queue release + one attempt row + one log line")
print("  -> the rotation can cost more than the useful work; parking cooled jobs until the cooling ends, or counting holds instead of storing a row each, are PROPOSALS (untested).")

print("\n== Settings of the measured run")
print(f"  {settings['worker_processes']} worker processes, per-account limit {settings['account_limit']}, throttle delay {settings['upstream_throttle_delay_ms']} ms, one run")
PY
