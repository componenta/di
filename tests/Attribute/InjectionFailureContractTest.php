<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Attribute\InjectionFailureContract;

use Componenta\Caster\CasterProvider;
use Componenta\Caster\CasterProviderInterface;
use Componenta\Caster\Scalar\Boolean;
use Componenta\Caster\Scalar\Integer;
use Componenta\Caster\Scalar\Str;
use Componenta\Config\Config;
use Componenta\Config\ConfigPath;
use Componenta\Config\Environment;
use Componenta\Config\Exception\ConfigException;
use Componenta\DI\Attribute\Cast;
use Componenta\DI\Attribute\Composition\AttributeDefinition;
use Componenta\DI\Attribute\Composition\Capability\ValueProvider;
use Componenta\DI\Attribute\Config as ConfigAttribute;
use Componenta\DI\Attribute\Inject;
use Componenta\DI\Attribute\Transform;
use Componenta\DI\Container;
use Componenta\DI\Exception\NotFoundException;
use Componenta\DI\Resolver\Attribute\Handler\ConfigHandler;
use Componenta\DI\Resolver\Attribute\Handler\InjectHandler;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Componenta\DI\Tests\Support\ForeignNotFoundException;
use LogicException;
use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionProperty;
use ReflectionType;

use function Componenta\DI\Tests\Support\fixtureInstance;
use function Componenta\DI\Tests\Support\sourceFailure;

const TARGETS = ['parameter' => false, 'property' => true];

final class ServiceSource implements ContainerInterface
{
    public ?\Throwable $failure = null;

    public function __construct(private readonly string $id, public object $entry) {}

    public function has(string $id): bool
    {
        return $this->id === $id && !$this->failure instanceof ForeignNotFoundException;
    }

    public function get(string $id): object
    {
        if ($id !== $this->id) {
            throw NotFoundException::forService($id);
        }
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->entry;
    }
}

function configContainer(ServiceSource $source): Container
{
    return (new ContainerBuilder())
        ->replaceAttributeDefinitions()
        ->addAttributeDefinition(new AttributeDefinition(ConfigAttribute::class, new ConfigHandler($source), [ValueProvider::class]))
        ->build();
}

final class Settings
{
    #[ConfigAttribute('retries', default: 3)]
    public int $limit;
}

test('Config rejects a malformed provider before applying a default and reads the repaired provider', function (bool $property): void {
    $source = new ServiceSource(Config::class, new \stdClass());
    $container = configContainer($source);
    $read = static fn(#[ConfigAttribute('retries', default: 3)] int $limit): int => $limit;
    $resolve = $property
        ? static fn(): int => fixtureInstance($container->make(Settings::class), Settings::class)->limit
        : static fn(): mixed => $container->call($read);

    $error = sourceFailure($resolve);
    $cause = $error->getPrevious();
    Assert::assertInstanceOf(LogicException::class, $cause);
    expect($cause->getMessage())->toContain(Config::class);
    if ($property) {
        expect($error->propertyClass)->toBe(Settings::class)
            ->and($error->propertyName)->toBe('limit')
            ->and($error->propertyType)->toBe('int');
    } else {
        expect($error->parameterContext)->toBe('Closure')
            ->and($error->parameterName)->toBe('limit')
            ->and($error->parameterType)->toBe('int');
    }

    $source->entry = new Config(['retries' => 0], new Environment([]));
    expect($resolve())->toBe(0);
    $source->entry = new Config([], new Environment([]));
    expect($resolve())->toBe(3);
})->with(TARGETS);

final class Client
{
    #[ConfigAttribute(new ConfigPath('db.port'))]
    public int $port;

    public function __construct(#[ConfigAttribute(new ConfigPath('db.host'))] public readonly string $host) {}
}

test('Config retries missing paths without sharing a client built from an incomplete snapshot', function (): void {
    $source = new ServiceSource(Config::class, new Config(['db.host' => 'literal'], new Environment([])));
    $container = configContainer($source);
    $get = static fn(): Client => fixtureInstance($container->get(Client::class), Client::class);

    $failure = sourceFailure($get);
    $cause = $failure->getPrevious();
    Assert::assertInstanceOf(ConfigException::class, $cause);
    expect($cause->key)->toBe('db.host')
        ->and($failure->parameterName)->toBe('host')
        ->and($failure->parameterContext)->toBe(Client::class . '::__construct()');

    $source->entry = new Config(['db' => ['host' => 'stale']], new Environment([]));
    $failure = sourceFailure($get);
    $cause = $failure->getPrevious();
    Assert::assertInstanceOf(ConfigException::class, $cause);
    expect($cause->key)->toBe('db.port')
        ->and($failure->propertyClass)->toBe(Client::class)
        ->and($failure->propertyName)->toBe('port');

    $source->entry = new Config(['db' => ['host' => 'replica', 'port' => 5433]], new Environment([]));
    $client = $get();
    expect($client->host)->toBe('replica')
        ->and($client->port)->toBe(5433)
        ->and($get())->toBe($client);
});

class InvalidTarget
{
    #[Inject]
    public int $limit;
}

final class ChildTarget extends InvalidTarget {}

test('Inject reports the declaring property when the type cannot identify a service', function (): void {
    $container = (new ContainerBuilder())->addService('limit', 5)->build();
    $error = sourceFailure(static fn() => $container->make(ChildTarget::class));

    expect($error->propertyClass)->toBe(InvalidTarget::class)
        ->and($error->propertyName)->toBe('limit')
        ->and($error->propertyType)->toBe('int')
        ->and($error->getMessage())->toContain('#[Inject]', 'class-typed property')
        ->and($error->getPrevious())->toBeNull();
});

interface Transport {}

final class HttpTransport implements Transport {}

final class Gateway
{
    #[Inject]
    public Transport $transport;
}

test('Inject recovers from a failed factory and an incompatible replacement before sharing the client', function (): void {
    $offline = new \RuntimeException('transport offline');
    $container = (new ContainerBuilder())
        ->addFactory(Transport::class, static fn(): never => throw $offline)
        ->build();
    $get = static fn(): Gateway => fixtureInstance($container->get(Gateway::class), Gateway::class);

    $failure = sourceFailure($get);
    expect($failure->serviceId)->toBe(Transport::class)
        ->and($failure->getPrevious())->toBe($offline);

    $container->set(Transport::class, new \stdClass());
    $failure = sourceFailure($get);
    expect($failure->propertyClass)->toBe(Gateway::class)
        ->and($failure->propertyName)->toBe('transport')
        ->and($failure->propertyType)->toBe(Transport::class)
        ->and($failure->getPrevious())->toBeInstanceOf(\TypeError::class);

    $transport = new HttpTransport();
    $container->set(Transport::class, $transport);
    $gateway = $get();
    expect($gateway->transport)->toBe($transport)
        ->and($get())->toBe($gateway);
});

test('Inject keeps a foreign failure as the property cause and retries the same source', function (bool $missing): void {
    $source = new ServiceSource(Transport::class, new HttpTransport());
    $source->failure = $missing ? new ForeignNotFoundException(Transport::class) : new \Error('provider failed');
    $container = (new ContainerBuilder())
        ->replaceAttributeDefinitions()
        ->addAttributeDefinition(new AttributeDefinition(Inject::class, new InjectHandler($source), [ValueProvider::class]))
        ->build();

    $error = sourceFailure(static fn() => $container->get(Gateway::class));
    expect($error->propertyClass)->toBe(Gateway::class)
        ->and($error->propertyName)->toBe('transport')
        ->and($error->getPrevious())->toBe($source->failure);

    $source->failure = null;
    $gateway = fixtureInstance($container->get(Gateway::class), Gateway::class);
    expect($gateway->transport)->toBe($source->entry)
        ->and($container->get(Gateway::class))->toBe($gateway);
})->with(['foreign not found' => true, 'provider error' => false]);

final class RetryOptions
{
    #[Cast('retry_count')]
    public int $limit;
}

test('Cast retries a repaired provider and a newly registered caster with fresh input', function (bool $property): void {
    $container = (new ContainerBuilder())
        ->addService(CasterProviderInterface::class, new \stdClass())
        ->build();
    $read = static fn(#[Cast('retry_count')] int $limit): int => $limit;
    $resolve = $property
        ? static fn(string $input): int => fixtureInstance(
            $container->make(RetryOptions::class, ['limit' => $input]),
            RetryOptions::class,
        )->limit
        : static fn(string $input): mixed => $container->call($read, ['limit' => $input]);

    $failure = sourceFailure(static fn() => $resolve('12'));
    $cause = $failure->getPrevious();
    Assert::assertInstanceOf(LogicException::class, $cause);
    expect($cause->getMessage())->toContain(CasterProviderInterface::class)
        ->and($property ? $failure->propertyName : $failure->parameterName)->toBe('limit');

    $provider = new CasterProvider();
    $container->set(CasterProviderInterface::class, $provider);
    $failure = sourceFailure(static fn() => $resolve('7'));
    $cause = $failure->getPrevious();
    Assert::assertInstanceOf(LogicException::class, $cause);
    expect($cause->getMessage())->toContain('retry_count');
    if ($property) {
        expect($failure->propertyClass)->toBe(RetryOptions::class)
            ->and($failure->propertyName)->toBe('limit');
    } else {
        expect($failure->parameterName)->toBe('limit')
            ->and($failure->providedParameterTypes)->toBe(['limit' => 'string']);
    }

    $provider->register('retry_count', static fn(): Integer => new Integer());
    expect($resolve('0'))->toBe(0);
})->with(TARGETS);

final class Feature
{
    #[ConfigAttribute('feature'), Cast('enabled')]
    public bool $enabled;
}

test('Cast rejects a string result for a boolean target and retries with the corrected caster', function (bool $property): void {
    $provider = new CasterProvider();
    $provider->register('enabled', static fn(): Str => new Str());
    $config = new Config(['feature' => 'false'], new Environment([]));
    $container = (new ContainerBuilder($config))
        ->addService(CasterProviderInterface::class, $provider)
        ->build();
    $read = static fn(#[ConfigAttribute('feature'), Cast('enabled')] bool $enabled): bool => $enabled;
    $resolve = $property
        ? static fn(): bool => fixtureInstance($container->get(Feature::class), Feature::class)->enabled
        : static fn(): mixed => $container->call($read);

    $failure = sourceFailure($resolve);
    if ($property) {
        expect($failure->propertyClass)->toBe(Feature::class)
            ->and($failure->propertyName)->toBe('enabled')
            ->and($failure->propertyType)->toBe('bool');
    } else {
        expect($failure->parameterName)->toBe('enabled')
            ->and($failure->parameterType)->toBe('bool');
    }

    $provider->register('enabled', static fn(): Boolean => new Boolean());
    expect($resolve())->toBeFalse();
})->with(TARGETS);

final class SwitchSetting
{
    #[Cast('trim'), Transform(self::decode(...))]
    public bool $enabled;

    public static function decode(string $value): bool|string
    {
        return $value === 'off' ? false : $value;
    }
}

test('Cast checks only the final transformed value before writing the property', function (): void {
    $container = (new ContainerBuilder())->addService(CasterProviderInterface::class, new CasterProvider())->build();
    $resolve = static fn(string $value): SwitchSetting => fixtureInstance(
        $container->make(SwitchSetting::class, ['enabled' => $value]),
        SwitchSetting::class,
    );

    $failure = sourceFailure(static fn() => $resolve('  invalid  '));
    expect($failure->propertyName)->toBe('enabled')
        ->and($failure->getMessage())->toContain('string', 'bool')
        ->and($failure->getMessage())->not->toContain('invalid');
    expect($resolve('  off  ')->enabled)->toBeFalse();
});

final class HookSetting
{
    /** @var list<string|bool> */
    public array $writes = [];

    #[Cast('trim')]
    public bool $enabled {
        set(bool|string $value) {
            $this->writes[] = $value;
            $this->enabled = $value === 'yes';
        }
    }
}

test('Cast respects the wider input type of a property setter', function (): void {
    $container = (new ContainerBuilder())->addService(CasterProviderInterface::class, new CasterProvider())->build();
    $setting = fixtureInstance($container->make(HookSetting::class, ['enabled' => '  no  ']), HookSetting::class);

    expect($setting->writes)->toBe(['no'])
        ->and($setting->enabled)->toBeFalse();
});

final class UntypedMetadata extends ReflectionProperty
{
    public function getSettableType(): ?ReflectionType
    {
        return null;
    }
}

/** @extends ReflectionClass<Feature> */
final class FeatureMetadata extends ReflectionClass
{
    /** @return list<ReflectionProperty> */
    public function getProperties(?int $filter = null): array
    {
        return [new UntypedMetadata(Feature::class, 'enabled')];
    }
}

test('Cast checks the native setter type even when supplied metadata omits it', function (): void {
    $provider = new CasterProvider();
    $provider->register('enabled', static fn(): Str => new Str());
    $config = new Config(['feature' => 'false'], new Environment([]));
    $pipeline = (new ContainerBuilder($config))
        ->addService(CasterProviderInterface::class, $provider)
        ->assemble()[1]->objects;
    $metadata = new FeatureMetadata(Feature::class);

    $failure = sourceFailure(static fn() => $pipeline->create($metadata));
    expect($failure->propertyClass)->toBe(Feature::class)
        ->and($failure->propertyName)->toBe('enabled')
        ->and($failure->propertyType)->toBe('bool');

    $provider->register('enabled', static fn(): Boolean => new Boolean());
    $feature = fixtureInstance($pipeline->create($metadata), Feature::class);
    expect($feature->enabled)->toBeFalse();
});
