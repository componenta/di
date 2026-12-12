<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Runtime\MutationRetirementContract;

use Closure;
use Componenta\DI\Container;
use Componenta\DI\Definition\Definition;
use Componenta\DI\Exception\InvalidConfigurationException;
use Componenta\DI\Exception\MutationRetirementException;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Componenta\DI\Tests\Support\RetirementScope;
use Fiber;
use InvalidArgumentException;
use LogicException;
use Psr\Container\ContainerInterface;
use Throwable;
use WeakReference;

final readonly class Product
{
    public function __construct(public string $label) {}
}

final class NativeDecorator
{
    public static function keep(Product $entry): Product
    {
        return $entry;
    }
}

final class RetiringFactory
{
    public function __construct(public readonly object $payload, private readonly ?Closure $retire = null) {}

    public function __invoke(): Product
    {
        return new Product('old');
    }

    public function __destruct()
    {
        ($this->retire ?? static function (): void {})();
    }
}

final class Wrapper
{
    public static ?Closure $retire = null;

    public function __construct(public readonly Product $source, public readonly string $name) {}

    public function __destruct()
    {
        if (self::$retire !== null) {
            (self::$retire)($this);
        }
    }
}

function wrapper(Container $container, string $id): Wrapper
{
    $entry = $container->get($id);
    if (!$entry instanceof Wrapper) {
        throw new LogicException('Expected a decorated wrapper.');
    }
    return $entry;
}

/** @return Throwable|null */
function mutationFailure(Closure $operation): ?Throwable
{
    try {
        $operation();
        return null;
    } catch (InvalidConfigurationException $error) {
        return $error;
    }
}

test('a retained test factory does not call its retirement callback after the operation fails', function (): void {
    $calls = 0;
    $retirement = new RetirementScope();
    $observe = $retirement->callback(static function () use (&$calls): void {
        ++$calls;
    });
    $retirement->during(static function () use ($observe): void {
        $active = new RetiringFactory(new \stdClass(), $observe);
        unset($active);
    });
    expect($calls)->toBe(1);

    $calls = 0;
    $retained = new RetiringFactory(new \stdClass(), $observe);
    $failure = new LogicException('The operation failed before releasing the factory.');

    expect(fn() => $retirement->during(static fn() => throw $failure))->toThrow(LogicException::class, $failure->getMessage());

    unset($retained);
    expect($calls)->toBe(0);
});

test('replacing a definition strategy releases obsolete factory configuration while the container stays alive', function (): void {
    $payload = new \stdClass();
    $factory = new RetiringFactory($payload);
    $factoryReference = WeakReference::create($factory);
    $payloadReference = WeakReference::create($payload);
    $container = (new ContainerBuilder())->addFactory('product', $factory)->build();
    unset($factory, $payload);
    expect($container->get('product'))->toEqual(new Product('old'));

    $container->set('product', Definition::invokable(\stdClass::class));

    expect($container->make('product'))->toBeInstanceOf(\stdClass::class)
        ->and($factoryReference->get())->toBeNull()
        ->and($payloadReference->get())->toBeNull();
});

test('aliasing a canonical id releases its unreachable factory and product after publishing the new route', function (): void {
    $state = new class () {
        public ?Container $container = null;
        /** @var list<mixed> */
        public array $events = [];
    };
    $replacement = new Product('replacement');
    $retirement = new RetirementScope();
    $observe = $retirement->callback(static function () use ($state): void {
        $container = $state->container ?? throw new LogicException('Expected the published container.');
        $state->events[] = $container->get('other-alias');
    });
    $factory = new RetiringFactory(new \stdClass(), $observe);
    $factoryReference = WeakReference::create($factory);
    $container = (new ContainerBuilder())
        ->addFactory('product', $factory)
        ->addAlias('other-alias', 'product')
        ->addService('replacement', $replacement)
        ->build();
    $state->container = $container;
    $old = $container->get('product');
    if (!is_object($old)) {
        throw new LogicException('Expected a factory result.');
    }
    $productReference = WeakReference::create($old);
    expect($container->get('other-alias'))->toBe($old);
    unset($factory, $old);

    $retirement->during(fn() => $container->alias('product', 'replacement'));

    expect($state->events)->toBe([$replacement])
        ->and($container->get('product'))->toBe($replacement)
        ->and($factoryReference->get())->toBeNull()
        ->and($productReference->get())->toBeNull();
});

test('retiring a closure-backed factory releases its captured state', function (bool $methodPair): void {
    $payload = new Product('captured');
    $factory = static fn(): Product => new Product($payload->label);
    $factoryReference = WeakReference::create($factory);
    $payloadReference = WeakReference::create($payload);
    $container = (new ContainerBuilder())
        ->addFactory('product', $methodPair ? [$factory, '__INVOKE'] : $factory)
        ->build();
    unset($factory, $payload);

    expect($container->get('product'))->toEqual(new Product('captured'));
    $container->set('product', Definition::invokable(\stdClass::class));

    expect($factoryReference->get())->toBeNull()
        ->and($payloadReference->get())->toBeNull();
})->with(['closure' => false, 'closure method pair' => true]);

test('a retired factory failure reports a committed definition after shared and fresh paths agree', function (): void {
    $cause = new LogicException('Old factory released.');
    $retirement = new RetirementScope();
    $failOnRelease = $retirement->callback(static function () use ($cause): never {
        throw $cause;
    });
    $container = (new ContainerBuilder())
        ->addFactory('product', new RetiringFactory(new \stdClass(), $failOnRelease))
        ->build();
    $old = $container->get('product');

    $error = $retirement->during(fn() => mutationFailure(fn() => $container->set('product', Definition::factory(
        static fn(): Product => new Product('new'),
    ))));

    $shared = $container->get('product');
    expect($container->get('product'))->toBe($shared);
    $fresh = $container->make('product');
    expect($shared)->toEqual(new Product('new'))
        ->and($shared)->not->toBe($old)
        ->and($container->get('product'))->toBe($shared)
        ->and($fresh)->toEqual(new Product('new'))
        ->and($fresh)->not->toBe($shared)
        ->and($error)->toBeInstanceOf(MutationRetirementException::class);
    if (!$error instanceof MutationRetirementException) {
        throw new LogicException('Expected committed retirement failure.');
    }
    expect($error->id)->toBe('product')
        ->and($error->causes)->toBe([$cause])
        ->and($error->getPrevious())->toBe($cause)
        ->and($error->getMessage())->toContain('committed');
});

function assertSourceFailure(?Throwable $error, Throwable $cause): void
{
    if (!$error instanceof MutationRetirementException) {
        throw new LogicException('Expected committed cache retirement failure.');
    }
    expect($error->id)->toBe('source')
        ->and($error->causes)->toBe([$cause])
        ->and($error->getPrevious())->toBe($cause);
}

test('throwing cache wrapper retirement cannot leave a sibling alias with its old result', function (): void {
    $container = (new ContainerBuilder())
        ->addService('source', new Product('old'))
        ->addAlias('a', 'source')
        ->addAlias('b', 'source')
        ->addDelegator('a', static fn(Product $source): Wrapper => new Wrapper($source, 'a'))
        ->addDelegator('b', static fn(Product $source): Wrapper => new Wrapper($source, 'b'))
        ->build();
    expect(wrapper($container, 'a')->source->label)->toBe('old')
        ->and(wrapper($container, 'b')->source->label)->toBe('old');
    $cause = new LogicException('Old wrapper released.');
    Wrapper::$retire = static function (Wrapper $wrapper) use ($cause): void {
        if ($wrapper->name === 'a' && $wrapper->source->label === 'old') {
            throw $cause;
        }
    };

    try {
        $error = null;
        try {
            $container->set('source', new Product('new'));
        } catch (Throwable $failure) {
            $error = $failure;
        }
        expect($container->get('source'))->toEqual(new Product('new'))
            ->and(wrapper($container, 'a')->source->label)->toBe('new')
            ->and(wrapper($container, 'b')->source->label)->toBe('new')
            ->and($error)->toBeInstanceOf(MutationRetirementException::class);
        assertSourceFailure($error, $cause);
    } finally {
        Wrapper::$retire = null;
    }
});

test('a reintroduced delegator dependency retires results in its new registration order', function (): void {
    $owner = __NAMESPACE__ . '\\LateDecorator_' . bin2hex(random_bytes(6));
    $container = (new ContainerBuilder())
        ->addAliases([$owner => 'route', 'stable.decorator' => 'route', 'route' => 'old.decorator'])
        ->addServices([
            'pruned' => new Product('pruned'),
            'stable' => new Product('stable'),
            'relinked' => new Product('relinked'),
            'old.decorator' => static fn(Product $source): Wrapper => new Wrapper($source, 'old'),
            'new.decorator' => static fn(Product $source): Wrapper => new Wrapper($source, 'new'),
        ])
        ->build();
    $container->delegator('pruned', $owner . '::keep');
    $container->delegator('stable', 'stable.decorator');
    class_alias(NativeDecorator::class, $owner);
    expect($container->get('pruned'))->toEqual(new Product('pruned'));
    $container->delegator('relinked', $owner);
    expect(wrapper($container, 'stable')->name)->toBe('old')
        ->and(wrapper($container, 'relinked')->name)->toBe('old');

    $retired = [];
    Wrapper::$retire = static function (Wrapper $wrapper) use (&$retired): void {
        $retired[] = $wrapper->source->label;
    };
    try {
        $container->alias('route', 'new.decorator');
        expect($retired)->toBe(['stable', 'relinked'])
            ->and(wrapper($container, 'stable')->name)->toBe('new')
            ->and(wrapper($container, 'relinked')->name)->toBe('new');
    } finally {
        Wrapper::$retire = null;
    }
});

final readonly class LabelDecorator
{
    public function __construct(public string $label) {}

    public function __invoke(Product $source): Wrapper
    {
        return new Wrapper(new Product($this->label), 'dependent');
    }
}

final readonly class ExternalDecorator implements ContainerInterface
{
    public function __construct(private LabelDecorator $decorator) {}

    public function has(string $id): bool
    {
        return $id === 'decorator';
    }

    public function get(string $id): mixed
    {
        if ($id !== 'decorator') {
            throw new LogicException('Unexpected external lookup.');
        }
        return $this->decorator;
    }
}

/** @return array{Container,Closure():void,?string} */
function mutationScenario(string $kind): array
{
    $builder = (new ContainerBuilder())
        ->addService('source', new Product('old'))
        ->addService('next', new Product('new'))
        ->addFactory('unrelated', static fn(): \stdClass => new \stdClass())
        ->addAlias('parent', 'source')
        ->addAlias('a', 'parent')
        ->addAlias('b', 'parent');
    foreach (['a', 'b'] as $id) {
        $builder->addDelegator($id, in_array($kind, ['delegator', 'external'], true)
            ? 'decorator'
            : static fn(Product $source): Wrapper => new Wrapper($source, $id));
    }
    $container = $builder->addService('decorator', new LabelDecorator('old'))->build();
    return match ($kind) {
        'set' => [$container, fn() => $container->set('source', new Product('new')), 'source'],
        'alias' => [$container, fn() => $container->alias('parent', 'next'), 'parent'],
        'delegator' => [$container, fn() => $container->delegator('decorator', static fn(): LabelDecorator => new LabelDecorator('new')), 'decorator'],
        'external' => [$container, fn() => $container->addContainer(new ExternalDecorator(new LabelDecorator('new'))), null],
        default => throw new LogicException('Unknown mutation fixture.'),
    };
}

test('every registration mutation completes invalidation before retired wrappers can reenter lookup', function (string $kind): void {
    [$container, $mutate, $id] = mutationScenario($kind);
    $unrelated = $container->get('unrelated');
    expect(wrapper($container, 'a')->source->label)->toBe('old')
        ->and(wrapper($container, 'b')->source->label)->toBe('old');
    $observed = [];
    $cause = new LogicException('Retirement reentered the complete new state.');
    Wrapper::$retire = static function (Wrapper $wrapper) use ($container, &$observed, $cause): void {
        if ($wrapper->source->label !== 'old' || $observed !== []) {
            return;
        }
        $observed = [wrapper($container, 'a'), wrapper($container, 'b')];
        throw $cause;
    };

    try {
        $error = mutationFailure($mutate);
        expect($error)->toBeInstanceOf(MutationRetirementException::class)
            ->and($observed)->toHaveCount(2)
            ->and($observed[0])->not->toBe($observed[1])
            ->and($observed[0]->source->label)->toBe('new')
            ->and($observed[1]->source->label)->toBe('new')
            ->and(wrapper($container, 'a'))->toBe($observed[0])
            ->and(wrapper($container, 'b'))->toBe($observed[1])
            ->and($container->get('unrelated'))->toBe($unrelated);
        if ($kind === 'set' || $kind === 'alias') {
            expect($observed[0]->name)->toBe('a')
                ->and($observed[1]->name)->toBe('b');
        }
        if (!$error instanceof MutationRetirementException) {
            throw new LogicException('Expected committed mutation.');
        }
        expect($error->id)->toBe($id)
            ->and($error->causes)->toBe([$cause])
            ->and($error->getPrevious())->toBe($cause)
            ->and($error->getMessage())->toContain($id === null ? 'The DI mutation committed' : sprintf('id "%s"', $id));
    } finally {
        Wrapper::$retire = null;
    }
})->with(['set', 'alias', 'delegator', 'external']);

test('retirement diagnostics reject invalid cause collections', function (array $causes, string $message): void {
    $create = static function () use ($causes): MutationRetirementException {
        // @phpstan-ignore argument.type (Exercise the native validation of a malformed cause list.)
        return new MutationRetirementException(id: null, causes: $causes);
    };

    expect($create)->toThrow(InvalidArgumentException::class, $message);
})->with([
    'empty' => [[], 'non-empty ordered list'],
    'non-list' => [[0 => new LogicException('First cause.'), 2 => new LogicException('Second cause.')], 'non-empty ordered list'],
    'non-throwable' => [[new LogicException('First cause.'), 'second is not a cause'], 'must implement Throwable'],
]);

test('a nested mutation from retirement remains current after the outer failure', function (): void {
    [$container, $mutate] = mutationScenario('set');
    wrapper($container, 'a');
    wrapper($container, 'b');
    $cause = new LogicException('Retired wrapper changed the source again.');
    $entered = false;
    Wrapper::$retire = static function (Wrapper $wrapper) use ($container, &$entered, $cause): void {
        if ($wrapper->source->label !== 'old' || $entered) {
            return;
        }
        $entered = true;
        expect(wrapper($container, 'a')->source->label)->toBe('new')
            ->and(wrapper($container, 'b')->source->label)->toBe('new');
        $container->set('source', new Product('nested'));
        throw $cause;
    };
    try {
        $error = mutationFailure($mutate);
        expect($error)->toBeInstanceOf(MutationRetirementException::class)
            ->and($entered)->toBeTrue()
            ->and(wrapper($container, 'a')->source->label)->toBe('nested')
            ->and(wrapper($container, 'b')->source->label)->toBe('nested');
        assertSourceFailure($error, $cause);
    } finally {
        Wrapper::$retire = null;
    }
});

test('suspended retirement performs no later writes over a newer mutation', function (): void {
    [$container, $mutate] = mutationScenario('set');
    wrapper($container, 'a');
    wrapper($container, 'b');
    $cause = new LogicException('Retirement resumed.');
    $entered = false;
    Wrapper::$retire = static function (Wrapper $wrapper) use (&$entered, $cause): void {
        if ($wrapper->source->label !== 'old' || $entered) {
            return;
        }
        $entered = true;
        Fiber::suspend('retiring');
        throw $cause;
    };
    $error = null;
    $fiber = new Fiber(static function () use ($mutate, &$error): void {
        $error = mutationFailure($mutate);
    });
    try {
        expect($fiber->start())->toBe('retiring')
            ->and(wrapper($container, 'a')->source->label)->toBe('new')
            ->and(wrapper($container, 'b')->source->label)->toBe('new');
        $container->set('source', new Product('newest'));
        $latest = [wrapper($container, 'a'), wrapper($container, 'b')];
        $fiber->resume();

        expect($fiber->isTerminated())->toBeTrue()
            ->and($error)->toBeInstanceOf(MutationRetirementException::class)
            ->and($latest[0]->source->label)->toBe('newest')
            ->and($latest[1]->source->label)->toBe('newest')
            ->and(wrapper($container, 'a'))->toBe($latest[0])
            ->and(wrapper($container, 'b'))->toBe($latest[1]);
        assertSourceFailure($error, $cause);
    } finally {
        Wrapper::$retire = null;
        if ($fiber->isSuspended()) {
            $fiber->resume();
        }
    }
});

test('raw shared replacement retires its old value while preserving the fresh definition and caller references', function (): void {
    $container = (new ContainerBuilder())->addFactory('product', static fn(): Product => new Product('factory'))->build();
    $application = new Product('application');
    $reference = WeakReference::create($application);
    $container->set('product', $application);
    $container->get('product');

    $container->set('product', new Product('replacement'));

    expect($container->get('product'))->toEqual(new Product('replacement'))
        ->and($container->make('product'))->toEqual(new Product('factory'))
        ->and($reference->get())->toBe($application);
    unset($application);
    expect($reference->get())->toBeNull();
});
