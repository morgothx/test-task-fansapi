<?php

namespace App\Http\Controllers;

use App\FakeUpstream\ScenarioResponder;
use Illuminate\Http\Response;

/**
 * Stand-in for the real upstream. The request carries no scenario: the scenario is
 * server-side state per account, so the client call is identical to a production call.
 * It answers 404 unless FANSAPI_FAKE_UPSTREAM is on, so a production image does not expose it.
 */
class FakeUpstreamController extends Controller
{
    public function __invoke(string $account, string $username, ScenarioResponder $responder): Response
    {
        abort_unless(config('fansapi.fake_upstream.enabled'), 404);

        $fake = $responder->respond($account, $username);

        return response($fake->body, $fake->status)->withHeaders($fake->headers);
    }
}
