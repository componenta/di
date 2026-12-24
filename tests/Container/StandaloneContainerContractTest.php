<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Container\StandaloneContainerContract;

use Closure;
use Componenta\Config\Config;
use Componenta\Config\DependencyDefinitions;
use Componenta\Config\Environment;
use Componenta\DI\Attribute\Lazy;
use Componenta\DI\Attribute\Proxy;
use Componenta\DI\CallableExecutorInterface;
use Componenta\DI\CallableResolver;
use Componenta\DI\Container;
use Componenta\DI\Definition\ReferenceDefinition;
use Componenta\DI\Exception\AttributeCompositionException;
use Componenta\DI\Exception\ConcurrentResolutionException;
use Componenta\DI\Exception\InvalidConfigurationException;
use Componenta\DI\Exception\NotFoundException;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\Internal\AliasResolver;
use Componenta\DI\Internal\ContainerConstruction;
use Componenta\DI\Internal\CycleGuard;
use Componenta\DI\Internal\DelegatorRegistry;
use Componenta\DI\Internal\EntryCache;
use Componenta\DI\Resolver\Entry\CompositeResolver;
use Componenta\DI\Resolver\Entry\EntryParameters;
use Componenta\DI\Resolver\Entry\EntryResolverInterface;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Componenta\DI\Tests\Support\ForeignNotFoundException;
use Fiber;
use LogicException;
use Psr\Container\ContainerInterface;

final readonly class StandaloneProduct
{
    /** @param array<string|int,mixed> $parameters */
    public function __construct(public array $parameters) {}
}

final class StandaloneEntryResolver implements EntryResolverInterface
{
    public function can(string $id): bool
    {
        return $id === 'product';
    }

    public function resolve(string $id, EntryParameters $params): mixed
    {
        if (!$this->can($id)) {
            throw new NotFoundException('Missing entry: ' . $id);
        }
        return new StandaloneProduct($params->values);
    }
}

test('a container can use an entry resolver without runtime definition support', function (): void {
    $container = new Container(
        new StandaloneEntryResolver(),
        (new ContainerBuilder())->build(),
        aliases: ['alias' => 'product'],
        services: ['provided' => 'value'],
    );
    expect($container->get('provided'))->toBe('value');
    $first = $container->get('alias');
    $fresh = $container->make('product', ['value' => 'fresh']);
    if (!$fresh instanceof StandaloneProduct) {
        throw new \LogicException('Expected the standalone product.');
    }

    expect($first)->toBeInstanceOf(StandaloneProduct::class)
        ->and($container->get('product'))->toBe($first)
        ->and($fresh->parameters)->toBe(['value' => 'fresh'])
        ->and(fn() => $container->set('product', new ReferenceDefinition('different')))
        ->toThrow(InvalidConfigurationException::class, 'Definition of type "' . ReferenceDefinition::class . '" is not supported.')
        ->and($container->get('product'))->toBe($first);
});

test('standalone container bootstrap accepts typed core services and rejects inconsistent replacements', function (): void {
    $environment = new Environment(['MODE' => 'standalone']);
    $config = new Config([], $environment);
    $executor = (new ContainerBuilder())->build();
    $container = ContainerConstruction::create(
        new StandaloneEntryResolver(),
        new AliasResolver(),
        $executor,
        bootstrapServices: [Config::class => $config, Environment::class => $environment],
    );

    expect($container->get(Config::class))->toBe($config)
        ->and($container->get(Environment::class))->toBe($environment)
        ->and(fn() => ContainerConstruction::create(
            new StandaloneEntryResolver(),
            new AliasResolver(),
            $executor,
            bootstrapServices: [Config::class => $environment],
        ))->toThrow(
            InvalidConfigurationException::class,
            'Bootstrap service "' . Config::class . '" must implement ' . Config::class . '; got ' . Environment::class . '.',
        );
});

test('standalone container bootstrap refuses ids outside the supported core services', function (string|int $id): void {
    expect(fn() => ContainerConstruction::create(
        new StandaloneEntryResolver(),
        new AliasResolver(),
        (new ContainerBuilder())->build(),
        bootstrapServices: [$id => new \stdClass()],
    ))->toThrow(InvalidConfigurationException::class, 'Unsupported bootstrap service id "' . $id . '".');
})->with(['application', Container::class, 7]);

test('standalone construction rejects protected alias sources before attaching its resolver', function (string $id): void {
    $resolver = new CompositeResolver(new StandaloneEntryResolver());
    $executor = (new ContainerBuilder())->build();
    $seed = new StandaloneProduct(['source' => 'seed']);
    expect(fn() => new Container(
        $resolver,
        $executor,
        aliases: [$id => 'product'],
        services: ['seed' => $seed],
    ))->toThrow(InvalidConfigurationException::class, 'Cannot replace protected DI alias "' . $id . '".');

    $container = new Container($resolver, $executor, services: ['seed' => $seed]);

    expect($container->get(ContainerInterface::class))->toBe($container)
        ->and($container->get('seed'))->toBe($seed);
})->with([
    Container::class,
    ContainerInterface::class,
    CallableExecutorInterface::class,
    Config::class,
    Environment::class,
    DependencyDefinitions::class,
    'config',
]);

test('standalone construction preserves the canonical config alias and application aliases to core services', function (): void {
    $environment = new Environment(['MODE' => 'standalone']);
    $config = new Config([], $environment);
    $container = ContainerConstruction::create(
        new StandaloneEntryResolver(),
        new AliasResolver([
            'config' => Config::class,
            'application.config' => 'config',
            'application.container' => ContainerInterface::class,
        ]),
        (new ContainerBuilder())->build(),
        bootstrapServices: [Config::class => $config, Environment::class => $environment],
    );

    expect($container->get('config'))->toBe($config)
        ->and($container->get('application.config'))->toBe($config)
        ->and($container->get('application.container'))->toBe($container)
        ->and($container->get(Config::class))->toBe($config)
        ->and($container->get(Environment::class))->toBe($environment);
});

test('standalone construction rejects an indirect reserved config alias through a mutable application alias', function (): void {
    expect(fn() => new Container(
        new StandaloneEntryResolver(),
        (new ContainerBuilder())->build(),
        aliases: ['config' => 'application.config', 'application.config' => Config::class],
    ))->toThrow(InvalidConfigurationException::class, 'Cannot replace protected DI alias "config".');
});

final class StandaloneProxyProduct
{
    public string $value = 'default';
}

final class StandaloneProxyFactory implements \Componenta\DI\ProxyFactoryInterface
{
    /** @var list<string> */
    public array $calls = [];

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param callable(T):void $initializer
     * @return T
     */
    public function makeLazy(string $class, callable $initializer): object
    {
        $this->calls[] = 'lazy';
        return (new \Componenta\DI\ProxyFactory())->makeLazy($class, $initializer);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param callable(T):T $factory
     * @return T
     */
    public function makeProxy(string $class, callable $factory): object
    {
        $this->calls[] = 'proxy';
        return (new \Componenta\DI\ProxyFactory())->makeProxy($class, $factory);
    }
}

test('standalone lazy and proxy creation uses the supplied proxy factory', function (): void {
    $factory = new StandaloneProxyFactory();
    $container = new Container(
        new StandaloneEntryResolver(),
        (new ContainerBuilder())->build(),
        proxyFactory: $factory,
    );
    $lazy = $container->makeLazy(StandaloneProxyProduct::class, static function (StandaloneProxyProduct $entry): void {
        $entry->value = 'initialized';
    });
    $proxy = $container->makeProxy(StandaloneProxyProduct::class, static function (): StandaloneProxyProduct {
        $entry = new StandaloneProxyProduct();
        $entry->value = 'factory';
        return $entry;
    });

    expect($factory->calls)->toBe(['lazy', 'proxy'])
        ->and($lazy->value)->toBe('initialized')
        ->and($proxy->value)->toBe('factory');
});

test('standalone construction rejects two supplied services for the same canonical id', function (): void {
    $resolver = new CompositeResolver(new StandaloneEntryResolver());
    $executor = (new ContainerBuilder())->build();
    $aliases = ['public' => 'internal', 'internal' => 'source'];

    expect(fn() => new Container($resolver, $executor, aliases: $aliases, services: ['source' => null, 'public' => false]))
        ->toThrow(InvalidConfigurationException::class, 'Canonical DI id "source" has multiple bindings');

    $container = new Container($resolver, $executor, aliases: $aliases, services: ['public' => null]);
    expect($container->has('source'))->toBeTrue()
        ->and($container->get('source'))->toBeNull()
        ->and($container->get('public'))->toBeNull();
});

test('standalone shared lookups preserve supplied values through alias retarget and replacement', function (): void {
    $container = new Container(
        new StandaloneEntryResolver(),
        (new ContainerBuilder())->build(),
        aliases: ['requested' => 'first', 'sibling' => 'first'],
        services: ['first' => null, 'second' => false],
    );

    expect($container->get('requested'))->toBeNull()
        ->and($container->get('requested'))->toBeNull()
        ->and($container->get('sibling'))->toBeNull()
        ->and($container->get('first'))->toBeNull();

    $container->alias('requested', 'second');

    expect($container->get('requested'))->toBeFalse()
        ->and($container->get('requested'))->toBeFalse()
        ->and($container->get('sibling'))->toBeNull()
        ->and($container->get('second'))->toBeFalse();

    $replacement = new StandaloneProduct(['source' => 'replacement']);
    $container->set('second', $replacement);

    expect($container->get('requested'))->toBe($replacement)
        ->and($container->get('requested'))->toBe($replacement)
        ->and($container->get('second'))->toBe($replacement)
        ->and($container->get('sibling'))->toBeNull();
});

test('standalone cache seeds keep caller reference changes out of cold and warmed aliases', function (bool $warm): void {
    $original = new StandaloneProduct(['source' => 'original']);
    $seed = $original;
    $container = new Container(
        new StandaloneEntryResolver(),
        (new ContainerBuilder())->build(),
        aliases: ['first.alias' => 'seed', 'second.alias' => 'seed'],
        services: ['seed' => &$seed],
    );
    if ($warm) {
        expect($container->get('first.alias'))->toBe($original);
    }
    $seed = new StandaloneProduct(['source' => 'caller replacement']);

    expect($container->get('first.alias'))->toBe($original)
        ->and($container->get('second.alias'))->toBe($original)
        ->and($container->get('seed'))->toBe($original)
        ->and($seed)->not->toBe($original);
})->with(['cold aliases' => false, 'warmed alias' => true]);

test('standalone entry replacement does not write through a caller seed reference', function (): void {
    $original = new StandaloneProduct(['source' => 'original']);
    $seed = $original;
    $container = new Container(
        new StandaloneEntryResolver(),
        (new ContainerBuilder())->build(),
        aliases: ['alias' => 'seed'],
        services: ['seed' => &$seed],
    );
    expect($container->get('alias'))->toBe($original);
    $replacement = new StandaloneProduct(['source' => 'container replacement']);

    $container->set('seed', $replacement);

    expect($seed)->toBe($original)
        ->and($container->get('seed'))->toBe($replacement)
        ->and($container->get('alias'))->toBe($replacement);
});

test('standalone core bootstrap isolates protected entries from supplied seed reference cells', function (): void {
    $original = new \stdClass();
    $seed = $original;
    $container = ContainerConstruction::create(
        new StandaloneEntryResolver(),
        new AliasResolver(['core.alias' => ContainerInterface::class]),
        (new ContainerBuilder())->build(),
        cache: new EntryCache([ContainerInterface::class => &$seed]),
    );
    expect($seed)->toBe($original);
    $seed = new \stdClass();

    expect($container->get(ContainerInterface::class))->toBe($container)
        ->and($container->get('core.alias'))->toBe($container)
        ->and($seed)->not->toBe($container);
});

test('standalone seed ownership preserves nested references and service object identity', function (): void {
    $nested = 'initial';
    $object = new \stdClass();
    $service = ['nested' => &$nested, 'object' => $object];
    $container = new Container(
        new StandaloneEntryResolver(),
        (new ContainerBuilder())->build(),
        services: ['seed' => &$service],
    );
    $nested = 'updated';
    $service['caller.only'] = true;
    $value = $container->get('seed');

    expect($value)->toBe(['nested' => 'updated', 'object' => $object]);
});

test('standalone mutations refresh supplied delegator pipelines for affected requested ids', function (): void {
    $decorators = (new ContainerBuilder())->addService(
        'selected.decorator',
        static fn(StandaloneProduct $entry): StandaloneProduct => new StandaloneProduct($entry->parameters + ['decorator' => 'initial']),
    )->build();
    $container = ContainerConstruction::create(
        new StandaloneEntryResolver(),
        new AliasResolver(['requested' => 'first']),
        (new ContainerBuilder())->build(),
        cache: new EntryCache([
            'first' => new StandaloneProduct(['source' => 'first']),
            'second' => new StandaloneProduct(['source' => 'second']),
        ]),
        delegators: new DelegatorRegistry($decorators),
    );
    $container->delegator('first', 'selected.decorator');
    $container->delegator('requested', 'selected.decorator');

    expect($container->get('first'))->toEqual(new StandaloneProduct(['source' => 'first', 'decorator' => 'initial']))
        ->and($container->get('requested'))->toEqual(new StandaloneProduct(['source' => 'first', 'decorator' => 'initial']));

    $decorators->set('selected.decorator', static fn(StandaloneProduct $entry): StandaloneProduct => new StandaloneProduct($entry->parameters + ['decorator' => 'replacement']));
    $container->set('requested', new StandaloneProduct(['source' => 'replacement']));
    $first = $container->get('first');

    expect($first)->toEqual(new StandaloneProduct(['source' => 'replacement', 'decorator' => 'replacement']))
        ->and($container->get('requested'))->toEqual(new StandaloneProduct(['source' => 'replacement', 'decorator' => 'replacement']));

    $decorators->set('selected.decorator', static fn(StandaloneProduct $entry): StandaloneProduct => new StandaloneProduct($entry->parameters + ['decorator' => 'retargeted']));
    $container->alias('requested', 'second');
    $requested = $container->get('requested');

    expect($requested)->toEqual(new StandaloneProduct(['source' => 'second', 'decorator' => 'retargeted']))
        ->and($container->get('requested'))->toBe($requested)
        ->and($container->get('first'))->toBe($first)
        ->and($container->get('second'))->toEqual(new StandaloneProduct(['source' => 'second']));
});

final class StandaloneDecoratorExecutor implements CallableExecutorInterface
{
    public Container $container;

    /** @param array<string,Closure(Container):callable> $selectors */
    public function __construct(private readonly array $selectors) {}

    public function call(mixed $callable, array $params = []): mixed
    {
        throw new LogicException('Delegators invoke the selected callable directly.');
    }

    public function resolve(mixed $callable): callable
    {
        if (!is_string($callable) || !isset($this->selectors[$callable])) {
            throw new LogicException('Expected the application decorator token.');
        }
        return ($this->selectors[$callable])($this->container);
    }
}

/** @return Closure(StandaloneProduct):StandaloneProduct */
function standaloneDecorator(string $label): Closure
{
    return static fn(StandaloneProduct $entry): StandaloneProduct => new StandaloneProduct($entry->parameters + ['decorator' => $label]);
}

/**
 * @param Closure(Container):callable $select
 * @param array<string,mixed> $services
 * @param array<string,string> $aliases
 */
function standaloneDelegatedContainer(Closure $select, array $services, array $aliases = []): Container
{
    $executor = new StandaloneDecoratorExecutor(['selected.decorator' => $select]);
    $container = new Container(new StandaloneEntryResolver(), $executor, aliases: $aliases, services: $services);
    $executor->container = $container;
    $container->delegator('product', 'selected.decorator');
    return $container;
}

function boundDecorator(Container $container, string $id): Closure
{
    $decorator = $container->get($id);
    if (!$decorator instanceof Closure) {
        throw new LogicException('Expected a bound decorator.');
    }
    return $decorator;
}

test('a missing PSR dependency during delegator selection reports the requested entry and permits retry', function (): void {
    $failure = new ForeignNotFoundException('Missing decorator dependency.');
    $container = standaloneDelegatedContainer(
        static fn(Container $di): Closure => $di->has('available')
            ? standaloneDecorator('ready')
            : throw $failure,
        [],
    );

    try {
        $container->get('product');
        throw new LogicException('Expected the selection to fail.');
    } catch (ResolutionException $error) {
        expect($error->serviceId)->toBe('product')
            ->and($error->getPrevious())->toBe($failure);
    }

    $container->set('available', true);
    $product = $container->get('product');
    expect($product)->toEqual(new StandaloneProduct(['decorator' => 'ready']))
        ->and($container->get('product'))->toBe($product);
});

test('custom standalone delegators track the selected service and its current alias target', function (bool $nativeLookup): void {
    $container = standaloneDelegatedContainer(
        $nativeLookup
            ? static fn(Container $container): callable => new CallableResolver($container)->resolve('active.decorator')
            : static fn(Container $container): Closure => boundDecorator($container, 'active.decorator'),
        ['first.decorator' => standaloneDecorator('initial'), 'second.decorator' => standaloneDecorator('second')],
        ['active.decorator' => 'first.decorator'],
    );
    $first = $container->get('product');
    expect($first)->toEqual(new StandaloneProduct(['decorator' => 'initial']));

    $container->set('unrelated', standaloneDecorator('unrelated'));
    expect($container->get('product'))->toBe($first);

    $container->set('first.decorator', standaloneDecorator('replacement'));
    expect($container->get('product'))->toEqual(new StandaloneProduct(['decorator' => 'replacement']));

    $container->alias('active.decorator', 'second.decorator');
    $second = $container->get('product');
    expect($second)->toEqual(new StandaloneProduct(['decorator' => 'second']));

    $container->set('first.decorator', standaloneDecorator('retired'));
    expect($container->get('product'))->toBe($second);
})->with(['public get' => false, 'resolvable lookup' => true]);

test('a busy cached dependency still invalidates the selected delegator when replaced', function (): void {
    $di = standaloneDelegatedContainer(static function (Container $di): Closure {
        try {
            $di->get('dependency');
        } catch (ConcurrentResolutionException) {
            return standaloneDecorator('busy');
        }
        return standaloneDecorator('available');
    }, []);
    $job = $di->makeProxy(StandaloneProduct::class, static function (): StandaloneProduct {
        Fiber::suspend('paused');
        return new StandaloneProduct(['old']);
    });
    $di->set('dependency', $job);
    expect($di->get('dependency'))->toBe($job);
    $fiber = new Fiber(static fn(): array => $job->parameters);
    expect($fiber->start())->toBe('paused');
    try {
        expect($di->get('product'))->toEqual(new StandaloneProduct(['decorator' => 'busy']));
    } finally {
        $fiber->resume();
    }

    $di->set('dependency', new StandaloneProduct(['replacement']));
    $product = $di->get('product');
    expect($product)->toEqual(new StandaloneProduct(['decorator' => 'available']))
        ->and($di->get('product'))->toBe($product);
});

test('custom standalone delegators refresh a route selected by a previously missing binding', function (): void {
    $container = standaloneDelegatedContainer(
        static fn(Container $container): Closure => boundDecorator(
            $container,
            $container->has('override.decorator') ? 'override.decorator' : 'default.decorator',
        ),
        ['default.decorator' => standaloneDecorator('default')],
    );
    expect($container->get('product'))->toEqual(new StandaloneProduct(['decorator' => 'default']));

    $container->set('override.decorator', standaloneDecorator('override'));

    expect($container->get('product'))->toEqual(new StandaloneProduct(['decorator' => 'override']));
});

#[Lazy, Proxy]
final class ConflictingDecorator
{
    public string $name = 'conflict';
}

test('standalone selection follows public availability when a provider knows an unresolvable entry', function (): void {
    $container = standaloneDelegatedContainer(
        static fn(Container $di): Closure => standaloneDecorator($di->has(ConflictingDecorator::class) ? 'known' : 'absent'),
        [],
    );
    expect($container->get('product'))->toEqual(new StandaloneProduct(['decorator' => 'absent']));

    $container->addContainer((new ContainerBuilder())->build());

    expect($container->has(ConflictingDecorator::class))->toBeTrue();
    $current = $container->get('product');
    expect($current)->toEqual(new StandaloneProduct(['decorator' => 'known']))
        ->and($container->get('product'))->toBe($current);
});

test('delegators sharing an id refresh only the routes taken over by a new provider', function (): void {
    $executor = new StandaloneDecoratorExecutor([
        'public' => static fn(Container $di): Closure => boundDecorator($di, ConflictingDecorator::class),
        'optional' => static fn(Container $di): callable => new CallableResolver($di)->resolve(ConflictingDecorator::class),
    ]);
    $container = new Container(new CompositeResolver(), $executor, services: [
        'first' => new StandaloneProduct([]),
        'second' => new StandaloneProduct([]),
        ConflictingDecorator::class => standaloneDecorator('local'),
    ]);
    $executor->container = $container;
    $container->delegator('first', 'public');
    $container->delegator('second', 'optional');
    $optional = $container->get('second');
    expect($container->get('first'))->toEqual(new StandaloneProduct(['decorator' => 'local']))
        ->and($optional)->toEqual(new StandaloneProduct(['decorator' => 'local']));

    $container->addContainer((new ContainerBuilder())->build());

    expect(fn() => $container->get('first'))->toThrow(AttributeCompositionException::class)
        ->and($container->get('second'))->toBe($optional);
});

test('nested standalone decoration preserves the dependencies of each selection', function (bool $inFiber): void {
    $container = standaloneDelegatedContainer(
        static function (Container $container): Closure {
            $route = $container->get('decoration.route');
            if (!is_string($route)) {
                throw new LogicException('Expected a decorator service name.');
            }
            return boundDecorator($container, $route);
        },
        [
            'decoration.route' => 'decorator',
            'locale' => 'en',
            'decorator.en' => standaloneDecorator('initial'),
            'decorator.fr' => standaloneDecorator('translated'),
        ],
    );
    $container->delegator('decoration.route', static function (string $prefix, ContainerInterface $container): string {
        $locale = $container->get('locale');
        if (!is_string($locale)) {
            throw new LogicException('Expected a locale.');
        }
        return $prefix . '.' . $locale;
    });

    $read = static function () use ($container, $inFiber): mixed {
        if (!$inFiber) {
            return $container->get('product');
        }
        $fiber = new Fiber(static fn(): mixed => $container->get('product'));
        $fiber->start();
        return $fiber->getReturn();
    };
    $initial = $read();
    expect($initial)->toEqual(new StandaloneProduct(['decorator' => 'initial']));

    $container->set('locale', 'fr');
    expect($read())->toBe($initial);

    $container->set('decorator.en', standaloneDecorator('replacement'));
    expect($read())->toEqual(new StandaloneProduct(['decorator' => 'replacement']));
})->with(['main execution' => false, 'Fiber' => true]);

test('external notifications release obsolete IDs as a standalone delegator changes owners', function (bool $registering): void {
    $provider = new class () implements ContainerInterface {
        public string $id = 'owner.initial';
        public bool $pauseOnNextCheck = false;

        public function has(string $id): bool
        {
            if ($this->pauseOnNextCheck) {
                $this->pauseOnNextCheck = false;
                Fiber::suspend('checking ownership');
            }
            return $id === $this->id;
        }

        public function get(string $id): Closure
        {
            if ($id !== $this->id) {
                throw new NotFoundException($id);
            }
            return standaloneDecorator($id);
        }
    };
    $container = standaloneDelegatedContainer(
        static fn(Container $container): Closure => boundDecorator($container, $provider->id),
        [],
    );
    $container->addContainer($provider);
    expect($container->get('product'))->toEqual(new StandaloneProduct(['decorator' => $provider->id]));

    $registration = null;
    if ($registering) {
        $candidate = (new ContainerBuilder())->addService('candidate', true)->build();
        $provider->pauseOnNextCheck = true;
        $registration = new Fiber(static fn() => $container->addContainer($candidate));
        expect($registration->start())->toBe('checking ownership');
    }
    gc_collect_cycles();
    $before = memory_get_usage();

    for ($index = 0; $index < 512; ++$index) {
        $oldId = $provider->id;
        $provider->id = str_pad('owner.rotating.' . $index, 4096, '_');
        $container->notifyExternalEntriesChanged($provider, $oldId);
        $result = $container->get('product');
        if (!$result instanceof StandaloneProduct || $result->parameters !== ['decorator' => $provider->id]) {
            throw new LogicException('The delegator must use the current external owner.');
        }
    }
    unset($oldId, $result);
    gc_collect_cycles();
    $retained = memory_get_usage() - $before;

    if ($registration !== null) {
        $registration->resume();
        expect($registration->isTerminated())->toBeTrue()->and($container->get('candidate'))->toBeTrue();
    }
    // Retaining the generated IDs would take two megabytes even before map overhead.
    expect($retained)->toBeLessThan(512 * 1024);
})->with(['idle registry' => false, 'suspended registration' => true]);

test('custom standalone delegators publish a selection only while its observed bindings stay current', function (
    bool $suspended,
    bool $affected,
): void {
    $selection = 0;
    $changedId = $affected ? 'actual.decorator' : 'unrelated';
    $container = standaloneDelegatedContainer(
        static function (Container $container) use (&$selection, $suspended, $changedId): Closure {
            $decorator = boundDecorator($container, 'actual.decorator');
            if (++$selection === 1) {
                if ($suspended) {
                    Fiber::suspend('selected');
                } else {
                    $container->set($changedId, standaloneDecorator('replacement'));
                }
            }
            return $decorator;
        },
        ['actual.decorator' => standaloneDecorator('initial')],
    );
    if ($suspended) {
        $fiber = new Fiber(static fn(): mixed => $container->get('product'));
        expect($fiber->start())->toBe('selected');
        expect($container->has($changedId))->toBe($affected);
        $container->set($changedId, standaloneDecorator('replacement'));
        $fiber->resume();
        $first = $fiber->getReturn();
    } else {
        $first = $container->get('product');
    }
    expect($first)->toEqual(new StandaloneProduct(['decorator' => 'initial']));

    $current = $container->get('product');
    if ($affected) {
        expect($current)->toEqual(new StandaloneProduct(['decorator' => 'replacement']));
    } else {
        expect($current)->toBe($first);
    }
    expect($container->get('product'))->toBe($current)
        ->and($selection)->toBe($affected ? 2 : 1);
})->with(['reentrant' => false, 'suspended' => true])->with(['related' => true, 'unrelated' => false]);

test('standalone construction rejects a cycle guard until its existing resolution is complete', function (): void {
    $guard = new CycleGuard();
    $executor = (new ContainerBuilder())->build();
    $build = static fn(): Container => ContainerConstruction::create(
        new StandaloneEntryResolver(),
        new AliasResolver(['requested' => 'product']),
        $executor,
        cycleGuard: $guard,
    );
    $guard->enter('product');

    try {
        expect($build)->toThrow(InvalidConfigurationException::class, 'An active cycle guard');
    } finally {
        $guard->leave('product');
    }

    expect($build()->get('requested'))->toEqual(new StandaloneProduct([]));
});
