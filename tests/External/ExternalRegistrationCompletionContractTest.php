<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\External\ExternalRegistrationCompletionContract;

use Closure;
use Componenta\Config\ContainerValue;
use Componenta\DI\Attribute\EntryId;
use Componenta\DI\Attribute\Lazy;
use Componenta\DI\Attribute\Make;
use Componenta\DI\Attribute\Proxy;
use Componenta\DI\Container;
use Componenta\DI\Definition\Definition;
use Componenta\DI\Exception\InvalidCallableException;
use Componenta\DI\Exception\InvalidConfigurationException;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Fiber;
use LogicException;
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

final readonly class InjectedProxy
{
    public function __construct(#[Make('proxy.backing'), Proxy] public Product $product) {}
}

final readonly class OwnershipContainer implements ContainerInterface
{
    /**
     * @param array<string, mixed> $entries
     * @param Closure(string):bool|null $onHas
     * @param Closure(string):void|null $onGet
     */
    public function __construct(private array $entries, private ?Closure $onHas = null, private ?Closure $onGet = null) {}

    public function has(string $id): bool
    {
        return $this->onHas === null ? array_key_exists($id, $this->entries) : ($this->onHas)($id);
    }

    public function get(string $id): mixed
    {
        $this->onGet?->__invoke($id);
        return $this->entries[$id] ?? throw new LogicException('Unexpected external lookup: ' . $id);
    }
}

test('registration ownership probes allow nested lookups without reentering an existing provider', function (bool $read, bool $takeover): void {
    $local = static fn(Product $entry): Product => new Product($entry->value . ':local');
    $remote = static fn(Product $entry): Product => new Product($entry->value . ':remote');
    $container = (new ContainerBuilder())
        ->addServices(['entry' => new Product('base'), 'owner' => $local])
        ->addDelegator('entry', 'owner')
        ->build();
    $state = new class () {
        public bool $armed = false;
        public bool $insideProbe = false;
        public bool $reentered = false;
        /** @var list<mixed> */
        public array $nested = [];
    };
    $existing = new OwnershipContainer([], static function (string $id) use ($container, $read, $state): bool {
        if ($id !== 'owner' || !$state->armed) {
            return false;
        }
        if ($state->insideProbe) {
            $state->reentered = true;
            throw new LogicException('The same ownership callback was entered recursively.');
        }
        $state->insideProbe = true;
        try {
            $state->nested[] = $read ? $container->get($id) : $container->has($id);
        } finally {
            $state->insideProbe = false;
        }
        return false;
    });
    $container->addContainer($existing);
    $warm = $container->get('entry');
    $candidate = new OwnershipContainer($takeover ? ['owner' => $remote] : ['candidate.entry' => 'registered']);

    $state->armed = true;
    $container->addContainer($candidate);
    $state->armed = false;

    expect($state->reentered)->toBeFalse()
        ->and($state->nested)->not->toBeEmpty();
    foreach ($state->nested as $result) {
        expect($result)->toBe($read ? $local : true);
    }
    $entry = $container->get('entry');
    if ($takeover) {
        expect($entry)->toEqual(new Product('base:remote'))
            ->and($container->get('entry'))->toBe($entry);
    } else {
        expect($entry)->toBe($warm)
            ->and($container->get('candidate.entry'))->toBe('registered');
    }
})->with(['get' => true, 'has' => false])
    ->with(['new owner' => true, 'unaffected entry' => false]);

test('lookups that skip an active owner do not cache a dependent result', function (bool $duringRegistration, bool $factory): void {
    $local = static fn(Product $entry): Product => new Product($entry->value . ':local');
    $remote = static fn(Product $entry): Product => new Product($entry->value . ':remote');
    $builder = (new ContainerBuilder())->addService('owner', $local);
    if ($factory) {
        $builder->addService('inspection.trigger', new Product('trigger'))->addDelegator('inspection.trigger', 'owner');
        $builder->addFactory('entry', static function (ContainerValue $value): Product {
            $owner = $value->container->get('owner');
            if (!$owner instanceof Closure) {
                throw new LogicException('Expected the selected callback.');
            }
            $entry = $owner(new Product('base'));
            if (!$entry instanceof Product) {
                throw new LogicException('Expected a decorated product.');
            }
            return $entry;
        });
    } else {
        $builder->addService('entry', new Product('base'))->addDelegator('entry', 'owner');
    }
    $container = $builder->build();
    $state = new class () {
        public bool $armed = false;
        public mixed $nested = null;
    };
    $owner = new OwnershipContainer(['owner' => $remote], static function (string $id) use ($container, $state): bool {
        if ($id !== 'owner') {
            return false;
        }
        if ($state->armed) {
            $state->armed = false;
            $state->nested = $container->get('entry');
        }
        return true;
    });
    $container->addContainer($owner);
    $state->armed = true;
    if ($duringRegistration) {
        $container->addContainer(new OwnershipContainer(['candidate.entry' => 'registered']));
    } else {
        expect($container->get('owner'))->toBe($remote);
    }

    expect($state->nested)->toEqual(new Product('base:local'));
    $entry = $container->get('entry');
    expect($entry)->toEqual(new Product('base:remote'))
        ->and($container->get('entry'))->toBe($entry);
})->with(['provider registration' => true, 'ordinary lookup' => false])
    ->with(['factory' => true, 'delegator' => false]);

test('a nested registration can change ownership that consulted the existing registry', function (bool $introducesFeature): void {
    $local = static fn(Product $entry): Product => new Product($entry->value . ':local');
    $remote = static fn(Product $entry): Product => new Product($entry->value . ':remote');
    $container = (new ContainerBuilder())
        ->addServices(['entry' => new Product('base'), 'owner' => $local])
        ->addDelegator('entry', 'owner')
        ->build();
    $candidate = new OwnershipContainer([$introducesFeature ? 'feature' : 'unrelated' => true]);
    $state = new class () {
        public bool $armed = false;
        public mixed $nested = null;
    };
    $provider = new OwnershipContainer(['owner' => $remote], static function (string $id) use ($container, $candidate, $state): bool {
        if ($id !== 'owner') {
            return false;
        }
        if ($state->armed) {
            $state->armed = false;
            $container->addContainer($candidate);
            $state->nested = $container->get('entry');
        }
        return $container->has('feature');
    });
    $container->addContainer($provider);
    $state->armed = true;

    $container->addContainer($candidate);
    $resolved = $container->get('entry');

    expect($state->nested)->toEqual(new Product('base:local'))
        ->and($container->get('owner'))->toBe($introducesFeature ? $remote : $local)
        ->and($resolved)->toEqual(new Product($introducesFeature ? 'base:remote' : 'base:local'))
        ->and($container->get('entry'))->toBe($resolved);
    expect($container->has($introducesFeature ? 'feature' : 'unrelated'))->toBeTrue()
        ->and($container->get($introducesFeature ? 'feature' : 'unrelated'))->toBeTrue();
})->with(['registration enables the earlier owner' => true, 'registration leaves ownership unchanged' => false]);

test('an attached container caches its result only after its dependency has a complete route', function (bool $provisional): void {
    $root = (new ContainerBuilder())->addService('source', 'local')->build();
    $attached = (new ContainerBuilder())
        ->addFactory('job', static function () use ($root): Product {
            $value = $root->get('source');
            if (!is_string($value)) {
                throw new LogicException('Expected a source name.');
            }
            return new Product($value);
        })
        ->build();
    $state = new class () {
        public bool $armed = false;
        public mixed $nested = null;
    };
    $root->addContainer(new OwnershipContainer(['source' => 'remote'], static function (string $id) use ($root, $state): bool {
        if ($id !== 'source') {
            return false;
        }
        if ($state->armed) {
            $state->armed = false;
            $state->nested = $root->get('job');
        }
        return true;
    }));
    $root->addContainer($attached);
    $state->armed = $provisional;

    $source = $root->get('source');
    $resolved = $root->get('job');

    expect($source)->toBe('remote')
        ->and($state->nested)->toEqual($provisional ? new Product('local') : null)
        ->and($resolved)->toEqual(new Product('remote'))
        ->and($attached->get('job'))->toBe($resolved);
})->with(['reentrant lookup' => true, 'ordinary lookup' => false]);

test('an incomplete route in one execution leaves a shared factory in another Fiber eligible for caching', function (): void {
    $root = (new ContainerBuilder())->addService('source', 'local')->build();
    $probe = new class () {
        public bool $active = false;
        public bool $reentered = false;
    };
    $root->addContainer(new OwnershipContainer(['source' => 'remote'], static function (string $id) use ($root, $probe): bool {
        if ($id !== 'source') {
            return false;
        }
        if ($probe->active) {
            $probe->reentered = true;
            return false;
        }
        $probe->active = true;
        try {
            return $root->get('source') === 'local';
        } finally {
            $probe->active = false;
        }
    }));
    $attached = (new ContainerBuilder())->addFactory('job', static function (): Product {
        if (Fiber::getCurrent() !== null) {
            Fiber::suspend();
        }
        return new Product('complete');
    })->build();
    $root->addContainer($attached);
    $pending = new Fiber(static fn(): mixed => $root->get('job'));
    $pending->start();

    $source = $root->get('source');
    $pending->resume();

    expect($probe->reentered)->toBeFalse()
        ->and($source)->toBe('remote')
        ->and($pending->getReturn())->toEqual(new Product('complete'))
        ->and($root->get('job'))->toBe($pending->getReturn());
});

function deferredProduct(Container $container, string $type): LazyProduct|ProxyProduct|Product
{
    $product = $container->get($type);
    return match (true) {
        $product instanceof InjectedProxy => $product->product,
        $product instanceof LazyProduct, $product instanceof ProxyProduct => $product,
        default => throw new LogicException('Expected a deferred product.'),
    };
}

test('a shared deferred object retries initialization after an incomplete external lookup', function (string $type, string $entryId, bool $prewarm): void {
    $container = (new ContainerBuilder())->addService('source', 'local')
        ->addFactory('proxy.backing', static function (ContainerValue $value): Product {
            $source = $value->container->get('source');
            if (!is_string($source)) {
                throw new LogicException('Expected a source name.');
            }
            return new Product($source);
        })->build();
    $state = new class () {
        public bool $armed = false;
        public ?string $provisional = null;
        public ?ResolutionException $failure = null;
        public LazyProduct|ProxyProduct|Product|null $entry = null;
    };
    $container->addContainer(new OwnershipContainer(['source' => 'remote'], static function (string $id) use ($container, $type, $state): bool {
        if ($id !== 'source') {
            return false;
        }
        if ($state->armed) {
            $state->armed = false;
            $entry = $state->entry ??= deferredProduct($container, $type);
            try {
                /** @throws ResolutionException A native lazy property access can run the initializer. */
                $state->provisional = $entry->value;
            } catch (ResolutionException $failure) {
                $state->failure = $failure;
            }
        }
        return true;
    }));
    $state->entry = $prewarm ? deferredProduct($container, $type) : null;
    $state->armed = true;

    $source = $container->get('source');
    $resolved = deferredProduct($container, $type);

    expect($source)->toBe('remote')
        ->and($state->provisional)->toBeNull()
        ->and($state->failure)->toBeInstanceOf(ResolutionException::class)
        ->and($state->failure?->getMessage())->toContain($entryId)
        ->and($state->failure?->serviceId)->toBe($entryId)
        ->and($resolved)->toBe($state->entry)
        ->and($resolved->value)->toBe('remote');
})->with([
    'lazy ghost' => [LazyProduct::class, LazyProduct::class],
    'virtual proxy' => [ProxyProduct::class, ProxyProduct::class],
    'injected proxy' => [InjectedProxy::class, 'proxy.backing'],
])
    ->with(['published before the probe' => true, 'published during the probe' => false]);

test('interleaved incomplete lookups leave both lazy objects available for a fresh attempt', function (bool $alreadyIncomplete): void {
    $lookup = static function () use ($alreadyIncomplete): mixed {
        $container = (new ContainerBuilder())
            ->addService('source', 'local')
            ->addFactory('proxy.backing', static function (ContainerValue $value): Product {
                $source = $value->container->get('source');
                if (!is_string($source)) {
                    throw new LogicException('Expected a source name.');
                }
                if ($source === 'local') {
                    Fiber::suspend($source);
                }
                return new Product($source);
            })
            ->build();
        $entry = deferredProduct($container, InjectedProxy::class);
        $state = new class () {
            public bool $armed = false;
            public mixed $earlierLookup = null;
            public ?string $provisional = null;
            public ?ResolutionException $failure = null;
        };
        $container->addContainer(new OwnershipContainer(['source' => 'remote'], static function (string $id) use (
            $container,
            $entry,
            $alreadyIncomplete,
            $state,
        ): bool {
            if ($id !== 'source') {
                return false;
            }
            if ($state->armed) {
                $state->armed = false;
                if ($alreadyIncomplete) {
                    $state->earlierLookup = $container->get('source');
                }
                try {
                    /** @throws ResolutionException A native lazy property access can run the initializer. */
                    $state->provisional = $entry->value;
                } catch (ResolutionException $failure) {
                    $state->failure = $failure;
                }
            }
            return true;
        }));
        $state->armed = true;
        $source = $container->get('source');
        expect($state->earlierLookup)->toBe($alreadyIncomplete ? 'local' : null)
            ->and($state->provisional)->toBeNull()
            ->and($state->failure?->serviceId)->toBe('proxy.backing')
            ->and($entry->value)->toBe('remote');

        return $source;
    };

    $first = new Fiber($lookup);
    $second = new Fiber($lookup);
    expect($first->start())->toBe('local')
        ->and($second->start())->toBe('local');

    $first->resume();
    $second->resume();

    expect($first->getReturn())->toBe('remote')
        ->and($second->getReturn())->toBe('remote');
})->with(['first partial lookup' => false, 'another partial lookup within the same Fiber' => true]);

test('an ownership notification invalidates a confirmation from a nested registration', function (): void {
    $local = static fn(Product $entry): Product => new Product($entry->value . ':local');
    $remote = static fn(Product $entry): Product => new Product($entry->value . ':remote');
    $container = (new ContainerBuilder())
        ->addServices(['entry' => new Product('base'), 'owner' => $local])
        ->addDelegator('entry', 'owner')
        ->build();
    $candidate = new OwnershipContainer(['candidate.entry' => 'registered']);
    $state = new class () {
        public bool $armed = false;
        public bool $owns = true;
        public ?OwnershipContainer $provider = null;
        public mixed $nested = null;
    };
    $provider = new OwnershipContainer(['owner' => $remote], static function (string $id) use ($container, $candidate, $state): bool {
        if ($id !== 'owner') {
            return false;
        }
        if ($state->armed) {
            $state->armed = false;
            $container->addContainer($candidate);
            $state->owns = false;
            $container->notifyExternalEntriesChanged($state->provider ?? throw new LogicException('Expected a registered provider.'), $id);
            $state->nested = $container->get('entry');
        }
        return $state->owns;
    });
    $state->provider = $provider;
    $container->addContainer($provider);
    $state->armed = true;

    $container->addContainer($candidate);

    $stored = $container->get('entry');
    expect($state->nested)->toEqual(new Product('base:local'))
        ->and($stored)->toEqual(new Product('base:local'))
        ->and($stored)->not->toBe($state->nested)
        ->and($container->get('entry'))->toBe($stored);
});

test('a registration ownership probe is isolated to its execution while suspended', function (): void {
    $local = static fn(Product $entry): Product => new Product($entry->value . ':local');
    $remote = static fn(Product $entry): Product => new Product($entry->value . ':remote');
    $container = (new ContainerBuilder())
        ->addServices(['entry' => new Product('base'), 'owner' => $local])
        ->addDelegator('entry', 'owner')
        ->build();
    $state = new class () {
        public bool $pause = false;
        public mixed $nested = null;
    };
    $existing = new OwnershipContainer(['owner' => $remote], static function (string $id) use ($container, $state): bool {
        if ($id !== 'owner') {
            return false;
        }
        if ($state->pause && Fiber::getCurrent() !== null) {
            $state->pause = false;
            Fiber::suspend('checking ownership');
            $state->nested = $container->get($id);
        }
        return true;
    });
    $container->addContainer($existing);
    $warm = $container->get('entry');
    $state->pause = true;
    $registration = new Fiber(static fn() => $container->addContainer(new OwnershipContainer(['candidate.entry' => 'registered'])));

    expect($registration->start())->toBe('checking ownership')
        ->and($container->get('owner'))->toBe($remote)
        ->and($container->has('candidate.entry'))->toBeFalse();
    $registration->resume();

    expect($state->nested)->toBe($local)
        ->and($container->get('entry'))->toBe($warm)
        ->and($container->get('candidate.entry'))->toBe('registered');
});

test('a failed registration releases its ownership probe before retry', function (): void {
    $local = static fn(Product $entry): Product => new Product($entry->value . ':local');
    $remote = static fn(Product $entry): Product => new Product($entry->value . ':remote');
    $container = (new ContainerBuilder())
        ->addServices(['entry' => new Product('base'), 'owner' => $local])
        ->addDelegator('entry', 'owner')
        ->build();
    $state = new class () {
        public ?LogicException $failure = null;
    };
    $existing = new OwnershipContainer(['owner' => $remote], static function (string $id) use ($state): bool {
        if ($id !== 'owner') {
            return false;
        }
        if ($state->failure !== null) {
            throw $state->failure;
        }
        return true;
    });
    $container->addContainer($existing);
    $warm = $container->get('entry');
    $candidate = new OwnershipContainer(['candidate.entry' => 'registered']);
    $failure = new LogicException('Ownership inspection failed.');
    $state->failure = $failure;

    try {
        $container->addContainer($candidate);
        throw new LogicException('Expected registration to fail.');
    } catch (InvalidConfigurationException $exception) {
        expect($exception->getPrevious())->toBe($failure);
    }
    expect($container->has('candidate.entry'))->toBeFalse();
    $state->failure = null;

    expect($container->get('owner'))->toBe($remote);
    $container->addContainer($candidate);
    expect($container->get('candidate.entry'))->toBe('registered')
        ->and($container->get('entry'))->toBe($warm);
});

test('external registration refreshes stale owner evidence after a nested membership change', function (): void {
    $local = static fn(Product $entry): Product => new Product($entry->value . ':local');
    $existing = static fn(Product $entry): Product => new Product($entry->value . ':existing');
    $selected = static fn(Product $entry): Product => new Product($entry->value . ':selected');
    $container = (new ContainerBuilder())
        ->addServices(['entry' => new Product('base'), 'owner' => $local])
        ->addDelegator('entry', 'owner')
        ->build();
    $state = new class () {
        public bool $armed = false;
        public bool $owns = true;
    };
    $added = new OwnershipContainer(['nested.entry' => 'registered']);
    $earlier = new OwnershipContainer(['owner' => $existing], static function (string $id) use ($container, $added, $state): bool {
        if ($id !== 'owner') {
            return false;
        }
        $owned = $state->owns;
        if ($state->armed) {
            $state->armed = false;
            $container->addContainer($added);
            $state->owns = false;
        }
        return $owned;
    });
    $container->addContainer($earlier);
    $previous = $container->get('entry');
    $state->armed = true;

    $container->addContainer(new OwnershipContainer(['owner' => $selected]));
    $current = $container->get('entry');

    expect($previous)->toEqual(new Product('base:existing'))
        ->and($current)->toEqual(new Product('base:selected'))
        ->and($current)->not->toBe($previous)
        ->and($container->get('entry'))->toBe($current)
        ->and($container->get('owner'))->toBe($selected)
        ->and($container->get('nested.entry'))->toBe('registered');
});

test('a provider added during another dependency check can release an already inspected owner', function (bool $introducesFeature): void {
    $local = static fn(Product $entry): Product => new Product($entry->value . ':local');
    $original = static fn(Product $entry): Product => new Product($entry->value . ':original');
    $replacement = static fn(Product $entry): Product => new Product($entry->value . ':replacement');
    $container = (new ContainerBuilder())->addServices([
        'entry' => new Product('base'),
        'trigger' => new Product('trigger'),
        'owner' => $local,
        'trigger.owner' => $local,
    ])->addDelegator('entry', 'owner')->addDelegator('trigger', 'trigger.owner')->build();
    $addition = new OwnershipContainer([$introducesFeature ? 'feature' : 'unrelated' => true]);
    $state = new class () {
        public bool $armed = false;
        public int $candidateChecks = 0;
    };
    $existing = new OwnershipContainer(['owner' => $original], static function (string $id) use ($container, $addition, $state): bool {
        if ($id === 'trigger.owner' && $state->armed) {
            $state->armed = false;
            $container->addContainer($addition);
        }
        return $id === 'owner' && !$container->has('feature');
    });
    $candidate = new OwnershipContainer(['owner' => $replacement], static function (string $id) use ($state): bool {
        if ($id !== 'owner') {
            return false;
        }
        ++$state->candidateChecks;
        return true;
    });
    $container->addContainer($existing);
    $warm = $container->get('entry');
    $state->armed = true;

    $container->addContainer($candidate);

    $checksDuringRegistration = $state->candidateChecks;
    expect($container->get('owner'))->toBe($introducesFeature ? $replacement : $original)
        ->and($warm)->toEqual(new Product('base:original'));
    if ($introducesFeature) {
        expect($container->get('entry'))->toEqual(new Product('base:replacement'));
    } else {
        expect($container->get('entry'))->toBe($warm);
    }
    expect($checksDuringRegistration)->toBe($introducesFeature ? 1 : 0);
    expect($container->has($introducesFeature ? 'feature' : 'unrelated'))->toBeTrue()
        ->and($container->get($introducesFeature ? 'feature' : 'unrelated'))->toBeTrue();
})->with(['registry-dependent owner releases the entry' => true, 'unrelated append preserves ownership' => false]);

test('external registration refreshes a candidate answer that used an earlier registry', function (bool $mounted, ?bool $readByValue, bool $appendInsideProbe): void {
    $local = static fn(Product $entry): Product => new Product($entry->value . ':local');
    $replacement = static fn(Product $entry): Product => new Product($entry->value . ':replacement');
    $builder = (new ContainerBuilder())->addServices([
        'entry' => new Product('base'),
        'trigger' => new Product('trigger'),
        'owner' => $local,
        'trigger.owner' => $local,
    ])->addDelegator('entry', 'owner')->addDelegator('trigger', 'trigger.owner');
    if ($readByValue === true) {
        $builder->addService('feature', false);
    }
    $container = $builder->build();
    if ($mounted) {
        $container->addContainer(new OwnershipContainer([]));
    }
    if ($readByValue === true) {
        expect($container->get('feature'))->toBeFalse();
    }
    $addition = new OwnershipContainer(['feature' => true]);
    $state = new class () {
        public int $candidateChecks = 0;
    };
    $candidate = new OwnershipContainer(['owner' => $replacement], static function (string $id) use ($container, $addition, $readByValue, $appendInsideProbe, $state): bool {
        if ($id === 'trigger.owner' && !$appendInsideProbe) {
            $container->addContainer($addition);
        }
        if ($id !== 'owner') {
            return false;
        }
        ++$state->candidateChecks;
        $owns = match ($readByValue) {
            true => $container->get('feature') === true,
            false => $container->has('feature'),
            null => false,
        };
        if ($appendInsideProbe) {
            $container->addContainer($addition);
        }
        return $owns;
    });
    $warm = $container->get('entry');

    $container->addContainer($candidate);

    $checksDuringRegistration = $state->candidateChecks;
    expect($container->has('feature'))->toBeTrue()
        ->and($container->get('feature'))->toBeTrue();
    if ($readByValue !== null) {
        expect($container->get('owner'))->toBe($replacement)
            ->and($container->get('entry'))->toEqual(new Product('base:replacement'));
    } else {
        expect($container->get('owner'))->toBe($local)
            ->and($container->get('entry'))->toBe($warm);
    }
    expect($checksDuringRegistration)->toBe($readByValue === null ? 1 : 2);
})->with([
    'availability before first provider' => [false, false],
    'cached value before first provider' => [false, true],
    'availability with a mounted provider' => [true, false],
    'independent answer' => [false, null],
])->with(['append during another dependency' => false, 'append after reading inside the same probe' => true]);

test('a later registration probe can revoke an earlier candidate claim without evicting the local result', function (): void {
    $local = static fn(Product $entry): Product => new Product($entry->value . ':local');
    $di = (new ContainerBuilder())
        ->addServices(['entry' => new Product('base'), 'owner' => $local, 'trigger.owner' => $local])
        ->addDelegator('entry', 'owner')
        ->addDelegator('trigger', 'trigger.owner')
        ->build();
    $feature = new OwnershipContainer(['feature' => true]);
    $candidate = new OwnershipContainer(['owner' => static fn(): Product => new Product('remote')], static function (string $id) use ($di, $feature): bool {
        if ($id === 'trigger.owner') {
            $di->addContainer($feature);
        }
        return $id === 'owner' && !$di->has('feature');
    });
    $warm = $di->get('entry');

    $di->addContainer($candidate);

    expect($di->has('feature'))->toBeTrue()
        ->and($di->get('owner'))->toBe($local)
        ->and($di->get('entry'))->toBe($warm);
});

test('registration rechecks an ownership answer after its observed feature changes', function (string $change, bool $ownedBefore, bool $suspend): void {
    $local = static fn(Product $entry): Product => new Product($entry->value . ':local');
    $external = static fn(Product $entry): Product => new Product($entry->value . ':external');
    $container = (new ContainerBuilder())
        ->addServices(['entry' => new Product('base'), 'owner' => $local, 'enabled' => true])
        ->addDelegator('entry', 'owner')
        ->build();
    $state = new class () {
        public bool $enabled = false;
    };
    $feature = new OwnershipContainer(['feature' => true], static function (string $id) use ($state): bool {
        return $id === 'feature' && $state->enabled;
    });
    if ($change === 'notification') {
        $container->addContainer($feature);
    }
    if ($change === 'alias' || $change === 'alias source') {
        $container->alias('feature', 'missing.feature');
    }
    $publish = static function () use ($change, $container, $feature, $state): void {
        match ($change) {
            'set' => $container->set('feature', true),
            'alias' => $container->alias('feature', 'enabled'),
            'alias source' => $container->set('missing.feature', true),
            'append' => $container->addContainer(new OwnershipContainer(['feature' => true])),
            'notification' => (static function () use ($container, $feature, $state): void {
                $state->enabled = true;
                $container->notifyExternalEntriesChanged($feature, 'feature');
            })(),
            default => throw new LogicException('Expected a feature publication fixture.'),
        };
    };
    $checks = 0;
    $candidate = new OwnershipContainer(['owner' => $external], static function (string $id) use ($container, $publish, $ownedBefore, $suspend, &$checks): bool {
        if ($id !== 'owner') {
            return false;
        }
        $owns = $container->has('feature') !== $ownedBefore;
        if (++$checks === 1) {
            if ($suspend) {
                Fiber::suspend('checked owner');
            } else {
                $publish();
            }
        }
        return $owns;
    });
    $warm = $container->get('entry');

    if ($suspend) {
        $registration = new Fiber(static fn() => $container->addContainer($candidate));
        expect($registration->start())->toBe('checked owner');
        $publish();
        $registration->resume();
    } else {
        $container->addContainer($candidate);
    }

    $registrationChecks = $checks;
    $current = $container->get('entry');
    if ($ownedBefore) {
        expect($current)->toBe($warm)
            ->and($container->get('owner'))->toBe($local);
    } else {
        expect($current)->toEqual(new Product('base:external'))
            ->and($current)->not->toBe($warm)
            ->and($container->get('owner'))->toBe($external);
    }
    expect($container->get('entry'))->toBe($current)
        ->and($registrationChecks)->toBe(2);
})->with(['set', 'alias', 'alias source', 'append', 'notification'])
    ->with(['candidate gains ownership' => false, 'candidate loses ownership' => true])
    ->with(['reentrant publication' => false, 'publication while suspended' => true]);

test('registration preserves a negative ownership answer when its observed IDs stay current', function (bool $mutate): void {
    $local = static fn(Product $entry): Product => new Product($entry->value . ':local');
    $container = (new ContainerBuilder())
        ->addServices(['entry' => new Product('base'), 'owner' => $local])
        ->addDelegator('entry', 'owner')
        ->build();
    $checks = 0;
    $candidate = new OwnershipContainer([], static function (string $id) use ($container, $mutate, &$checks): bool {
        if ($id !== 'owner') {
            return false;
        }
        $owns = $container->has('feature');
        if (++$checks > 1) {
            throw new LogicException('An unchanged miss must not be checked again.');
        }
        if ($mutate) {
            $container->set('unrelated', true);
        }
        return $owns;
    });
    $warm = $container->get('entry');

    $container->addContainer($candidate);

    expect($checks)->toBe(1)
        ->and($container->get('entry'))->toBe($warm);
})->with(['stable miss' => false, 'changes an unrelated ID in its callback' => true]);

test('republishing a known binding keeps an observed availability check current', function (bool $write, bool $deferred): void {
    $original = static fn(Product $entry): Product => new Product('local');
    $external = static fn(Product $entry): Product => new Product('external');
    $container = (new ContainerBuilder())
        ->addServices(['entry' => new Product('base'), 'owner' => $original])
        ->addDelegator('entry', 'owner')
        ->build();
    $binding = $deferred ? Definition::factory(static fn(): bool => true) : true;
    $container->set('feature', $binding);
    $warm = $container->get('entry');
    $state = new class () {
        public int $checks = 0;
        public bool $registering = true;
    };
    $candidate = new OwnershipContainer(['owner' => $external], static function (string $id) use ($container, $binding, $write, $state): bool {
        if ($id !== 'owner') {
            return false;
        }
        if ($state->registering && ++$state->checks > 2) {
            throw new LogicException('An unchanged availability must not reopen the inspection.');
        }
        $known = $container->has('feature');
        if ($write) {
            $container->set('feature', $binding);
        }
        return $known;
    });

    $container->addContainer($candidate);
    $state->registering = false;

    expect($state->checks)->toBe(1)
        ->and($container->get('feature'))->toBeTrue()
        ->and($container->get('owner'))->toBe($external)
        ->and($container->get('entry'))->toEqual(new Product('external'))
        ->and($container->get('entry'))->not->toBe($warm);
})->with(['pure ownership check' => false, 'publishes the same binding' => true])
    ->with(['scalar' => false, 'unresolved definition' => true]);

test('registration rechecks ownership when an observed decorated value changes', function (bool $deferred): void {
    $local = static fn(Product $entry): Product => new Product($entry->value . ':local');
    $external = static fn(Product $entry): Product => new Product($entry->value . ':external');
    $builder = (new ContainerBuilder())
        ->addServices(['entry' => new Product('base'), 'owner' => $local, 'feature' => false, 'feature.owner' => static fn(): bool => false])
        ->addFactory('shared.factory', static fn(ContainerValue $value): Product => new Product($value->container->get('feature') ? 'enabled' : 'disabled'))
        ->addDelegator('entry', 'owner');
    if ($deferred) {
        $builder->addDelegator('feature', 'feature.owner');
    }
    $container = $builder->build();
    expect($container->get('feature'))->toBeFalse();
    $shared = $container->get('shared.factory');
    expect($shared)->toEqual(new Product('disabled'));
    $warm = $container->get('entry');

    $checks = 0;
    $candidate = new OwnershipContainer(['owner' => $external], static function (string $id) use ($container, $deferred, &$checks): bool {
        if ($id !== 'owner') {
            return false;
        }
        $owns = $container->get('feature') === true;
        if (++$checks === 1) {
            if ($deferred) {
                $container->set('feature.owner', static fn(): bool => true);
            } else {
                $container->delegator('feature', static fn(): bool => true);
            }
        }
        return $owns;
    });

    $container->addContainer($candidate);

    $checksDuringRegistration = $checks;
    expect($container->get('feature'))->toBeTrue()
        ->and($container->get('owner'))->toBe($external)
        ->and($container->get('shared.factory'))->toBe($shared)
        ->and($container->get('entry'))->toEqual(new Product('base:external'))
        ->and($container->get('entry'))->not->toBe($warm)
        ->and($checksDuringRegistration)->toBe(2);
})->with(['new delegator' => false, 'replacement of deferred callable' => true]);

test('registration refreshes a previous owner whose observed binding changes during a later probe', function (): void {
    $local = static fn(Product $entry): Product => new Product($entry->value . ':local');
    $earlier = static fn(Product $entry): Product => new Product($entry->value . ':earlier');
    $external = static fn(Product $entry): Product => new Product($entry->value . ':external');
    $container = (new ContainerBuilder())
        ->addServices(['entry' => new Product('base'), 'owner' => $local, 'trigger' => new Product('trigger'), 'trigger.owner' => $local])
        ->addDelegator('entry', 'owner')
        ->addDelegator('trigger', 'trigger.owner')
        ->build();
    $container->addContainer(new OwnershipContainer(['owner' => $earlier], static function (string $id) use ($container): bool {
        return $id === 'owner' && !$container->has('feature');
    }));
    $candidate = new OwnershipContainer(['owner' => $external], static function (string $id) use ($container): bool {
        if ($id === 'trigger.owner') {
            $container->set('feature', true);
        }
        return $id === 'owner';
    });
    $warm = $container->get('entry');
    expect($warm)->toEqual(new Product('base:earlier'));

    $container->addContainer($candidate);
    $current = $container->get('entry');

    expect($container->get('owner'))->toBe($external)
        ->and($current)->toEqual(new Product('base:external'))
        ->and($container->get('entry'))->toBe($current);
});

test('registration during the first delegator selection rechecks the owner before reusing the result', function (bool $gain): void {
    $container = new ContainerBuilder()
        ->addServices(['entry' => new Product('base'), 'owner' => static fn(): Product => new Product('local')])
        ->addDelegator('entry', 'owner')
        ->addDelegator('entry', 'tail')
        ->build();
    $feature = new OwnershipContainer(['feature' => true]);
    $container->addContainer(new OwnershipContainer(
        ['owner' => static fn(): Product => new Product('remote'), 'tail' => static fn(Product $entry): Product => $entry],
        static fn(string $id): bool => $id === 'tail' || ($id === 'owner' && $container->has('feature') === $gain),
        static function (string $id) use ($container, $feature): void {
            if ($id === 'tail') {
                $container->addContainer($feature);
            }
        },
    ));

    $first = $container->get('entry');
    $second = $container->get('entry');
    expect($first)->toEqual(new Product($gain ? 'local' : 'remote'))
        ->and($second)->toEqual(new Product($gain ? 'remote' : 'local'))
        ->and($container->get('entry'))->toBe($second);
})->with(['new owner' => true, 'former owner' => false]);

test('set rechecks a provider decision without replacing a result whose owner is unchanged', function (bool $availability): void {
    $container = new ContainerBuilder()
        ->addServices(['entry' => new Product('base'), 'owner' => static fn(): Product => new Product('local')])
        ->addDelegator('entry', 'owner')
        ->addAlias('flag', 'feature')
        ->build();
    if (!$availability) {
        $container->set('feature', 0);
    }
    $container->addContainer(new OwnershipContainer(
        ['owner' => static fn(): Product => new Product('remote')],
        static fn(string $id): bool => $id === 'owner'
            && ($availability ? $container->has('flag') : $container->get('flag') !== 0),
    ));

    $original = $container->get('entry');
    $container->set('unrelated', true);
    expect($container->get('entry'))->toBe($original)
        ->and($original)->toEqual(new Product('local'));

    $container->set('feature', 1);
    $selected = $container->get('entry');
    expect($selected)->toEqual(new Product('remote'));
    $container->set('flag', 2);
    expect($container->get('entry'))->toBe($selected);
    $container->set('feature', 0);
    expect($container->get('entry'))->toEqual(new Product($availability ? 'remote' : 'local'));
})->with(['has' => true, 'get' => false]);

test('a pending read uses the ownership decision after the candidate publishes its own feature', function (string $type, bool $gain): void {
    $container = (new ContainerBuilder())->addService('owner', 'local')->build();
    $candidate = new OwnershipContainer(
        ['feature' => true, 'owner' => 'remote'],
        static fn(string $id): bool => $id === 'feature' || ($id === 'owner' && $container->has('feature') === $gain),
    );
    $container->addContainer(new class ($container, $candidate) implements ContainerInterface {
        public function __construct(private Container $container, private ContainerInterface $candidate) {}

        public function has(string $id): bool
        {
            return $id === 'source';
        }

        public function get(string $id): mixed
        {
            $value = $this->container->get('owner');
            $this->container->addContainer($this->candidate);
            return $value;
        }
    });
    $product = deferredProduct($container, $type);

    if ($gain) {
        expect(static fn(): string => $product->value)->toThrow(ResolutionException::class);
    }
    expect($product->value)->toBe($gain ? 'remote' : 'local')
        ->and(deferredProduct($container, $type))->toBe($product);
})->with(['lazy' => LazyProduct::class, 'proxy' => ProxyProduct::class])
    ->with(['new owner' => true, 'unchanged owner' => false]);

test('set preserves owner observations across registration and a failed selection on another entry', function (bool $late): void {
    $container = new ContainerBuilder()
        ->addServices(['entry' => 1, 'other' => 2, 'owner' => static fn(): Product => new Product('local')])
        ->addDelegator('entry', 'owner')
        ->addDelegator('other', 'owner')
        ->build();
    $state = new class () {
        public bool $fail = false;
    };
    $provider = new OwnershipContainer(['owner' => static fn(): Product => new Product('remote')], static function (string $id) use ($container, $state): bool {
        if ($id !== 'owner') {
            return false;
        }
        if ($state->fail) {
            throw new LogicException('Owner unavailable');
        }
        return $container->has('feature');
    });
    if (!$late) {
        $container->addContainer($provider);
    }
    $first = $container->get('entry');
    if ($late) {
        $container->addContainer($provider);
    } else {
        $state->fail = true;
        expect(static fn(): mixed => $container->get('other'))->toThrow(InvalidCallableException::class);
        $state->fail = false;
    }

    expect($container->get('entry'))->toBe($first)
        ->and($first)->toEqual(new Product('local'));
    $container->set('feature', true);
    expect($container->get('entry'))->toEqual(new Product('remote'));
})->with(['late registration' => true, 'failed sibling' => false]);

test('set follows a cached value used to select the owner of another chain', function (bool $change): void {
    $container = new ContainerBuilder()
        ->addServices(['entry' => 1, 'feature' => 0, 'switch' => static fn(): bool => false, 'owner' => static fn(): Product => new Product('local')])
        ->addDelegator('feature', 'switch')
        ->addDelegator('entry', 'owner')
        ->build();
    $container->addContainer(new OwnershipContainer(
        ['owner' => static fn(): Product => new Product('remote'), 'switch' => static fn(): bool => $change],
        static fn(string $id): bool => match ($id) {
            'owner' => $container->get('feature') === true,
            'switch' => $container->has('flag'),
            default => false,
        },
    ));
    expect($container->get('feature'))->toBeFalse();
    $first = $container->get('entry');
    $container->set('flag', true);
    $second = $container->get('entry');
    expect($second)->toEqual(new Product($change ? 'remote' : 'local'))
        ->and($first === $second)->toBe(!$change)
        ->and($container->get('entry'))->toBe($second);
})->with(['changed value' => true, 'same value' => false]);

test('a change made during the final ownership check still affects the pending read', function (): void {
    $container = new ContainerBuilder()->addService('owner', 'local')->build();
    $candidate = new OwnershipContainer(['feature' => true], static function (string $id) use ($container): bool {
        if ($id === 'owner' && $container->has('feature')) {
            $container->set('owner', 'updated');
        }
        return $id === 'feature';
    });
    $container->addContainer(new OwnershipContainer(['source' => 'read'], onGet: static function () use ($container, $candidate): void {
        $container->get('owner');
        $container->addContainer($candidate);
    }));
    $product = deferredProduct($container, LazyProduct::class);

    expect(static fn(): string => $product->value)->toThrow(ResolutionException::class)
        ->and($container->get('owner'))->toBe('updated')
        ->and($product->value)->toBe('read');
});

test('registration compares the cached delegator with the owner after the feature becomes visible', function (string $source, bool $gain): void {
    $local = static fn(Product $entry): Product => new Product('local');
    $remote = static fn(Product $entry): Product => new Product('remote');
    $container = (new ContainerBuilder())
        ->addServices(['entry' => new Product('base'), 'owner' => $local, 'trigger' => new Product('trigger'), 'trigger.owner' => $local])
        ->addDelegator('trigger', 'trigger.owner')
        ->addDelegator('entry', 'owner')
        ->build();
    $owns = static fn(): bool => $container->has('feature') === $gain;
    if ($source !== 'candidate') {
        $container->addContainer(new OwnershipContainer(['owner' => $remote], static fn(string $id): bool => $id === 'owner' && $owns()));
    }
    $warm = $container->get('entry');
    $candidate = new OwnershipContainer(['feature' => true, 'owner' => $remote], static function (string $id) use ($container, $source, $owns): bool {
        if ($source === 'local') {
            if ($id === 'trigger.owner') {
                $container->set('feature', true);
            }
            return false;
        }
        return $id === 'feature' || ($source === 'candidate' && $id === 'owner' && $owns());
    });

    $container->addContainer($candidate);

    $current = $container->get('entry');
    expect($current)->toEqual(new Product($gain ? 'remote' : 'local'))
        ->and($container->get('entry'))->toBe($current)
        ->and($current === $warm)->toBe($source === 'candidate' && !$gain);
})->with(['local', 'existing', 'candidate'])->with(['takes over' => true, 'releases' => false]);

test('a provider can publish an unrelated value while confirming a transitive delegator after registration', function (): void {
    $local = static fn(Product $entry): Product => new Product('local');
    $remote = static fn(Product $entry): Product => new Product('remote');
    $container = (new ContainerBuilder())
        ->addServices(['entry' => new Product('base'), 'route' => $local, 'switch' => static fn(): Closure => $local, 'enabled' => false])
        ->addDelegator('route', 'switch')
        ->addDelegator('entry', 'route')
        ->build();
    $warm = $container->get('entry');
    $candidate = new OwnershipContainer(['enabled' => true, 'switch' => static fn(): Closure => $remote], static function (string $id) use ($container): bool {
        if ($id === 'switch' && $container->get('enabled') === true) {
            $container->set('unrelated', true);
            return true;
        }
        return $id === 'enabled';
    });

    $container->addContainer($candidate);

    $current = $container->get('entry');
    expect($warm)->toEqual(new Product('local'))
        ->and($current)->toEqual(new Product('remote'))
        ->and($container->get('entry'))->toBe($current);
});

test('a later provider is not asked about a feature already supplied by an earlier owner', function (): void {
    $local = static fn(Product $entry): Product => new Product('local');
    $container = (new ContainerBuilder())
        ->addServices(['entry' => new Product('base'), 'owner' => $local])
        ->addDelegator('entry', 'owner')
        ->build();
    $container->addContainer(new OwnershipContainer(['feature' => true]));
    $warm = $container->get('entry');
    $candidate = new OwnershipContainer([], static function (string $id) use ($container): bool {
        if ($id === 'feature') {
            throw new LogicException('A previous provider already supplies this feature.');
        }
        return $id === 'owner' && !$container->has('feature');
    });

    $container->addContainer($candidate);

    expect($container->get('entry'))->toBe($warm);
});

test('a candidate can supply nested dependencies of its own ownership decision', function (): void {
    $container = (new ContainerBuilder())
        ->addServices(['entry' => new Product('base'), 'owner' => static fn(): Product => new Product('local')])
        ->addDelegator('entry', 'owner')
        ->build();
    $warm = $container->get('entry');
    $candidate = new OwnershipContainer(
        ['owner' => static fn(): Product => new Product('remote'), 'feature' => true, 'flag' => true],
        static fn(string $id): bool => match ($id) {
            'owner' => $container->has('feature'),
            'feature' => $container->has('flag'),
            default => $id === 'flag',
        },
    );
    $container->addContainer($candidate);

    $current = $container->get('entry');
    expect($warm)->toEqual(new Product('local'))
        ->and($current)->toEqual(new Product('remote'))
        ->and($container->get('entry'))->toBe($current);
});

test('an unrelated registration during confirmation preserves the cached delegator', function (): void {
    $container = (new ContainerBuilder())
        ->addServices(['entry' => new Product('base'), 'owner' => static fn(): Product => new Product('local')])
        ->addDelegator('entry', 'owner')
        ->build();
    $warm = $container->get('entry');
    $other = new OwnershipContainer(['other' => true]);
    $appended = false;
    $candidate = new OwnershipContainer(['feature' => true], static function (string $id) use ($container, $other, &$appended): bool {
        if ($id === 'owner' && $container->has('feature') && !$appended) {
            $appended = true;
            $container->addContainer($other);
        }
        return $id === 'feature';
    });
    $container->addContainer($candidate);

    expect($container->get('entry'))->toBe($warm)
        ->and($container->get('other'))->toBeTrue();
});

test('external registration stops inspecting ownership once nested work registered its candidate', function (string $completion): void {
    $local = static fn(Product $entry): Product => new Product($entry->value . ':local');
    $selected = static fn(Product $entry): Product => new Product($entry->value . ':selected');
    $container = (new ContainerBuilder())->addServices([
        'entry' => new Product('base'),
        'owner' => $local,
        'other' => new Product('other'),
        'other.owner' => $local,
    ])->addDelegator('entry', 'owner')->addDelegator('other', 'other.owner')->build();
    $state = new class () {
        public bool $armed = false;
        public bool $candidateInspected = false;
        public bool $completed = false;
        public bool $reinspected = false;
        public ?OwnershipContainer $candidate = null;
        public ?Product $warmed = null;
    };
    $complete = static function () use ($container, $state): void {
        $state->armed = false;
        $container->addContainer($state->candidate ?? throw new LogicException('Expected the registration candidate.'));
        $entry = $container->get('entry');
        if (!$entry instanceof Product) {
            throw new LogicException('Expected the decorated product.');
        }
        $state->warmed = $entry;
        $state->completed = true;
    };
    $candidate = new OwnershipContainer([
        'owner' => $selected,
        'candidate.entry' => 'registered',
    ], static function (string $id) use ($state, $complete, $completion): bool {
        if ($state->completed && ($id === 'owner' || $id === 'other.owner')) {
            $state->reinspected = true;
            throw new LogicException('Completed nested registration must not repeat candidate inspection.');
        }
        if ($id === 'owner') {
            $state->candidateInspected = true;
            if ($state->armed && $completion === 'candidate callback') {
                $complete();
            }
            return true;
        }
        return $id === 'candidate.entry';
    });
    $state->candidate = $candidate;
    $observer = new OwnershipContainer(['owner' => $selected], static function (string $id) use ($state, $complete, $completion): bool {
        if ($state->completed && ($id === 'owner' || $id === 'other.owner')) {
            $state->reinspected = true;
            throw new LogicException('Completed nested registration must not repeat existing-owner inspection.');
        }
        if ($id !== 'owner') {
            return false;
        }
        if ($completion === 'existing owner callback') {
            if ($state->armed) {
                $complete();
            }
            return true;
        }
        if ($completion === 'owner callback after candidate validation' && $state->armed && $state->candidateInspected) {
            $complete();
            return true;
        }
        return false;
    });
    $container->addContainer($observer);
    $unaffected = $container->get('other');
    $state->armed = true;

    $container->addContainer($candidate);

    expect($state->completed)->toBeTrue()
        ->and($state->reinspected)->toBeFalse()
        ->and($state->warmed)->toEqual(new Product('base:selected'))
        ->and($container->get('entry'))->toBe($state->warmed)
        ->and($container->get('other'))->toBe($unaffected)
        ->and($container->get('candidate.entry'))->toBe('registered');
})->with([
    'existing owner callback',
    'candidate callback',
    'owner callback after candidate validation',
]);
