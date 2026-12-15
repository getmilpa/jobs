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
 * Deterministic exponential backoff retry policy governing retryable job failures.
 */
final readonly class RetryPolicy
{
    public function __construct(
        public int $baseDelaySeconds = 5,
        public float $multiplier = 2.0,
        public int $maxDelaySeconds = 300,
        public int $maxAttempts = 3,
    ) {
        if ($baseDelaySeconds < 0) {
            throw new \InvalidArgumentException('baseDelaySeconds must be >= 0.');
        }
        if ($multiplier < 1.0) {
            throw new \InvalidArgumentException('multiplier must be >= 1.0.');
        }
        if ($maxDelaySeconds < $baseDelaySeconds) {
            throw new \InvalidArgumentException('maxDelaySeconds must be >= baseDelaySeconds.');
        }
        if ($maxAttempts < 1) {
            throw new \InvalidArgumentException('maxAttempts must be >= 1.');
        }
    }

    /**
     * Named factory for standard capped exponential backoff.
     */
    public static function exponential(
        int $baseDelaySeconds = 5,
        float $multiplier = 2.0,
        int $maxDelaySeconds = 300,
        int $maxAttempts = 3,
    ): self {
        return new self($baseDelaySeconds, $multiplier, $maxDelaySeconds, $maxAttempts);
    }

    /**
     * Computes the backoff delay in seconds after `$attempt` failures (`attempt >= 1`), capped at `maxDelaySeconds`.
     */
    public function nextDelaySeconds(int $attempt): int
    {
        $exponent = max(0, $attempt - 1);
        $raw = (int) round($this->baseDelaySeconds * ($this->multiplier ** $exponent));

        return min($this->maxDelaySeconds, max(0, $raw));
    }

    /**
     * True when another retry is permitted under both policy and optional envelope ceiling.
     */
    public function shouldRetry(int $attempts, ?int $envelopeMaxAttempts = null): bool
    {
        $limit = $envelopeMaxAttempts === null
            ? $this->maxAttempts
            : min($this->maxAttempts, $envelopeMaxAttempts);

        return $attempts < $limit;
    }
}
