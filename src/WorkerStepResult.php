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
 * Immutable outcome of one bounded {@see JobWorker::processNext()} step.
 */
final readonly class WorkerStepResult
{
    public const STATUS_IDLE = 'idle';

    public const STATUS_PROCESSED = 'processed';

    public const STATUS_DEDUPLICATED = 'deduplicated';

    public const STATUS_RETRIED = 'retried';

    public const STATUS_DEAD_LETTERED = 'dead_lettered';

    /**
     * @param self::STATUS_* $status
     */
    public function __construct(
        public string $status,
        public ?string $jobId = null,
        public ?string $idempotencyKey = null,
        public ?string $error = null,
    ) {
    }

    /**
     * Returned when no due job is available to reserve.
     */
    public static function idle(): self
    {
        return new self(self::STATUS_IDLE);
    }

    /**
     * Returned when a job executed its handler, recorded its idempotency key, and was acknowledged.
     */
    public static function processed(string $jobId, string $idempotencyKey): self
    {
        return new self(self::STATUS_PROCESSED, $jobId, $idempotencyKey);
    }

    /**
     * Returned when a redelivered job was skipped because its idempotency key was already recorded.
     */
    public static function deduplicated(string $jobId, string $idempotencyKey): self
    {
        return new self(self::STATUS_DEDUPLICATED, $jobId, $idempotencyKey);
    }

    /**
     * Returned when a transient failure released the job back to the queue with backoff delay.
     */
    public static function retried(string $jobId, string $idempotencyKey, string $error): self
    {
        return new self(self::STATUS_RETRIED, $jobId, $idempotencyKey, $error);
    }

    /**
     * Returned when a poison or retry-exhausted job was moved to the dead-letter queue.
     */
    public static function deadLettered(string $jobId, string $idempotencyKey, string $error): self
    {
        return new self(self::STATUS_DEAD_LETTERED, $jobId, $idempotencyKey, $error);
    }
}
