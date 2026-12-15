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
 * Durable queue and dead-letter storage contract operated by {@see JobWorker}.
 */
interface JobStoreInterface
{
    /**
     * Enqueues a job envelope for execution when `$job->availableAt` is reached.
     */
    public function enqueue(JobEnvelope $job): void;

    /**
     * Reserves the next due job whose lease has expired, increments its attempts count, and leases it for `$leaseSeconds`.
     */
    public function reserve(int $now, int $leaseSeconds = 60): ?JobEnvelope;

    /**
     * Acknowledges successful processing (or deduplication) and removes the job from the active queue.
     */
    public function ack(string $jobId): void;

    /**
     * Returns a failed retryable job back to the queue with its updated delay and last error.
     */
    public function release(JobEnvelope $job): void;

    /**
     * Moves an exhausted or poison job from the active queue into the dead-letter queue.
     */
    public function deadLetter(JobEnvelope $job, string $reason, int $failedAt): void;

    /**
     * Returns all dead-lettered records in insertion order.
     *
     * @return list<DeadLetterRecord>
     */
    public function deadLetters(): array;

    /**
     * Number of jobs currently remaining in the active queue (ready, delayed, or leased).
     */
    public function pendingCount(): int;
}
