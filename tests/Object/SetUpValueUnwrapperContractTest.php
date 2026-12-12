<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Object\SetUpValueUnwrapperContract;

use Closure;
use Componenta\Config\Config;
use Componenta\Config\ConfigEntry;
use Componenta\Config\ConfigPath;
use Componenta\Config\ContainerEntry;
use Componenta\Config\ContainerValue;
use Componenta\Config\Environment;
use Componenta\Config\EnvironmentEntry;
use Componenta\Config\Exception\ConfigException;
use Componenta\Config\Exception\InvalidConfigValueException;
use Componenta\Config\LazyValue;
use Componenta\DI\Attribute\Config as ConfigDescriptor;
use Componenta\DI\Attribute\Env as EnvDescriptor;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\Resolver\Entry\SetUp\ConfigUnwrapper;
use Componenta\DI\Resolver\Entry\SetUp\ContainerValueUnwrapper;
use Componenta\DI\Resolver\Entry\SetUp\EnvUnwrapper;
use Componenta\DI\Tests\Support\ContainerBuilder;
use LogicException;
use Psr\Container\ContainerInterface;
use ReflectionFunction;
use stdClass;

use function Componenta\DI\Tests\Support\fixtureInstance;

test('setup value unwrapping resolves each supported descriptor in its own context', function (object $descriptor, mixed $expected): void {
    $container = (new ContainerBuilder(new Config(['setting' => 'configured'], new Environment(['VALUE' => 'environment']))))
        ->addService('service', 'container')
        ->build();
    $unwrapper = new ContainerValueUnwrapper(fixtureInstance($container->get(ContainerValue::class), ContainerValue::class));

    expect($unwrapper->supports($descriptor))->toBeTrue()
        ->and($unwrapper->unwrap($descriptor, 'argument'))->toBe($expected);
})->with([
    [new ContainerEntry('service'), 'container'],
    [new ConfigEntry('setting'), 'configured'],
    [new EnvironmentEntry('VALUE'), 'environment'],
    [new LazyValue(static function (ContainerValue $context): string {
        $service = $context->get('service');
        if (!is_string($service)) {
            throw new \LogicException('Expected a string fixture service.');
        }
        return $service . ':' . $context->config->string('setting');
    }), 'container:configured'],
]);

test('setup value unwrapping leaves unsupported values unchanged', function (mixed $value): void {
    $container = (new ContainerBuilder())->build();
    $unwrapper = new ContainerValueUnwrapper(fixtureInstance($container->get(ContainerValue::class), ContainerValue::class));

    expect($unwrapper->supports($value))->toBeFalse()
        ->and($unwrapper->unwrap($value, 'argument'))->toBe($value);
})->with([null, 'literal', 7, [['nested' => 'data']], new stdClass()]);

test('standalone setup descriptors preserve their contracts when configuration has the wrong type', function (): void {
    $id = 'COMPONENTA_DI_TEST_SETUP_VALUE';
    $wrongConfig = (object) ['environment' => new Environment([$id => 'fixture environment value'])];
    $container = new class ($wrongConfig) implements ContainerInterface {
        public function __construct(private readonly object $config) {}

        public function get(string $id): object
        {
            if (!$this->has($id)) {
                throw new LogicException('Expected the setup configuration lookup.');
            }
            return $this->config;
        }

        public function has(string $id): bool
        {
            return $id === Config::class;
        }
    };
    $config = new ConfigUnwrapper($container);
    $environment = new EnvUnwrapper($container);

    expect(fn() => $config->unwrap(new ConfigDescriptor('setting'), 'argument'))
        ->toThrow(ResolutionException::class, 'Container entry')
        ->and($environment->unwrap(new EnvDescriptor($id, 'explicit default'), 'argument'))->toBe('explicit default')
        ->and(fn() => $environment->unwrap(new EnvDescriptor($id), 'argument'))
        ->toThrow(ResolutionException::class, 'configuration is unavailable');
});

test('setup environment descriptors convert according to the declared parameter type', function (Closure $signature, mixed $raw, mixed $expected): void {
    $container = (new ContainerBuilder(new Config([], new Environment([]))))->build();
    $unwrapper = new ContainerValueUnwrapper(fixtureInstance($container->get(ContainerValue::class), ContainerValue::class));
    $parameter = (new ReflectionFunction($signature))->getParameters()[0];

    expect($unwrapper->unwrap(new EnvironmentEntry('MISSING', $raw), 'value', $parameter))->toBe($expected);
})->with([
    'integer to string' => [static fn(string $value): string => $value, 7, '7'],
    'string to nullable integer' => [static fn(?int $value): ?int => $value, '7', 7],
    'string to float' => [static fn(float $value): float => $value, '1.25', 1.25],
    'string to boolean' => [static fn(bool $value): bool => $value, 'no', false],
    'comma-separated array' => [static fn(array $value): array => $value, 'a,b', ['a', 'b']],
    'comma-separated variadic values' => [static fn(string ...$value): array => $value, 'a,b', ['a', 'b']],
    'null stays null' => [static fn(?int $value): ?int => $value, null, null],
    'union stays unresolved' => [static fn(int|string $value): int|string => $value, '7', '7'],
    'mixed stays unchanged' => [static fn(mixed $value): mixed => $value, ['a' => 1], ['a' => 1]],
]);

test('typed array defaults resolve nested descriptors in isolation while mixed defaults stay raw', function (): void {
    $config = new Config(['mode' => 'outer'], new Environment(['REGION' => 'west']));
    $container = (new ContainerBuilder($config))->build();
    $unwrapper = new ContainerValueUnwrapper(fixtureInstance($container->get(ContainerValue::class), ContainerValue::class));
    $defaults = ['region' => new EnvironmentEntry('REGION'), 'mode' => new ConfigEntry('mode', 'local')];
    $entry = new EnvironmentEntry('OPTIONS', $defaults);
    [$options, $raw] = (new ReflectionFunction(static fn(array $options, mixed $raw): array => [$options, $raw]))->getParameters();

    expect($unwrapper->unwrap($entry, 'options', $options))->toBe(['region' => 'west', 'mode' => 'local'])
        ->and($unwrapper->unwrap($entry, 'raw', $raw))->toBe($defaults);
});

test('setup distinguishes an absent environment key from an invalid typed value', function (): void {
    $container = (new ContainerBuilder(new Config([], new Environment(['PORT' => 'bad']))))->build();
    $unwrapper = new ContainerValueUnwrapper(fixtureInstance($container->get(ContainerValue::class), ContainerValue::class));
    $port = (new ReflectionFunction(static fn(int $port): int => $port))->getParameters()[0];

    expect(fn() => $unwrapper->unwrap(new EnvironmentEntry(new ConfigPath('db.port')), 'port', $port))
        ->toThrow(ConfigException::class, "Configuration key 'DB_PORT' is missing")
        ->and(fn() => $unwrapper->unwrap(new EnvironmentEntry('PORT', '8080'), 'port', $port))
        ->toThrow(InvalidConfigValueException::class, "Cannot convert configuration key 'value' to int (got string)");
});
