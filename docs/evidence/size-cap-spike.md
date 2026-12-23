# Size-cap spike (task 5.1)  -  2026-12-23T03:21:05Z  -  base commit 3812083 + uncommitted work

Throwaway PHP server inside the app container (127.0.0.1:9911), real HTTP through HttpProfileUpstream.
Limit: 262144 bytes. HTTP timeout: 5 s. Scenarios: ok (30 B), big (5 MB chunked, no Content-Length),
bigcl (5 MB with Content-Length), slowhead (headers after 8 s), stall (headers + 9 bytes, then 10 s silence).

## Attempt 1: withOptions(['stream' => true]) + chunked read   -> REJECTED
ok        status=200 bytes=30 truncated=false                                    0.0s peak_mem_delta=4096KB
big       status=200 bytes=262144 truncated=true                                 0.0s peak_mem_delta=0KB
bigcl     status=200 bytes=0 truncated=true                                      0.0s peak_mem_delta=0KB
slowhead  NoUpstreamResponse (Illuminate\Http\Client\ConnectionException)        5.0s peak_mem_delta=0KB
stall     status=200 bytes=11 truncated=false                                    10.0s peak_mem_delta=0KB

Finding: Guzzle's stream handler downloads the whole body before returning, and its timeout did not
cover the body: "stall" waited 10 s and returned the body (no timeout), "big" was fully downloaded
before being cut. The size cap and the timeout were both not enforced.

## Attempt 2: default cURL handler + sink that refuses writes over the limit + on_headers   -> KEPT
ok        status=200 bytes=30 truncated=false                                    0.1s peak_mem_delta=4096KB
big       status=200 bytes=0 truncated=true                                      0.0s peak_mem_delta=0KB
bigcl     status=200 bytes=0 truncated=true                                      0.0s peak_mem_delta=0KB
slowhead  NoUpstreamResponse (Illuminate\Http\Client\ConnectionException)        5.0s peak_mem_delta=0KB
stall     NoUpstreamResponse (Illuminate\Http\Client\ConnectionException)        5.0s peak_mem_delta=0KB

Result: big and bigcl end as truncated without keeping any body (the transfer is aborted by the refused
write, 0.0 s), slowhead and stall both end as NoUpstreamResponse at 5.0 s (cURL's total timeout covers the body).
peak_mem_delta is coarse (memory_get_peak_usage(true) moves in 2 MB steps); the evidence of "not held in
memory" is the aborted transfer, not that number.

## Attempt 3: dripping body (added during spec 4 review)  -  2026-12-23T03:53:56Z

Concern raised in review: with `stream => true` Guzzle uses its StreamHandler, where `timeout` is a per-read timeout, so a body dripped one byte every 4 s would never reach 5 s. That plan was already rejected above (attempt 1). This run checks the KEPT mechanism (cURL handler + capped sink).

Throwaway server: headers at once, then 1 byte every 4 s for 40 s (each gap is under the 5 s HTTP timeout).

```
drip      NoUpstreamResponse (Illuminate\Http\Client\ConnectionException) after 5.1s (http_timeout=5s)
```

Result: aborted as no response at 5.1 s. cURL's `CURLOPT_TIMEOUT_MS` is a TOTAL deadline for the whole transfer, so the "HTTP 5 s" value in the timeout order is a real upper bound for an attempt, whatever the upstream does with the body.
