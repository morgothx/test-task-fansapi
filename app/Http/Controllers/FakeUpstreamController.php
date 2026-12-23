<?php

namespace App\Http\Controllers;

use App\FakeUpstream\ScenarioResponder;
use Illuminate\Http\Response;

/**
 * Stand-in for the real upstream. The request carries no scenario: the scenario is
 * server-side state per account, so the client call is identical to a production call.
 */
class FakeUpstreamController extends Controller
{
    public function __invoke(string $account, string $username, ScenarioResponder $responder): Response
    {
        $fake = $responder->respond($account, $username);

        return response($fake->body, $fake->status)->withHeaders($fake->headers);
    }
}
