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

use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\Operation;
use Milpa\Interfaces\Clock;
use Milpa\Jobs\DeadLetterRequeueInterface;
use Milpa\Jobs\InMemoryIdempotencyStore;
use Milpa\Jobs\InMemoryJobStore;
use Milpa\Jobs\JobEnvelope;
use Milpa\Jobs\JobHandlerInterface;
use Milpa\Jobs\JobStoreInterface;
use Milpa\Jobs\JobWorker;
use Milpa\Jobs\Operations\JobsOperations;
use Milpa\Support\FixedClock;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;

final class JobsOperationsTest extends TestCase
{
    public function testCapabilityDeclaresOperationsWithoutResolvingServices(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->expects(self::never())->method('has');
        $container->expects(self::never())->method('get');
        $operations = (new JobsOperations($container))->operations();
        $names = ['jobs:status', 'jobs:work', 'jobs:dlq:list', 'jobs:dlq:retry'];

        self::assertSame($names, array_column($operations, 'name'));
        $manifest = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([JobsOperations::class], $manifest['extra']['milpa']['capability']['operations']);
        foreach ($operations as $operation) {
            self::assertContains($operation->name, $manifest['extra']['milpa']['capability']['unlocks']);
            self::assertSame(['cli', 'tui', 'mcp'], $operation->surfaces);
            self::assertFalse($operation->supportsSurface('http'));
            self::assertTrue($operation->effectCeiling()->isFullyClassified());
        }
    }

    public function testEffectsAndInputsDescribeThePublishedContracts(): void
    {
        [$status, $work, $list, $retry] = (new JobsOperations($this->createStub(ContainerInterface::class)))->operations();

        self::assertFalse($status->mutating);
        self::assertEquals(EffectProfile::readOnly(), $status->effects);
        self::assertFalse($list->mutating);
        self::assertEquals(EffectProfile::readOnly(), $list->effects);
        $this->assertMutation($work, Reversibility::ManualRecovery);
        self::assertNotNull($work->inputSchema);
        self::assertSame('integer', $work->inputSchema['properties']['max']['type']);
        self::assertSame(1, $work->inputSchema['properties']['max']['minimum']);
        self::assertSame(500, $work->inputSchema['properties']['max']['maximum']);
        self::assertSame(20, $work->inputSchema['properties']['max']['default']);
        self::assertSame('job_id', $retry->namedTarget);
        self::assertNotNull($retry->inputSchema);
        self::assertSame(['job_id'], $retry->inputSchema['required']);
        self::assertSame('string', $retry->inputSchema['properties']['job_id']['type']);
        $this->assertMutation($retry, Reversibility::ManualRecovery);
    }

    public function testMissingAndMisconfiguredServicesNameTheRequiredContract(): void
    {
        foreach (['jobs:status', 'jobs:dlq:list', 'jobs:dlq:retry'] as $name) {
            $this->assertMissing(JobStoreInterface::class, $this->runOperation($name, [], ['job_id' => 'target']));
        }
        $this->assertMissing(JobWorker::class, $this->runOperation('jobs:work'));
        $this->assertMissing(JobStoreInterface::class, $this->runOperation('jobs:status', [JobStoreInterface::class => new \stdClass()]));
        $this->assertMissing(JobWorker::class, $this->runOperation('jobs:work', [JobWorker::class => new \stdClass()]));
    }

    public function testStatusAndDeadLetterListOnlyExposeQueueMetadata(): void
    {
        $store = new InMemoryJobStore();
        $services = [JobStoreInterface::class => $store];
        self::assertSame(['ok' => true, 'pending' => 0, 'deadLetters' => 0], $this->runOperation('jobs:status', $services));
        self::assertSame(['ok' => true, 'deadLetters' => []], $this->runOperation('jobs:dlq:list', $services));

        $store->enqueue(JobEnvelope::create('next', [], 'next'));
        $job = JobEnvelope::create('mail', ['token' => 'private'], 'private-key', id: 'failed')->withAttempt(3, 333, 'private trace');
        $store->deadLetter($job, 'timeout', 80);
        self::assertSame(['ok' => true, 'pending' => 1, 'deadLetters' => 1], $this->runOperation('jobs:status', $services));
        self::assertSame(['ok' => true, 'deadLetters' => [[
            'jobId' => 'failed',
            'type' => 'mail',
            'attempts' => 3,
            'reason' => 'timeout',
            'failedAt' => 80,
        ]]], $this->runOperation('jobs:dlq:list', $services));
        self::assertSame($job, $store->deadLetters()[0]->job);
    }

    public function testWorkCountsEveryOutcomeAndUsesTheInjectedClock(): void
    {
        $store = new InMemoryJobStore();
        $handler = $this->createMock(JobHandlerInterface::class);
        $handler->expects(self::once())->method('handle');
        $failing = $this->createStub(JobHandlerInterface::class);
        $failing->method('handle')->willThrowException(new \RuntimeException('retry'));
        $worker = new JobWorker($store, new InMemoryIdempotencyStore(), ['ok' => $handler, 'fail' => $failing]);
        $services = [JobWorker::class => $worker, Clock::class => new FixedClock('@100')];
        $store->enqueue(JobEnvelope::create('ok', [], 'once', now: 99));
        $store->enqueue(JobEnvelope::create('ok', [], 'once', now: 99));
        $store->enqueue(JobEnvelope::create('fail', [], 'retry', now: 99));
        $store->enqueue(JobEnvelope::create('unknown', [], 'poison', now: 99));
        $store->enqueue(JobEnvelope::create('ok', [], 'future', now: 101));

        self::assertSame([
            'ok' => true,
            'processed' => 4,
            'counts' => ['processed' => 1, 'deduplicated' => 1, 'retried' => 1, 'dead_lettered' => 1],
        ], $this->runOperation('jobs:work', $services, ['max' => 500]));
        self::assertSame(100, $store->deadLetters()[0]->failedAt);
        self::assertSame(2, $store->pendingCount());
        self::assertSame(0, $this->runOperation('jobs:work', $services)['processed']);
    }

    public function testOneWorkCallHonorsDefaultAndExplicitLimitsWithoutAClock(): void
    {
        $store = new InMemoryJobStore();
        $worker = new JobWorker($store, new InMemoryIdempotencyStore(), ['ok' => $this->createStub(JobHandlerInterface::class)]);
        for ($i = 0; $i < 22; ++$i) {
            $store->enqueue(JobEnvelope::create('ok', [], 'job-' . $i, now: 1));
        }
        $services = [JobWorker::class => $worker];
        self::assertSame(20, $this->runOperation('jobs:work', $services)['processed']);
        self::assertSame(1, $this->runOperation('jobs:work', $services, ['max' => 1])['processed']);
        self::assertSame(1, $store->pendingCount());
    }

    public function testRetryMovesOneDeadLetterAndReportsMissingOrUnsupportedJobs(): void
    {
        $store = new InMemoryJobStore();
        $job = JobEnvelope::create('mail', [], 'receipt', now: 1, id: 'target');
        $store->deadLetter($job->withAttempt(3, 300, 'failed'), 'timeout', 80);
        $services = [JobStoreInterface::class => $store, Clock::class => new FixedClock('@100')];
        $input = ['job_id' => 'target'];
        $unsupported = [JobStoreInterface::class => $this->createStub(JobStoreInterface::class)];
        $this->assertMissing(DeadLetterRequeueInterface::class, $this->runOperation('jobs:dlq:retry', $unsupported, $input));

        self::assertSame(['ok' => true, 'jobId' => 'target'], $this->runOperation('jobs:dlq:retry', $services, $input));
        self::assertSame([], $store->deadLetters());
        self::assertNull($store->reserve(99));
        self::assertEquals($job->withAttempt(1, 100), $store->reserve(100));
        $store->ack('target');
        $repeat = $this->runOperation('jobs:dlq:retry', $services, $input);
        self::assertFalse($repeat['ok']);
        self::assertStringContainsString('job_id', $repeat['error']);
        self::assertSame(0, $store->pendingCount());
    }

    public function testInvalidInputsCannotStartWorkOrRetryAJob(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->expects(self::never())->method('has');
        $container->expects(self::never())->method('get');
        foreach ([0, -1, 501, '1', 2.5, false, null, []] as $max) {
            $result = $this->invoke($container, 'jobs:work', ['max' => $max]);
            self::assertFalse($result['ok']);
            self::assertStringContainsString('max', $result['error']);
        }
        foreach ([[], ['job_id' => ''], ['job_id' => '  '], ['job_id' => 1], ['job_id' => null]] as $input) {
            $result = $this->invoke($container, 'jobs:dlq:retry', $input);
            self::assertFalse($result['ok']);
            self::assertStringContainsString('job_id', $result['error']);
        }
    }

    public function testAMisconfiguredClockDoesNotProcessOrRequeueJobs(): void
    {
        $store = new InMemoryJobStore();
        $store->deadLetter(JobEnvelope::create('mail', [], 'receipt', id: 'target'), 'failed', 1);
        $store->enqueue(JobEnvelope::create('mail', [], 'next', now: 1));
        $services = [
            JobStoreInterface::class => $store,
            JobWorker::class => new JobWorker($store, new InMemoryIdempotencyStore(), []),
            Clock::class => new \stdClass(),
        ];
        $this->assertMissing(Clock::class, $this->runOperation('jobs:work', $services));
        $this->assertMissing(Clock::class, $this->runOperation('jobs:dlq:retry', $services, ['job_id' => 'target']));
        self::assertSame(1, $store->pendingCount());
        self::assertCount(1, $store->deadLetters());
    }

    public function testContainerFailuresNameTheUnavailableServiceWithoutLeakingDetails(): void
    {
        $failure = new class ('private details') extends \RuntimeException implements ContainerExceptionInterface {};
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturn(true);
        $container->method('get')->willReturnCallback(static fn (string $id): object => $id === JobStoreInterface::class
            ? new InMemoryJobStore()
            : throw $failure);
        $result = $this->invoke($container, 'jobs:work');
        $this->assertMissing(JobWorker::class, $result);
        self::assertStringNotContainsString('private details', $result['error']);
        $this->assertMissing(Clock::class, $this->invoke($container, 'jobs:dlq:retry', ['job_id' => 'target']));
    }

    /** @param array<string, mixed> $result */
    private function assertMissing(string $contract, array $result): void
    {
        self::assertFalse($result['ok']);
        self::assertStringContainsString($contract, $result['error']);
    }

    /**
     * @param array<string, object> $services
     * @param array<string, mixed>  $input
     *
     * @return array<string, mixed>
     */
    private function runOperation(string $name, array $services = [], array $input = []): array
    {
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturnCallback(static fn (string $id): bool => isset($services[$id]));
        $container->method('get')->willReturnCallback(static fn (string $id): object => $services[$id]);

        return $this->invoke($container, $name, $input);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function invoke(ContainerInterface $container, string $name, array $input = []): array
    {
        foreach ((new JobsOperations($container))->operations() as $operation) {
            if ($operation->name === $name) {
                self::assertIsCallable($operation->handler);

                return ($operation->handler)($input);
            }
        }

        self::fail('Unknown operation ' . $name);
    }

    private function assertMutation(Operation $operation, Reversibility $reversibility): void
    {
        self::assertTrue($operation->mutating);
        self::assertSame([$operation->name], $operation->scopes);
        self::assertNotNull($operation->effects);
        self::assertSame(Mutation::Persistent, $operation->effects->mutation);
        self::assertSame(Externality::None, $operation->effects->externality);
        self::assertSame($reversibility, $operation->effects->reversibility);
        self::assertSame(Authority::Privileged, $operation->effects->authority);
        self::assertSame(Subject::Data, $operation->effects->subject);
    }
}
