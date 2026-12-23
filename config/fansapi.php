<?php

return [
    /*
    | Timeout ordering that the whole incident depends on:
    |   http_timeout (client gives up)  <  slow_delay (fake upstream stalls)  <  job_timeout (worker kills the job)
    | If slow_delay were below http_timeout the "slow" scenario would just succeed; if it were above
    | job_timeout the worker would kill the job before the HTTP client reports a timeout.
    */
    'upstream' => [
        'base_url' => env('FAKE_UPSTREAM_URL', 'http://app:8000'),
        'http_timeout' => (float) env('FANSAPI_HTTP_TIMEOUT', 5),
        'connect_timeout' => (float) env('FANSAPI_CONNECT_TIMEOUT', 2),
    ],

    'fake_upstream' => [
        'slow_delay' => (int) env('FANSAPI_SLOW_DELAY', 12),
        'rate_limit_per_minute' => (int) env('FANSAPI_RATE_LIMIT', 60),
        'default_scenario' => env('FANSAPI_DEFAULT_SCENARIO', 'old_format'),
    ],

    'job_timeout' => (int) env('FANSAPI_JOB_TIMEOUT', 30),

    // Response handler used by the refresh job: "safe" (correct) or "broken" (the incident, kept for the comparison).
    'handler' => env('FANSAPI_HANDLER', 'safe'),

    // Largest upstream body that is ever read (bytes). Over it, the response is invalid.
    'max_response_bytes' => (int) env('FANSAPI_MAX_RESPONSE_BYTES', 262144),

    // Unique-job lock lifetime. MUST exceed job_timeout plus the expected wait in the queue,
    // otherwise a second job for the same profile could be queued while the first still runs.
    'unique_lock_seconds' => (int) env('FANSAPI_UNIQUE_LOCK_SECONDS', 600),

    'schedule' => [
        'hot_threshold' => 100000, // strictly more than this is "hot"; exactly 100000 is not
        'hot_hours' => 24,
        'cold_hours' => 72,
    ],

    // Public profile fields are stored, capped. Anything else in a response is dropped.
    'details' => [
        'name_max' => 100,
        'about_max' => 500,
    ],
];
