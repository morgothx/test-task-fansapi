# Workload comparison

|  | Broken + protection off | Safe + protection off | Safe + protection on |
|---|---|---|---|
| Date | 2026-12-23 05:03:59 UTC | 2026-12-23 05:02:09 UTC | 2026-12-23 05:03:02 UTC |
| Commit | fd1e82e | fd1e82e | fd1e82e |
| Handler seen in the attempts | App\Refresh\BrokenResponseHandler | App\Refresh\SafeResponseHandler | App\Refresh\SafeResponseHandler |
| Queue protection seen in the attempts | off | off | on |

## Totals

| Figure | Broken + protection off | Safe + protection off | Safe + protection on |
|---|---|---|---|
| Jobs | 16 | 16 | 16 |
| Jobs finished | 16 | 16 | 16 |
| Unfinished jobs | 0 | 0 | 0 |
| Upstream attempts | 16 | 16 | 20 |
| Held attempts (no request made) | 0 | 0 | 21 |
| Recorded successes | 16 | 8 | 16 |
| Expected-data refreshes | 0 | 8 | 16 |
| Attempts per recorded success | 1 | 2 | 1.25 |
| Attempts per expected-data refresh | not computable | 2 | 1.25 |
| Longest wait of an attempt (s) | 4.91 | 7.53 | 2.44 |
| Average wait of an attempt (s) | 3.88 | 6.2 | 1.49 |
| Worker time used by attempts (s) | 12.45 | 12.45 | 6.56 |
| Peak concurrent attempts | 3 | 3 | 3 |
| Oldest unfinished job age (s) | - | - | - |
| Damaged profiles | 16 | 0 | 0 |
| Drain time (s) | 6.24 | 8.88 | 27.62 |
| Recovery after the burst cleared (s) | - | - | - |

## Account acct_burst

| Figure | Broken + protection off | Safe + protection off | Safe + protection on |
|---|---|---|---|
| Upstream attempts | 8 | 8 | 12 |
| Held attempts (no request made) | 0 | 0 | 21 |
| Recorded successes | 8 | 0 | 8 |
| Expected-data refreshes | 0 | 0 | 8 |
| Longest wait of an attempt (s) | 4.7 | 7.34 | 2.44 |
| Worker time used by attempts (s) | 12.28 | 12.3 | 6.39 |
| Peak concurrent attempts | 3 | 3 | 2 |
| Damaged profiles | 8 | 0 | 0 |
| Recovery after the burst cleared (s) | - | - | 7.52 |

## Account acct_ok

| Figure | Broken + protection off | Safe + protection off | Safe + protection on |
|---|---|---|---|
| Upstream attempts | 8 | 8 | 8 |
| Held attempts (no request made) | 0 | 0 | 0 |
| Recorded successes | 8 | 8 | 8 |
| Expected-data refreshes | 0 | 8 | 8 |
| Longest wait of an attempt (s) | 4.91 | 7.53 | 1.9 |
| Worker time used by attempts (s) | 0.16 | 0.15 | 0.17 |
| Peak concurrent attempts | 1 | 2 | 1 |
| Damaged profiles | 8 | 0 | 0 |
| Recovery after the burst cleared (s) | - | - | - |

## Requests the upstream actually answered, per account and status

- Broken + protection off, acct_burst: 429 x8
- Broken + protection off, acct_ok: 200 x8
- Safe + protection off, acct_burst: 429 x8
- Safe + protection off, acct_ok: 200 x8
- Safe + protection on, acct_burst: 200 x8, 429 x4
- Safe + protection on, acct_ok: 200 x8
