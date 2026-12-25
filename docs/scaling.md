# Scaling to 50 million jobs a day
Everything here is arithmetic and reasoning. **Nothing was measured at this volume.** Numbers come from `scripts/scaling-numbers.sh` (`docs/evidence/scaling-numbers.txt`); each is marked measured here (M), documented by the vendor (D) or an assumption (A).

**Arrival.** 50,000,000 / 86,400 = 578.7 jobs per second on average, 34,722 per minute (arithmetic). The average hides the peak: a 3x peak (A) is 1,736 per second.

**The first ceiling is not the workers.** The upstream limits requests **per team/workspace**, shared by every key and connected account, in a fixed 60-second window (D: docs.onlyfansapi.com, Rate Limits). The documented plans are 60 (Free), 1,000 (Basic) and 5,000 (Pro) requests a minute; Enterprise is custom. One request per job is 34,722 a minute: 6.9 times the Pro plan on average and 20.8 times at the 3x peak. With the 1.19 attempts per success measured in the burst workload (M, one small run) it is 41,319 a minute, 8.3 times. Cached profile responses last 24 hours and cost no credit but **still count against the limit**; `?fresh=true` skips the cache and costs credits (D).

**So the answer to "what changes" is demand first, infrastructure second:**
1. Reduce and prioritise demand: refresh by how often a profile actually changes (build on the 24 h / 72 h rule: quiet profiles less often, active ones more), ask for fresh data only when needed, and discuss a higher plan with the vendor.
2. A workspace-wide token budget in front of the per-account cooling and the per-account limit, so the shared budget is spent on purpose and a burst of one account cannot starve the rest (proposal, untested).
3. Only then more worker capacity. More workers cannot raise throughput above the shared limit. Spreading the load over several workspaces to get around the limit is not proposed: it works against the vendor's terms.

**Workers (Little's law: concurrent workers = arrival rate x time per job).** The real time per job is unknown (the upstream is simulated; locally a healthy attempt took 0.04 s (M), which says nothing about the real upstream):

| time per job (A) | workers at the average | workers at a 3x peak |
|---|---|---|
| 0.2 s | 116 | 347 |
| 0.5 s | 289 | 868 |
| 1 s | 579 | 1,736 |
| 2 s | 1,157 | 3,472 |

This work waits on the network, so these are processes waiting. A Horizon worker measured 59 MB idle (M, one reading) against a 128 MB restart ceiling (configuration); 868 workers is 50 to 109 GB. Several concurrent HTTP requests per process would cut that (proposal, untested).

**Other limits, in the order I expect to meet them after the upstream limit:**
- *Dispatch side.* The scheduler would have to find and dispatch about 34,700 due profiles a minute. That needs an indexed "due and not pending" selection taken in batches (proposal).
- *Held attempts.* A throttled account's waiting jobs are put back repeatedly while it cools: 19 holds for 8 jobs in a 28.5 s run (M) is 0.083 per job per second. Linearly, 10,000 jobs waiting on throttled accounts would mean about 833 holds a second, each one a queue release, an attempt row and a log line, more than the useful work (assumption: linear, not measured). Parking cooled jobs until the cooling ends, or counting holds instead of storing a row each, would remove it (proposal).
- *Uniqueness locks.* 579 x 720 s = 416,667 keys is the ceiling if every lock lived its whole lifetime. A lock is released when its job finishes, so the normal figure is the jobs in flight (about 289 at 0.5 s per job) plus the backlog; held jobs keep their lock while they wait, and the keys of killed jobs wait out the 720 s.
- *Database.* One attempt row per attempt and per hold at this rate is tens of millions of rows a day: retention, partitioning by day and fewer indexes are needed (proposal). Write contention per profile is bounded by the unique job.
- *Redis* holds the queue, the locks and the cooling: memory per queued job and operations per second are the numbers to measure.
- *Log volume*: one JSON line per attempt at 579 a second.

**What to measure next:** peak arrivals and their shape; the real time per job and its tail; concurrency actually reached; retry amplification (attempts per success) and held attempts per minute; Redis memory and commands per second; database writes per second and table growth; the share of the workspace limit consumed, per account; the largest accounts.

**Likely bottleneck of this solution, evidence, first change.** The workspace limit, not the code. Evidence: requests per minute against `x-rate-limit-limit-minute` and `x-rate-limit-remaining-minute` (already logged on every attempt) summed per workspace; 429 share; attempts per success. First change: reduce demand (refresh by change rate, `fresh` only when needed) and add the workspace-wide token budget. After that, the held-attempt rotation and the dispatch query.

**Built and tested here:** the per-account limit and cooling, the retry budgets, the attempt records and the three-way workload. **Proposals, untested:** everything marked "proposal" above.
