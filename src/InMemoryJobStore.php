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
 * Deterministic in-memory {@see JobStoreInterface} for fast unit tests and ephemeral workers.
 */
final class InMemoryJobStore implements JobStoreInterface, DeadLetterRequeueInterface
{
    /** @var array<string, array{job: JobEnvelope, leased_until: int}> */
    private array $queue = [];

    /** @var list<DeadLetterRecord> */
    private array $dlq = [];

    /**
     * {@inheritDoc}
     */
    public function enqueue(JobEnvelope $job): void
    {
        $this->queue[$job->id] = ['job' => $job, 'leased_until' => 0];
    }

    /**
     * {@inheritDoc}
     */
    public function reserve(int $now, int $leaseSeconds = 60): ?JobEnvelope
    {
        foreach ($this->queue as $id => $entry) {
            if ($entry['job']->availableAt > $now || $entry['leased_until'] > $now) {
                continue;
            }
            $reserved = $entry['job']->withAttempt(
                $entry['job']->attempts + 1,
                $entry['job']->availableAt,
                $entry['job']->lastError,
            );
            $this->queue[$id] = [
                'job' => $reserved,
                'leased_until' => $now + $leaseSeconds,
            ];

            return $reserved;
        }

        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function ack(string $jobId): void
    {
        unset($this->queue[$jobId]);
    }

    /**
     * {@inheritDoc}
     */
    public function release(JobEnvelope $job): void
    {
        $this->queue[$job->id] = ['job' => $job, 'leased_until' => 0];
    }

    /**
     * {@inheritDoc}
     */
    public function deadLetter(JobEnvelope $job, string $reason, int $failedAt): void
    {
        unset($this->queue[$job->id]);
        $this->dlq[] = new DeadLetterRecord($job, $reason, $failedAt);
    }

    /**
     * {@inheritDoc}
     */
    public function requeueDeadLetter(string $jobId, int $now): bool
    {
        if (isset($this->queue[$jobId])) {
            return false;
        }

        foreach ($this->dlq as $index => $record) {
            if ($record->job->id === $jobId) {
                $job = $record->job->withAttempt(0, $now);
                array_splice($this->dlq, $index, 1);
                $this->enqueue($job);

                return true;
            }
        }

        return false;
    }

    /**
     * {@inheritDoc}
     */
    public function deadLetters(): array
    {
        return $this->dlq;
    }

    /**
     * {@inheritDoc}
     */
    public function pendingCount(): int
    {
        return \count($this->queue);
    }
}
