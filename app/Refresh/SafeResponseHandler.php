<?php

namespace App\Refresh;

use App\Models\Profile;
use App\Upstream\UpstreamResponse;

/**
 * The correct handler. Only a 200 response whose body validates can change the stored profile, and
 * only through the revision-ordered write. Everything else is reported as a failure and stores nothing.
 */
class SafeResponseHandler implements ResponseHandler
{
    public function __construct(
        private readonly ProfileResponseParser $parser,
        private readonly ProfileWriter $writer,
    ) {}

    public function handle(Profile $profile, UpstreamResponse $response): RefreshResult
    {
        if ($response->status !== 200) {
            return RefreshResult::failed($this->reasonForStatus($response));
        }

        if ($response->truncated) {
            return RefreshResult::failed(FailureReason::ResponseTooLarge);
        }

        try {
            $parsed = $this->parser->parse($response->body);
        } catch (InvalidProfileResponse $e) {
            return RefreshResult::failed($e->reason);
        }

        return $this->writer->applyIfNewer($profile, $parsed);
    }

    private function reasonForStatus(UpstreamResponse $response): string
    {
        if ($response->status === 404) {
            $body = json_decode($response->body);

            if (is_object($body) && ($body->code ?? null) === 'account_not_found') {
                return FailureReason::AccountNotFound;
            }
        }

        return FailureReason::http($response->status);
    }
}
