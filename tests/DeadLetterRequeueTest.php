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
use Milpa\Jobs\DeadLetterRequeueInterface;
use Milpa\Jobs\FileIdempotencyStore;
use Milpa\Jobs\FileJobStore;
use Milpa\Jobs\InMemoryJobStore;
use Milpa\Jobs\JobEnvelope;
use Milpa\Jobs\JobException;
use Milpa\Jobs\JobHandlerInterface;
use Milpa\Jobs\JobStoreInterface;
use Milpa\Jobs\JobWorker;
use Milpa\Jobs\WorkerStepResult;
use PHPUnit\Framework\TestCase;

final class DeadLetterRequeueTest extends TestCase
{
    public function testInMemoryRetryRestartsOnlyTheRequestedJob(): void
    {
        $this->exercise(new InMemoryJobStore());
    }

    public function testFileRetryPersistsAcrossIndependentlyOpenedStores(): void
    {
        $path = sys_get_temp_dir() . '/milpa-dlq-' . bin2hex(random_bytes(8)) . '.json';
        try {
            $store = new FileJobStore($path);
            self::assertFalse($store->requeueDeadLetter('absent', 200));
            self::assertFileDoesNotExist($path);
            $this->exercise($store, new FileJobStore($path));
        } finally {
            foreach ([$path, $path . '.lock'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    public function testRetriedJobsStillHonorTheDurableIdempotencyLedger(): void
    {
        $dir = sys_get_temp_dir() . '/milpa-retry-' . bin2hex(random_bytes(8));
        $ledger = new FileIdempotencyStore($dir . '/ledger');
        $store = new FileJobStore($dir . '/queue');
        $handler = $this->createMock(JobHandlerInterface::class);
        $handler->expects(self::never())->method('handle');
        try {
            $ledger->record('receipt', 'previous', 50);
            $store->deadLetter(JobEnvelope::create('mail', [], 'receipt', id: 'failed'), 'failure', 80);
            self::assertTrue($store->requeueDeadLetter('failed', 100));

            $worker = new JobWorker($store, $ledger, ['mail' => $handler]);
            self::assertSame(WorkerStepResult::STATUS_DEDUPLICATED, $worker->processNext(100)->status);
            self::assertSame(0, $store->pendingCount());
            self::assertSame([], $store->deadLetters());
        } finally {
            foreach (['queue', 'queue.lock', 'ledger', 'ledger.lock'] as $file) {
                if (is_file($dir . '/' . $file)) {
                    unlink($dir . '/' . $file);
                }
            }
            rmdir($dir);
        }
    }

    public function testAStoreCannotConfirmDeliveryWhenTheLockCannotBeOpened(): void
    {
        $path = sys_get_temp_dir() . '/milpa-lock-' . bin2hex(random_bytes(8));
        mkdir($path . '.lock');
        try {
            $this->expectException(JobException::class);
            $this->expectExceptionMessage('lock');
            (new FileJobStore($path))->requeueDeadLetter('target', 1);
        } finally {
            rmdir($path . '.lock');
        }
    }

    public function testAFailedAtomicRenameThrowsAndRemovesTheTemporaryFile(): void
    {
        $path = sys_get_temp_dir() . '/milpa-rename-' . bin2hex(random_bytes(8));
        mkdir($path);
        try {
            $this->expectException(JobException::class);
            $this->expectExceptionMessage('persist');
            (new FileJobStore($path))->enqueue(JobEnvelope::create('mail', [], 'receipt'));
        } finally {
            rmdir($path);
            unlink($path . '.lock');
            self::assertSame([], glob($path . '.tmp.*'));
        }
    }

    private function exercise(
        JobStoreInterface&DeadLetterRequeueInterface $writer,
        (JobStoreInterface&DeadLetterRequeueInterface)|null $reader = null,
    ): void {
        $reader ??= $writer;
        $job = JobEnvelope::create('mail', ['locale' => 'es'], 'receipt', schemaVersion: 2, maxAttempts: 4, now: 100, id: 'target');
        $failed = $job->withAttempt(4, 900, 'unavailable');
        $writer->deadLetter(JobEnvelope::create('a', [], 'a', id: 'first'), 'poison', 110);
        $writer->deadLetter($failed, 'exhausted', 120);
        $writer->deadLetter(JobEnvelope::create('b', [], 'b', id: 'last'), 'poison', 130);
        $before = $reader->deadLetters();

        self::assertFalse($writer->requeueDeadLetter('missing', 200));
        self::assertEquals($before, $reader->deadLetters());
        $active = JobEnvelope::create('live', [], 'other-key', now: 125, id: 'target');
        $reader->enqueue($active);
        self::assertFalse($writer->requeueDeadLetter('target', 200));
        self::assertEquals($before, $reader->deadLetters());
        self::assertEquals($active->withAttempt(1, 125), $reader->reserve(200));
        self::assertFalse($writer->requeueDeadLetter('target', 200));
        $reader->ack('target');

        self::assertTrue($writer->requeueDeadLetter('target', 200));
        self::assertFalse($reader->requeueDeadLetter('target', 201));
        self::assertSame(['first', 'last'], array_map(static fn (DeadLetterRecord $record): string => $record->job->id, $reader->deadLetters()));
        self::assertSame(1, $reader->pendingCount());
        self::assertNull($reader->reserve(199));
        self::assertEquals($job->withAttempt(1, 200), $reader->reserve(200));
        $reader->ack('target');
        self::assertSame(0, $writer->pendingCount());
        self::assertFalse($writer->requeueDeadLetter('target', 210));
    }
}
