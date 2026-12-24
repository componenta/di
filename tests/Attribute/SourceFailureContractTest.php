<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Attribute\SourceFailureContract;

use Closure;
use Componenta\Config\Config;
use Componenta\Config\Environment;
use Componenta\Config\Exception\InvalidConfigValueException;
use Componenta\DI\Attribute\Composition\AttributeDefinition;
use Componenta\DI\Attribute\Composition\Capability\ValueProvider;
use Componenta\DI\Attribute\EntryId;
use Componenta\DI\Attribute\Env;
use Componenta\DI\Container;
use Componenta\DI\Exception\NotFoundException;
use Componenta\DI\Resolver\Attribute\Handler\EntryIdHandler;
use Componenta\DI\Resolver\Attribute\Handler\EnvHandler;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Componenta\DI\Tests\Support\ForeignNotFoundException;
use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;

use function Componenta\DI\Tests\Support\fixtureInstance;
use function Componenta\DI\Tests\Support\sourceFailure;

const TARGETS = ['parameter' => false, 'property' => true];

final class ConfigSource implements ContainerInterface
{
    public function __construct(public Config $config) {}

    public function has(string $id): bool
    {
        return $id === Config::class;
    }

    public function get(string $id): Config
    {
        return $this->has($id) ? $this->config : throw NotFoundException::forService($id);
    }
}

function environmentContainer(ConfigSource $source): Container
{
    return (new ContainerBuilder())
        ->replaceAttributeDefinitions()
        ->addAttributeDefinition(new AttributeDefinition(Env::class, new EnvHandler($source), [ValueProvider::class]))
        ->build();
}

test('missing Env identifies the parameter and retries the same call with the corrected source', function (): void {
    $source = new ConfigSource(new Config([], new Environment([])));
    $container = environmentContainer($source);
    $entered = false;
    $connect = static function (string $host, #[Env] int $dbPort = 80) use (&$entered): string {
        $entered = true;
        return $host . ':' . $dbPort;
    };

    $error = sourceFailure(static fn() => $container->call($connect, ['host' => 'db']));
    expect($error->getMessage())->toContain('Environment variable "DB_PORT" is not defined')
        ->and($error->parameter?->name)->toBe('dbPort')
        ->and($error->parameterPosition)->toBe(1)
        ->and($error->parameterType)->toBe('int')
        ->and($error->parameterContext)->toBe('Closure')
        ->and($error->providedParameterTypes)->toBe(['host' => 'string'])
        ->and($error->resolvedParameterTypes)->toBe([0 => 'string']);

    expect($entered)->toBeFalse();
    $source->config = new Config([], new Environment(['DB_PORT' => '5432']));
    expect($container->call($connect, ['host' => 'db']))->toBe('db:5432');
});

class ConnectionSettings
{
    #[Env('DB_PORT')]
    public int $port;
}

final class ChildSettings extends ConnectionSettings {}

test('missing Env identifies the declaring property and get publishes only the repaired settings', function (): void {
    $source = new ConfigSource(new Config([], new Environment([])));
    $container = environmentContainer($source);

    $error = sourceFailure(static fn() => $container->get(ChildSettings::class));
    expect($error->getMessage())->toContain('Environment variable "DB_PORT" is not defined')
        ->and($error->property?->name)->toBe('port')
        ->and($error->propertyClass)->toBe(ConnectionSettings::class)
        ->and($error->propertyType)->toBe('int');

    $source->config = new Config([], new Environment(['DB_PORT' => '5432']));
    $settings = fixtureInstance($container->get(ChildSettings::class), ChildSettings::class);
    expect($settings->port)->toBe(5432)
        ->and($container->get(ChildSettings::class))->toBe($settings);
});

final readonly class ConnectionArguments
{
    public function __construct(#[Env('DB_PORT', default: 80)] public int $port) {}
}

test('invalid Env preserves the conversion error and retries after correction', function (bool $property): void {
    $class = $property ? ChildSettings::class : ConnectionArguments::class;
    $source = new ConfigSource(new Config([], new Environment(['DB_PORT' => 'private-invalid'])));
    $container = environmentContainer($source);

    $error = sourceFailure(static fn() => $container->make($class));
    $cause = $error->getPrevious();
    Assert::assertInstanceOf(InvalidConfigValueException::class, $cause);
    expect($cause->key)->toBe('DB_PORT')
        ->and($cause->expectedType)->toBe('int')
        ->and($cause->actualType)->toBe('string')
        ->and($error->getMessage())->not->toContain('private-invalid');
    if (!$property) {
        expect($error->parameterName)->toBe('port')
            ->and($error->parameterContext)->toBe(ConnectionArguments::class . '::__construct()');
    } else {
        expect($error->propertyName)->toBe('port')
            ->and($error->propertyClass)->toBe(ConnectionSettings::class);
    }

    $source->config = new Config([], new Environment(['DB_PORT' => '0']));
    $settings = fixtureInstance($container->make($class), $class);
    expect($settings->port)->toBe(0);
})->with(TARGETS);

final class DatabaseSettings extends ConnectionSettings
{
    public function __construct(#[Env] public readonly string $dbHost) {}
}

test('standard Env injection uses the corrected snapshot only in the rebuilt container', function (): void {
    $original = (new ContainerBuilder())->build();
    $error = sourceFailure(static fn() => $original->make(DatabaseSettings::class));
    expect($error->parameterName)->toBe('dbHost')
        ->and($error->parameterContext)->toBe(DatabaseSettings::class . '::__construct()')
        ->and($error->getMessage())->toContain('DB_HOST');

    $corrected = new Config([], new Environment(['DB_HOST' => 'primary', 'DB_PORT' => '5432']));
    $rebuilt = (new ContainerBuilder($corrected))->build();
    $settings = fixtureInstance($rebuilt->make(DatabaseSettings::class), DatabaseSettings::class);
    expect($settings->dbHost)->toBe('primary')
        ->and($settings->port)->toBe(5432);

    $error = sourceFailure(static fn() => $original->make(DatabaseSettings::class, ['dbHost' => 'provided']));
    expect($error->propertyClass)->toBe(ConnectionSettings::class)
        ->and($error->propertyName)->toBe('port')
        ->and($error->getMessage())->toContain('DB_PORT');
});

final readonly class EntryArgument
{
    public function __construct(#[EntryId('storage.primary')] public object $storage) {}
}

final class EntryProperty
{
    #[EntryId('storage.primary')]
    public object $storage;
}

test('get reports the requested alias and retries a missing EntryId without sharing a partial result', function (bool $property): void {
    $class = $property ? EntryProperty::class : EntryArgument::class;
    $container = (new ContainerBuilder())->addAlias('client', $class)->build();
    expect($container->has('client'))->toBeTrue();

    $error = sourceFailure(static fn() => $container->get('client'));
    $cause = $error->getPrevious();
    Assert::assertInstanceOf(NotFoundException::class, $cause);
    expect($error->serviceId)->toBe('client')
        ->and($cause->id)->toBe('storage.primary');

    $storage = new \stdClass();
    $container->set('storage.primary', $storage);
    $client = fixtureInstance($container->get('client'), $class);
    expect($client->storage)->toBe($storage)
        ->and($container->get($class))->toBe($client);
})->with(TARGETS);

test('make preserves the EntryId factory failure and retries with the replacement entry', function (bool $property): void {
    $class = $property ? EntryProperty::class : EntryArgument::class;
    $cause = new \RuntimeException('storage offline');
    $container = (new ContainerBuilder())
        ->addFactory('storage.primary', static fn(): never => throw $cause)
        ->build();

    $error = sourceFailure(static fn() => $container->make($class));
    expect($error->serviceId)->toBe('storage.primary')
        ->and($error->getPrevious())->toBe($cause);

    $storage = new \stdClass();
    $container->set('storage.primary', $storage);
    $client = fixtureInstance($container->make($class), $class);
    expect($client->storage)->toBe($storage);
})->with(TARGETS);

final class StorageSource implements ContainerInterface
{
    public ?object $storage = null;

    public function __construct(public readonly ForeignNotFoundException $missing) {}

    public function has(string $id): bool
    {
        return $id === 'storage.primary' && $this->storage !== null;
    }

    public function get(string $id): object
    {
        return $id === 'storage.primary' && $this->storage !== null ? $this->storage : throw $this->missing;
    }
}

function storageReader(Container $container, bool $property): Closure
{
    $read = static fn(#[EntryId('storage.primary')] object $storage): object => $storage;
    return $property
        ? static fn(): object => fixtureInstance($container->make(EntryProperty::class), EntryProperty::class)->storage
        : static fn(): mixed => $container->call($read);
}

test('a foreign EntryId lookup failure identifies the target and retains the original cause', function (bool $property): void {
    $source = new StorageSource(new ForeignNotFoundException('storage.primary'));
    $container = (new ContainerBuilder())
        ->replaceAttributeDefinitions()
        ->addAttributeDefinition(new AttributeDefinition(EntryId::class, new EntryIdHandler($source), [ValueProvider::class]))
        ->build();
    $resolve = storageReader($container, $property);

    $error = sourceFailure($resolve);
    expect($error->getPrevious())->toBe($source->missing);
    if ($property) {
        expect($error->propertyName)->toBe('storage')
            ->and($error->propertyClass)->toBe(EntryProperty::class);
    } else {
        expect($error->parameterName)->toBe('storage')
            ->and($error->parameterContext)->toBe('Closure');
    }

    $source->storage = new \stdClass();
    expect($resolve())->toBe($source->storage);
})->with(TARGETS);

test('an incompatible EntryId identifies the failed target and can be replaced on the same container', function (bool $property): void {
    $container = (new ContainerBuilder())->addService('storage.primary', 'wrong type')->build();
    $resolve = storageReader($container, $property);
    $error = sourceFailure($resolve);

    if ($property) {
        expect($error->propertyClass)->toBe(EntryProperty::class)
            ->and($error->propertyName)->toBe('storage')
            ->and($error->propertyType)->toBe('object')
            ->and($error->getPrevious())->toBeInstanceOf(\TypeError::class);
    } else {
        expect($error->parameterName)->toBe('storage')
            ->and($error->parameterType)->toBe('object')
            ->and($error->parameterContext)->toBe('Closure')
            ->and($error->getMessage())->toContain('does not satisfy the declared type');
    }

    $storage = new \stdClass();
    $container->set('storage.primary', $storage);
    expect($resolve())->toBe($storage);
})->with(TARGETS);
