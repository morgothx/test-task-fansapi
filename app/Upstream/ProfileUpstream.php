<?php

namespace App\Upstream;

interface ProfileUpstream
{
    /**
     * @throws NoUpstreamResponse when no response arrived at all
     */
    public function fetch(string $account, string $username): UpstreamResponse;
}
