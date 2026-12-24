<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Support;

use Closure;
use Componenta\Config\Config;
use Componenta\Config\DependencyDefinitions;
use Componenta\Config\Environment;
use Componenta\DI\Container;
use Componenta\DI\ContainerFactory;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\Internal\ContainerAssembly;
use Componenta\DI\Internal\ResolutionRuntime;
use Pest\Mutate\Support\StreamWrapper;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Symfony\Component\Process\Process;

/** @param array<string, mixed> $sections */
function container(array $sections = [], ?Config $config = null): Container
{
    $value = (new ContainerFactory())->create(
        $config ?? new Config([], new Environment([])),
        new DependencyDefinitions($sections),
    );

    if (!$value->container instanceof Container) {
        throw new RuntimeException('DI factory returned an unsupported container implementation.');
    }

    return $value->container;
}

/**
 * @param array<string, mixed> $sections
 * @return array{Container, ResolutionRuntime}
 */
function assembledContainer(
    array $sections = [],
    ?Config $config = null,
    bool $targetedDiscovery = false,
    ?ResolutionRuntime $runtime = null,
): array {
    $runtime ??= new ResolutionRuntime($targetedDiscovery);
    $value = ContainerAssembly::assembleWithRuntime(
        $config ?? new Config([], new Environment([])),
        new DependencyDefinitions($sections),
        $runtime,
    );

    if (!$value->container instanceof Container) {
        throw new RuntimeException('DI factory returned an unsupported container implementation.');
    }

    return [$value->container, $runtime];
}

/**
 * @template T of object
 * @param class-string<T> $type
 * @return T
 */
function fixtureInstance(mixed $value, string $type): object
{
    Assert::assertInstanceOf($type, $value);
    return $value;
}

function sourceFailure(Closure $attempt): ResolutionException
{
    try {
        $attempt();
    } catch (ResolutionException $failure) {
        return $failure;
    }

    Assert::fail('Expected injection to fail before the target was available.');
}

/**
 * Runs an isolated PHP fixture, including cases with expected engine failures.
 *
 * @return array{code:int,stdout:string,stderr:string}
 */
function runPhpFixture(string ...$arguments): array
{
    // Pest takes a blocking shared lock even when WindowsPipes asks for a non-blocking lock.
    // The child inherits the mutation environment and loads the replacement itself.
    $restore = PHP_OS_FAMILY === 'Windows' && getenv('PEST_MUTATION_TESTING') !== false
        && class_exists(StreamWrapper::class, false);
    if ($restore) {
        StreamWrapper::disable();
    }
    try {
        $process = new Process([PHP_BINARY, '-n', ...$arguments], timeout: 30.0);
        $code = $process->run();

        return ['code' => $code, 'stdout' => $process->getOutput(), 'stderr' => $process->getErrorOutput()];
    } finally {
        if ($restore) {
            StreamWrapper::enable();
        }
    }
}

/** @return array<array-key, mixed> */
function runJsonFixture(string ...$arguments): array
{
    $process = runPhpFixture(...$arguments);
    Assert::assertSame(0, $process['code'], $process['stderr'] . $process['stdout']);
    Assert::assertSame('', $process['stderr']);
    $result = json_decode($process['stdout'], true, flags: JSON_THROW_ON_ERROR);
    Assert::assertIsArray($result);

    return $result;
}

/** @return array<array-key, mixed> */
function runContainerFixture(string $fixture, string ...$arguments): array
{
    $root = dirname(__DIR__, 2);

    return runJsonFixture(
        $root . '/tests/Fixtures/' . $fixture,
        $root . '/vendor/autoload.php',
        $root . '/src',
        ...$arguments,
    );
}
