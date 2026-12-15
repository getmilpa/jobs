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
 * Thrown by a {@see JobHandlerInterface} when a job payload is permanently unprocessable
 * and MUST move directly to the dead-letter queue without wasting retries.
 */
final class PoisonJobException extends JobException
{
}
