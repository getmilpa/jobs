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
 * Crash-safe JSON file-backed {@see JobStoreInterface} using exclusive file locks and atomic renames.
 */
final readonly class FileJobStore implements JobStoreInterface, DeadLetterRequeueInterface
{
    public function __construct(private string $path)
    {
        if (trim($path) === '') {
            throw new \InvalidArgumentException('Job store file path cannot be empty.');
        }
    }

    /**
     * {@inheritDoc}
     */
    public function enqueue(JobEnvelope $job): void
    {
        $this->mutate(static function (array $state) use ($job): array {
            $state['queue'][$job->id] = [
                'job' => $job->toArray(),
                'leased_until' => 0,
            ];

            return [$state, null];
        });
    }

    /**
     * {@inheritDoc}
     */
    public function reserve(int $now, int $leaseSeconds = 60): ?JobEnvelope
    {
        /** @var JobEnvelope|null $reserved */
        $reserved = $this->mutate(static function (array $state) use ($now, $leaseSeconds): array {
            foreach ($state['queue'] as $id => $entry) {
                $job = JobEnvelope::fromArray($entry['job']);
                if ($job->availableAt > $now || $entry['leased_until'] > $now) {
                    continue;
                }
                $claimed = $job->withAttempt($job->attempts + 1, $job->availableAt, $job->lastError);
                $state['queue'][$id] = [
                    'job' => $claimed->toArray(),
                    'leased_until' => $now + $leaseSeconds,
                ];

                return [$state, $claimed];
            }

            return [$state, null];
        });

        return $reserved;
    }

    /**
     * {@inheritDoc}
     */
    public function ack(string $jobId): void
    {
        $this->mutate(static function (array $state) use ($jobId): array {
            unset($state['queue'][$jobId]);

            return [$state, null];
        });
    }

    /**
     * {@inheritDoc}
     */
    public function release(JobEnvelope $job): void
    {
        $this->mutate(static function (array $state) use ($job): array {
            $state['queue'][$job->id] = [
                'job' => $job->toArray(),
                'leased_until' => 0,
            ];

            return [$state, null];
        });
    }

    /**
     * {@inheritDoc}
     */
    public function deadLetter(JobEnvelope $job, string $reason, int $failedAt): void
    {
        $this->mutate(static function (array $state) use ($job, $reason, $failedAt): array {
            unset($state['queue'][$job->id]);
            $state['dlq'][] = (new DeadLetterRecord($job, $reason, $failedAt))->toArray();

            return [$state, null];
        });
    }

    /**
     * {@inheritDoc}
     */
    public function requeueDeadLetter(string $jobId, int $now): bool
    {
        return $this->mutate(static function (array $state) use ($jobId, $now): array {
            if (isset($state['queue'][$jobId])) {
                return [$state, false];
            }

            foreach ($state['dlq'] as $index => $row) {
                $record = DeadLetterRecord::fromArray($row);
                if ($record->job->id === $jobId) {
                    $job = $record->job->withAttempt(0, $now);
                    array_splice($state['dlq'], $index, 1);
                    $state['queue'][$jobId] = ['job' => $job->toArray(), 'leased_until' => 0];

                    return [$state, true];
                }
            }

            return [$state, false];
        });
    }

    /**
     * {@inheritDoc}
     */
    public function deadLetters(): array
    {
        $state = $this->readState();
        $records = [];
        foreach ($state['dlq'] as $row) {
            $records[] = DeadLetterRecord::fromArray($row);
        }

        return $records;
    }

    /**
     * {@inheritDoc}
     */
    public function pendingCount(): int
    {
        return \count($this->readState()['queue']);
    }

    /**
     * Atomically reads, mutates, and persists store state under an exclusive flock.
     *
     * @param callable(array{queue: array<string, array{job: array<string, mixed>, leased_until: int}>, dlq: list<array<string, mixed>>}): array{0: array{queue: array<string, array{job: array<string, mixed>, leased_until: int}>, dlq: list<array<string, mixed>>}, 1: mixed} $fn
     */
    private function mutate(callable $fn): mixed
    {
        $dir = \dirname($this->path);
        if (!is_dir($dir)) {
            mkdir($dir, 0o775, true);
        }
        $lock = @fopen($this->path . '.lock', 'cb');
        if ($lock === false || !flock($lock, \LOCK_EX)) {
            throw new JobException(\sprintf('Cannot lock job store "%s".', $this->path));
        }

        try {
            $state = $this->readState();
            [$nextState, $result] = $fn($state);
            if ($nextState === $state) {
                return $result;
            }

            $tmp = $this->path . '.tmp.' . bin2hex(random_bytes(4));
            $encoded = json_encode($nextState, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR) . "\n";
            if (@file_put_contents($tmp, $encoded, \LOCK_EX) !== \strlen($encoded) || !@rename($tmp, $this->path)) {
                @unlink($tmp);

                throw new JobException(\sprintf('Cannot persist job store "%s".', $this->path));
            }

            return $result;
        } finally {
            flock($lock, \LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Reads and validates persisted store JSON.
     *
     * @return array{queue: array<string, array{job: array<string, mixed>, leased_until: int}>, dlq: list<array<string, mixed>>}
     */
    private function readState(): array
    {
        if (!is_file($this->path)) {
            return ['queue' => [], 'dlq' => []];
        }
        $decoded = json_decode((string) file_get_contents($this->path), true);
        if (!\is_array($decoded)) {
            throw new JobException(\sprintf('Corrupted job store JSON at "%s".', $this->path));
        }

        /** @var array<string, array{job: array<string, mixed>, leased_until: int}> $queue */
        $queue = \is_array($decoded['queue'] ?? null) ? $decoded['queue'] : [];
        /** @var list<array<string, mixed>> $dlq */
        $dlq = \is_array($decoded['dlq'] ?? null) ? array_values($decoded['dlq']) : [];

        return ['queue' => $queue, 'dlq' => $dlq];
    }
}
