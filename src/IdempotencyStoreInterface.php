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
 * Durable ledger of completed job idempotency keys preventing duplicate domain execution after crashes.
 */
interface IdempotencyStoreInterface
{
    /**
     * True when `$idempotencyKey` has already committed its domain effect.
     */
    public function has(string $idempotencyKey): bool;

    /**
     * Persists `$idempotencyKey` as completed BEFORE the job queue acknowledges the envelope.
     */
    public function record(string $idempotencyKey, string $jobId, int $recordedAt): void;

    /**
     * Returns all recorded idempotency entries keyed by idempotency key.
     *
     * @return array<string, array{job_id: string, recorded_at: int}>
     */
    public function all(): array;
}
