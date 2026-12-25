# How to read the workload comparison

Three runs of the same workload (`make workload-before`, `make workload-mixed`, `make workload-after`, then
`make workload-compare`): 8 profiles on each of two accounts, the first account answering 429 with `Retry-After: 4`
for 20 s, every rate-limited response delayed 1500 ms by the upstream, 3 worker processes, per-account limit 2.
The numbers were fixed before the first run and never changed; only the two switches differ, and the scheduler is
stopped during a run so that it adds no jobs without a run id. Last run of each case, one run per case.

| Case | Handler | Queue protection |
|---|---|---|
| before | broken | off |
| mixed | safe | off |
| after | safe | on |

## What each switch bought
- **The handler (before -> mixed)** is what fixed the data: damaged profiles 16 -> 0. In *before* the broken handler
  read the new format as 0 likes on BOTH accounts and recorded every 429 as a success (16 recorded successes, 0
  refreshes with the expected data).
- **The queue (mixed -> after)** is what let the throttled account recover: in *mixed* the healthy account is correct
  (8 expected-data refreshes) but each profile of the throttled account makes one attempt, fails on the 429 and stays at
  the old data for good (8 failed jobs, no retry, no recovery). In *after* all 16 profiles end with the expected
  data, the throttled account having sent 4 429s, been held without a request while cooling, and recovered by itself
  after the limit cleared.
- **Cost of protecting:** upstream attempts 16 -> 19 (1.19 per correct refresh) and drain time ~6 s -> ~28 s,
  because the job waits out the limit instead of giving up.

## Why the waits are what they are
All jobs are dispatched at the same moment, so every job is ready at time zero and the wait is the time until a worker
is free. In *before* each of the 8 jobs of the throttled account holds a worker for about 1.55 s (the upstream's
1.5 s delay on a 429), so 3 workers need 3 waves (3 x 1.55 = ~4.7 s) before any job of the healthy account gets a
worker: that is the 4.7-5.1 s longest wait of the last *before* and *mixed* runs, and the healthy account is stuck behind the
throttled one. Earlier runs of the same case showed up to ~8 s: the structure explains ~4.7 s; the extra seconds were
not traced (Horizon's auto-scaling of worker processes after a restart is a candidate; it was not measured). In *after*
the throttled account can hold only 2 workers (per-account limit), so the healthy account's longest wait is ~2.1 s.

## Where the recovery time goes (after)
Recovery = from the limit clearing (20 s after dispatch) to the last success of the throttled account. The per-run
report splits it. In the last run (8.35 s): 6.54 s was the delay still running on the last job's previous 429 (the
announced `Retry-After` of 4 s plus the random spread of up to 5 s, so up to 9 s per release), 1.77 s waiting for a
free worker and the account's slot, 0.03 s the successful attempt. Recovery is therefore dominated by the release delay,
not by the work. It varied between runs (9.8 s and 7.5 s in earlier runs).

## Limits
One run per case: no variance is known (the *held attempts* figure, 12 and 21 in earlier *after* runs and 19 in the last,
shows it moves). Held attempts of a cooling account can race at the moment the cooling starts: up to the per-account
limit minus one extra requests can still reach the upstream; this run did not isolate it. A small local workload does
not prove behaviour at production volume.
