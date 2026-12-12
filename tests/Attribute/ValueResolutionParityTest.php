<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Attribute\ValueResolutionParity;

use Componenta\Caster\CasterProviderInterface;
use Componenta\Config\Config;
use Componenta\Config\ConfigPath;
use Componenta\Config\Environment;
use Componenta\DI\Attribute\Cast;
use Componenta\DI\Attribute\Config as ConfigAttribute;
use Componenta\DI\Attribute\EntryId;
use Componenta\DI\Attribute\Env;
use Componenta\DI\Attribute\Init;
use Componenta\DI\Attribute\Make;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\PreparedCallable;
use Componenta\DI\Resolver\Parameter\ParametersResolverInterface;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Componenta\DI\Tests\Support\TestCasterProvider;
use Componenta\DI\Tests\Support\TestCounter;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\ServerRequestInterface;

use function Componenta\DI\Tests\Support\fixtureInstance;

final class CastParameterParityDto
{
    public function __construct(
        #[Cast('int')]
        public int $value,
    ) {}
}

final class CastDefaultParityDto
{
    public function __construct(
        #[Cast('int', default: '7')]
        public int $value,
    ) {}
}

final class CastDefaultPropertyParityDto
{
    #[Cast('int', default: '7')]
    public int $value;
}

final class CastPropertyParityDto
{
    #[Cast('int')]
    public int $value = 51;
}

final class InitPropertyParityDto
{
    #[Init([TestCounter::class, 'next'])]
    public int $value;

    public readonly int $callsAtConstruction;

    public function __construct()
    {
        $this->callsAtConstruction = TestCounter::$value;
    }
}

final class ConfigOverrideParityDto
{
    public function __construct(
        #[ConfigAttribute('value')]
        public ?string $value,
    ) {}
}

final class AttributedRequestTransportDto
{
    public function __construct(
        #[ConfigAttribute('request')]
        public ServerRequestInterface $request,
    ) {}
}

final class AttributedRequestUnionTransportDto
{
    public function __construct(
        #[ConfigAttribute('request')]
        public ServerRequestInterface|AttributedTypedOverrideA $request,
    ) {}
}

interface AttributedTypedOverrideA {}

interface AttributedTypedOverrideB {}

final class AttributedTypedOverrideAValue implements AttributedTypedOverrideA {}

final class AttributedTypedOverrideBValue implements AttributedTypedOverrideB {}

final class AttributedTypedOverrideDto
{
    public function __construct(
        #[ConfigAttribute('dependency')]
        public AttributedTypedOverrideA|AttributedTypedOverrideB $dependency,
    ) {}
}

final class TypedEnvironmentParityDto
{
    public function __construct(
        #[Env('DATABASE_PORT')]
        public int $port,
        #[Env('HTTP_DEBUG')]
        public bool $debug,
    ) {}
}

final class MissingEnvironmentDefaultParityDto
{
    public function __construct(
        #[Env('PORT', default: 8080)]
        public int $port,
    ) {}
}

final readonly class EntryIdParameterParityDto
{
    public function __construct(
        #[EntryId('explicit.entry')]
        public object $entry,
    ) {}
}

final class EntryIdPropertyParityDto
{
    #[EntryId('explicit.entry')]
    public object $entry;
}

final readonly class PropertyMadeValue
{
    public function __construct(public string $value) {}
}

final class PropertyValueSourcesDto
{
    #[ConfigAttribute(new ConfigPath('application.name'))]
    public string $applicationName;

    #[ConfigAttribute(new ConfigPath('application.missing'), default: 'configured-default')]
    public string $configDefault;

    #[Env]
    public string $apiToken;

    #[Env('RATE')]
    public float $rate;

    /** @var list<string> */
    #[Env('FLAGS')]
    public array $flags;

    #[Env('RAW')]
    public mixed $raw;

    #[Make(PropertyMadeValue::class, ['value' => 'fresh-property'])]
    public PropertyMadeValue $made;
}

final class MissingPropertyEnvironmentDto
{
    #[Env('MISSING_REQUIRED_VALUE')]
    public string $required;
}

function parityValueContainer(): \Componenta\DI\Container
{
    return (new ContainerBuilder())
        ->addService(CasterProviderInterface::class, new TestCasterProvider())
        ->build();
}

test('Cast parameter resolution stays in the parameter resolver chain', function (): void {
    $dto = parityValueContainer()->make(CastParameterParityDto::class, ['value' => '42']);
    Assert::assertInstanceOf(CastParameterParityDto::class, $dto);

    expect($dto->value)->toBe(42);
});

test('Cast keeps its attribute-owned default contract', function (): void {
    $container = parityValueContainer();

    expect(fixtureInstance($container->make(CastDefaultParityDto::class), CastDefaultParityDto::class)->value)->toBe(7)
        ->and(fixtureInstance($container->make(CastDefaultPropertyParityDto::class), CastDefaultPropertyParityDto::class)->value)->toBe(7)
        ->and(fixtureInstance($container->make(CastDefaultPropertyParityDto::class, ['value' => '0']), CastDefaultPropertyParityDto::class)->value)->toBe(0);
});

test('Cast property requires a creation parameter even when the property is initialized', function (): void {
    $container = parityValueContainer();

    expect(fixtureInstance($container->make(CastPropertyParityDto::class, ['value' => '9']), CastPropertyParityDto::class)->value)->toBe(9)
        ->and(fn() => $container->make(CastPropertyParityDto::class))
        ->toThrow(ResolutionException::class, 'missing context key "value"');
});

test('Init remains a property attribute handler and executes once after instantiation', function (): void {
    TestCounter::reset();

    $dto = parityValueContainer()->make(InitPropertyParityDto::class);
    Assert::assertInstanceOf(InitPropertyParityDto::class, $dto);

    expect($dto->callsAtConstruction)->toBe(0)
        ->and($dto->value)->toBe(1)
        ->and(TestCounter::$value)->toBe(1);
});

test('explicit parameters including null keep precedence over Config parameter resolution', function (array $provided, ?string $expected): void {
    $container = ContainerBuilder::configure(new Config(
        ['value' => 'configured'],
        new Environment([]),
    ))->build();

    expect(fixtureInstance($container->make(ConfigOverrideParityDto::class, $provided), ConfigOverrideParityDto::class)->value)
        ->toBe($expected);
})->with([
    'named value' => [['value' => 'explicit'], 'explicit'],
    'named null' => [['value' => null], null],
    'positional null' => [[null], null],
]);

test('Config resolves an explicit null default and prepared calls preserve native arguments', function (): void {
    $container = ContainerBuilder::configure(new Config([], new Environment([])))->build();
    $withNullDefault = static fn(
        #[ConfigAttribute(new ConfigPath('application.missing'), default: null)]
        ?string $value = 'php-default',
    ): ?string => $value;
    $withoutConfigDefault = static fn(
        #[ConfigAttribute(new ConfigPath('application.missing'))]
        ?string $value = 'php-default',
    ): ?string => $value;
    $prepared = new PreparedCallable($withNullDefault);
    $parameters = $container->get(ParametersResolverInterface::class);
    Assert::assertInstanceOf(ParametersResolverInterface::class, $parameters);
    $arguments = $parameters->resolve((new \ReflectionFunction($withNullDefault))->getParameters());

    expect($container->call($withNullDefault))->toBeNull()
        ->and(fn() => $container->call($withoutConfigDefault))
        ->toThrow(ResolutionException::class, "Configuration key 'application.missing' is missing")
        ->and($container->call($prepared))->toBe('php-default')
        ->and($container->call($prepared, $arguments))->toBeNull();
});

test('HTTP request transport is not a generic attributed typed override', function (): void {
    $configured = new ServerRequest('GET', '/configured');
    $transport = new ServerRequest('GET', '/transport');
    $explicit = new ServerRequest('GET', '/explicit');
    $typed = new AttributedTypedOverrideAValue();
    $container = ContainerBuilder::configure(new Config(
        ['request' => $configured],
        new Environment([]),
    ))->build();

    expect(fixtureInstance($container->make(AttributedRequestTransportDto::class, [
        ServerRequestInterface::class => $transport,
    ]), AttributedRequestTransportDto::class)->request)->toBe($configured)
        ->and(fixtureInstance($container->make(AttributedRequestTransportDto::class, [
            ServerRequestInterface::class => $transport,
            'request' => $explicit,
        ]), AttributedRequestTransportDto::class)->request)->toBe($explicit)
        ->and(fixtureInstance($container->make(AttributedRequestUnionTransportDto::class, [
            ServerRequestInterface::class => $transport,
            AttributedTypedOverrideA::class => $typed,
        ]), AttributedRequestUnionTransportDto::class)->request)->toBe($typed);
});

test('attributed typed overrides must satisfy the type named by their key', function (): void {
    $configured = new AttributedTypedOverrideAValue();
    $validOverride = new AttributedTypedOverrideAValue();
    $validSecondOverride = new AttributedTypedOverrideBValue();
    $wrongKeyValue = new AttributedTypedOverrideBValue();
    $container = ContainerBuilder::configure(new Config(
        ['dependency' => $configured],
        new Environment([]),
    ))->build();

    expect(fixtureInstance($container->make(AttributedTypedOverrideDto::class, [
        AttributedTypedOverrideA::class => $validOverride,
    ]), AttributedTypedOverrideDto::class)->dependency)->toBe($validOverride)
        ->and(fixtureInstance($container->make(AttributedTypedOverrideDto::class, [
            AttributedTypedOverrideA::class => $wrongKeyValue,
        ]), AttributedTypedOverrideDto::class)->dependency)->toBe($configured)
        ->and(fixtureInstance($container->make(AttributedTypedOverrideDto::class, [
            AttributedTypedOverrideB::class => $validSecondOverride,
        ]), AttributedTypedOverrideDto::class)->dependency)->toBe($validSecondOverride);
});

test('Env infers names at lowercase-to-uppercase boundaries and preserves literal names', function (): void {
    $container = ContainerBuilder::configure(new Config([], new Environment([
        'APP_MODE' => 'dev',
        'API_URLPATH' => '/api',
        'HTTP2PORT' => '8443',
        'custom.Label' => 'ready',
    ])))->build();

    $values = $container->call(static fn(
        #[Env] string $appMode,
        #[Env] string $apiURLPath,
        #[Env] int $http2Port,
        #[Env('custom.Label')] string $label,
    ): array => [$appMode, $apiURLPath, $http2Port, $label]);

    expect($values)->toBe(['dev', '/api', 8443, 'ready']);
});

test('Env uses explicit names and converts values for scalar target types', function (): void {
    $container = ContainerBuilder::configure(new Config(
        [],
        new Environment([
            'DATABASE_PORT' => '3306',
            'HTTP_DEBUG' => 'true',
            'PORT' => '9999',
            'DEBUG' => 'false',
        ]),
    ))->build();

    $dto = $container->make(TypedEnvironmentParityDto::class);
    Assert::assertInstanceOf(TypedEnvironmentParityDto::class, $dto);

    expect($dto->port)->toBe(3306)
        ->and($dto->debug)->toBeTrue();
});

test('Env preserves explicit null defaults and does not replace a stored null', function (): void {
    $container = ContainerBuilder::configure(new Config([], new Environment(['PRESENT' => null])))->build();

    expect($container->call(static fn(#[Env('MISSING', default: null)] ?int $value): ?int => $value))->toBeNull()
        ->and($container->call(static fn(#[Env('PRESENT', default: 'fallback')] mixed $value): mixed => $value))->toBeNull()
        ->and($container->call(static fn(#[Env('MISSING', default: null)] ?int $value = 42): ?int => $value))->toBeNull()
        ->and($container->call(static fn(#[Env('PRESENT', default: 'fallback')] mixed $value = 'native'): mixed => $value))->toBeNull();
});

test('Env uses its attribute default when the runtime environment key is missing', function (): void {
    $container = ContainerBuilder::configure(new Config([], new Environment([])))->build();

    expect(fixtureInstance($container->make(MissingEnvironmentDefaultParityDto::class), MissingEnvironmentDefaultParityDto::class)->port)->toBe(8080);
});

test('EntryId resolves the exact configured entry for constructor parameters and properties', function (): void {
    $entry = new \stdClass();
    $container = (new ContainerBuilder())
        ->addService('explicit.entry', $entry)
        ->build();

    expect(fixtureInstance($container->make(EntryIdParameterParityDto::class), EntryIdParameterParityDto::class)->entry)->toBe($entry)
        ->and(fixtureInstance($container->make(EntryIdPropertyParityDto::class), EntryIdPropertyParityDto::class)->entry)->toBe($entry);
});

test('EntryId preserves the container missing-entry failure contract', function (): void {
    $container = (new ContainerBuilder())->build();

    foreach ([EntryIdParameterParityDto::class, EntryIdPropertyParityDto::class] as $class) {
        try {
            $container->make($class);
            Assert::fail('Expected the missing EntryId to be rejected.');
        } catch (\Componenta\DI\Exception\NotFoundException $failure) {
            expect($failure->id)->toBe('explicit.entry')
                ->and($failure->getMessage())->toContain('explicit.entry');
        }
    }
});

test('Config Env and Make resolve properties through the same public object pipeline', function (): void {
    $raw = new \stdClass();
    $config = new Config(
        ['application' => ['name' => 'Componenta']],
        new Environment([
            'API_TOKEN' => 'secret',
            'RATE' => '1.25',
            'FLAGS' => ['first', 'second'],
            'RAW' => $raw,
        ]),
    );
    $container = ContainerBuilder::configure($config)->build();

    $dto = $container->make(PropertyValueSourcesDto::class);
    Assert::assertInstanceOf(PropertyValueSourcesDto::class, $dto);

    expect($dto->applicationName)->toBe('Componenta')
        ->and($dto->configDefault)->toBe('configured-default')
        ->and($dto->apiToken)->toBe('secret')
        ->and($dto->rate)->toBe(1.25)
        ->and($dto->flags)->toBe(['first', 'second'])
        ->and($dto->raw)->toBe($raw)
        ->and($dto->made->value)->toBe('fresh-property');
});

test('missing required Env property reports the public resolution context', function (): void {
    $container = ContainerBuilder::configure(new Config([], new Environment([])))->build();

    expect(fn() => $container->make(MissingPropertyEnvironmentDto::class))
        ->toThrow(
            ResolutionException::class,
            'Environment variable "MISSING_REQUIRED_VALUE" is not defined (required by '
                . MissingPropertyEnvironmentDto::class . '::$required).',
        );
});
