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

namespace Milpa\Jobs\Operations;

use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\Interfaces\Clock;
use Milpa\Jobs\DeadLetterRecord;
use Milpa\Jobs\DeadLetterRequeueInterface;
use Milpa\Jobs\JobStoreInterface;
use Milpa\Jobs\JobWorker;
use Milpa\Jobs\WorkerStepResult;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;

/** Offers queue inspection, a bounded worker batch and explicit dead-letter retries. */
final readonly class JobsOperations implements CommandProvider
{
    private const SURFACES = ['cli', 'tui', 'mcp'];
    private const DEFAULT_BATCH = 20;
    private const MAX_BATCH = 500;

    /**
     * The input of a command that takes none, closed. Left undeclared, a flag it does not have reached a handler that
     * reads no input, and `jobs:status --type=mail` counted every job.
     */
    private const NO_INPUT = ['type' => 'object', 'properties' => [], 'required' => [], 'additionalProperties' => false];

    /** Defer all queue and clock lookups until an operation runs. */
    public function __construct(private ContainerInterface $container)
    {
    }

    /**
     * Declare queue commands without connecting to a store or constructing a worker.
     *
     * @return list<Operation>
     */
    public function operations(): array
    {
        return [
            new Operation(
                name: 'jobs:status',
                description: 'Count pending jobs and dead letters.',
                handler: $this->status(...),
                inputSchema: self::NO_INPUT,
                surfaces: self::SURFACES,
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'jobs:work',
                description: 'Process one bounded batch of due jobs and report counts by outcome.',
                handler: $this->work(...),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'max' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_BATCH, 'default' => self::DEFAULT_BATCH],
                    ],
                    'additionalProperties' => false,
                ],
                mutating: true,
                scopes: ['jobs:work'],
                surfaces: self::SURFACES,
                effects: self::mutation(),
            ),
            new Operation(
                name: 'jobs:dlq:list',
                description: 'List failed jobs with attempts, reasons and timestamps.',
                handler: $this->deadLetters(...),
                inputSchema: self::NO_INPUT,
                surfaces: self::SURFACES,
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'jobs:dlq:retry',
                description: 'Return a dead letter to the queue for immediate processing.',
                handler: $this->retry(...),
                inputSchema: [
                    'type' => 'object',
                    'properties' => [
                        'job_id' => ['type' => 'string', 'minLength' => 1],
                    ],
                    'required' => ['job_id'],
                    'additionalProperties' => false,
                ],
                mutating: true,
                scopes: ['jobs:dlq:retry'],
                surfaces: self::SURFACES,
                namedTarget: 'job_id',
                effects: self::mutation(),
            ),
        ];
    }

    /** Classify changes to persistent queue data that require manual recovery. */
    private static function mutation(): EffectProfile
    {
        return new EffectProfile(
            Mutation::Persistent,
            Externality::None,
            Reversibility::ManualRecovery,
            Authority::Privileged,
            subject: Subject::Data,
        );
    }

    /** @return array<string, mixed> */
    private function status(): array
    {
        $store = $this->service(JobStoreInterface::class);
        if ($store === null) {
            return self::missing(JobStoreInterface::class);
        }

        return ['ok' => true, 'pending' => $store->pendingCount(), 'deadLetters' => \count($store->deadLetters())];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function work(array $input = []): array
    {
        $max = \array_key_exists('max', $input) ? $input['max'] : self::DEFAULT_BATCH;
        if (!\is_int($max) || $max < 1 || $max > self::MAX_BATCH) {
            return ['ok' => false, 'error' => 'max must be an integer between 1 and ' . self::MAX_BATCH . '.'];
        }
        $worker = $this->service(JobWorker::class);
        if ($worker === null) {
            return self::missing(JobWorker::class);
        }

        $now = $this->now();
        if ($now === null) {
            return self::missing(Clock::class);
        }
        $results = $worker->processBatch($max, $now);
        $counts = [
            WorkerStepResult::STATUS_PROCESSED => 0,
            WorkerStepResult::STATUS_DEDUPLICATED => 0,
            WorkerStepResult::STATUS_RETRIED => 0,
            WorkerStepResult::STATUS_DEAD_LETTERED => 0,
        ];
        foreach ($results as $result) {
            $counts[$result->status] = ($counts[$result->status] ?? 0) + 1;
        }

        return ['ok' => true, 'processed' => \count($results), 'counts' => $counts];
    }

    /** @return array<string, mixed> */
    private function deadLetters(): array
    {
        $store = $this->service(JobStoreInterface::class);
        if ($store === null) {
            return self::missing(JobStoreInterface::class);
        }

        $letters = array_map(static fn (DeadLetterRecord $record): array => [
            'jobId' => $record->job->id,
            'type' => $record->job->type,
            'attempts' => $record->job->attempts,
            'reason' => $record->reason,
            'failedAt' => $record->failedAt,
        ], $store->deadLetters());

        return ['ok' => true, 'deadLetters' => $letters];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function retry(array $input = []): array
    {
        $id = $input['job_id'] ?? null;
        if (!\is_string($id) || trim($id) === '') {
            return ['ok' => false, 'error' => 'job_id must be a non-empty string.'];
        }
        $store = $this->service(JobStoreInterface::class);
        if ($store === null) {
            return self::missing(JobStoreInterface::class);
        }
        if (!$store instanceof DeadLetterRequeueInterface) {
            return ['ok' => false, 'error' => 'The job store must implement ' . DeadLetterRequeueInterface::class . '.'];
        }
        $now = $this->now();
        if ($now === null) {
            return self::missing(Clock::class);
        }
        if (!$store->requeueDeadLetter($id, $now)) {
            return ['ok' => false, 'error' => 'No dead letter can be retried for this job_id. Check for a missing or already active job.'];
        }

        return ['ok' => true, 'jobId' => $id];
    }

    /** Use wall time only when the application has no clock binding. */
    private function now(): ?int
    {
        try {
            if (!$this->container->has(Clock::class)) {
                return time();
            }
            $clock = $this->container->get(Clock::class);
        } catch (ContainerExceptionInterface) {
            return null;
        }

        return $clock instanceof Clock ? $clock->instant()->getTimestamp() : null;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T|null
     */
    private function service(string $id): ?object
    {
        try {
            if (!$this->container->has($id)) {
                return null;
            }
            $service = $this->container->get($id);
        } catch (ContainerExceptionInterface) {
            return null;
        }

        return $service instanceof $id ? $service : null;
    }

    /** @return array{ok: false, error: string} */
    private static function missing(string $id): array
    {
        return ['ok' => false, 'error' => 'Register ' . $id . ' in the application container.'];
    }
}
