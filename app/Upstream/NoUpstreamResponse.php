<?php

namespace App\Upstream;

use RuntimeException;

/**
 * Nothing came back (timeout or connection failure). The outcome is UNKNOWN:
 * the upstream may or may not have processed the request. Never a success.
 */
class NoUpstreamResponse extends RuntimeException {}
