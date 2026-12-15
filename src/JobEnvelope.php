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
 * Immutable, explicitly versioned durable job envelope carrying a mandatory idempotency key.
 */
final readonly class JobEnvelope
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public string $id,
        public string $type,
        public int $schemaVersion,
        public array $payload,
        public string $idempotencyKey,
        public int $attempts,
        public int $maxAttempts,
        public int $availableAt,
        public int $createdAt,
        public ?string $lastError = null,
    ) {
        if (trim($id) === '') {
            throw new \InvalidArgumentException('Job envelope id cannot be empty.');
        }
        if (trim($type) === '') {
            throw new \InvalidArgumentException('Job type cannot be empty.');
        }
        if ($schemaVersion < 1) {
            throw new \InvalidArgumentException('Job schemaVersion must be >= 1.');
        }
        if (trim($idempotencyKey) === '') {
            throw new \InvalidArgumentException('Job idempotencyKey cannot be empty.');
        }
        if ($attempts < 0) {
            throw new \InvalidArgumentException('Job attempts must be >= 0.');
        }
        if ($maxAttempts < 1) {
            throw new \InvalidArgumentException('Job maxAttempts must be >= 1.');
        }
    }

    /**
     * Creates a new durable job envelope ready to be enqueued.
     *
     * @param array<string, mixed> $payload
     */
    public static function create(
        string $type,
        array $payload,
        string $idempotencyKey,
        int $schemaVersion = 1,
        int $maxAttempts = 3,
        ?int $availableAt = null,
        ?int $now = null,
        ?string $id = null,
    ): self {
        $timestamp = $now ?? time();

        return new self(
            id: $id ?? 'job_' . bin2hex(random_bytes(8)),
            type: trim($type),
            schemaVersion: $schemaVersion,
            payload: $payload,
            idempotencyKey: trim($idempotencyKey),
            attempts: 0,
            maxAttempts: $maxAttempts,
            availableAt: $availableAt ?? $timestamp,
            createdAt: $timestamp,
        );
    }

    /**
     * Returns an updated immutable copy with new attempt count, next availability timestamp, and optional error.
     */
    public function withAttempt(int $attempts, int $availableAt, ?string $lastError = null): self
    {
        return new self(
            id: $this->id,
            type: $this->type,
            schemaVersion: $this->schemaVersion,
            payload: $this->payload,
            idempotencyKey: $this->idempotencyKey,
            attempts: $attempts,
            maxAttempts: $this->maxAttempts,
            availableAt: $availableAt,
            createdAt: $this->createdAt,
            lastError: $lastError,
        );
    }

    /**
     * Serializes the envelope into a JSON-safe associative array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'schema_version' => $this->schemaVersion,
            'payload' => $this->payload,
            'idempotency_key' => $this->idempotencyKey,
            'attempts' => $this->attempts,
            'max_attempts' => $this->maxAttempts,
            'available_at' => $this->availableAt,
            'created_at' => $this->createdAt,
            'last_error' => $this->lastError,
        ];
    }

    /**
     * Hydrates a {@see self} from persisted array storage, failing closed on missing required keys.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $id = $data['id'] ?? null;
        $type = $data['type'] ?? null;
        $schemaVersion = $data['schema_version'] ?? null;
        $payload = $data['payload'] ?? null;
        $idempotencyKey = $data['idempotency_key'] ?? null;
        $attempts = $data['attempts'] ?? null;
        $maxAttempts = $data['max_attempts'] ?? null;
        $availableAt = $data['available_at'] ?? null;
        $createdAt = $data['created_at'] ?? null;
        $lastError = $data['last_error'] ?? null;

        if (!\is_string($id) || !\is_string($type) || !\is_int($schemaVersion) || !\is_array($payload)
            || !\is_string($idempotencyKey) || !\is_int($attempts) || !\is_int($maxAttempts)
            || !\is_int($availableAt) || !\is_int($createdAt)) {
            throw new JobException('Corrupted job envelope record.');
        }

        /** @var array<string, mixed> $typedPayload */
        $typedPayload = $payload;

        return new self(
            id: $id,
            type: $type,
            schemaVersion: $schemaVersion,
            payload: $typedPayload,
            idempotencyKey: $idempotencyKey,
            attempts: $attempts,
            maxAttempts: $maxAttempts,
            availableAt: $availableAt,
            createdAt: $createdAt,
            lastError: \is_string($lastError) ? $lastError : null,
        );
    }
}
