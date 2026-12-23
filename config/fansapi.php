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

    // Response handler used by the refresh job: "broken" (the incident). Spec 3 adds the correct one.
    'handler' => env('FANSAPI_HANDLER', 'broken'),
];
