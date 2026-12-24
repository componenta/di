<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Request\RequestPropertyTransformationSourceContract;

use Attribute;
use Closure;
use Componenta\Caster\CasterInterface;
use Componenta\Caster\CasterProviderInterface;
use Componenta\DI\Attribute\Composition\AttributeCompositionRuleInterface;
use Componenta\DI\Attribute\Composition\AttributeDefinition;
use Componenta\DI\Attribute\Composition\AttributeSet;
use Componenta\DI\Attribute\Composition\AttributeUsage;
use Componenta\DI\Attribute\EntryId;
use Componenta\DI\Exception\RequestParameterSourceConflictException;
use Componenta\DI\Resolver\Attribute\AttributeHandlerInterface;
use Componenta\DI\Resolver\Attribute\AttributePhase;
use Componenta\DI\Resolver\Entry\ObjectCreationContext;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionClass;
use Reflector;

#[Attribute(Attribute::TARGET_CLASS)]
final class WriteRole implements AttributeHandlerInterface
{
    public function handle(object $attribute, Reflector $target, ObjectCreationContext $context): void
    {
        if (!$target instanceof ReflectionClass) {
            throw new \LogicException('Expected an object class.');
        }
        $role = $target->getProperty('role');
        $context->claimProperty($role);
        State::prepare();
        $context->writeProperty($role, 'present');
    }
}

#[Attribute(Attribute::TARGET_PROPERTY)]
final class UncachedMarker {}

final class NoOpRule implements AttributeCompositionRuleInterface
{
    public function validate(AttributeUsage $attribute, AttributeSet $set): void {}
}

final class State
{
    public static string $source;
    public static bool $reveal = false;
    public static int $prepared = 0;
    public static int $constructed = 0;
    public static int $written = 0;
    public static int $invoked = 0;
    /** @var list<mixed> */
    public static array $values = [];
    /** @var list<string> */
    public static array $casterNames = [];

    public static function prepare(): void
    {
        ++self::$prepared;
        if (self::$reveal) {
            class_alias(EntryId::class, self::$source);
        }
    }
}

final class Dependency {}

final class Provider implements CasterProviderInterface, CasterInterface
{
    public string $name = 'role';

    public function provide(string $name): CasterInterface
    {
        State::$casterNames[] = $name;
        State::prepare();
        return $this;
    }

    public function cast(mixed $value): mixed
    {
        State::$values[] = $value;
        return is_string($value) ? 'cast:' . $value : $value;
    }
}

function transform(string $value, Dependency $dependency): string
{
    State::$values[] = $value;
    return 'transform:' . $value;
}

function revealDuringTransform(string $value): string
{
    State::$values[] = $value;
    class_alias(EntryId::class, State::$source);
    return $value;
}

define(__NAMESPACE__ . '\\TRANSFORM', transform(...));

function builder(bool $uncached): ContainerBuilder
{
    $builder = (new ContainerBuilder())
        ->addService('trusted', 'trusted value')
        ->addService(CasterProviderInterface::class, new Provider())
        ->addFactory(Dependency::class, static function (): Dependency {
            State::prepare();
            return new Dependency();
        });
    if ($uncached) {
        $builder->addAttributeDefinition(new AttributeDefinition(UncachedMarker::class, rules: [new NoOpRule()]));
    }
    return $builder;
}

beforeEach(function (): void {
    State::$source = __NAMESPACE__ . '\\Source_' . bin2hex(random_bytes(5));
    State::$reveal = false;
    State::$prepared = State::$constructed = State::$written = State::$invoked = 0;
    State::$values = [];
    State::$casterNames = [];
});

test('property transformations recheck mapped sources after preparing their dependencies', function (
    bool $transform,
    bool $noConstructor,
    bool $uncached,
    string $discovery,
): void {
    $dto = 'Dto_' . bin2hex(random_bytes(5));
    $attribute = $transform ? '\\Componenta\\DI\\Attribute\\Transform(TRANSFORM)' : '\\Componenta\\DI\\Attribute\\Cast("role")';
    eval(sprintf(
        'namespace %s; %s final class %s {
            #[UncachedMarker, %s] public string $role = "default" {
                set { ++State::$written; $this->role = $value; }
            }
            public function __construct(#[\\%s("trusted")] string $role) { ++State::$constructed; }
        }',
        __NAMESPACE__,
        $noConstructor ? '#[\\Componenta\\DI\\Attribute\\NoConstructor]' : '',
        $dto,
        $attribute,
        State::$source,
    ));
    $target = eval(sprintf(
        'namespace %s; return static function (#[\\Componenta\\DI\\Attribute\\MapQueryString] %s $dto): string { ++State::$invoked; return $dto->role; };',
        __NAMESPACE__,
        $dto,
    ));
    if (!$target instanceof Closure) {
        throw new \LogicException('Expected the public request mapping callable.');
    }
    State::$reveal = $discovery === 'during preparation';
    if ($discovery === 'already available') {
        class_alias(EntryId::class, State::$source);
    }
    $container = builder($uncached)->build();
    $request = (new ServerRequest('GET', '/'))->withQueryParams(['role' => 'mapped value']);

    if ($discovery === 'unavailable') {
        expect($container->call($target, [ServerRequestInterface::class => $request]))
            ->toBe($transform ? 'transform:mapped value' : 'cast:mapped value')
            ->and(State::$values)->toBe(['mapped value'])
            ->and(State::$written)->toBe(1)
            ->and(State::$invoked)->toBe(1);
    } else {
        try {
            $container->call($target, [ServerRequestInterface::class => $request]);
            \PHPUnit\Framework\Assert::fail('A conflicting mapped value must not reach the property transformation.');
        } catch (RequestParameterSourceConflictException $exception) {
            expect($exception->dtoClass)->toBe(__NAMESPACE__ . '\\' . $dto)
                ->and($exception->parameter)->toBe('role')
                ->and($exception->key)->toBe('role')
                ->and($exception->source)->toBe(State::$source)
                ->and($exception->getPrevious())->toBeNull();
        }
        expect(State::$values)->toBe([])
            ->and(State::$written)->toBe(0)
            ->and(State::$invoked)->toBe(0);
    }

    expect(State::$prepared)->toBe($discovery === 'already available' ? 0 : 1)
        ->and(State::$casterNames)->toBe($transform || $discovery === 'already available' ? [] : ['role'])
        ->and(State::$constructed)->toBe($noConstructor || $discovery === 'already available' ? 0 : 1);
})->with(['Cast' => false, 'Transform' => true])
    ->with(['constructor' => false, 'NoConstructor' => true])
    ->with(['cached plans' => false, 'non-memoized plans' => true])
    ->with(['unavailable', 'during preparation', 'already available']);

test('a property transformation checks a source discovered on the mapped interface', function (bool $transform, bool $skip, bool $chain): void {
    $contract = 'Contract_' . bin2hex(random_bytes(5));
    $dto = 'Dto_' . $contract;
    $attribute = $transform ? '\\Componenta\\DI\\Attribute\\Transform(TRANSFORM)' : '\\Componenta\\DI\\Attribute\\Cast("role")';
    $target = eval(sprintf(
        'namespace %1$s;
        interface %2$s { public function __construct(#[\\%3$s("trusted")] string $role); }
        %4$s final class %5$s implements %2$s {
            #[%7$s%6$s] public string $role = "default" {
                set { ++State::$written; $this->role = $value; }
            }
            public function __construct(string $role) { ++State::$constructed; }
        }
        return static fn(#[\\Componenta\\DI\\Attribute\\MapQueryString] %2$s $dto): string => $dto->role;',
        __NAMESPACE__,
        $contract,
        State::$source,
        $skip ? '#[\\Componenta\\DI\\Attribute\\NoConstructor]' : '',
        $dto,
        $attribute,
        $chain ? '\Componenta\DI\Attribute\Transform(\trim(...)), ' : '',
    ));
    if (!$target instanceof Closure) {
        throw new \LogicException('Expected the public request mapping callable.');
    }
    State::$reveal = true;
    $container = builder(false)->build();
    $container->alias(__NAMESPACE__ . '\\' . $contract, __NAMESPACE__ . '\\' . $dto);
    $request = (new ServerRequest('GET', '/'))->withQueryParams(['role' => 'mapped value']);
    expect(fn() => $container->call($target, [ServerRequestInterface::class => $request]))
        ->toThrow(RequestParameterSourceConflictException::class);
    expect(State::$prepared)->toBe(1)
        ->and(State::$constructed)->toBe($skip ? 0 : 1)
        ->and(State::$written)->toBe(0)
        ->and(State::$values)->toBe([]);
})->with(['Cast' => false, 'Transform' => true])
    ->with(['constructor' => false, 'NoConstructor' => true])
    ->with(['first handler' => false, 'after Transform' => true]);

test('a property transformation checks mapped constructor arguments of a nested DTO', function (string $handler): void {
    $suffix = bin2hex(random_bytes(5));
    $attribute = match ($handler) {
        'Cast' => '\Componenta\DI\Attribute\Cast("role")',
        'Transform' => '\Componenta\DI\Attribute\Transform(TRANSFORM)',
        'setter' => '\Componenta\DI\Attribute\Transform(revealDuringTransform(...))',
        'class' => '',
        default => throw new \LogicException('Unexpected property handler.'),
    };
    eval(sprintf(
        'namespace %1$s;
        final class Input%2$s {
            public function __construct(#[\%3$s("trusted")] int $id) {}
        }
        %5$s final class Outer%2$s {
            public function __construct(#[\Componenta\DI\Attribute\MapQueryString] public Input%2$s $input) {}
            %4$s public string $role {
                set { ++State::$written; $this->role = $value; }
            }
        }',
        __NAMESPACE__,
        $suffix,
        State::$source,
        $attribute === '' ? '' : '#[' . $attribute . ']',
        $handler === 'class' ? '#[WriteRole]' : '',
    ));
    $request = new ServerRequest('GET', '/')->withQueryParams(['id' => 17]);
    State::$reveal = true;
    $container = builder(false)
        ->addAttributeDefinition(new AttributeDefinition(WriteRole::class, new WriteRole(), phase: AttributePhase::AfterInstantiation))
        ->build();

    expect(static fn(): object => $container->make(__NAMESPACE__ . '\\Outer' . $suffix, [
        ServerRequestInterface::class => $request,
        'role' => 'present',
    ]))->toThrow(RequestParameterSourceConflictException::class, 'id')
        ->and(State::$values)->toBe($handler === 'setter' ? ['present'] : [])
        ->and(State::$written)->toBe(0);
})->with(['Cast', 'Transform', 'setter', 'class']);

test('a default property value cannot reach a caster after the provider reveals a source', function (): void {
    $target = eval(sprintf(
        'namespace %1$s;
        final class Default%2$s {
            public function __construct(#[\%3$s("trusted")] int $id) {}
            #[\Componenta\DI\Attribute\Cast("role", default: "fallback")] public string $role;
        }
        return static fn(#[\Componenta\DI\Attribute\MapQueryString] Default%2$s $dto): string => $dto->role;',
        __NAMESPACE__,
        bin2hex(random_bytes(5)),
        State::$source,
    ));
    if (!$target instanceof Closure) {
        throw new \LogicException('Expected a mapped DTO callable.');
    }
    State::$reveal = true;
    $container = builder(false)->build();
    $request = new ServerRequest('GET', '/')->withQueryParams(['id' => 17]);

    expect(static fn(): mixed => $container->call($target, [ServerRequestInterface::class => $request]))
        ->toThrow(RequestParameterSourceConflictException::class, 'id')
        ->and(State::$prepared)->toBe(1)
        ->and(State::$values)->toBe([]);
});

test('a transformation revealing a source cannot publish its pending value to the setter', function (): void {
    $suffix = bin2hex(random_bytes(5));
    $target = eval(sprintf(
        'namespace %1$s;
        interface Input%2$s { public function __construct(#[\%3$s("trusted")] string $role); }
        final class Setter%2$s implements Input%2$s {
            #[\Componenta\DI\Attribute\Transform(revealDuringTransform(...))]
            public string $role {
                set { ++State::$written; $this->role = $value; }
            }
            public function __construct(string $role) {}
        }
        return static fn(#[\Componenta\DI\Attribute\MapQueryString] Input%2$s $dto): string => $dto->role;',
        __NAMESPACE__,
        $suffix,
        State::$source,
    ));
    if (!$target instanceof Closure) {
        throw new \LogicException('Expected the public request mapping callable.');
    }
    $container = builder(false)->addAlias(__NAMESPACE__ . '\\Input' . $suffix, __NAMESPACE__ . '\\Setter' . $suffix)->build();
    $request = new ServerRequest('GET', '/')->withQueryParams(['role' => 'mapped value']);
    expect(fn() => $container->call($target, [ServerRequestInterface::class => $request]))
        ->toThrow(RequestParameterSourceConflictException::class, 'role');
    expect(State::$values)->toBe(['mapped value'])
        ->and(State::$written)->toBe(0);
});

test('a setup method checks the mapped constructor before transforming its arguments', function (bool $transform): void {
    $contract = 'Contract_' . bin2hex(random_bytes(5));
    $dto = 'Dto_' . $contract;
    $target = eval(sprintf(
        'namespace %1$s;
        interface %2$s { public function __construct(#[\%3$s("trusted")] string $role); }
        #[\Componenta\DI\Attribute\SetUp("apply")]
        final class %4$s implements %2$s {
            public function __construct(string $role) {}
            public function apply(#[%5$s] string $role): void { ++State::$invoked; }
        }
        return static fn(#[\Componenta\DI\Attribute\MapQueryString] %2$s $dto): object => $dto;',
        __NAMESPACE__,
        $contract,
        State::$source,
        $dto,
        $transform ? '\Componenta\DI\Attribute\Transform(TRANSFORM)' : '\Componenta\DI\Attribute\Cast("role")',
    ));
    if (!$target instanceof Closure) {
        throw new \LogicException('Expected the public request mapping callable.');
    }
    State::$reveal = true;
    $container = builder(false)->addAlias(__NAMESPACE__ . '\\' . $contract, __NAMESPACE__ . '\\' . $dto)->build();
    $request = new ServerRequest('GET', '/')->withQueryParams(['role' => 'mapped value']);
    expect(fn() => $container->call($target, [ServerRequestInterface::class => $request]))
        ->toThrow(RequestParameterSourceConflictException::class, 'role');
    expect(State::$prepared)->toBe(1)
        ->and(State::$invoked)->toBe(0)
        ->and(State::$values)->toBe([]);
})->with(['Cast' => false, 'Transform' => true]);

test('transforming a provider-owned property does not materialize unused context parameters', function (
    bool $transform,
    bool $uncached,
): void {
    $dto = 'ProviderDto_' . bin2hex(random_bytes(5));
    $attribute = $transform ? '\\Componenta\\DI\\Attribute\\Transform(TRANSFORM)' : '\\Componenta\\DI\\Attribute\\Cast("role")';
    eval(sprintf(
        'namespace %s; #[\\Componenta\\DI\\Attribute\\NoConstructor] final class %s {
            #[UncachedMarker, \\Componenta\\DI\\Attribute\\EntryId("trusted"), %s] public string $role;
        }',
        __NAMESPACE__,
        $dto,
        $attribute,
    ));
    $class = __NAMESPACE__ . '\\' . $dto;
    if (!class_exists($class)) {
        throw new \LogicException('Expected the declared property fixture.');
    }
    [$container, $runtime] = builder($uncached)->assemble();

    $parametersRequested = false;
    $entry = $runtime->objects->create($class, resolveParameters: static function () use (&$parametersRequested): never {
        $parametersRequested = true;
        throw new \LogicException('The provider supplies the value without reading the public parameter bag.');
    });

    expect(get_object_vars($entry))->toBe(['role' => $transform ? 'transform:trusted value' : 'cast:trusted value'])
        ->and($parametersRequested)->toBeFalse()
        ->and(State::$values)->toBe(['trusted value'])
        ->and(State::$prepared)->toBe(1)
        ->and(State::$casterNames)->toBe($transform ? [] : ['role']);
})->with(['Cast' => false, 'Transform' => true])
    ->with(['cached plans' => false, 'non-memoized plans' => true]);
