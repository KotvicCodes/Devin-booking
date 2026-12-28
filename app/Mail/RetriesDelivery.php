<?php

namespace App\Mail;

/** Outlasts a short outage of the mail server: tries again after 1 minute, 10 minutes and 1 hour. */
trait RetriesDelivery
{
    public int $tries = 4;

    /** @return list<int> seconds */
    public function backoff(): array
    {
        return [60, 600, 3600];
    }
}
