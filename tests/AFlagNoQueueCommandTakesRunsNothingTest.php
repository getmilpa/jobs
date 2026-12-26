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

use Milpa\Command\Operation;
use Milpa\Console\CliRunner;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Jobs\InMemoryJobStore;
use Milpa\Jobs\JobEnvelope;
use Milpa\Jobs\JobStoreInterface;
use Milpa\Jobs\Operations\JobsOperations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * `coa jobs:status --type=mail` counted every job and said nothing: with no input schema a flag reached a handler that
 * reads none, and the answer to another question looked like the answer to this one.
 */
final class AFlagNoQueueCommandTakesRunsNothingTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function slips(): iterable
    {
        foreach (['jobs:status', 'jobs:dlq:list'] as $command) {
            foreach (['--type=mail', '--max=1', '--job_id=job_42', '--dry-run', '--pending'] as $flag) {
                yield $command . ' ' . $flag => [$command, $flag];
            }
        }
    }

    #[DataProvider('slips')]
    public function testAFlagItDoesNotTakeIsRefusedBeforeTheStoreIsAsked(string $command, string $flag): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->expects(self::never())->method('has');
        $container->expects(self::never())->method('get');
        [$exit, $said] = $this->terminal($container, $command, [$flag]);

        self::assertSame(1, $exit, $said);
        self::assertStringContainsString("unknown field '" . explode('=', ltrim($flag, '-'))[0] . "'", $said);
    }

    /** The control: the same commands without the flag answer, so what stopped the others was the flag. */
    public function testTheSameCommandsWithoutTheFlagAnswer(): void
    {
        $store = new InMemoryJobStore();
        $store->deadLetter(JobEnvelope::create('mail', [], 'key', id: 'job_42'), 'timeout', 80);
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')->willReturnCallback(static fn (string $id): bool => $id === JobStoreInterface::class);
        $container->method('get')->willReturn($store);
        foreach (['jobs:status' => 'deadLetters', 'jobs:dlq:list' => 'job_42'] as $command => $answer) {
            [$exit, $said] = $this->terminal($container, $command, []);

            self::assertSame(0, $exit, $said);
            self::assertStringContainsString($answer, $said);
        }
    }

    /** No operation of this package leaves its input undeclared: the next one is held to it as well. */
    public function testEveryOperationClosesItsInput(): void
    {
        foreach ((new JobsOperations($this->createStub(ContainerInterface::class)))->operations() as $operation) {
            self::assertSame('object', $operation->inputSchema['type'] ?? null, $operation->name);
            self::assertFalse($operation->inputSchema['additionalProperties'] ?? null, $operation->name);
        }
    }

    /**
     * One terminal call through the family's CLI runner.
     *
     * @param list<string> $argv
     *
     * @return array{0: int, 1: string} the exit code, and what was printed
     */
    private function terminal(ContainerInterface $container, string $command, array $argv): array
    {
        $said = '';
        $named = array_filter((new JobsOperations($container))->operations(), static fn (Operation $one): bool => $one->name === $command);
        $operation = array_shift($named);
        self::assertNotNull($operation);
        $exit = (new CliRunner())->run(
            $operation,
            $argv,
            $this->createStub(DIContainerInterface::class),
            static function (string $line) use (&$said): void {
                $said .= $line . "\n";
            },
        );

        return [$exit, $said];
    }
}
