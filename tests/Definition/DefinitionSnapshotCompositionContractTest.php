<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Definition\DefinitionSnapshotCompositionContract;

use Componenta\DI\Container;
use Componenta\DI\Definition\DefinitionInterface;
use Componenta\DI\Exception\InvalidConfigurationException;
use Componenta\DI\Internal\AliasResolver;
use Componenta\DI\Internal\ContainerConstruction;
use Componenta\DI\Internal\CycleGuard;
use Componenta\DI\Internal\DelegatorRegistry;
use Componenta\DI\Internal\EntryCache;
use Componenta\DI\Internal\MutationRetirement;
use Componenta\DI\Internal\Resolver\Entry\AttachedEntryBindings;
use Componenta\DI\Internal\Resolver\Entry\CompositeAttachment;
use Componenta\DI\Internal\RuntimeCollaboratorOwnership;
use Componenta\DI\Resolver\Entry\CompositeResolver;
use Componenta\DI\Resolver\Entry\DefinitionResolverInterface;
use Componenta\DI\Resolver\Entry\EntryParameters;
use Componenta\DI\Resolver\Entry\EntryResolverInterface;
use Componenta\DI\Tests\Support\ContainerBuilder;
use WeakReference;

final readonly class SnapshotDefinition implements DefinitionInterface
{
    public function __construct(public mixed $value) {}
}

final class SnapshotStrategy implements DefinitionResolverInterface
{
    public int $supportsCalls = 0;
    public int $validationCalls = 0;

    public function supportsDefinition(DefinitionInterface $definition): bool
    {
        ++$this->supportsCalls;
        return $definition instanceof SnapshotDefinition;
    }

    public function validateDefinition(string $id, DefinitionInterface $definition): DefinitionInterface
    {
        ++$this->validationCalls;
        return $definition;
    }

    public function resolveDefinition(string $id, DefinitionInterface $validated, array $params = []): mixed
    {
        if (!$validated instanceof SnapshotDefinition) {
            throw new \LogicException('Expected a snapshot definition.');
        }
        return $validated->value;
    }
}

final class FallbackTrace
{
    /** @var list<string> */
    public array $entries = [];
}

final readonly class TracedFallback implements EntryResolverInterface
{
    public function __construct(private string $label, private FallbackTrace $trace) {}

    public function can(string $id): bool
    {
        $this->trace->entries[] = $this->label;
        return false;
    }

    public function resolve(string $id, EntryParameters $params): mixed
    {
        throw new \LogicException('Unavailable fallbacks must not execute.');
    }
}

final class HybridProvider implements DefinitionResolverInterface, EntryResolverInterface
{
    public int $classifications = 0;
    public int $fallbackQueries = 0;

    public function supportsDefinition(DefinitionInterface $definition): bool
    {
        ++$this->classifications;
        return $definition instanceof SnapshotDefinition;
    }

    public function validateDefinition(string $id, DefinitionInterface $definition): DefinitionInterface
    {
        return $definition;
    }

    public function resolveDefinition(string $id, DefinitionInterface $validated, array $params = []): mixed
    {
        if (!$validated instanceof SnapshotDefinition) {
            throw new \LogicException('Expected a hybrid definition.');
        }
        return $validated->value;
    }

    public function can(string $id): bool
    {
        ++$this->fallbackQueries;
        return false;
    }

    public function resolve(string $id, EntryParameters $params): mixed
    {
        throw new \LogicException('The unavailable hybrid fallback must not execute.');
    }
}

test('composition imports identical bindings once and deduplicates shared definition strategies', function (): void {
    $strategy = new SnapshotStrategy();
    $common = new CompositeResolver($strategy);
    $common->setDefinition('shared', new SnapshotDefinition('shared-value'));
    $left = new CompositeResolver($common);
    $right = new CompositeResolver($common);
    $composed = new CompositeResolver($left, $right);

    expect($composed->resolve('shared'))->toBe('shared-value')
        ->and($strategy->validationCalls)->toBe(1);
    $strategy->supportsCalls = 0;
    expect(fn() => $composed->setDefinition('unsupported', new class () implements DefinitionInterface {}))
        ->toThrow(InvalidConfigurationException::class, 'is not supported')
        ->and($strategy->supportsCalls)->toBe(1)
        ->and($strategy->validationCalls)->toBe(1);
    $strategy->supportsCalls = 0;
    $composed->setDefinition('new', new SnapshotDefinition('new-value'));

    expect($strategy->supportsCalls)->toBe(1)
        ->and($strategy->validationCalls)->toBe(2)
        ->and($composed->resolve('new'))->toBe('new-value');
});

test('snapshot composition preserves every fallback occurrence in provider order', function (): void {
    $trace = new FallbackTrace();
    $shared = new TracedFallback('shared', $trace);
    $left = new CompositeResolver($shared, new TracedFallback('left', $trace));
    $right = new CompositeResolver($shared, new TracedFallback('right', $trace));
    $composed = new CompositeResolver($left, $right);

    expect($composed->can('missing'))->toBeFalse()
        ->and($trace->entries)->toBe(['shared', 'left', 'shared', 'right']);
});

test('shared hybrid providers retain fallback occurrences while deduplicating their strategy role', function (): void {
    $hybrid = new HybridProvider();
    $composed = new CompositeResolver(new CompositeResolver($hybrid), new CompositeResolver($hybrid));

    expect($composed->can('missing'))->toBeFalse()
        ->and($hybrid->fallbackQueries)->toBe(2);
    expect(fn() => $composed->setDefinition('unsupported', new class () implements DefinitionInterface {}))
        ->toThrow(InvalidConfigurationException::class, 'is not supported')
        ->and($hybrid->classifications)->toBe(1);
    $hybrid->classifications = 0;
    $composed->setDefinition('entry', new SnapshotDefinition('explicit'));

    expect($hybrid->classifications)->toBe(1)
        ->and($composed->resolve('entry'))->toBe('explicit')
        ->and($hybrid->fallbackQueries)->toBe(2);
});

test('different bindings for the same id conflict even when they contain the identical definition object', function (): void {
    $strategy = new SnapshotStrategy();
    $definition = new SnapshotDefinition('same-payload');
    $left = new CompositeResolver($strategy);
    $right = new CompositeResolver($strategy);
    $left->setDefinition('entry', $definition);
    $right->setDefinition('entry', $definition);

    expect(fn() => new CompositeResolver($left, $right))->toThrow(InvalidConfigurationException::class, 'entry')
        ->and($left->resolve('entry'))->toBe('same-payload')
        ->and($right->resolve('entry'))->toBe('same-payload');
});

test('source and composed snapshots mutate independently without retaining the source composite', function (): void {
    $strategy = new SnapshotStrategy();
    $child = new CompositeResolver($strategy);
    $child->setDefinition('entry', new SnapshotDefinition('original'));
    $reference = WeakReference::create($child);
    $composed = new CompositeResolver($child);

    $child->setDefinition('entry', new SnapshotDefinition('child-new'));
    expect($composed->resolve('entry'))->toBe('original');
    $composed->setDefinition('entry', new SnapshotDefinition('parent-new'));
    expect($child->resolve('entry'))->toBe('child-new');
    unset($child);

    expect($reference->get())->toBeNull()
        ->and($composed->resolve('entry'))->toBe('parent-new');
});

test('duplicate provider objects passed directly to a composition are rejected', function (bool $nested): void {
    $provider = $nested ? new CompositeResolver(new SnapshotStrategy()) : new SnapshotStrategy();

    expect(fn() => new CompositeResolver($provider, $provider))->toThrow(
        InvalidConfigurationException::class,
        sprintf('Entry resolver %s is registered more than once.', $provider::class),
    );
})->with(['strategy' => false, 'child composite' => true]);

test('an attached composite has one container mutation authority and cannot be imported as a child', function (): void {
    $strategy = new SnapshotStrategy();
    $root = new CompositeResolver($strategy);
    $root->setDefinition('entry', new SnapshotDefinition('original'));
    $executor = (new ContainerBuilder())->build();
    $container = new Container($root, $executor);

    expect($container->get('entry'))->toBe('original')
        ->and(fn() => $root->setDefinition('entry', new SnapshotDefinition('bypass')))
        ->toThrow(InvalidConfigurationException::class)
        ->and($strategy->validationCalls)->toBe(1)
        ->and(fn() => new Container($root, $executor))
        ->toThrow(InvalidConfigurationException::class)
        ->and(fn() => new CompositeResolver($root))->toThrow(InvalidConfigurationException::class)
        ->and($container->get('entry'))->toBe('original');

    $container->set('entry', new SnapshotDefinition('current'));

    expect($container->get('entry'))->toBe('current')
        ->and($root->resolve('entry'))->toBe('current');
});

// Defense in depth: a prepared binding is an internal authority token, not public input.
// Exercise the owner check independently of the public API, which never exposes this writer.
test('prepared bindings cannot be published into another composite', function (): void {
    $strategy = new SnapshotStrategy();
    $first = new CompositeResolver($strategy);
    $second = new CompositeResolver($strategy);
    $executor = (new ContainerBuilder())->build();
    $attach = static function (CompositeResolver $resolver) use ($executor): AttachedEntryBindings {
        $aliases = new AliasResolver();

        return CompositeAttachment::toContainer($resolver, new RuntimeCollaboratorOwnership(
            $aliases,
            new EntryCache(),
            new DelegatorRegistry($executor),
            new CycleGuard(),
            null,
            $aliases->validateProtectedRoutes(),
        ));
    };
    $firstWriter = $attach($first);
    $secondWriter = $attach($second);
    $binding = $firstWriter->prepare('entry', new SnapshotDefinition('foreign'));
    $retirement = new MutationRetirement('entry');

    expect(fn() => $secondWriter->publish($binding, $retirement))
        ->toThrow(InvalidConfigurationException::class, 'A prepared definition belongs to another composite.')
        ->and($second->can('entry'))->toBeFalse()
        ->and($first->can('entry'))->toBeFalse();

    $firstWriter->publish($binding, $retirement);
    $retirement->release();

    expect($first->resolve('entry'))->toBe('foreign')
        ->and($second->can('entry'))->toBeFalse();
});

test('an attached resolver keeps write operations private and issues its writer once', function (): void {
    $root = new CompositeResolver(new SnapshotStrategy());
    $root->setDefinition('entry', new SnapshotDefinition('original'));
    $container = new Container($root, (new ContainerBuilder())->build());

    expect(in_array('prepareDefinition', get_class_methods($root), true))->toBeFalse()
        ->and(in_array('publishDefinition', get_class_methods($root), true))->toBeFalse()
        ->and(in_array('retireDefinition', get_class_methods($root), true))->toBeFalse()
        ->and(in_array('attach', get_class_methods($root), true))->toBeFalse()
        ->and(fn() => new Container($root, $container))
        ->toThrow(InvalidConfigurationException::class, 'only one container')
        ->and($container->get('entry'))->toBe('original')
        ->and($root->resolve('entry'))->toBe('original');
});

test('invalid container bootstrap does not claim the standalone composite mutation authority', function (): void {
    $root = new CompositeResolver(new SnapshotStrategy());
    $executor = (new ContainerBuilder())->build();

    expect(fn() => ContainerConstruction::create($root, new AliasResolver(), $executor, bootstrapServices: ['invalid' => new \stdClass()]))
        ->toThrow(InvalidConfigurationException::class);
    $root->setDefinition('entry', new SnapshotDefinition('after-rejection'));
    $container = new Container($root, $executor);

    expect($container->get('entry'))->toBe('after-rejection');
});
