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
 * Immutable dead-letter queue record preserving a permanently failed or poison {@see JobEnvelope}.
 */
final readonly class DeadLetterRecord
{
    public function __construct(
        public JobEnvelope $job,
        public string $reason,
        public int $failedAt,
    ) {
    }

    /**
     * Serializes the dead-letter entry for durable JSON storage or operator inspection.
     *
     * @return array{job: array<string, mixed>, reason: string, failed_at: int}
     */
    public function toArray(): array
    {
        return [
            'job' => $this->job->toArray(),
            'reason' => $this->reason,
            'failed_at' => $this->failedAt,
        ];
    }

    /**
     * Hydrates a dead-letter entry from persisted storage.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $job = $data['job'] ?? null;
        $reason = $data['reason'] ?? null;
        $failedAt = $data['failed_at'] ?? null;

        if (!\is_array($job) || !\is_string($reason) || !\is_int($failedAt)) {
            throw new JobException('Corrupted dead-letter record.');
        }

        /** @var array<string, mixed> $typedJob */
        $typedJob = $job;

        return new self(JobEnvelope::fromArray($typedJob), $reason, $failedAt);
    }
}
