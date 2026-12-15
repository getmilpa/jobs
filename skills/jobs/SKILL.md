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

## Invariants

- Every envelope requires a non-empty `idempotencyKey` and explicit `schemaVersion >= 1`.
- `JobWorker` persists the idempotency record BEFORE calling `store->ack()`, guaranteeing zero duplicate domain executions if the worker dies between commit and ack.
- Throw `Milpa\Jobs\PoisonJobException` for permanently malformed payloads to send the job directly to `deadLetters()` without burning retries.
- Never spawn child daemons from application code; delegate scheduling and restarts to an external supervisor.
