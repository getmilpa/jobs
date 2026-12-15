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

/**
 * Domain handler executing one {@see JobEnvelope}.
 *
 * Throw {@see PoisonJobException} for permanently invalid payloads that must bypass retries
 * and move straight to the dead-letter queue.
 */
interface JobHandlerInterface
{
    /**
     * Executes the domain work for `$job`.
     */
    public function handle(JobEnvelope $job): void;
}
