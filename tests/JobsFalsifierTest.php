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

namespace Milpa\Jobs\Tests;

use Milpa\Jobs\DeadLetterRecord;
use Milpa\Jobs\FileIdempotencyStore;
use Milpa\Jobs\FileJobStore;
use Milpa\Jobs\InMemoryIdempotencyStore;
use Milpa\Jobs\InMemoryJobStore;
use Milpa\Jobs\JobEnvelope;
use Milpa\Jobs\JobHandlerInterface;
use Milpa\Jobs\JobStoreInterface;
use Milpa\Jobs\JobWorker;
use Milpa\Jobs\PoisonJobException;
use Milpa\Jobs\RetryPolicy;
use Milpa\Jobs\WorkerStepResult;
use PHPUnit\Framework\TestCase;

/**
 * F4.3 negative and positive falsifier for durable jobs (`decisions/0649`, row `6d`).
 *
 * Proves:
 * 1. Killing a worker process right between domain commit and queue `ack()` leaves the job un-acked
 *    on disk; when a fresh worker reserves it after lease expiry, the commit-before-ack idempotency
 *    ledger guarantees ZERO duplicate domain executions (`domainExecutions === 1`).
 * 2. Negative control without idempotency verification executes the domain handler TWICE (`=== 2`).
 * 3. Poison jobs (`PoisonJobException`, unknown job type) and retry-exhausted jobs land in the DLQ.
 */
final class JobsFalsifierTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/milpa-jobs-falsifier-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->dir)) {
            return;
        }
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    public function testCrashBetweenCommitAndAckExecutesZeroDuplicateDomainOperations(): void
    {
        $queuePath = $this->dir . '/queue.json';
        $ledgerPath = $this->dir . '/idempotency.json';

        $durableStore = new FileJobStore($queuePath);
        $durableLedger = new FileIdempotencyStore($ledgerPath);

        $envelope = JobEnvelope::create(
            type: 'billing.charge',
            payload: ['invoice' => 'INV-900', 'cents' => 2500],
            idempotencyKey: 'charge-INV-900',
            schemaVersion: 1,
            maxAttempts: 3,
            now: 1000,
            id: 'job_crash_test',
        );
        $durableStore->enqueue($envelope);

        $domainExecutions = 0;
        $handler = new class ($domainExecutions) implements JobHandlerInterface {
            public function __construct(private int &$executions)
            {
            }

            public function handle(JobEnvelope $job): void
            {
                ++$this->executions;
            }
        };

        // Simulate worker 1 dying right at ack() — AFTER handler committed AND idempotency persisted.
        $crashingStore = new class ($durableStore) implements JobStoreInterface {
            public function __construct(private readonly JobStoreInterface $inner)
            {
            }

            public function enqueue(JobEnvelope $job): void
            {
                $this->inner->enqueue($job);
            }

            public function reserve(int $now, int $leaseSeconds = 60): ?JobEnvelope
            {
                return $this->inner->reserve($now, $leaseSeconds);
            }

            public function ack(string $jobId): void
            {
                throw new \RuntimeException('SIGKILL simulated right before queue ack');
            }

            public function release(JobEnvelope $job): void
            {
                $this->inner->release($job);
            }

            public function deadLetter(JobEnvelope $job, string $reason, int $failedAt): void
            {
                $this->inner->deadLetter($job, $reason, $failedAt);
            }

            public function deadLetters(): array
            {
                return $this->inner->deadLetters();
            }

            public function pendingCount(): int
            {
                return $this->inner->pendingCount();
            }
        };

        $worker1 = new JobWorker($crashingStore, $durableLedger, ['billing.charge' => $handler], leaseSeconds: 30);
        // Handler commits (1), ledger persists 'charge-INV-900', ack() throws simulated crash -> release runs.
        $step1 = $worker1->processNext(now: 1000);
        self::assertSame(WorkerStepResult::STATUS_RETRIED, $step1->status);
        self::assertSame(1, $domainExecutions);
        self::assertSame(1, $durableStore->pendingCount(), 'job remains un-acked on disk after crash');
        self::assertTrue($durableLedger->has('charge-INV-900'));

        // Fresh Worker 2 boots from disk after backoff delay: reserves same un-acked job.
        $worker2 = new JobWorker(
            new FileJobStore($queuePath),
            new FileIdempotencyStore($ledgerPath),
            ['billing.charge' => $handler],
            leaseSeconds: 30,
        );
        $step2 = $worker2->processNext(now: 1050);

        self::assertSame(WorkerStepResult::STATUS_DEDUPLICATED, $step2->status);
        self::assertSame('job_crash_test', $step2->jobId);
        self::assertSame('charge-INV-900', $step2->idempotencyKey);
        self::assertSame(1, $domainExecutions, 'ZERO duplicate domain execution after crash between commit and ack');
        self::assertSame(0, (new FileJobStore($queuePath))->pendingCount());
        self::assertSame(['charge-INV-900' => ['job_id' => 'job_crash_test', 'recorded_at' => 1000]], (new FileIdempotencyStore($ledgerPath))->all());
    }

    public function testNegativeControlWithoutIdempotencyStoreExecutesDomainHandlerTwice(): void
    {
        $store = new InMemoryJobStore();
        $store->enqueue(JobEnvelope::create('billing.charge', ['invoice' => 'INV-901'], 'charge-INV-901', now: 1000, id: 'job_dup'));

        $executions = 0;
        $handler = new class ($executions) implements JobHandlerInterface {
            public function __construct(private int &$executions)
            {
            }

            public function handle(JobEnvelope $job): void
            {
                ++$this->executions;
            }
        };

        // Worker 1 reserves, runs handler, and dies without ack or idempotency record.
        $reserved1 = $store->reserve(1000, leaseSeconds: 30);
        self::assertNotNull($reserved1);
        $handler->handle($reserved1);

        // Lease expires; Worker 2 with an empty idempotency store executes the handler a SECOND time!
        $worker2 = new JobWorker($store, new InMemoryIdempotencyStore(), ['billing.charge' => $handler], leaseSeconds: 30);
        $step = $worker2->processNext(now: 1031);

        self::assertSame(WorkerStepResult::STATUS_PROCESSED, $step->status);
        self::assertSame(2, $executions, 'negative falsifier: without durable idempotency ledger, crash duplicates work');
    }

    public function testPoisonJobAndExhaustedRetriesMoveDeterministicallyToDeadLetterQueue(): void
    {
        $store = new FileJobStore($this->dir . '/dlq-queue.json');
        $ledger = new FileIdempotencyStore($this->dir . '/dlq-ledger.json');

        $store->enqueue(JobEnvelope::create('poison.task', ['bad' => true], 'poison-1', now: 2000, id: 'job_poison'));
        $store->enqueue(JobEnvelope::create('unknown.task', [], 'unknown-1', now: 2000, id: 'job_unknown'));
        $store->enqueue(JobEnvelope::create('flaky.task', [], 'flaky-1', maxAttempts: 2, now: 2000, id: 'job_flaky'));

        $poisonHandler = new class () implements JobHandlerInterface {
            public function handle(JobEnvelope $job): void
            {
                throw new PoisonJobException('schema mismatch: missing customer_id');
            }
        };

        $flakyHandler = new class () implements JobHandlerInterface {
            public function handle(JobEnvelope $job): void
            {
                throw new \RuntimeException('upstream 503');
            }
        };

        $worker = new JobWorker(
            $store,
            $ledger,
            ['poison.task' => $poisonHandler, 'flaky.task' => $flakyHandler],
            RetryPolicy::exponential(baseDelaySeconds: 10, multiplier: 2.0, maxDelaySeconds: 60, maxAttempts: 3),
        );

        // First batch at t=2000: poison -> DLQ, unknown -> DLQ, flaky -> retried (available at 2010).
        $batch = $worker->processBatch(10, now: 2000);
        self::assertCount(3, $batch);
        self::assertSame(WorkerStepResult::STATUS_DEAD_LETTERED, $batch[0]->status);
        self::assertSame(WorkerStepResult::STATUS_DEAD_LETTERED, $batch[1]->status);
        self::assertSame(WorkerStepResult::STATUS_RETRIED, $batch[2]->status);

        // Before backoff expires (t=2009): worker is idle.
        self::assertSame(WorkerStepResult::STATUS_IDLE, $worker->processNext(now: 2009)->status);

        // At t=2010: flaky reaches attempt 2 (maxAttempts=2) -> moves to DLQ.
        $final = $worker->processNext(now: 2010);
        self::assertSame(WorkerStepResult::STATUS_DEAD_LETTERED, $final->status);
        self::assertSame(0, $store->pendingCount());

        $dlq = $store->deadLetters();
        self::assertCount(3, $dlq);
        self::assertSame(['job_poison', 'job_unknown', 'job_flaky'], array_map(static fn (DeadLetterRecord $r): string => $r->job->id, $dlq));
        self::assertSame('schema mismatch: missing customer_id', $dlq[0]->reason);
        self::assertStringContainsString('unknown.task', $dlq[1]->reason);
        self::assertSame('upstream 503', $dlq[2]->reason);
    }
}
