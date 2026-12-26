<p align="center">
  <a href="https://github.com/getmilpa">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-dark.svg">
      <img src="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-light.svg" alt="Milpa" width="300">
    </picture>
  </a>
</p>

# Milpa Jobs

> Run bounded batches of **background jobs** with versioned envelopes, an **idempotency ledger**, exponential backoff and a **dead-letter queue**.

[![CI](https://github.com/getmilpa/jobs/actions/workflows/ci.yml/badge.svg)](https://github.com/getmilpa/jobs/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/milpa/jobs.svg)](https://packagist.org/packages/milpa/jobs)
[![PHP](https://img.shields.io/badge/php-%E2%89%A5%208.3-777bb4.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/license-Apache--2.0-blue.svg)](LICENSE)
[![Docs](https://img.shields.io/badge/docs-API%20reference-blue.svg)](https://getmilpa.github.io/jobs/)

## Install

```bash
composer require milpa/jobs
```

Or via Milpa's governed capability path:

```bash
php bin/coa capabilities:enable milpa/jobs --sign
```

## Quick Start

```php
use Milpa\Jobs\FileIdempotencyStore;
use Milpa\Jobs\FileJobStore;
use Milpa\Jobs\JobEnvelope;
use Milpa\Jobs\JobWorker;
use Milpa\Jobs\RetryPolicy;

$store = new FileJobStore('var/jobs/queue.json');
$idempotency = new FileIdempotencyStore('var/jobs/idempotency.json');

$store->enqueue(JobEnvelope::create(
    type: 'receipts.deliver',
    payload: ['receipt_id' => 'rcpt-42'],
    idempotencyKey: 'deliver-rcpt-42',
    schemaVersion: 1,
));

$worker = new JobWorker(
    store: $store,
    idempotency: $idempotency,
    handlers: ['receipts.deliver' => $deliverHandler],
    retryPolicy: RetryPolicy::exponential(baseDelaySeconds: 5, maxAttempts: 3),
);

$results = $worker->processBatch(maxJobs: 20);
```

Run worker steps from an external process supervisor (systemd, cron, Kubernetes CronJob, or your container entrypoint) — `milpa/jobs` never spawns background daemons itself.

## Queue operations

`php bin/coa capabilities:enable milpa/jobs --sign` declares
`Milpa\Jobs\Operations\JobsOperations` in `config/operations.php`. Add the
same provider there if you installed the package with Composer alone.

In plugin `boot()`, bind `JobStoreInterface::class` to the shared store
and `JobWorker::class` to a worker configured with that store, a durable
idempotency ledger and your handlers. Register `Milpa\Interfaces\Clock::class`
to control the batch and retry timestamps. The default clock uses `time()`.
The CLI, TUI and MCP resolve these bindings on each call, so the app can
boot before you configure a worker.

| CLI command | Behavior |
| --- | --- |
| `php bin/coa jobs:status --json` | Count pending jobs and dead letters. |
| `php bin/coa jobs:work --max=10 --sign --json` | Process up to ten due jobs and report outcomes. Requires `jobs:work`. |
| `php bin/coa jobs:dlq:list --json` | Read each failure's job ID, type, attempt count, reason and timestamp. |
| `php bin/coa jobs:dlq:retry --job_id=job_42 --sign --json` | Move one dead letter back to the queue. Requires `jobs:dlq:retry`. |

`jobs:status` and `jobs:dlq:list` take no input: a flag such as `--type=mail` is
refused, not ignored.

`jobs:work` runs one batch and exits. `max` accepts integers from 1 to 500
and defaults to 20. Schedule repeated runs through your supervisor.
`processed` is the total number of jobs handled during the batch. The
`counts` object breaks that total down by `processed`, `deduplicated`,
`retried` and `dead_lettered`. An idle batch has a total of zero.

Both built-in stores implement `DeadLetterRequeueInterface`. A retry preserves
the job ID, payload and idempotency key, clears the last error, resets the attempt
count to zero and makes the job due immediately. Third-party stores can opt in
without changing `JobStoreInterface`. An unsupported retry, a missing job or
an ID already queued or leased returns `ok: false`. An active ID keeps its
current lease and its dead letter remains available.

`FileJobStore` moves the record under one exclusive lock. If the write or
atomic rename fails, the store raises `JobException` and keeps the original
queue. The idempotency ledger still applies to requeued jobs. Keep handlers
idempotent in case a process stops between a domain side effect and the
ledger write.

## Public API

| Class or Interface | Role |
| --- | --- |
| `Milpa\Jobs\DeadLetterRequeueInterface` | Optional atomic retry of one dead letter |
| `Milpa\Jobs\Operations\JobsOperations` | Lazy provider for the four queue operations |
| `Milpa\Jobs\JobEnvelope` | Immutable versioned job envelope carrying mandatory `idempotencyKey` |
| `Milpa\Jobs\RetryPolicy` | Deterministic capped exponential backoff and attempt ceiling |
| `Milpa\Jobs\JobStoreInterface` | Queue, lease reservation, release, and dead-letter storage contract |
| `Milpa\Jobs\IdempotencyStoreInterface` | Durable commit-before-ack idempotency ledger contract |
| `Milpa\Jobs\JobHandlerInterface` | Domain handler contract (`PoisonJobException` routes straight to DLQ) |
| `Milpa\Jobs\JobWorker` | Bounded single-step and batch executor driven by an external supervisor |
| `Milpa\Jobs\WorkerStepResult` | Typed outcome (`idle`, `processed`, `deduplicated`, `retried`, `dead_lettered`) |
| `Milpa\Jobs\DeadLetterRecord` | Immutable dead-letter entry preserving failed envelope, reason, and timestamp |
| `Milpa\Jobs\FileJobStore` / `FileIdempotencyStore` | Lock-safe atomic JSON file stores surviving worker restarts |
| `Milpa\Jobs\InMemoryJobStore` / `InMemoryIdempotencyStore` | Fast in-memory stores for deterministic PHPUnit tests |

## License

Apache-2.0 — see [LICENSE](LICENSE).

Milpa is designed, built, and maintained by **[Rodrigo Vicente - TeamX Agency](https://teamx.agency/?utm_source=github&utm_medium=readme&utm_campaign=milpa&utm_content=jobs)**.
