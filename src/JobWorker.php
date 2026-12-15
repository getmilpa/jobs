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
 * Bounded, supervisor-driven worker executing durable jobs with commit-before-ack idempotency and DLQ routing.
 *
 * Never spawns background daemons or child processes: an external supervisor (systemd, cron, Kubernetes, or CLI
 * invocation) invokes {@see self::processNext()} or {@see self::processBatch()} deterministically.
 */
final readonly class JobWorker
{
    private RetryPolicy $retryPolicy;

    /**
     * @param array<string, JobHandlerInterface> $handlers map of job type to handler
     */
    public function __construct(
        private JobStoreInterface $store,
        private IdempotencyStoreInterface $idempotency,
        private array $handlers,
        ?RetryPolicy $retryPolicy = null,
        private int $leaseSeconds = 60,
    ) {
        if ($leaseSeconds < 1) {
            throw new \InvalidArgumentException('leaseSeconds must be >= 1.');
        }
        $this->retryPolicy = $retryPolicy ?? RetryPolicy::exponential();
    }

    /**
     * Reserves and executes at most one due job at `$now`.
     */
    public function processNext(?int $now = null): WorkerStepResult
    {
        $timestamp = $now ?? time();
        $job = $this->store->reserve($timestamp, $this->leaseSeconds);
        if ($job === null) {
            return WorkerStepResult::idle();
        }

        if ($this->idempotency->has($job->idempotencyKey)) {
            $this->store->ack($job->id);

            return WorkerStepResult::deduplicated($job->id, $job->idempotencyKey);
        }

        $handler = $this->handlers[$job->type] ?? null;
        if ($handler === null) {
            $reason = \sprintf('Unknown job type "%s".', $job->type);
            $this->store->deadLetter($job, $reason, $timestamp);

            return WorkerStepResult::deadLettered($job->id, $job->idempotencyKey, $reason);
        }

        try {
            $handler->handle($job);
            // Record idempotency BEFORE acknowledging queue delivery: if the process dies between
            // commit and ack, the lease-expired redelivery deduplicates with zero duplicate side effects.
            $this->idempotency->record($job->idempotencyKey, $job->id, $timestamp);
            $this->store->ack($job->id);

            return WorkerStepResult::processed($job->id, $job->idempotencyKey);
        } catch (PoisonJobException $poison) {
            $this->store->deadLetter($job, $poison->getMessage(), $timestamp);

            return WorkerStepResult::deadLettered($job->id, $job->idempotencyKey, $poison->getMessage());
        } catch (\Throwable $failure) {
            if ($this->retryPolicy->shouldRetry($job->attempts, $job->maxAttempts)) {
                $delay = $this->retryPolicy->nextDelaySeconds($job->attempts);
                $this->store->release($job->withAttempt($job->attempts, $timestamp + $delay, $failure->getMessage()));

                return WorkerStepResult::retried($job->id, $job->idempotencyKey, $failure->getMessage());
            }

            $this->store->deadLetter($job, $failure->getMessage(), $timestamp);

            return WorkerStepResult::deadLettered($job->id, $job->idempotencyKey, $failure->getMessage());
        }
    }

    /**
     * Processes up to `$maxJobs` due jobs sequentially, stopping early as soon as the queue goes idle.
     *
     * @return list<WorkerStepResult>
     */
    public function processBatch(int $maxJobs, ?int $now = null): array
    {
        if ($maxJobs < 1) {
            throw new \InvalidArgumentException('maxJobs must be >= 1.');
        }

        $results = [];
        for ($i = 0; $i < $maxJobs; ++$i) {
            $step = $this->processNext($now);
            if ($step->status === WorkerStepResult::STATUS_IDLE) {
                break;
            }
            $results[] = $step;
        }

        return $results;
    }
}
