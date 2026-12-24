<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\External\ExternalNotificationProbeContract;

use Closure;
use Componenta\Config\Config;
use Componenta\Config\ContainerValue;
use Componenta\DI\Attribute\EntryId;
use Componenta\DI\Attribute\Lazy;
use Componenta\DI\Attribute\Make;
use Componenta\DI\Attribute\Proxy;
use Componenta\DI\Container;
use Componenta\DI\Definition\Definition;
use Componenta\DI\Exception\InvalidConfigurationException;
use Componenta\DI\Exception\NotFoundException;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Fiber;
use LogicException;
use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;

final readonly class Product
{
    public function __construct(public string $value) {}
}

#[Lazy]
final readonly class LazyProduct
{
    public function __construct(#[EntryId('source')] public string $value) {}
}

#[Proxy]
final readonly class ProxyProduct
{
    public function __construct(#[EntryId('source')] public string $value) {}
}

final class Provider implements ContainerInterface
{
    /** @var array<string,string> */
    public array $entries = [];
    /** @var (Closure(string):void)|null */
    public ?Closure $onHas = null;
    /** @var (Closure(string):void)|null */
    public ?Closure $onGet = null;

    public function has(string $id): bool
    {
        $owns = array_key_exists($id, $this->entries);
        ($this->onHas)?->__invoke($id);
        return $owns;
    }

    public function get(string $id): string
    {
        $value = $this->entries[$id] ?? throw NotFoundException::forService($id);
        ($this->onGet)?->__invoke($id);
        return $value;
    }
}

test('a deferred constructor uses the owner of its dependency at first read', function (string $class, bool $withdraw): void {
    $di = (new ContainerBuilder())->build();
    $di->set('source', 'local');
    $di->delegator('source', static fn(string $value): string => $value . ':decorated');
    $provider = new Provider();
    $provider->entries['source'] = 'external';
    if ($withdraw) {
        $di->addContainer($provider);
    }
    expect($di->get('source'))->toBe($withdraw ? 'external' : 'local:decorated');
    $entry = $di->get($class);
    if (!$entry instanceof LazyProduct && !$entry instanceof ProxyProduct) {
        Assert::fail('Expected a deferred product.');
    }
    expect($entry::class)->toBe($class);

    if ($withdraw) {
        unset($provider->entries['source']);
        $di->notifyExternalEntriesChanged($provider, 'source');
    } else {
        $di->addContainer($provider);
    }

    expect($entry->value)->toBe($withdraw ? 'local:decorated' : 'external')
        ->and($di->get($class))->toBe($entry);
})->with(['ghost' => LazyProduct::class, 'proxy' => ProxyProduct::class])
    ->with(['new owner' => false, 'withdrawn owner' => true]);

test('a deferred initializer is affected only by a notification for an already read ID', function (
    string $dependency,
    string $changedId,
    bool $readBeforeChange,
): void {
    $di = (new ContainerBuilder())->build();
    $provider = new Provider();
    $provider->entries = ['source' => 'external', 'feature' => 'enabled', 'unrelated' => 'lease'];
    $di->addContainer($provider);
    $deferred = $di->get(LazyProduct::class);
    $notified = false;
    $provider->onHas = static function (string $id) use ($di, $provider, $dependency, $changedId, $readBeforeChange, &$notified): void {
        if ($id !== 'source') {
            return;
        }
        $provider->onHas = null;
        if ($readBeforeChange) {
            expect($di->has($dependency))->toBeTrue();
        }
        unset($provider->entries[$changedId]);
        $di->notifyExternalEntriesChanged($provider, $changedId);
        $notified = true;
        if (!$readBeforeChange) {
            expect($di->has($dependency))->toBeFalse();
        }
    };

    Assert::assertInstanceOf(LazyProduct::class, $deferred);
    if ($readBeforeChange && $dependency === $changedId) {
        expect(static fn(): string => $deferred->value)->toThrow(ResolutionException::class, 'external dependency lookup is incomplete');
    }
    expect($deferred->value)->toBe('external')
        ->and($notified)->toBeTrue()
        ->and($di->get(LazyProduct::class))->toBe($deferred);
})->with([
    'reads core before an unrelated change' => [Config::class, 'unrelated', true],
    'reads an external feature before an unrelated change' => ['feature', 'unrelated', true],
    'reads a changed feature before notification' => ['feature', 'feature', true],
    'reads a changed feature after notification' => ['feature', 'feature', false],
]);

function sourceProduct(ContainerValue $value): Product
{
    $source = $value->container->get('source');
    if (!is_string($source)) {
        throw new LogicException('Expected a string source.');
    }
    return new Product($source);
}

test('a notified ownership lookup cannot share its pre-notification fallback', function (bool $availabilityOnly): void {
    $builder = new ContainerBuilder();
    $factory = $availabilityOnly
        ? static fn(ContainerValue $value): Product => new Product($value->container->has('source') ? 'external' : 'local')
        : sourceProduct(...);
    if (!$availabilityOnly) {
        $builder->addService('source', 'local');
    }
    $di = $builder->addFactory('consumer', $factory)
        ->addFactory('previously.shared', $factory)
        ->build();
    $provider = new Provider();
    $di->addContainer($provider);
    $previouslyShared = $di->get('previously.shared');
    expect($previouslyShared)->toEqual(new Product('local'));
    $provider->onHas = static function (string $id) use ($provider): void {
        if ($id === 'source') {
            $provider->onHas = null;
            Fiber::suspend('checked ownership');
        }
    };

    $fiber = new Fiber(static fn(): mixed => $di->get('consumer'));
    expect($fiber->start())->toBe('checked ownership');
    $provider->entries['source'] = 'external';
    $di->notifyExternalEntriesChanged($provider, 'source');
    $fiber->resume();

    expect($fiber->getReturn())->toEqual(new Product('local'));
    $fresh = $di->get('consumer');
    expect($fresh)->toEqual(new Product('external'))
        ->and($di->get('consumer'))->toBe($fresh)
        ->and($di->get('previously.shared'))->toBe($previouslyShared);
})->with(['get' => false, 'has' => true]);

test('provider retrieval is superseded only by a matching external notification', function (bool $affectsSource): void {
    $di = (new ContainerBuilder())
        ->addFactory('consumer', sourceProduct(...))
        ->build();
    $provider = new Provider();
    $provider->entries = ['source' => 'before'];
    $di->addContainer($provider);
    $provider->onGet = static function (string $id) use ($provider): void {
        if ($id === 'source') {
            $provider->onGet = null;
            Fiber::suspend('retrieved value');
        }
    };

    $fiber = new Fiber(static fn(): mixed => $di->get('consumer'));
    expect($fiber->start())->toBe('retrieved value');
    $changedId = $affectsSource ? 'source' : 'unrelated';
    $provider->entries[$changedId] = 'after';
    $di->notifyExternalEntriesChanged($provider, $changedId);
    $fiber->resume();

    expect($fiber->getReturn())->toEqual(new Product('before'));
    $current = $di->get('consumer');
    expect($current)->toEqual(new Product($affectsSource ? 'after' : 'before'))
        ->and($di->get('consumer'))->toBe($current);
    if (!$affectsSource) {
        expect($current)->toBe($fiber->getReturn());
    }
})->with(['matching ID' => true, 'unrelated ID' => false]);

test('explicit lazy initialization retries a superseded external read on the same object', function (bool $proxy, bool $affected): void {
    $di = (new ContainerBuilder())->build();
    $provider = new Provider();
    $provider->entries['source'] = 'before';
    $di->addContainer($provider);
    $read = static function () use ($di): string {
        $value = $di->get('source');
        Assert::assertIsString($value);
        return $value;
    };
    $entry = $proxy
        ? $di->makeProxy(Product::class, static fn(): Product => new Product($read()))
        : $di->makeLazy(Product::class, static function (Product $product) use ($read): void {
            $product->__construct($read());
        });
    $provider->onGet = static function (string $id) use ($provider, $di, $affected): void {
        $provider->onGet = null;
        $changed = $affected ? $id : 'unrelated';
        $provider->entries[$changed] = 'after';
        $di->notifyExternalEntriesChanged($provider, $changed);
    };

    if ($affected) {
        expect(static fn(): string => $entry->value)->toThrow(ResolutionException::class, 'external dependency lookup is incomplete');
    }
    expect($entry->value)->toBe($affected ? 'after' : 'before');
})->with(['ghost' => false, 'proxy' => true])
    ->with(['matching ID' => true, 'unrelated ID' => false]);

final readonly class FallibleProduct
{
    public function __construct(public string $value, private LogicException $failure) {}

    public function __destruct()
    {
        if ($this->value === 'before') {
            throw $this->failure;
        }
    }
}

function rejectedProxyCause(Closure $initialize, string $serviceId, LogicException $failure): ResolutionException
{
    try {
        $initialize();
    } catch (ResolutionException $error) {
        expect($error->serviceId)->toBe($serviceId)
            ->and($error->getPrevious())->toBe($failure);
        $cause = $failure->getPrevious();
        Assert::assertInstanceOf(ResolutionException::class, $cause);
        expect($cause->serviceId)->toBe($serviceId);
        return $cause;
    }

    Assert::fail('Expected the proxy result to be discarded.');
}

test('discarding a superseded proxy result keeps both failures and permits a retry', function (bool $injected): void {
    $di = (new ContainerBuilder())->build();
    $provider = new Provider();
    $provider->entries['source'] = 'before';
    $di->addContainer($provider);
    $failure = new LogicException('failed to discard the old value');
    $factory = static function () use ($di, $failure): FallibleProduct {
        $source = $di->get('source');
        Assert::assertIsString($source);
        return new FallibleProduct($source, $failure);
    };
    if ($injected) {
        $di->set(FallibleProduct::class, Definition::factory($factory));
        $entry = $di->call(static fn(#[Make, Proxy] FallibleProduct $product): FallibleProduct => $product);
        Assert::assertInstanceOf(FallibleProduct::class, $entry);
    } else {
        $entry = $di->makeProxy(FallibleProduct::class, $factory);
    }
    $provider->onGet = static function (string $id) use ($provider): void {
        $provider->onGet = null;
        Fiber::suspend($id);
    };
    $lookup = new Fiber(static fn(): string => $entry->value);
    expect($lookup->start())->toBe('source');
    $provider->entries['source'] = 'after';
    $di->notifyExternalEntriesChanged($provider, 'source');

    $cause = rejectedProxyCause($lookup->resume(...), FallibleProduct::class, $failure);
    expect($cause->getMessage())->toContain('external dependency lookup is incomplete');
    expect($entry->value)->toBe('after');
})->with(['explicit proxy' => false, 'injected proxy' => true]);

test('a failed discard preserves the configured proxy entry and the incompatible backing type', function (): void {
    $di = (new ContainerBuilder())->build();
    $failure = new LogicException('failed to discard the incompatible product');
    $di->set('proxy.backing', Definition::factory(static fn(): FallibleProduct => new FallibleProduct('before', $failure)));
    $entry = $di->call(static fn(#[Make('proxy.backing'), Proxy] Product $product): Product => $product);
    Assert::assertInstanceOf(Product::class, $entry);

    $cause = rejectedProxyCause(static fn(): string => $entry->value, 'proxy.backing', $failure);
    expect($cause->getMessage())->toContain(Product::class, FallibleProduct::class);

    $di->set('proxy.backing', Definition::factory(static fn(): Product => new Product('corrected')));
    expect($entry->value)->toBe('corrected');
});

test('a provider retrieval uses the mutation state of its observed nested read for publication', function (string $consumer, string $change, bool $affected): void {
    $di = (new ContainerBuilder())
        ->addServices([
            'value' => $change === 'same null' ? null : 'before',
            'retarget' => 'after',
        ])
        ->addFactory('consumer', sourceProduct(...))
        ->addFactory('previously.shared', sourceProduct(...))
        ->build();
    if ($change === 'signed zero') {
        $di->set('value', 0.0);
    }
    if ($change === 'same decorated base' || $change === 'same base with canonical pipeline') {
        $decorations = 0;
        $di->alias('value', 'value.base');
        $di->set('value.base', 'before');
        $decoratedId = $change === 'same decorated base' ? 'value' : 'value.base';
        $di->delegator($decoratedId, static function () use (&$decorations): string {
            return ++$decorations === 1 ? 'before' : 'after';
        });
        if ($decoratedId === 'value.base') {
            expect($di->get($decoratedId))->toBe('before');
        }
    }
    $provider = new class ($di) implements ContainerInterface {
        public bool $pause = false;

        public function __construct(private readonly Container $di) {}

        public function has(string $id): bool
        {
            return $id === 'source';
        }

        public function get(string $id): string
        {
            if (!$this->has($id)) {
                throw NotFoundException::forService($id);
            }
            $value = $this->di->get('value');
            if ($value === null) {
                $value = 'before';
            } elseif (is_float($value)) {
                $value = fdiv(1.0, $value) < 0 ? 'after' : 'before';
            }
            if (!is_string($value)) {
                throw new LogicException('Expected the current value.');
            }
            if ($this->pause) {
                $this->pause = false;
                Fiber::suspend('read source');
            }
            return $value;
        }
    };
    $di->addContainer($provider);
    $shared = $di->get('previously.shared');
    expect($shared)->toEqual(new Product('before'));
    $expectedType = match ($consumer) {
        'consumer' => Product::class,
        LazyProduct::class => LazyProduct::class,
        ProxyProduct::class => ProxyProduct::class,
        default => throw new LogicException('Expected a known consumer.'),
    };
    $deferred = null;
    if ($expectedType !== Product::class) {
        $deferred = $di->get($consumer);
        Assert::assertInstanceOf($expectedType, $deferred);
    }
    $id = $affected ? 'value' : 'unrelated';
    $registration = null;
    if ($change === 'pending append') {
        $di->delegator('other.product', 'other.decorator');
        $candidate = new Provider();
        $candidate->entries[$id] = 'after';
        $candidate->onHas = static function (string $entry) use ($candidate): void {
            if ($entry === 'other.decorator') {
                $candidate->onHas = null;
                Fiber::suspend('inspecting provider');
            }
        };
        $registration = new Fiber(static fn() => $di->addContainer($candidate));
        expect($registration->start())->toBe('inspecting provider');
    }

    $provider->pause = true;
    $fiber = new Fiber(static fn(): mixed => $deferred === null ? $di->get('consumer') : $deferred->value);
    expect($fiber->start())->toBe('read source');

    if ($registration !== null) {
        $registration->resume();
        expect($registration->isTerminated())->toBeTrue();
    } elseif ($change === 'append') {
        $other = new Provider();
        $other->entries[$id] = 'after';
        $di->addContainer($other);
    } else {
        match ($change) {
            'set' => $di->set($id, 'after'),
            'alias' => $di->alias($id, 'retarget'),
            'delegator' => $di->delegator($id, static fn(): string => 'after'),
            'same scalar' => $di->set('value', 'before'),
            'same null' => $di->set('value', null),
            'same decorated base', 'same base with canonical pipeline' => $di->set('value.base', 'before'),
            'signed zero' => $di->set('value', -0.0),
            default => throw new LogicException('Expected a nested read mutation.'),
        };
    }

    if ($deferred !== null && $affected) {
        expect(static fn(): mixed => $fiber->resume())->toThrow(ResolutionException::class, 'external dependency lookup is incomplete');
    } else {
        $fiber->resume();
        expect($fiber->getReturn())->toEqual($deferred === null ? new Product('before') : 'before');
    }

    $current = $di->get($consumer);
    expect($di->get('source'))->toBe($affected ? 'after' : 'before')
        ->and($di->get('previously.shared'))->toBe($shared);
    Assert::assertInstanceOf($expectedType, $current);
    expect($current->value)->toBe($affected ? 'after' : 'before')
        ->and($di->get($consumer))->toBe($current);
    if ($deferred !== null) {
        expect($current)->toBe($deferred);
    } else {
        expect($current === $fiber->getReturn())->toBe(!$affected);
    }
})->with(['factory' => 'consumer', 'ghost' => LazyProduct::class, 'proxy' => ProxyProduct::class])
    ->with([
        'replaced observed binding' => ['set', true],
        'replaced unrelated binding' => ['set', false],
        'retargeted observed binding' => ['alias', true],
        'retargeted unrelated binding' => ['alias', false],
        'decorated observed binding' => ['delegator', true],
        'decorated unrelated binding' => ['delegator', false],
        'registered observed owner' => ['append', true],
        'registered unrelated owner' => ['append', false],
        'registration already in progress takes over the observed value' => ['pending append', true],
        'registration already in progress takes over an unrelated value' => ['pending append', false],
        'republished the same scalar' => ['same scalar', false],
        'republished the same null' => ['same null', false],
        'republished a scalar with a requested alias pipeline' => ['same decorated base', true],
        'republished a scalar with only a canonical pipeline' => ['same base with canonical pipeline', false],
        'changed the sign of zero' => ['signed zero', true],
    ]);

test('registration stops reconsidering a reopened alias after its pending read is superseded', function (bool $nested, bool $triggerFirst): void {
    $di = (new ContainerBuilder())
        ->addServices(['local' => 'current', 'trigger' => 'ready'])
        ->addFactory('consumer', sourceProduct(...))
        ->build();
    $di->alias('route', Config::class);
    $source = new Provider();
    $source->entries = ['source' => 'before'];
    $candidate = new Provider();
    $source->onGet = static function () use ($di, $source, $nested, $candidate, $triggerFirst): void {
        $source->onGet = null;
        $ids = $triggerFirst ? ['trigger', 'route'] : ['route', 'trigger'];
        $values = [];
        foreach ($ids as $id) {
            $values[$id] = $di->get($id);
        }
        expect($values['route'])->toBeInstanceOf(Config::class)->and($values['trigger'])->toBe('ready');
        if ($nested) {
            $di->addContainer($candidate);
        } else {
            Fiber::suspend('read protected alias');
        }
    };
    $di->addContainer($source);
    $read = new Fiber(static fn(): mixed => $di->get('consumer'));

    $candidate->entries = ['marker' => 'registered'];
    $candidate->onHas = static function (string $id) use ($di): void {
        if ($id === 'route') {
            throw new LogicException('A superseded read no longer requires an owner.');
        }
        if ($id === 'trigger') {
            $di->alias('route', 'local');
        }
    };
    if ($nested) {
        $read->start();
    } else {
        expect($read->start())->toBe('read protected alias');
        $di->addContainer($candidate);
        $read->resume();
    }
    $candidate->onHas = null;

    expect($di->get('marker'))->toBe('registered')
        ->and($di->get('route'))->toBe('current')
        ->and($read->getReturn())->toEqual(new Product('before'))
        ->and($di->get('consumer'))->not->toBe($read->getReturn());
})->with(['registration in a different execution' => false, 'registration inside the read' => true])
    ->with(['protected alias first' => false, 'trigger first' => true]);

final readonly class SuspendingSource implements ContainerInterface
{
    /** @param Closure():string $read */
    public function __construct(private Closure $read) {}

    public function has(string $id): bool
    {
        return $id === 'source';
    }

    public function get(string $id): string
    {
        if (!$this->has($id)) {
            throw NotFoundException::forService($id);
        }
        $value = ($this->read)();
        if (Fiber::getCurrent() !== null) {
            Fiber::suspend($value);
        }
        return $value;
    }
}

test('an ownership notification between reads invalidates the first answer during registration', function (): void {
    $di = (new ContainerBuilder())
        ->addService('value', 'local')
        ->addFactory('consumer', sourceProduct(...))
        ->build();
    $di->addContainer(new SuspendingSource(static function () use ($di): string {
        $value = $di->get('value');
        Assert::assertIsString($value);
        if ($value === 'original') {
            $di->has('trigger');
        }
        return $value;
    }));
    $earlier = new Provider();
    $earlier->entries = ['value' => 'original'];
    $di->addContainer($earlier);
    $first = new Fiber(static fn(): mixed => $di->get('source'));
    expect($first->start())->toBe('original');

    $candidate = new Provider();
    $candidate->entries = ['value' => 'after'];
    $candidate->onHas = static function (string $id) use ($candidate): void {
        if ($id === 'trigger') {
            $candidate->onHas = null;
            Fiber::suspend('inspecting provider');
        }
    };
    $registration = new Fiber(static fn() => $di->addContainer($candidate));
    expect($registration->start())->toBe('inspecting provider');
    unset($earlier->entries['value']);
    $di->notifyExternalEntriesChanged($earlier, 'value');
    $second = new Fiber(static fn(): mixed => $di->get('consumer'));
    expect($second->start())->toBe('local');
    $registration->resume();
    $second->resume();
    $first->resume();

    expect($first->getReturn())->toBe('original')
        ->and($second->getReturn())->toEqual(new Product('local'))
        ->and($di->get('value'))->toBe('after')
        ->and($di->get('consumer'))->toEqual(new Product('after'));
});

test('registration inspects only unfinished reads that a candidate could take over', function (string $scenario): void {
    $di = (new ContainerBuilder())
        ->addService('value', 'before')
        ->addFactory('consumer', sourceProduct(...))
        ->build();
    $earlier = new Provider();
    $earlier->entries = ['source' => 'before'];
    if ($scenario === 'current external owner') {
        $earlier->entries['value'] = 'before';
    }
    $di->addContainer($earlier);

    $fiber = null;
    if ($scenario !== 'ordinary registration') {
        $earlier->onGet = static function (string $id) use ($earlier, $di): void {
            if ($id === 'source') {
                $earlier->onGet = null;
                expect($di->get('value'))->toBe('before');
                Fiber::suspend('read source');
            }
        };
        $fiber = new Fiber(static fn(): mixed => $di->get('consumer'));
        expect($fiber->start())->toBe('read source');
    }

    $candidate = new Provider();
    $candidate->entries = ['value' => 'after', 'candidate.marker' => 'registered'];
    $cause = new LogicException('Expected the observed ownership probe to fail.');
    $calls = 0;
    $candidate->onHas = static function (string $id) use ($cause, &$calls): void {
        if ($id === 'value') {
            ++$calls;
            throw $cause;
        }
    };

    if ($scenario === 'ownership failure') {
        try {
            $di->addContainer($candidate);
            Assert::fail('A failed ownership check must prevent publication.');
        } catch (InvalidConfigurationException $error) {
            expect($error->getPrevious())->toBe($cause);
        }
        expect($calls)->toBe(1)
            ->and($di->has('candidate.marker'))->toBeFalse();
    } else {
        $di->addContainer($candidate);
        expect($calls)->toBe(0)
            ->and($di->get('candidate.marker'))->toBe('registered');
    }

    if ($fiber !== null) {
        $fiber->resume();
        expect($fiber->getReturn())->toEqual(new Product('before'))
            ->and($di->get('consumer'))->toBe($fiber->getReturn());
    }
})->with(['ordinary registration', 'current external owner', 'ownership failure']);

final class CaseDecorator
{
    public static function lower(string $value): string
    {
        return strtolower($value);
    }

    public static function upper(string $value): string
    {
        return strtoupper($value);
    }
}

test('registration refreshes a delegator added after its owner was checked for an external read', function (): void {
    $lower = CaseDecorator::class . '::lower';
    $upper = CaseDecorator::class . '::upper';
    $di = (new ContainerBuilder())
        ->addServices(['product' => 'Example', 'route' => $lower, 'trigger' => $lower])
        ->build();
    $earlier = new Provider();
    $earlier->entries = ['source' => 'ready'];
    $candidate = new Provider();
    $candidate->entries = ['route' => $upper, 'trigger' => $upper];
    $candidate->onHas = static function (string $id) use ($di, $earlier): void {
        if ($id === 'trigger') {
            $earlier->onHas = static function (string $id) use ($di, $earlier): void {
                if ($id === 'trigger') {
                    $earlier->onHas = null;
                    $di->delegator('product', 'route');
                    expect($di->get('product'))->toBe('example');
                }
            };
        }
    };
    $earlier->onGet = static function () use ($di, $candidate, $earlier): void {
        $earlier->onGet = null;
        $di->resolve('route');
        $di->resolve('trigger');
        $di->addContainer($candidate);
    };
    $di->addContainer($earlier);

    expect($di->get('source'))->toBe('ready')
        ->and($di->get('route'))->toBe($upper)
        ->and($di->get('product'))->toBe('EXAMPLE');
});

test('a pending read replaces a provisional delegator dependency during ownership inspection', function (): void {
    $owner = __NAMESPACE__ . '\\LateOwner_' . bin2hex(random_bytes(6));
    $lower = CaseDecorator::class . '::lower';
    $upper = CaseDecorator::class . '::upper';
    $di = (new ContainerBuilder())
        ->addServices(['product' => 'Example', $owner => $lower])
        ->addFactory('consumer', sourceProduct(...))
        ->build();
    $di->delegator('product', [$owner, 'upper']);
    $di->addContainer(new SuspendingSource(static function () use ($di, $owner): string {
        $value = $di->call($owner, ['value' => 'Example']);
        Assert::assertIsString($value);
        return $value;
    }));
    $read = new Fiber(static fn(): mixed => $di->get('consumer'));
    $candidate = new Provider();
    $candidate->entries = [$owner => $upper];
    $candidate->onHas = static function (string $id) use ($di, $owner, $candidate, $read): void {
        if ($id === $owner) {
            $candidate->onHas = null;
            class_alias(CaseDecorator::class, $owner);
            expect($di->get('product'))->toBe('EXAMPLE')
                ->and($read->start())->toBe('example');
        }
    };

    $di->addContainer($candidate);
    $read->resume();

    expect($read->getReturn())->toEqual(new Product('example'))
        ->and($di->resolve($owner))->toBe($upper)
        ->and($di->get('consumer'))->toEqual(new Product('EXAMPLE'));
});

test('registration reuses ordinary provider answers across lookup modes', function (string $entryId): void {
    $lower = CaseDecorator::class . '::lower';
    $di = (new ContainerBuilder())
        ->addService('decorated', 'Example')
        ->addFactory('consumer', sourceProduct(...))
        ->build();
    $di->set($entryId, $lower);
    $di->delegator('decorated', $entryId);
    $earlier = new Provider();
    $earlier->entries = ['source' => 'read source'];
    $candidate = new Provider();
    $candidate->entries = [$entryId => CaseDecorator::class . '::upper'];

    $earlierChecks = $candidateChecks = 0;
    $earlier->onGet = static function (string $id) use ($di, $entryId, $lower, $earlier, $candidate, &$earlierChecks, &$candidateChecks): void {
        if ($id !== 'source') {
            return;
        }
        $earlier->onGet = null;
        expect($di->get($entryId))->toBe($lower)
            ->and($di->call($entryId, ['value' => 'Example']))->toBe('example');
        $earlier->onHas = static function (string $id) use ($entryId, &$earlierChecks): void {
            if ($id === $entryId) {
                ++$earlierChecks;
            }
        };
        $candidate->onHas = static function (string $id) use ($entryId, &$candidateChecks): void {
            if ($id === $entryId) {
                ++$candidateChecks;
            }
        };

        try {
            $di->addContainer($candidate);
        } finally {
            $earlier->onHas = $candidate->onHas = null;
        }
    };
    $di->addContainer($earlier);

    expect($di->get('consumer'))->toEqual(new Product('read source'))
        ->and($earlierChecks)->toBeLessThanOrEqual(2)
        ->and($candidateChecks)->toBe(1)
        ->and($di->get('decorated'))->toBe('EXAMPLE');
})->with(['text ID' => 'value', 'numeric ID' => '42']);

test('ownership probes do not add their own reads to the retrieval registration checklist', function (): void {
    $di = (new ContainerBuilder())
        ->addService('value', 'before')
        ->addFactory('consumer', sourceProduct(...))
        ->build();
    $candidate = new Provider();
    $candidate->entries = ['read.during.probe' => 'candidate value'];
    $checks = [];
    $availability = [];
    $candidate->onHas = static function (string $id) use ($di, &$checks, &$availability): void {
        $checks[] = $id;
        if ($id === 'value') {
            $availability[] = $di->has('read.during.probe');
        }
    };
    $source = new Provider();
    $source->entries = ['source' => 'before'];
    $source->onGet = static function (string $id) use ($di, $source, $candidate, &$checks, &$availability): void {
        if ($id === 'source') {
            $source->onGet = null;
            expect($di->get('value'))->toBe('before');
            $di->addContainer($candidate);
            expect($checks)->toBe(['value'])
                ->and($availability)->toBe([false]);
        }
    };
    $di->addContainer($source);

    $value = $di->get('consumer');

    expect($checks)->toBe(['value', 'value', 'read.during.probe'])
        ->and($availability)->toBe([false, true])
        ->and($value)->toEqual(new Product('before'))
        ->and($di->get('consumer'))->toBe($value)
        ->and($di->get('read.during.probe'))->toBe('candidate value');
});
