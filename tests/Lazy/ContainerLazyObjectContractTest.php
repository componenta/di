<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Lazy\ContainerLazyObjectContract;

use Closure;
use Componenta\Config\ContainerValue;
use Componenta\DI\Attribute\EntryId;
use Componenta\DI\Attribute\Lazy;
use Componenta\DI\Attribute\Proxy;
use Componenta\DI\Attribute\SetUp;
use Componenta\DI\Container;
use Componenta\DI\Definition\Definition;
use Componenta\DI\Exception\CircularDependencyException;
use Componenta\DI\Exception\ConcurrentResolutionException;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\LazyServiceFactoryInterface;
use Componenta\DI\ProxyFactory;
use Componenta\DI\ProxyFactoryInterface;
use Componenta\DI\Resolver\Entry\CompositeResolver;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Componenta\DI\Tests\Support\ForeignNotFoundException;
use Fiber;
use PHPUnit\Framework\Assert;
use ReflectionClass;
use RuntimeException;
use WeakReference;

class ContainerLazyObjectTarget
{
    public function __construct(public string $value) {}

    public function kind(): string
    {
        return 'product';
    }

    public function read(): string
    {
        return $this->value;
    }
}

final class ContainerLazyObjectChild extends ContainerLazyObjectTarget {}

abstract class DeferredService
{
    public string $value = 'incomplete';

    public function __construct(#[EntryId('dependency')] string $value)
    {
        $this->value = $value;
    }
}

#[Lazy]
final class LazyService extends DeferredService {}

#[Proxy]
final class ProxyService extends DeferredService {}

final readonly class DataSource
{
    /** @param Closure():string $read */
    public function __construct(public Closure $read) {}
}

abstract class Report
{
    public string $value;

    #[EntryId(DataSource::class)]
    public DataSource $injected;
    public DataSource $named;
    public DataSource $configured;

    public function __construct(public DataSource $source)
    {
        $this->value = ($source->read)();
    }

    public function configure(DataSource $source, DataSource $current): void
    {
        $this->named = $source;
        $this->configured = $current;
    }
}

#[Lazy, SetUp('configure')]
final class LazyReport extends Report {}

#[Proxy, SetUp('configure')]
final class ProxyReport extends Report {}

#[Proxy]
final class ProxyPartner
{
    public function __construct(#[EntryId('back')] public string $value) {}
}

test('a cycle spanning two deferred initializers unwinds both attempts before a retry', function (): void {
    $di = (new ContainerBuilder())->addAlias('root', LazyService::class)->build();
    $di->set('dependency', Definition::factory(static function () use ($di): string {
        $partner = $di->get(ProxyPartner::class);
        Assert::assertInstanceOf(ProxyPartner::class, $partner);
        return $partner->value;
    }));
    $di->set('back', Definition::factory(static function () use ($di): string {
        $root = $di->get('root');
        Assert::assertInstanceOf(LazyService::class, $root);
        return $root->value;
    }));
    $root = $di->get('root');
    $partner = $di->get(ProxyPartner::class);
    Assert::assertInstanceOf(LazyService::class, $root);
    try {
        Assert::fail('Unexpected initialization result: ' . $root->value);
    } catch (CircularDependencyException $error) {
        expect($error->chain)->toBe([LazyService::class, 'dependency', ProxyPartner::class, 'back', LazyService::class]);
    }

    $di->set('back', 'ready');
    expect($root->value)->toBe('ready')
        ->and($di->get('root'))->toBe($root)
        ->and($di->get(ProxyPartner::class))->toBe($partner);
});

test('a different object of the same class may initialize inside the first callback', function (): void {
    $di = (new ContainerBuilder())->build();
    $other = $di->makeProxy(ContainerLazyObjectTarget::class, static fn() => new ContainerLazyObjectTarget('inner'));
    $di->set('other', $other);
    $entry = $di->makeLazy(ContainerLazyObjectTarget::class, static function (ContainerLazyObjectTarget $target) use ($di): void {
        $nested = $di->get('other');
        Assert::assertInstanceOf(ContainerLazyObjectTarget::class, $nested);
        $target->__construct('outer-' . $nested->read());
    });
    expect($entry->read())->toBe('outer-inner')->and($di->get('other'))->toBe($other);
});

test('an explicit callback can run after its container has been collected', function (): void {
    $di = (new ContainerBuilder())->build();
    $reference = WeakReference::create($di);
    $entry = $di->makeProxy(ContainerLazyObjectTarget::class, static fn() => new ContainerLazyObjectTarget('independent'));
    unset($di);
    gc_collect_cycles();

    expect($reference->get())->toBeNull()->and($entry->read())->toBe('independent');
});

test('a deferred constructor uses the binding at first read and keeps that value afterwards', function (string $class): void {
    $di = (new ContainerBuilder())->build();
    $di->set('dependency', Definition::factory(static fn(): never => throw new RuntimeException('Obsolete factory.')));
    $entry = $di->get($class);
    Assert::assertInstanceOf(DeferredService::class, $entry);

    $di->set('dependency', 'current');
    expect($di->get($class))->toBe($entry)
        ->and($entry->value)->toBe('current');

    $di->set('dependency', 'later');
    $fresh = $di->make($entry::class);
    Assert::assertInstanceOf(DeferredService::class, $fresh);
    expect($entry->value)->toBe('current')
        ->and($fresh->value)->toBe('later');
})->with(['ghost' => LazyService::class, 'proxy' => ProxyService::class]);

test('a replaced dependency failing in an inherited deferred constructor identifies the instance being initialized', function (string $class): void {
    $di = (new ContainerBuilder())->addAlias('report', $class)->build();
    $di->set(DataSource::class, new DataSource(static fn(): string => 'old'));
    $entry = $di->get('report');
    Assert::assertInstanceOf(Report::class, $entry);

    $di->set('other', 'unrelated');
    $di->alias('report', 'other');
    $cause = new ForeignNotFoundException('Missing report data.');
    $di->set(DataSource::class, new DataSource(static fn(): never => throw $cause));
    try {
        Assert::fail('Expected the replaced source to fail, got ' . $entry->value);
    } catch (ResolutionException $error) {
        expect($error->getPrevious())->toBe($cause)
            ->and($error->serviceId)->toBe($class);
    }

    $ready = new DataSource(static fn(): string => 'ready');
    $di->set(DataSource::class, $ready);
    expect($di->get('report'))->toBe('unrelated')
        ->and($di->get($class))->toBe($entry)
        ->and($entry->value)->toBe('ready')
        ->and($entry->source)->toBe($ready);
})->with(['ghost' => LazyReport::class, 'proxy' => ProxyReport::class]);

test('a retargeted dependency is used at initialization while an explicit constructor argument stays fixed', function (string $class): void {
    $di = (new ContainerBuilder())->addAlias(DataSource::class, 'old')->build();
    $old = new DataSource(static fn(): string => 'old');
    $current = new DataSource(static fn(): string => 'current');
    $di->set('old', $old);
    $di->set('current', $current);
    expect($di->get(DataSource::class))->toBe($old);
    $shared = $di->get($class);
    Assert::assertInstanceOf(Report::class, $shared);
    $explicit = $di->make($shared::class, ['source' => $old]);
    Assert::assertInstanceOf(Report::class, $explicit);

    $di->alias(DataSource::class, 'current');
    expect($shared->value)->toBe('current')
        ->and($shared->source)->toBe($current)
        ->and($shared->injected)->toBe($current)
        ->and($shared->named)->toBe($current)
        ->and($shared->configured)->toBe($current)
        ->and($explicit->value)->toBe('old')
        ->and($explicit->source)->toBe($old)
        ->and($explicit->injected)->toBe($current)
        ->and($explicit->named)->toBe($old)
        ->and($explicit->configured)->toBe($current);
})->with(['ghost' => LazyReport::class, 'proxy' => ProxyReport::class]);

test('a late delegator decorates a cached dependency before the deferred constructor reads it', function (string $class): void {
    $di = (new ContainerBuilder())->build();
    $di->set('dependency', 'base');
    expect($di->get('dependency'))->toBe('base');
    $entry = $di->get($class);
    Assert::assertInstanceOf(DeferredService::class, $entry);

    $di->delegator('dependency', static fn(string $value): string => $value . ':decorated');
    expect($entry->value)->toBe('base:decorated')
        ->and($di->get($class))->toBe($entry);
})->with(['ghost' => LazyService::class, 'proxy' => ProxyService::class]);

test('a dependency cannot read an active deferred service and can be replaced for retry', function (string $class): void {
    $di = (new ContainerBuilder())->build();
    $di->set('dependency', Definition::factory(static function () use ($di, $class): string {
        $owner = $di->get($class);
        Assert::assertInstanceOf(DeferredService::class, $owner);
        return $owner->value;
    }));
    $entry = $di->get($class);
    Assert::assertInstanceOf(DeferredService::class, $entry);
    try {
        Assert::fail('The dependency observed partially initialized state: ' . $entry->value);
    } catch (CircularDependencyException $error) {
        expect($error->chain)->toBe([$class, 'dependency', $class]);
    }

    $di->set('dependency', 'ready');
    expect($entry->value)->toBe('ready')
        ->and($di->get($class))->toBe($entry);
})->with(['ghost' => LazyService::class, 'proxy' => ProxyService::class]);

test('a suspended initialization protects both aliases and a failed attempt releases the same object for retry', function (string $class): void {
    $di = (new ContainerBuilder())->addAlias('warm', $class)->addAlias('cold', $class)->build();
    $di->set('dependency', Definition::factory(static function (): string {
        Fiber::suspend('waiting');
        return 'first';
    }));
    $entry = $di->get('warm');
    Assert::assertInstanceOf(DeferredService::class, $entry);
    $owner = new Fiber(static fn(): string => $entry->value);
    expect($owner->start())->toBe('waiting');

    foreach (['warm', 'cold', $class] as $id) {
        expect($di->has($id))->toBeTrue()
            ->and(fn() => $di->get($id))->toThrow(ConcurrentResolutionException::class);
    }

    $cause = new RuntimeException('Initialization interrupted.');
    try {
        $owner->throw($cause);
        Assert::fail('The interruption was lost.');
    } catch (ResolutionException $error) {
        expect($error->getPrevious())->toBe($cause)->and($error->serviceId)->toBe('dependency');
    }

    $di->set('dependency', 'retry');
    expect($di->get('cold'))->toBe($entry)
        ->and($entry->value)->toBe('retry')
        ->and($di->get('warm'))->toBe($entry);
})->with(['ghost' => LazyService::class, 'proxy' => ProxyService::class]);

test('a registered explicit initializer cannot recover its own unfinished object through get', function (bool $proxy): void {
    $di = (new ContainerBuilder())->build();
    $read = static function () use ($di): string {
        if (!$di->has('ready')) {
            $di->get(ContainerLazyObjectTarget::class);
        }
        return 'ready';
    };
    $entry = $proxy
        ? $di->makeProxy(ContainerLazyObjectTarget::class, static fn() => new ContainerLazyObjectTarget($read()))
        : $di->makeLazy(ContainerLazyObjectTarget::class, static function (ContainerLazyObjectTarget $target) use ($read): void {
            $target->__construct($read());
        });
    $di->set(ContainerLazyObjectTarget::class, $entry);

    try {
        Assert::fail('Unexpected initialization result: ' . $entry->read());
    } catch (CircularDependencyException $error) {
        expect($error->chain)->toBe([ContainerLazyObjectTarget::class, ContainerLazyObjectTarget::class]);
    }

    $di->set('ready', true);
    expect($entry->read())->toBe('ready')
        ->and($di->get(ContainerLazyObjectTarget::class))->toBe($entry);
})->with(['ghost' => false, 'proxy' => true]);

test('returning an unfinished object through another route cannot publish it after failure', function (string $route): void {
    $di = (new ContainerBuilder())->build();
    $entry = $di->makeLazy(ContainerLazyObjectTarget::class, static function (ContainerLazyObjectTarget $target) use ($di, $route): void {
        $other = $route === 'fresh' ? $di->make('bridge') : $di->get('bridge');
        Assert::assertInstanceOf(ContainerLazyObjectTarget::class, $other);
        $target->__construct($other === $target ? 'unfinished' : $other->read());
    });
    $result = $entry;
    $supply = static function () use (&$result): ContainerLazyObjectTarget {
        return $result;
    };
    if ($route === 'delegator') {
        $di->set('bridge', 'base');
        $di->delegator('bridge', $supply);
    } elseif ($route === 'external') {
        $external = (new ContainerBuilder())->build();
        $external->set('bridge', $entry);
        $di->addContainer($external);
    } else {
        $di->set('bridge', Definition::factory($supply));
    }

    try {
        Assert::fail('Unexpected initialization result: ' . $entry->read());
    } catch (CircularDependencyException $error) {
        expect($error->chain)->toBe([ContainerLazyObjectTarget::class, 'bridge', ContainerLazyObjectTarget::class]);
    }
    $result = new ContainerLazyObjectTarget('ready');
    if (isset($external)) {
        $external->set('bridge', $result);
    }
    expect($entry->read())->toBe('ready')
        ->and($di->get('bridge'))->toBe($result);
})->with(['shared', 'fresh', 'delegator', 'external']);

test('the next delegator cannot observe a suspended unfinished object', function (): void {
    $di = (new ContainerBuilder())->build();
    $entry = $di->makeLazy(ContainerLazyObjectTarget::class, static function (ContainerLazyObjectTarget $target): void {
        Fiber::suspend();
        $target->__construct('ready');
    });
    $di->set('chain', 'start');
    $di->delegator('chain', static fn() => $entry);
    $di->delegator('chain', static fn(ContainerLazyObjectTarget $target): string => $target->kind());
    $owner = new Fiber(static fn(): string => $entry->read());
    $owner->start();
    expect(fn() => $di->get('chain'))->toThrow(ConcurrentResolutionException::class);
    $owner->resume();
    expect($owner->getReturn())->toBe('ready')
        ->and($di->get('chain'))->toBe('product');
});

test('a factory supplied to a second container cannot move an active initialization to it', function (): void {
    $provider = new class () implements LazyServiceFactoryInterface {
        public function lazy(ContainerValue $container, ProxyFactoryInterface $proxyFactory, array $context = []): object
        {
            return $proxyFactory;
        }
    };
    $di = (new ContainerBuilder())->addFactory('factory', $provider)->build();
    $factory = $di->get('factory');
    Assert::assertInstanceOf(ProxyFactoryInterface::class, $factory);
    $entry = $factory->makeProxy(ContainerLazyObjectTarget::class, static function (): ContainerLazyObjectTarget {
        Fiber::suspend();
        return new ContainerLazyObjectTarget('ready');
    });
    $di->set('service', $entry);
    $owner = new Fiber(static fn(): string => $entry->read());
    $owner->start();
    $second = new Container(new CompositeResolver(), $di, proxyFactory: $factory);
    expect(fn() => $di->get('service'))->toThrow(ConcurrentResolutionException::class);
    $owner->resume();
    expect($owner->getReturn())->toBe('ready')->and($di->get('service'))->toBe($entry);

    $other = $second->makeProxy(ContainerLazyObjectTarget::class, static function () use ($second): ContainerLazyObjectTarget {
        $second->get('service');
        return new ContainerLazyObjectTarget('unexpected');
    });
    $second->set('service', $other);
    expect(fn() => $other->read())->toThrow(CircularDependencyException::class);
});

test('selecting a delegator can suspend initialization of the previously idle input', function (): void {
    $di = (new ContainerBuilder())->build();
    $entry = $di->makeLazy(ContainerLazyObjectTarget::class, static function (ContainerLazyObjectTarget $target): void {
        Fiber::suspend();
        $target->__construct('ready');
    });
    $owner = new Fiber(static fn(): string => $entry->read());
    $di->set('service', $entry);
    $di->set('decorator', Definition::factory(static function () use ($owner): callable {
        $owner->start();
        return static fn(ContainerLazyObjectTarget $target): string => $target->kind();
    }));
    $di->delegator('service', 'decorator');

    expect(fn() => $di->get('service'))->toThrow(ConcurrentResolutionException::class);
    $owner->resume();
    expect($owner->getReturn())->toBe('ready')
        ->and($di->get('service'))->toBe('product');
});

test('abandoning a suspended initializer releases its owner and permits a later retry', function (string $class): void {
    $di = (new ContainerBuilder())->build();
    $di->set('dependency', Definition::factory(static function (): string {
        Fiber::suspend();
        return 'first';
    }));
    $entry = $di->get($class);
    Assert::assertInstanceOf(DeferredService::class, $entry);
    $owner = new Fiber(static fn(): string => $entry->value);
    $owner->start();
    $reference = WeakReference::create($owner);
    unset($owner);
    gc_collect_cycles();

    expect($reference->get())->toBeNull()->and($di->get($class))->toBe($entry);
    $di->set('dependency', 'retry');
    expect($entry->value)->toBe('retry');
})->with(['ghost' => LazyService::class, 'proxy' => ProxyService::class]);

test('container makeLazy defers and performs one public ghost initialization', function (): void {
    $initializations = 0;
    $receiver = null;
    $container = (new ContainerBuilder())->build();

    $lazy = $container->makeLazy(
        ContainerLazyObjectTarget::class,
        static function (ContainerLazyObjectTarget $target) use (&$initializations, &$receiver): void {
            ++$initializations;
            $receiver = $target;
            $target->__construct('ghost');
        },
    );

    expect($lazy)->toBeInstanceOf(ContainerLazyObjectTarget::class)
        ->and($lazy->kind())->toBe('product')
        ->and($initializations)->toBe(0)
        ->and($receiver)->toBeNull()
        ->and($lazy->read())->toBe('ghost')
        ->and($lazy->read())->toBe('ghost')
        ->and($receiver)->toBe($lazy)
        ->and($initializations)->toBe(1);
});

test('container makeProxy defers and reuses one public proxy backing object', function (): void {
    $factoryCalls = 0;
    $receiver = null;
    $backing = new ContainerLazyObjectTarget('proxy');
    $container = (new ContainerBuilder())->build();

    $proxy = $container->makeProxy(
        ContainerLazyObjectTarget::class,
        static function (ContainerLazyObjectTarget $target) use (&$factoryCalls, &$receiver, $backing): ContainerLazyObjectTarget {
            ++$factoryCalls;
            $receiver = $target;
            return $backing;
        },
    );

    expect($proxy)->toBeInstanceOf(ContainerLazyObjectTarget::class)
        ->and($proxy)->not->toBe($backing)
        ->and($proxy->kind())->toBe('product')
        ->and($factoryCalls)->toBe(0)
        ->and($receiver)->toBeNull()
        ->and($proxy->read())->toBe('proxy')
        ->and($proxy->read())->toBe('proxy')
        ->and($receiver)->toBe($proxy)
        ->and($factoryCalls)->toBe(1);

    $backing->value = 'updated through backing';

    expect($proxy->read())->toBe('updated through backing');

    $proxy->value = 'updated through proxy';

    expect($backing->read())->toBe('updated through proxy')
        ->and($factoryCalls)->toBe(1);
});

test('a parent-backed virtual proxy retains the requested child type', function (bool $useContainer): void {
    $factory = $useContainer ? (new ContainerBuilder())->build() : new ProxyFactory();
    $backing = new ContainerLazyObjectTarget('parent backing');
    $receiver = null;
    $create = static function (Container|ProxyFactory $factory) use ($backing, &$receiver): ContainerLazyObjectChild {
        return $factory->makeProxy(
            ContainerLazyObjectChild::class,
            static function (ContainerLazyObjectChild $proxy) use ($backing, &$receiver): ContainerLazyObjectTarget {
                $receiver = $proxy;
                return $backing;
            },
        );
    };

    $proxy = $create($factory);

    expect($receiver)->toBeNull()
        ->and($proxy->read())->toBe('parent backing')
        ->and($receiver)->toBe($proxy)
        ->and($proxy)->not->toBe($backing)
        ->and(new ReflectionClass(ContainerLazyObjectChild::class)->initializeLazyObject($proxy))->toBe($backing);
})->with(['container' => true, 'native adapter' => false]);
