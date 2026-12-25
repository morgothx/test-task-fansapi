# Workload comparison

|  | Broken + protection off | Safe + protection off | Safe + protection on |
|---|---|---|---|
| Date | 2026-12-25 02:10:41 UTC | 2026-12-25 02:11:32 UTC | 2026-12-25 02:12:32 UTC |
| Commit | da3a04f | da3a04f | da3a04f |
| Handler seen in the attempts | App\Refresh\BrokenResponseHandler | App\Refresh\SafeResponseHandler | App\Refresh\SafeResponseHandler |
| Queue protection seen in the attempts | off | off | on |

## Totals

| Figure | Broken + protection off | Safe + protection off | Safe + protection on |
|---|---|---|---|
| Jobs | 16 | 16 | 16 |
| Jobs finished | 16 | 16 | 16 |
| Unfinished jobs | 0 | 0 | 0 |
| Upstream attempts | 16 | 16 | 19 |
| Held attempts (no request made) | 0 | 0 | 19 |
| Recorded successes | 16 | 8 | 16 |
| Expected-data refreshes | 0 | 8 | 16 |
| Attempts per recorded success | 1 | 2 | 1.19 |
| Attempts per expected-data refresh | not computable | 2 | 1.19 |
| Longest wait of an attempt (s) | 5.12 | 4.74 | 2.07 |
| Average wait of an attempt (s) | 4.02 | 3.59 | 1.21 |
| Worker time used by attempts (s) | 12.91 | 12.89 | 5.5 |
| Peak concurrent attempts | 3 | 3 | 3 |
| Oldest unfinished job age (s) | - | - | - |
| Damaged profiles | 16 | 0 | 0 |
| Drain time (s) | 6.43 | 5.98 | 28.5 |
| Recovery after the burst cleared (s) | - | - | - |

## Account acct_burst

| Figure | Broken + protection off | Safe + protection off | Safe + protection on |
|---|---|---|---|
| Upstream attempts | 8 | 8 | 11 |
| Held attempts (no request made) | 0 | 0 | 19 |
| Recorded successes | 8 | 0 | 8 |
| Expected-data refreshes | 0 | 0 | 8 |
| Longest wait of an attempt (s) | 4.85 | 4.41 | 2.07 |
| Worker time used by attempts (s) | 12.68 | 12.62 | 5.19 |
| Peak concurrent attempts | 3 | 3 | 2 |
| Damaged profiles | 8 | 0 | 0 |
| Recovery after the burst cleared (s) | - | - | 8.35 |

## Account acct_ok

| Figure | Broken + protection off | Safe + protection off | Safe + protection on |
|---|---|---|---|
| Upstream attempts | 8 | 8 | 8 |
| Held attempts (no request made) | 0 | 0 | 0 |
| Recorded successes | 8 | 8 | 8 |
| Expected-data refreshes | 0 | 8 | 8 |
| Longest wait of an attempt (s) | 5.12 | 4.74 | 1.89 |
| Worker time used by attempts (s) | 0.22 | 0.27 | 0.31 |
| Peak concurrent attempts | 1 | 1 | 1 |
| Damaged profiles | 8 | 0 | 0 |
| Recovery after the burst cleared (s) | - | - | - |

## Requests the upstream actually answered, per account and status

- Broken + protection off, acct_burst: 429 x8
- Broken + protection off, acct_ok: 200 x8
- Safe + protection off, acct_burst: 429 x8
- Safe + protection off, acct_ok: 200 x8
- Safe + protection on, acct_burst: 200 x8, 429 x3
- Safe + protection on, acct_ok: 200 x8
