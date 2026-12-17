<?php

/**
 * This file is part of milpa/jobs — durable versioned background jobs with idempotency and DLQ for Milpa apps.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/jobs
 */

declare(strict_types=1);

namespace Milpa\Jobs;

/** Optional capability for stores that can move a dead letter back to the active queue atomically. */
interface DeadLetterRequeueInterface
{
    /**
     * Restore one job at the supplied Unix timestamp with zero attempts and no previous error.
     * Keep the envelope identity and idempotency key. If the job is missing or its ID is
     * already queued or leased, leave both collections unchanged and return false.
     */
    public function requeueDeadLetter(string $jobId, int $now): bool;
}
