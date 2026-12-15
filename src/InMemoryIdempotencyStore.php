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
 * In-memory {@see IdempotencyStoreInterface} for deterministic testing.
 */
final class InMemoryIdempotencyStore implements IdempotencyStoreInterface
{
    /** @var array<string, array{job_id: string, recorded_at: int}> */
    private array $records = [];

    /**
     * {@inheritDoc}
     */
    public function has(string $idempotencyKey): bool
    {
        return isset($this->records[$idempotencyKey]);
    }

    /**
     * {@inheritDoc}
     */
    public function record(string $idempotencyKey, string $jobId, int $recordedAt): void
    {
        $this->records[$idempotencyKey] = [
            'job_id' => $jobId,
            'recorded_at' => $recordedAt,
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function all(): array
    {
        return $this->records;
    }
}
