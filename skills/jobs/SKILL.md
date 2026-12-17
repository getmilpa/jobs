---
name: jobs
description: Enqueue durable versioned background jobs with commit-before-ack idempotency, exponential backoff retries, and dead-letter queues using milpa/jobs.
---

# Using `milpa/jobs`

`milpa/jobs` is an opt-in durable background job capability (`Milpa\Jobs\*`) designed so external supervisors own worker processes while domain operations remain idempotent and crash-safe.

## Core Pattern

1. Create versioned envelopes via `Milpa\Jobs\JobEnvelope::create($type, $payload, $idempotencyKey, schemaVersion: 1)`.
2. Persist envelopes with `Milpa\Jobs\FileJobStore` (or `InMemoryJobStore` in tests) paired with `Milpa\Jobs\FileIdempotencyStore` (or `InMemoryIdempotencyStore`).
3. Register handlers implementing `Milpa\Jobs\JobHandlerInterface` in `Milpa\Jobs\JobWorker` alongside a `RetryPolicy`.
4. Drive bounded batches via `$worker->processNext($now)` or `$worker->processBatch($maxJobs, $now)` from a CLI command supervised externally.

## Queue operations

Enable `milpa/jobs` with `capabilities:enable` or declare `Milpa\Jobs\Operations\JobsOperations` in `config/operations.php`. Bind `JobStoreInterface::class` and `JobWorker::class` with the same store in plugin `boot()`. Use `jobs:status` and `jobs:dlq:list` to inspect it. Schedule one `jobs:work` call per batch (`max` from 1 to 500, default 20). For a specific failed job, `jobs:dlq:retry` requires `job_id` and a store implementing `DeadLetterRequeueInterface`. Register `Milpa\Interfaces\Clock` to supply a deterministic timestamp.

## Invariants

- Every envelope requires a non-empty `idempotencyKey` and explicit `schemaVersion >= 1`.
- `JobWorker` records the key before acknowledging a job. A retry keeps that key and checks the same ledger. Make handlers idempotent to cover a crash before the ledger write.
- Throw `Milpa\Jobs\PoisonJobException` for permanently malformed payloads to send the job directly to `deadLetters()` without burning retries.
- Never spawn child daemons from application code; delegate scheduling and restarts to an external supervisor.
