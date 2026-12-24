<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Object\ObjectHandlerContextContract;

use Attribute;
use Closure;
use Componenta\DI\Attribute\Composition\AttributeDefinition;
use Componenta\DI\Attribute\Composition\Capability\ValueProvider;
use Componenta\DI\Attribute\EntryId;
use Componenta\DI\Attribute\NoConstructor;
use Componenta\DI\Container;
use Componenta\DI\Exception\InvalidConfigurationException;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\Internal\ObjectAttributeAccess;
use Componenta\DI\Internal\Resolver\Entry\ObjectCreationAccess;
use Componenta\DI\Object\CreationStrategy;
use Componenta\DI\Object\ObjectPipeline;
use Componenta\DI\Resolver\Attribute\AttributeHandlerInterface;
use Componenta\DI\Resolver\Attribute\AttributePhase;
use Componenta\DI\Resolver\Entry\ObjectCreationContext;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Fiber;
use LogicException;
use PHPUnit\Framework\Assert;
use ReflectionClass;
use ReflectionProperty;
use Reflector;
use RuntimeException;
use Throwable;

use function Componenta\DI\Tests\Support\fixtureInstance;

#[Attribute(Attribute::TARGET_CLASS)]
final class CreationContextExtension {}

#[CreationContextExtension]
final class CreationContextProduct
{
    public function __construct(public int $value) {}
}

#[CreationContextExtension]
final class CreationContextProperties
{
    public int $value = 1;
    public int $other = 10;
}

final readonly class CreationContextObserver implements AttributeHandlerInterface
{
    /** @param Closure(ObjectCreationContext):void $observe */
    public function __construct(private Closure $observe) {}

    public function handle(object $attribute, Reflector $target, ObjectCreationContext $context): void
    {
        ($this->observe)($context);
    }
}

final class SuspendedContext
{
    public ?ObjectCreationContext $observed = null;
}

test('a rejected property access leaves the creation phase usable for the same object', function (): void {
    $handler = new CreationContextObserver(static function (ObjectCreationContext $context): void {
        $property = $context->class->getProperty('value');
        if ($context->entry === null) {
            expect(fn() => $context->claimProperty($property))->toThrow(LogicException::class, 'before')
                ->and(fn() => $context->readProperty($property))->toThrow(LogicException::class, 'before');
            $context->selectStrategy(CreationStrategy::Lazy);
            return;
        }

        expect(fn() => $context->writeProperty($property, 99))->toThrow(LogicException::class, 'must be claimed')
            ->and($context->readProperty($property))->toBe(1)
            ->and($context->claimProperty($property))->toBeTrue();
        $context->writeProperty($property, 7);
    });
    $container = (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(CreationContextExtension::class, $handler, phase: AttributePhase::Both))
        ->build();

    $entry = fixtureInstance($container->make(CreationContextProperties::class), CreationContextProperties::class);
    expect(new ReflectionClass($entry)->isUninitializedLazyObject($entry))->toBeTrue()
        ->and($entry->value)->toBe(7);
});

test('a suspended attribute handler keeps its constructor policy in its own execution', function (): void {
    $retained = new SuspendedContext();
    $handler = new CreationContextObserver(static function (ObjectCreationContext $context) use ($retained): void {
        $retained->observed = $context;
        Fiber::suspend('before');
    });
    $container = new ContainerBuilder()
        ->addAttributeDefinition(new AttributeDefinition(CreationContextExtension::class, $handler, phase: AttributePhase::BeforeInstantiation))
        ->build();
    $fiber = new Fiber(static fn(): object => $container->make(CreationContextProduct::class, ['value' => 7]));
    expect($fiber->start())->toBe('before');
    $context = $retained->observed ?? throw new LogicException('Expected an active context.');

    expect(static fn() => $context->disableConstructor())->toThrow(LogicException::class, 'execution');
    $fiber->resume();

    expect($fiber->getReturn())->toEqual(new CreationContextProduct(7));
});

test('another fiber cannot change a staged property while its handler is suspended', function (): void {
    $retained = new SuspendedContext();
    $property = new ReflectionProperty(CreationContextProperties::class, 'value');
    $handler = new CreationContextObserver(static function (ObjectCreationContext $context) use ($retained, $property): void {
        $retained->observed = $context;
        $context->claimProperty($property);
        ObjectCreationAccess::withinProperty($context, $property, static function () use ($context, $property): void {
            $context->writeProperty($property, 2);
            Fiber::suspend('after');
        });
    });
    $container = new ContainerBuilder()
        ->addAttributeDefinition(new AttributeDefinition(CreationContextExtension::class, $handler, phase: AttributePhase::AfterInstantiation))
        ->build();
    $fiber = new Fiber(static fn(): object => $container->make(CreationContextProperties::class));
    expect($fiber->start())->toBe('after');
    $context = $retained->observed ?? throw new LogicException('Expected an active context.');

    expect(static fn() => $context->writeProperty($property, 9))->toThrow(LogicException::class, 'execution');
    $fiber->resume();

    expect(fixtureInstance($fiber->getReturn(), CreationContextProperties::class)->value)->toBe(2);
});

#[Attribute(Attribute::TARGET_PROPERTY)]
final class StagedPropertyExtension {}

function stagedPropertyContainer(CreationContextObserver $handler): Container
{
    return (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(StagedPropertyExtension::class, $handler, [ValueProvider::class]))
        ->build();
}

final class StagedPropertyProduct
{
    #[StagedPropertyExtension]
    public \stdClass $value;

    public int $committed = 7;
}

class ParentPropertyProduct
{
    public int $value;
}

abstract class AbstractPropertyParent
{
    abstract public int $value { get; }
}

final class WritablePropertyProduct extends AbstractPropertyParent
{
    #[StagedPropertyExtension]
    public int $value = 1;
}

test('a writable implementation of a get-only contract can be claimed through the parent', function (): void {
    $handler = new CreationContextObserver(static function (ObjectCreationContext $context): void {
        $parent = new ReflectionProperty(AbstractPropertyParent::class, 'value');
        expect($context->claimProperty($parent))->toBeTrue();
        $context->writeProperty($parent, 3);
    });

    $entry = stagedPropertyContainer($handler)->make(WritablePropertyProduct::class);
    expect(fixtureInstance($entry, WritablePropertyProduct::class)->value)->toBe(3);
});

final class HookedPropertyProduct extends ParentPropertyProduct
{
    #[StagedPropertyExtension]
    public int $value {
        get => $this->value ?? 41;
    }
}

test('reading a parent declaration uses the getter of the uninitialized child property', function (): void {
    $handler = new CreationContextObserver(static function (ObjectCreationContext $context): void {
        $parent = new ReflectionProperty(ParentPropertyProduct::class, 'value');
        expect($context->claimProperty($parent))->toBeTrue();
        $value = $context->readProperty($parent);
        Assert::assertSame(41, $value);
        $context->writeProperty($parent, $value + 1);
    });

    $entry = stagedPropertyContainer($handler)->make(HookedPropertyProduct::class);
    expect(fixtureInstance($entry, HookedPropertyProduct::class)->value)->toBe(42);
});

class PrivateParentProduct
{
    private int $value = 2;

    public function parentValue(): int
    {
        return $this->value;
    }
}

#[CreationContextExtension]
final class SeparatePropertyProduct extends PrivateParentProduct
{
    public int $value = 3;
}

test('a private parent property stays separate from a child property of the same name', function (): void {
    $handler = new CreationContextObserver(static function (ObjectCreationContext $context): void {
        $parent = new ReflectionProperty(PrivateParentProduct::class, 'value');
        $child = new ReflectionProperty(SeparatePropertyProduct::class, 'value');

        expect($context->claimProperty($parent))->toBeTrue()
            ->and($context->propertyClaimed($child))->toBeFalse()
            ->and($context->claimProperty($child))->toBeTrue();
        $context->writeProperty($parent, 5);
        $context->writeProperty($child, 7);
    });
    $container = (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(CreationContextExtension::class, $handler, phase: AttributePhase::AfterInstantiation))
        ->build();

    $entry = fixtureInstance($container->make(SeparatePropertyProduct::class), SeparatePropertyProduct::class);
    expect($entry->parentValue())->toBe(5)->and($entry->value)->toBe(7);
});

final class RedeclaredPropertyProduct extends ParentPropertyProduct
{
    #[StagedPropertyExtension]
    public int $value = 2;
}

#[CreationContextExtension]
final class PromotedPropertyProduct extends ParentPropertyProduct
{
    public function __construct(public int $value) {}
}

class PromotingParent
{
    public function __construct(public int $value) {}
}

final class InheritedConstructorProduct extends PromotingParent
{
    #[EntryId('configured.value')]
    public int $value;
}

#[NoConstructor]
final class SkippedConstructorProduct extends PromotingParent
{
    #[EntryId('configured.value')]
    public int $value;
}

class PrivatePromotingParent
{
    public function __construct(private int $value) {}

    public function parentValue(): int
    {
        return $this->value;
    }
}

final class SeparatePromotedProduct extends PrivatePromotingParent
{
    #[EntryId('configured.value')]
    public int $value;
}

test('redeclaration does not overwrite a value promoted by the inherited constructor', function (): void {
    $container = (new ContainerBuilder())->addService('configured.value', 99)->build();

    foreach ([7, 11] as $supplied) {
        $entry = $container->make(InheritedConstructorProduct::class, ['value' => $supplied]);
        expect(fixtureInstance($entry, InheritedConstructorProduct::class)->value)->toBe($supplied);
    }
});

test('a skipped constructor or private promotion does not block injection into the child property', function (): void {
    $container = (new ContainerBuilder())->addService('configured.value', 99)->build();
    $skipped = fixtureInstance($container->make(SkippedConstructorProduct::class), SkippedConstructorProduct::class);
    $separate = fixtureInstance($container->make(SeparatePromotedProduct::class, ['value' => 7]), SeparatePromotedProduct::class);

    expect($skipped->value)->toBe(99)
        ->and($separate->parentValue())->toBe(7)
        ->and($separate->value)->toBe(99);
});

test('a parent declaration cannot bypass the promoted property policy of the constructed object', function (): void {
    $handler = new CreationContextObserver(static function (ObjectCreationContext $context): void {
        $parent = new ReflectionProperty(ParentPropertyProduct::class, 'value');
        $child = new ReflectionProperty(PromotedPropertyProduct::class, 'value');

        expect($context->claimProperty($parent))->toBeFalse()
            ->and($context->propertyClaimed($child))->toBeFalse()
            ->and($context->claimProperty($parent, allowPromoted: true))->toBeTrue()
            ->and($context->readProperty($child))->toBe(7);
    });
    $container = (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(CreationContextExtension::class, $handler, phase: AttributePhase::AfterInstantiation))
        ->build();

    $entry = fixtureInstance($container->make(PromotedPropertyProduct::class, ['value' => 7]), PromotedPropertyProduct::class);
    expect($entry->value)->toBe(7);
});

test('a redeclared public property keeps one pending write through either declaration', function (): void {
    $handler = new CreationContextObserver(static function (ObjectCreationContext $context): void {
        $parent = new ReflectionProperty(ParentPropertyProduct::class, 'value');
        $child = new ReflectionProperty(RedeclaredPropertyProduct::class, 'value');
        $entry = fixtureInstance($context->entry, RedeclaredPropertyProduct::class);

        expect($context->claimProperty($parent))->toBeTrue();
        $context->writeProperty($parent, 9);

        expect($entry->value)->toBe(2)
            ->and($context->readProperty($child))->toBe(9)
            ->and($context->propertyClaimed($child))->toBeTrue()
            ->and($context->claimProperty($child))->toBeFalse();
    });
    $container = stagedPropertyContainer($handler);

    $entry = fixtureInstance($container->make(RedeclaredPropertyProduct::class), RedeclaredPropertyProduct::class);
    expect($entry->value)->toBe(9);
});

test('a failed parent write leaves the object unchanged and the next lookup starts a new attempt', function (): void {
    $failed = null;
    $handler = new CreationContextObserver(static function (ObjectCreationContext $context) use (&$failed): void {
        $parent = new ReflectionProperty(ParentPropertyProduct::class, 'value');
        if (!$context->claimProperty($parent)) {
            throw new LogicException('Expected an unclaimed property.');
        }
        $context->writeProperty($parent, 9);
        if ($failed === null) {
            $failed = $context->entry;
            throw new RuntimeException('rejected property value');
        }
    });
    $container = stagedPropertyContainer($handler);

    expect(fn() => $container->get(RedeclaredPropertyProduct::class))
        ->toThrow(ResolutionException::class, 'rejected property value');
    $first = fixtureInstance($failed, RedeclaredPropertyProduct::class);
    $next = fixtureInstance($container->get(RedeclaredPropertyProduct::class), RedeclaredPropertyProduct::class);
    expect($first->value)->toBe(2)
        ->and($next)->not->toBe($first)
        ->and($next->value)->toBe(9)
        ->and($container->get(RedeclaredPropertyProduct::class))->toBe($next);
});

test('only the owning execution can read an uncommitted property value', function (): void {
    $retained = new SuspendedContext();
    $property = new ReflectionProperty(StagedPropertyProduct::class, 'value');
    $handler = new CreationContextObserver(static function (ObjectCreationContext $context) use ($retained, $property): void {
        $retained->observed = $context;
        $pending = (object) ['label' => 'owner'];
        expect($context->claimProperty($property))->toBeTrue();
        $context->writeProperty($property, $pending);
        expect($context->readProperty($property))->toBe($pending);
        Fiber::suspend('staged');
    });
    $container = stagedPropertyContainer($handler);
    $owner = new Fiber(static fn(): object => $container->make(StagedPropertyProduct::class));
    expect($owner->start())->toBe('staged');
    $context = $retained->observed ?? throw new LogicException('Expected a suspended property handler.');
    $read = static fn(): mixed => $context->readProperty($property);

    expect($property->isInitialized($context->entry))->toBeFalse()
        ->and($context->readProperty(new ReflectionProperty(StagedPropertyProduct::class, 'committed')))->toBe(7)
        ->and(static fn() => new Fiber($read)->start())->toThrow(LogicException::class, 'another execution');
    $owner->resume();

    $entry = fixtureInstance($owner->getReturn(), StagedPropertyProduct::class);
    expect($read())->toBe($entry->value)->and($entry->value->label)->toBe('owner');
});

function beforeInstantiationPipeline(CreationContextObserver $handler): ObjectPipeline
{
    $pipeline = (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(CreationContextExtension::class, $handler, phase: AttributePhase::BeforeInstantiation))
        ->assemble()[1]->objects;
    Assert::assertInstanceOf(ObjectPipeline::class, $pipeline);
    return $pipeline;
}

test('object handlers materialize public parameters once and share them with the constructor', function (bool $deferred): void {
    $observed = [];
    $handler = new CreationContextObserver(static function (ObjectCreationContext $context) use (&$observed): void {
        $observed = [$context->constructorEnabled, $context->parameters, $context->parameters];
    });
    $pipeline = beforeInstantiationPipeline($handler);
    $calls = 0;
    $source = static function () use (&$calls): array {
        ++$calls;
        return ['value' => 7];
    };

    $entry = $deferred
        ? $pipeline->create(CreationContextProduct::class, resolveParameters: $source)
        : $pipeline->create(CreationContextProduct::class, ['value' => 7]);

    expect($entry)->toEqual(new CreationContextProduct(7))
        ->and($observed)->toBe([true, ['value' => 7], ['value' => 7]])
        ->and($calls)->toBe($deferred ? 1 : 0);
})->with([true, false]);

test('a handler can retry reading its parameters after the supplier reads the same context recursively', function (): void {
    $retained = new SuspendedContext();
    $handler = new CreationContextObserver(static function (ObjectCreationContext $context) use ($retained): void {
        $retained->observed = $context;
        expect(static fn(): array => $context->parameters)->toThrow(LogicException::class, 'already being resolved');
        expect($context->parameters)->toBe(['value' => 7]);
    });
    $pipeline = beforeInstantiationPipeline($handler);
    $calls = 0;
    $entry = $pipeline->create(CreationContextProduct::class, resolveParameters: static function () use ($retained, &$calls): array {
        if (++$calls === 1) {
            $context = $retained->observed ?? throw new LogicException('Expected an active handler.');
            return $context->parameters;
        }
        return ['value' => 7];
    });

    expect($entry)->toEqual(new CreationContextProduct(7))
        ->and($calls)->toBe(2);
});

test('only the creation fiber can materialize deferred parameters while its handler is suspended', function (): void {
    $retained = new SuspendedContext();
    $handler = new CreationContextObserver(static function (ObjectCreationContext $context) use ($retained): void {
        $retained->observed = $context;
        Fiber::suspend('before');
    });
    $pipeline = beforeInstantiationPipeline($handler);
    $executions = [];
    $source = static function () use (&$executions): array {
        $executions[] = Fiber::getCurrent();
        return ['value' => Fiber::getCurrent() === null ? 3 : 7];
    };
    $fiber = new Fiber(static fn(): object => $pipeline->create(
        CreationContextProduct::class,
        resolveParameters: $source,
    ));
    expect($fiber->start())->toBe('before');
    $context = $retained->observed ?? throw new LogicException('Expected an active context.');

    try {
        expect(static fn(): array => $context->parameters)->toThrow(LogicException::class, 'execution')
            ->and($executions)->toBe([]);
    } finally {
        $fiber->resume();
    }

    expect($fiber->getReturn())->toEqual(new CreationContextProduct(7))
        ->and($executions)->toBe([$fiber]);
});

test('a retained context cannot redispatch lifecycle handlers for a completed phase', function (): void {
    $retained = new SuspendedContext();
    $calls = 0;
    $handler = new CreationContextObserver(static function (ObjectCreationContext $context) use ($retained, &$calls): void {
        $retained->observed = $context;
        ++$calls;
    });
    [$container, $runtime] = new ContainerBuilder()->addAttributeDefinition(new AttributeDefinition(CreationContextExtension::class, $handler))->assemble();
    $container->make(CreationContextProduct::class, ['value' => 7]);
    $context = $retained->observed ?? throw new LogicException('Expected a completed context.');

    expect(static fn() => ObjectAttributeAccess::executor($runtime->attributeProcessor)->process(
        new ReflectionClass(CreationContextProduct::class),
        AttributePhase::AfterInstantiation,
        $context,
    ))->toThrow(LogicException::class, 'phase');
    expect($calls)->toBe(1);
});

test('editing a copy of handler parameters with reference-valued slots cannot change the constructor arguments', function (): void {
    $values = [];
    $handler = new CreationContextObserver(static function (ObjectCreationContext $context) use (&$values): void {
        $copy = $context->parameters;
        $values[] = $copy['value'];
        $copy['value'] = 11;
        $values[] = $copy['value'];
    });
    $container = new ContainerBuilder()
        ->addAttributeDefinition(new AttributeDefinition(CreationContextExtension::class, $handler, phase: AttributePhase::BeforeInstantiation))
        ->build();
    $value = 7;

    expect($container->make(CreationContextProduct::class, ['value' => &$value]))->toEqual(new CreationContextProduct(7))
        ->and($values)->toBe([7, 11])
        ->and($value)->toBe(7);
});

test('object handlers may select the same creation strategy repeatedly', function (CreationStrategy $strategy): void {
    $handler = new CreationContextObserver(static function (ObjectCreationContext $context) use ($strategy): void {
        $context->selectStrategy($strategy);
        $context->selectStrategy($strategy);
    });
    $container = (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(CreationContextExtension::class, $handler, phase: AttributePhase::BeforeInstantiation))
        ->build();

    $entry = fixtureInstance($container->make(CreationContextProduct::class, ['value' => 9]), CreationContextProduct::class);
    $reflection = new ReflectionClass($entry);

    expect($reflection->isUninitializedLazyObject($entry))->toBe($strategy !== CreationStrategy::Eager)
        ->and($reflection->initializeLazyObject($entry) === $entry)->toBe($strategy !== CreationStrategy::Proxy)
        ->and($entry->value)->toBe(9);
})->with(CreationStrategy::cases());

test('a creation strategy cannot change after a handler makes an explicit selection', function (CreationStrategy $first, CreationStrategy $second): void {
    $handler = new CreationContextObserver(static function (ObjectCreationContext $context) use ($first, $second): void {
        $context->selectStrategy($first);
        $context->selectStrategy($second);
    });
    $container = (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(CreationContextExtension::class, $handler, phase: AttributePhase::BeforeInstantiation))
        ->build();

    expect(fn() => $container->make(CreationContextProduct::class, ['value' => 9]))
        ->toThrow(InvalidConfigurationException::class, sprintf(
            'Creation strategies "%s" and "%s" cannot be combined for "%s".',
            $first->name,
            $second->name,
            CreationContextProduct::class,
        ));
})->with([
    [CreationStrategy::Eager, CreationStrategy::Lazy],
    [CreationStrategy::Eager, CreationStrategy::Proxy],
    [CreationStrategy::Lazy, CreationStrategy::Eager],
    [CreationStrategy::Proxy, CreationStrategy::Eager],
    [CreationStrategy::Lazy, CreationStrategy::Proxy],
    [CreationStrategy::Proxy, CreationStrategy::Lazy],
]);

test('object handlers cannot install an entry or reset the current creation attempt', function (): void {
    $handler = new CreationContextObserver(static function (ObjectCreationContext $context): void {
        $operations = get_class_methods($context);

        expect(array_intersect(['initialize', 'freshAttempt'], $operations))->toBe([])
            ->and($context->entry)->toBeNull();
    });
    $container = (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(CreationContextExtension::class, $handler, phase: AttributePhase::BeforeInstantiation))
        ->build();

    expect($container->make(CreationContextProduct::class, ['value' => 9]))->toEqual(new CreationContextProduct(9));
});

test('same-property reentry preserves the original value and permits a new resolution', function (): void {
    $handler = new CreationContextObserver(static function (ObjectCreationContext $context): void {
        $entry = $context->entry;
        if (!$entry instanceof CreationContextProperties) {
            throw new LogicException('Expected an initialized creation context.');
        }
        $value = $context->class->getProperty('value');
        $other = $context->class->getProperty('other');
        expect($context->claimProperty($value))->toBeTrue()
            ->and($context->claimProperty($other))->toBeTrue();

        $failure = null;
        try {
            ObjectCreationAccess::withinProperty($context, $value, static function () use ($context, $value): void {
                $context->writeProperty($value, 2);
                ObjectCreationAccess::withinProperty($context, $value, static fn() => $context->writeProperty($value, 3));
                throw new RuntimeException('The outer handler failed.');
            });
        } catch (Throwable $error) {
            $failure = $error;
        }

        expect($entry->value)->toBe(1)
            ->and($failure)->toBeInstanceOf(LogicException::class)
            ->and($failure?->getMessage())->toContain('is already being resolved.');

        ObjectCreationAccess::withinProperty($context, $value, static function () use ($context, $entry, $value, $other): void {
            $context->writeProperty($value, 4);
            ObjectCreationAccess::withinProperty($context, $other, static fn() => $context->writeProperty($other, 11));
            expect($entry->value)->toBe(1)->and($entry->other)->toBe(11);
        });
    });
    $container = (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(CreationContextExtension::class, $handler, phase: AttributePhase::AfterInstantiation))
        ->build();

    $entry = $container->make(CreationContextProperties::class);
    Assert::assertInstanceOf(CreationContextProperties::class, $entry);
    expect($entry->value)->toBe(4)->and($entry->other)->toBe(11);
});
