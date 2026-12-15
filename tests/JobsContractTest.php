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
use Milpa\Jobs\JobException;
use Milpa\Jobs\JobHandlerInterface;
use Milpa\Jobs\JobWorker;
use Milpa\Jobs\RetryPolicy;
use Milpa\Jobs\WorkerStepResult;
use PHPUnit\Framework\TestCase;

/**
 * Unit and edge-case tests for {@see JobEnvelope}, {@see RetryPolicy}, {@see DeadLetterRecord},
 * {@see InMemoryJobStore}, {@see FileJobStore}, {@see FileIdempotencyStore}, and {@see JobWorker}.
 */
final class JobsContractTest extends TestCase
{
    public function testJobEnvelopeValidationSerializationAndHydration(): void
    {
        $job = JobEnvelope::create('mail.send', ['to' => 'a@example.com'], 'mail-1', schemaVersion: 2, maxAttempts: 4, now: 5000, id: 'job_1');
        $roundTrip = JobEnvelope::fromArray($job->toArray());
        self::assertSame($job->toArray(), $roundTrip->toArray());

        $dlq = new DeadLetterRecord($job, 'permanent error', 5010);
        self::assertSame($dlq->toArray(), DeadLetterRecord::fromArray($dlq->toArray())->toArray());

        $invalidEnvelopes = [
            static fn (): JobEnvelope => new JobEnvelope('', 't', 1, [], 'k', 0, 1, 1, 1),
            static fn (): JobEnvelope => new JobEnvelope('id', ' ', 1, [], 'k', 0, 1, 1, 1),
            static fn (): JobEnvelope => new JobEnvelope('id', 't', 0, [], 'k', 0, 1, 1, 1),
            static fn (): JobEnvelope => new JobEnvelope('id', 't', 1, [], ' ', 0, 1, 1, 1),
            static fn (): JobEnvelope => new JobEnvelope('id', 't', 1, [], 'k', -1, 1, 1, 1),
            static fn (): JobEnvelope => new JobEnvelope('id', 't', 1, [], 'k', 0, 0, 1, 1),
        ];
        foreach ($invalidEnvelopes as $build) {
            try {
                $build();
                self::fail('Expected InvalidArgumentException.');
            } catch (\InvalidArgumentException) {
                // Expected.
            }
        }

        try {
            JobEnvelope::fromArray(['id' => 'broken']);
            self::fail('Expected JobException for corrupted envelope.');
        } catch (JobException) {
            // Expected.
        }

        $this->expectException(JobException::class);
        DeadLetterRecord::fromArray(['reason' => 'missing job']);
    }

    public function testRetryPolicyValidationAndExponentialBackoffCap(): void
    {
        $policy = RetryPolicy::exponential(baseDelaySeconds: 5, multiplier: 2.0, maxDelaySeconds: 15, maxAttempts: 4);
        self::assertSame(5, $policy->nextDelaySeconds(1));
        self::assertSame(10, $policy->nextDelaySeconds(2));
        self::assertSame(15, $policy->nextDelaySeconds(3));
        self::assertTrue($policy->shouldRetry(2));
        self::assertFalse($policy->shouldRetry(4));
        self::assertFalse($policy->shouldRetry(2, envelopeMaxAttempts: 2));

        $bad = [
            static fn (): RetryPolicy => new RetryPolicy(-1, 2.0, 10, 3),
            static fn (): RetryPolicy => new RetryPolicy(5, 0.5, 10, 3),
            static fn (): RetryPolicy => new RetryPolicy(10, 2.0, 5, 3),
            static fn (): RetryPolicy => new RetryPolicy(5, 2.0, 10, 0),
        ];
        foreach ($bad as $build) {
            try {
                $build();
                self::fail('Expected InvalidArgumentException.');
            } catch (\InvalidArgumentException) {
                // Expected.
            }
        }
    }

    public function testInMemoryStoresAndWorkerGuards(): void
    {
        $store = new InMemoryJobStore();
        $ledger = new InMemoryIdempotencyStore();
        self::assertSame([], $ledger->all());

        $j1 = JobEnvelope::create('sync.run', ['k' => 1], 'sync-1', now: 100, id: 'j1');
        $j2 = JobEnvelope::create('sync.run', ['k' => 2], 'sync-2', availableAt: 200, now: 100, id: 'j2');
        $store->enqueue($j1);
        $store->enqueue($j2);
        self::assertSame(2, $store->pendingCount());

        // Reserve j1; j2 is not due yet at t=100, so second reserve returns null.
        $claimed = $store->reserve(100, leaseSeconds: 30);
        self::assertNotNull($claimed);
        self::assertSame('j1', $claimed->id);
        self::assertNull($store->reserve(100, leaseSeconds: 30));

        $store->release($claimed);
        $store->deadLetter($j2, 'manual', 150);
        self::assertCount(1, $store->deadLetters());

        $okHandler = new class () implements JobHandlerInterface {
            public function handle(JobEnvelope $job): void
            {
            }
        };
        $worker = new JobWorker($store, $ledger, ['sync.run' => $okHandler]);
        $results = $worker->processBatch(5, now: 100);
        self::assertCount(1, $results);
        self::assertSame(WorkerStepResult::STATUS_PROCESSED, $results[0]->status);
        self::assertArrayHasKey('sync-1', $ledger->all());

        try {
            new JobWorker($store, $ledger, [], leaseSeconds: 0);
            self::fail('Expected InvalidArgumentException for leaseSeconds < 1.');
        } catch (\InvalidArgumentException) {
            // Expected.
        }

        $this->expectException(\InvalidArgumentException::class);
        $worker->processBatch(0);
    }

    public function testFileStoresRejectEmptyPathsAndCorruptedJson(): void
    {
        try {
            new FileJobStore('  ');
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException) {
            // Expected.
        }

        try {
            new FileIdempotencyStore('  ');
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException) {
            // Expected.
        }

        $dir = sys_get_temp_dir() . '/milpa-jobs-corrupt-' . bin2hex(random_bytes(5));
        mkdir($dir, 0o775, true);
        $badQueue = $dir . '/queue.json';
        $badLedger = $dir . '/ledger.json';
        file_put_contents($badQueue, '{not-json');
        file_put_contents($badLedger, '{not-json');

        try {
            try {
                (new FileJobStore($badQueue))->pendingCount();
                self::fail('Expected JobException on corrupted queue JSON.');
            } catch (JobException) {
                // Expected.
            }

            $this->expectException(JobException::class);
            (new FileIdempotencyStore($badLedger))->all();
        } finally {
            @unlink($badQueue);
            @unlink($badLedger);
            @rmdir($dir);
        }
    }

    public function testCapabilityBriefingDocumentsBootTimeStoreRegistration(): void
    {
        $manifest = json_decode((string) file_get_contents(\dirname(__DIR__) . '/composer.json'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        $extra = $manifest['extra'] ?? null;
        self::assertIsArray($extra);
        $milpa = $extra['milpa'] ?? null;
        self::assertIsArray($milpa);
        $capability = $milpa['capability'] ?? null;
        self::assertIsArray($capability);
        $briefing = $capability['briefing'] ?? null;
        self::assertIsString($briefing);
        self::assertStringContainsString('JobStoreInterface::class', $briefing);
        self::assertStringContainsString('IdempotencyStoreInterface::class', $briefing);
        self::assertStringContainsString('FileJobStore', $briefing);
    }
}
