<p align="center">
  <a href="https://github.com/getmilpa">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-dark.svg">
      <img src="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-light.svg" alt="Milpa" width="300">
    </picture>
  </a>
</p>

# Milpa Jobs

> Opt-in **durable background jobs** with explicitly versioned **`JobEnvelope`**, commit-before-ack **idempotency ledger**, exponential **`RetryPolicy`**, **dead-letter queue**, and supervisor-driven worker steps — zero hidden daemons, zero duplicate side effects on worker crashes, PHPStan Level 8 clean.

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
php bin/coa capabilities:enable jobs --sign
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

## Public API

| Class or Interface | Role |
| --- | --- |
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
