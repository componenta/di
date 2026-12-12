<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Object\SetUpEnvironmentContract;

use Componenta\Config\Config;
use Componenta\Config\DependencyDefinitions;
use Componenta\Config\Environment;
use Componenta\Config\EnvironmentEntry;
use Componenta\DI\Attribute\Env;
use Componenta\DI\Attribute\SetUp;
use Componenta\DI\Container;
use Componenta\DI\ContainerFactory;
use PHPUnit\Framework\Assert;

use function Componenta\DI\Tests\Support\container;
use function Componenta\DI\Tests\Support\fixtureInstance;

#[SetUp('configure', [
    'port' => new Env('PORT'),
    'runtimePort' => new EnvironmentEntry('RUNTIME_PORT'),
    'debug' => new Env('DEBUG'),
    'runtimeDebug' => new EnvironmentEntry('RUNTIME_DEBUG'),
    'sameKeyPort' => new EnvironmentEntry('PORT'),
    'sameKeyDebug' => new EnvironmentEntry('DEBUG'),
])]
final class SetUpEnvironmentTarget
{
    public int $port = 0;
    public int $runtimePort = 0;
    public bool $debug;
    public bool $runtimeDebug;
    public int $sameKeyPort;
    public bool $sameKeyDebug;

    public function configure(
        int $port,
        int $runtimePort,
        bool $debug,
        bool $runtimeDebug,
        int $sameKeyPort,
        bool $sameKeyDebug,
    ): void {
        $this->port = $port;
        $this->runtimePort = $runtimePort;
        $this->debug = $debug;
        $this->runtimeDebug = $runtimeDebug;
        $this->sameKeyPort = $sameKeyPort;
        $this->sameKeyDebug = $sameKeyDebug;
    }
}

test('SetUp resolves typed environment descriptors through the public runtime factory', function (
    string $port,
    string $debug,
    int $expectedPort,
    bool $expectedDebug,
    string $runtimePort,
    string $runtimeDebug,
    int $expectedRuntimePort,
    bool $expectedRuntimeDebug,
): void {
    $environment = new Environment([
        'PORT' => $port,
        'DEBUG' => $debug,
        'RUNTIME_PORT' => $runtimePort,
        'RUNTIME_DEBUG' => $runtimeDebug,
    ]);
    $config = new Config([], $environment);
    $container = (new ContainerFactory())->create(
        $config,
        new DependencyDefinitions([]),
    )->container;

    if (!$container instanceof Container) {
        throw new \RuntimeException('ContainerFactory returned an unsupported container implementation.');
    }

    $entry = $container->make(SetUpEnvironmentTarget::class);
    Assert::assertInstanceOf(SetUpEnvironmentTarget::class, $entry);

    expect($entry->port)->toBe($expectedPort)
        ->and($entry->runtimePort)->toBe($expectedRuntimePort)
        ->and($entry->debug)->toBe($expectedDebug)
        ->and($entry->runtimeDebug)->toBe($expectedRuntimeDebug)
        ->and($entry->sameKeyPort)->toBe($expectedPort)
        ->and($entry->sameKeyDebug)->toBe($expectedDebug)
        ->and($container->get(Config::class))->toBe($config)
        ->and($container->get(Environment::class))->toBe($environment);
})->with([
    'enabled' => ['9001', 'yes', 9001, true, '9090', 'no', 9090, false],
    'disabled' => ['9090', 'no', 9090, false, '9001', 'yes', 9001, true],
]);

#[SetUp('configure', [
    'port' => new EnvironmentEntry('PORT', new EnvironmentEntry('FALLBACK_PORT')),
    'ids' => new EnvironmentEntry('IDS', null),
])]
final class SetUpEnvironmentDefaults
{
    public ?int $port;
    /** @var array<array-key, ?int> */
    public array $ids;

    public function configure(?int $port, ?int ...$ids): void
    {
        $this->port = $port;
        $this->ids = $ids;
    }
}

test('SetUp distinguishes a missing environment entry from a stored null and expands nullable variadics', function (): void {
    $missing = container(config: new Config([], new Environment(['FALLBACK_PORT' => '8080'])));
    $present = container(config: new Config([], new Environment(['PORT' => null, 'IDS' => [4, 7]])));

    $first = fixtureInstance($missing->make(SetUpEnvironmentDefaults::class), SetUpEnvironmentDefaults::class);
    $second = fixtureInstance($present->make(SetUpEnvironmentDefaults::class), SetUpEnvironmentDefaults::class);

    expect($first->port)->toBe(8080)
        ->and($first->ids)->toBe([])
        ->and($second->port)->toBeNull()
        ->and($second->ids)->toBe([4, 7]);
});
