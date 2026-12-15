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
 * Crash-safe JSON file-backed {@see IdempotencyStoreInterface} with exclusive lock and atomic rename.
 */
final readonly class FileIdempotencyStore implements IdempotencyStoreInterface
{
    public function __construct(private string $path)
    {
        if (trim($path) === '') {
            throw new \InvalidArgumentException('Idempotency store file path cannot be empty.');
        }
    }

    /**
     * {@inheritDoc}
     */
    public function has(string $idempotencyKey): bool
    {
        return isset($this->all()[$idempotencyKey]);
    }

    /**
     * {@inheritDoc}
     */
    public function record(string $idempotencyKey, string $jobId, int $recordedAt): void
    {
        $dir = \dirname($this->path);
        if (!is_dir($dir)) {
            mkdir($dir, 0o775, true);
        }
        $lock = fopen($this->path . '.lock', 'cb');
        if ($lock === false) {
            throw new JobException(\sprintf('Cannot open lock file for "%s".', $this->path));
        }

        try {
            flock($lock, \LOCK_EX);
            $records = $this->all();
            $records[$idempotencyKey] = [
                'job_id' => $jobId,
                'recorded_at' => $recordedAt,
            ];
            $tmp = $this->path . '.tmp.' . bin2hex(random_bytes(4));
            $encoded = json_encode($records, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
            file_put_contents($tmp, $encoded . "\n", \LOCK_EX);
            rename($tmp, $this->path);
        } finally {
            flock($lock, \LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function all(): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($this->path), true);
        if (!\is_array($decoded)) {
            throw new JobException(\sprintf('Corrupted idempotency store JSON at "%s".', $this->path));
        }

        /** @var array<string, array{job_id: string, recorded_at: int}> $records */
        $records = $decoded;

        return $records;
    }
}
