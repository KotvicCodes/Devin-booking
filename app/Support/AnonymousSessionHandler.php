<?php

namespace App\Support;

use Illuminate\Session\DatabaseSessionHandler;

/** Every visitor of the public page has a session. Nothing in the app needs their address or browser. */
final class AnonymousSessionHandler extends DatabaseSessionHandler
{
    protected function addRequestInformation(&$payload): static
    {
        // Written out, because leaving them out would keep the values of older sessions.
        $payload['ip_address'] = null;
        $payload['user_agent'] = null;

        return $this;
    }
}
