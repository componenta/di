<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\External\ExternalLookupMutationContract;

use Closure;
use Componenta\Config\ContainerValue;
use Componenta\Config\DependencyDefinitions;
use Componenta\DI\Container;
use Componenta\DI\Definition\Definition;
use Componenta\DI\Exception\NotFoundException;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Fiber;
use LogicException;
use Psr\Container\ContainerInterface;

final readonly class Product
{
    public function __construct(public string $value) {}
}

final readonly class OwnershipProvider implements ContainerInterface
{
    /**
     * @param array<string,string> $entries
     * @param (Closure(string):bool)|null $owns
     */
    public function __construct(private array $entries, private ?Closure $owns = null) {}

    public function has(string $id): bool
    {
        return $this->owns === null ? array_key_exists($id, $this->entries) : ($this->owns)($id);
    }

    public function get(string $id): string
    {
        return $this->entries[$id] ?? throw NotFoundException::forService($id);
    }
}

final class RetargetingContainer implements ContainerInterface
{
    public int $getCalls = 0;
    private bool $armed = true;

    public function __construct(
        private readonly Container $container,
        private readonly string $alias,
        private readonly string $target,
        private readonly bool $owns,
    ) {}

    public function has(string $id): bool
    {
        if ($id !== 'requested') {
            return false;
        }
        if ($this->armed) {
            $this->armed = false;
            $this->container->alias($this->alias, $this->target);
        }

        return $this->owns;
    }

    public function get(string $id): mixed
    {
        ++$this->getCalls;
        return new Product('external');
    }
}

function expectUnavailableAlias(Container $container): void
{
    try {
        $container->get('requested');
        throw new LogicException('Expected the requested alias to be unavailable.');
    } catch (NotFoundException $error) {
        expect($error->id)->toBe('requested');
    }
}

test('local resolution uses current alias routing after an external ownership query', function (bool $ancestor): void {
    $old = new Product('old');
    $current = new Product('current');
    $container = (new ContainerBuilder())->addServices(['old' => $old, 'current' => $current])->build();
    $container->alias('parent', 'old');
    $container->alias('requested', 'parent');
    $container->alias('sibling', 'old');
    expect($container->get('requested'))->toBe($old)
        ->and($container->get('sibling'))->toBe($old);
    $external = new RetargetingContainer($container, $ancestor ? 'parent' : 'requested', 'current', false);
    $container->addContainer($external);

    expect($container->get('requested'))->toBe($current)
        ->and($container->get('requested'))->toBe($current)
        ->and($container->get('old'))->toBe($old)
        ->and($container->get('sibling'))->toBe($old)
        ->and($container->get('current'))->toBe($current)
        ->and($external->getCalls)->toBe(0);
})->with(['requested alias' => false, 'ancestor alias' => true]);

test('availability uses current alias routing after an external ownership query', function (bool $ancestor, bool $available, bool $warm): void {
    $known = new Product('known');
    $container = (new ContainerBuilder())->addService('known', $known)->build();
    $container->alias('parent', $available ? 'missing' : 'known');
    $container->alias('requested', 'parent');
    if ($warm) {
        expect($container->has('requested'))->toBe(!$available);
        if (!$available) {
            expect($container->get('requested'))->toBe($known);
        }
    }
    $external = new RetargetingContainer(
        $container,
        $ancestor ? 'parent' : 'requested',
        $available ? 'known' : 'missing',
        false,
    );
    $container->addContainer($external);

    expect($container->has('requested'))->toBe($available)
        ->and($container->has('requested'))->toBe($available)
        ->and($external->getCalls)->toBe(0);
    if ($available) {
        expect($container->get('requested'))->toBe($known);
    } else {
        expectUnavailableAlias($container);
    }
    expect($external->getCalls)->toBe(0);
})->with(['requested alias' => false, 'ancestor alias' => true])
    ->with(['becomes unavailable' => false, 'becomes available' => true])
    ->with(['cold' => false, 'warm' => true]);

test('external ownership cannot override an alias retargeted to protected core during its query', function (bool $ancestor): void {
    $old = new Product('old');
    $container = (new ContainerBuilder())->addService('old', $old)->build();
    $container->alias('parent', 'old');
    $container->alias('requested', 'parent');
    expect($container->get('requested'))->toBe($old);
    $external = new RetargetingContainer($container, $ancestor ? 'parent' : 'requested', ContainerInterface::class, true);
    $container->addContainer($external);

    expect($container->get('requested'))->toBe($container)
        ->and($container->get('requested'))->toBe($container)
        ->and($container->get(ContainerInterface::class))->toBe($container)
        ->and($container->get('old'))->toBe($old)
        ->and($external->getCalls)->toBe(0);
})->with(['requested alias' => false, 'ancestor alias' => true]);

test('availability rejects external ownership after the alias points to an unavailable protected id', function (): void {
    $container = (new ContainerBuilder())->addService('known', new Product('known'))->build();
    $container->alias('requested', 'known');
    $external = new RetargetingContainer($container, 'requested', DependencyDefinitions::class, true);
    $container->addContainer($external);

    expect($container->has('requested'))->toBeFalse();
    expectUnavailableAlias($container);
    expect($external->getCalls)->toBe(0);
});

test('repeated local lookups probe every provider in order until the first current owner', function (int $count): void {
    $local = new Product('local');
    $container = (new ContainerBuilder())->addService('known', $local)->build();
    $queries = [];
    $owner = null;
    $ids = range(1, $count);
    foreach ($ids as $index) {
        $container->addContainer(new OwnershipProvider(
            ['known' => 'external-' . $index],
            static function (string $id) use ($index, &$queries, &$owner): bool {
                if ($id === 'known') {
                    $queries[] = $index;
                    return $index === $owner;
                }
                return false;
            },
        ));
    }
    foreach ([null, $count, 1, null] as $owner) {
        $expected = $owner === null ? $ids : range(1, $owner);
        $queries = [];
        expect($container->has('known'))->toBeTrue()
            ->and($queries)->toBe($expected);
        $queries = [];
        expect($container->get('known'))->toBe($owner === null ? $local : 'external-' . $owner)
            ->and($queries)->toBe($expected);
    }
})->with([1, 4, 16]);

test('a suspended lookup stops inspecting providers after its parent alias becomes protected', function (bool $availability): void {
    $container = (new ContainerBuilder())->addService('known', new Product('known'))->build();
    $container->alias('parent', 'known');
    $container->alias('requested', 'parent');
    $container->addContainer(new OwnershipProvider([], static function (string $id): bool {
        if ($id === 'requested') {
            Fiber::suspend($id);
        }
        return false;
    }));
    $laterQueries = [];
    $container->addContainer(new OwnershipProvider([], static function (string $id) use (&$laterQueries): bool {
        $laterQueries[] = $id;
        return false;
    }));

    $lookup = new Fiber(static function () use ($container, $availability): void {
        if ($availability) {
            expect($container->has('requested'))->toBeFalse();
        } else {
            expectUnavailableAlias($container);
        }
    });
    expect($lookup->start())->toBe('requested');
    $container->alias('parent', DependencyDefinitions::class);
    $lookup->resume();
    expect($lookup->isTerminated())->toBeTrue()
        ->and($laterQueries)->toBe([]);
})->with(['get' => false, 'has' => true]);

function sourceProduct(ContainerValue $context): Product
{
    $source = $context->container->get('source');
    if (!is_string($source)) {
        throw new LogicException('Expected a string source.');
    }
    return new Product($source);
}

test('a local replacement affects sharing only when it changes the external ownership decision', function (string $changed): void {
    $di = (new ContainerBuilder())
        ->addServices(['source' => 'local', 'enabled' => true])
        ->addFactory('consumer', sourceProduct(...))
        ->build();
    $di->addContainer(new OwnershipProvider(['source' => 'external'], static function (string $id) use ($di): bool {
        if ($id !== 'source') {
            return false;
        }
        $enabled = $di->get('enabled');
        if (Fiber::getCurrent() !== null) {
            Fiber::suspend('checked feature');
        }
        return $enabled === true;
    }));

    $lookup = new Fiber(static fn(): mixed => $di->get('consumer'));
    expect($lookup->start())->toBe('checked feature');
    $di->set($changed, false);
    $lookup->resume();
    $first = $lookup->getReturn();
    expect($first)->toEqual(new Product('external'));

    $current = $di->get('consumer');
    if ($changed === 'enabled') {
        expect($current)->toEqual(new Product('local'));
    } else {
        expect($current)->toBe($first);
    }
    expect($di->get('consumer'))->toBe($current);
})->with(['observed binding' => 'enabled', 'independent binding' => 'unrelated']);

test('ownership based on make follows the factory independently of its shared value', function (bool $replaceFactory): void {
    $di = (new ContainerBuilder())
        ->addService('source', 'local')
        ->addFactory('feature', static fn(): Product => new Product('enabled'))
        ->addFactory('consumer', sourceProduct(...))
        ->build();
    $di->addContainer(new OwnershipProvider(['source' => 'external'], static function (string $id) use ($di): bool {
        if ($id !== 'source' || !$di->has('feature')) {
            return false;
        }
        $feature = $di->make('feature');
        if (Fiber::getCurrent() !== null) {
            Fiber::suspend('created feature');
        }
        return $feature instanceof Product && $feature->value === 'enabled';
    }));

    $lookup = new Fiber(static fn(): mixed => $di->get('consumer'));
    expect($lookup->start())->toBe('created feature');
    $di->set('feature', $replaceFactory
        ? Definition::factory(static fn(): Product => new Product('disabled'))
        : new Product('disabled'));
    $lookup->resume();
    $first = $lookup->getReturn();
    expect($first)->toEqual(new Product('external'))
        ->and($di->get('feature'))->toEqual(new Product('disabled'));

    $current = $di->get('consumer');
    if ($replaceFactory) {
        expect($current)->toEqual(new Product('local'));
    } else {
        expect($current)->toBe($first);
    }
    expect($di->get('consumer'))->toBe($current);
})->with(['new definition' => true, 'shared value only' => false]);

test('a factory does not share a fallback based on an ownership check before another provider was published', function (bool $readsRegistry, bool $inFiber): void {
    $di = (new ContainerBuilder())
        ->addService('source', 'local')
        ->addFactory('consumer', sourceProduct(...))
        ->build();
    $feature = new OwnershipProvider(['feature' => 'enabled']);
    $checks = 0;
    $di->addContainer(new OwnershipProvider(['source' => 'external'], static function (string $id) use ($di, $readsRegistry, &$checks): bool {
        if ($id !== 'source') {
            return false;
        }
        ++$checks;
        return $readsRegistry && $di->has('feature');
    }));
    $di->addContainer(new OwnershipProvider([], static function (string $id) use ($di, $feature): bool {
        if ($id === 'source') {
            $di->addContainer($feature);
        }
        return false;
    }));

    if ($inFiber) {
        $lookup = new Fiber(static fn(): mixed => $di->get('consumer'));
        $lookup->start();
        $first = $lookup->getReturn();
    } else {
        $first = $di->get('consumer');
    }

    expect($first)->toEqual(new Product('local'))
        ->and($checks)->toBe(1);
    expect($di->get('feature'))->toBe('enabled');
    $current = $di->get('consumer');
    expect($current)->toEqual(new Product($readsRegistry ? 'external' : 'local'))
        ->and($checks)->toBe($readsRegistry ? 2 : 1)
        ->and($di->get('consumer'))->toBe($current);
    if (!$readsRegistry) {
        expect($current)->toBe($first);
    }
})->with(['depends on registry' => true, 'independent ownership check' => false])
    ->with(['main execution' => false, 'Fiber' => true]);

test('a factory does not share a positive owner that read the registry before publishing a provider', function (bool $readsBeforePublication): void {
    $di = (new ContainerBuilder())
        ->addService('source', 'local')
        ->addFactory('consumer', sourceProduct(...))
        ->build();
    $feature = new OwnershipProvider(['feature' => 'enabled']);
    $checks = 0;
    $di->addContainer(new OwnershipProvider(['source' => 'external'], static function (string $id) use ($di, $feature, $readsBeforePublication, &$checks): bool {
        if ($id !== 'source') {
            return false;
        }
        ++$checks;
        if ($readsBeforePublication) {
            $owns = !$di->has('feature');
            $di->addContainer($feature);
            return $owns;
        }
        $di->addContainer($feature);
        return !$di->has('feature');
    }));

    $first = $di->get('consumer');

    expect($first)->toEqual(new Product($readsBeforePublication ? 'external' : 'local'))
        ->and($checks)->toBe(1);
    $current = $di->get('consumer');
    expect($current)->toEqual(new Product('local'))
        ->and($checks)->toBe($readsBeforePublication ? 2 : 1)
        ->and($di->get('consumer'))->toBe($current);
    if (!$readsBeforePublication) {
        expect($current)->toBe($first);
    }
})->with(['read before publication' => true, 'read after publication' => false]);
