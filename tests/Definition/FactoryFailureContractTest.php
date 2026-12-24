<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Definition\FactoryFailureContract;

use Closure;
use Componenta\Config\ContainerValue;
use Componenta\DI\Definition\Definition;
use Componenta\DI\Exception\ConcurrentResolutionException;
use Componenta\DI\Exception\InvalidConfigurationException;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Componenta\DI\Tests\Support\ForeignNotFoundException;
use Fiber;
use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use stdClass;

final class ProductFactory
{
    /** @param array<array-key, mixed> $params */
    public function create(ContainerValue $context, array $params): object
    {
        return (object) ['params' => $params];
    }
}

test('an invalid deferred method identifies its owner and recovers after replacement', function (): void {
    $container = (new ContainerBuilder())
        ->addFactory('product', ['factory.owner', 'create'])
        ->addService('factory.owner', new stdClass())
        ->build();

    expect($container->has('product'))->toBeTrue();
    try {
        $container->get('product');
        Assert::fail('A missing factory method cannot produce a service.');
    } catch (InvalidConfigurationException $error) {
        expect($error->getMessage())->toContain('"product"', 'factory.owner', 'create', 'stdClass');
    }

    $container->set('factory.owner', new ProductFactory());
    $shared = $container->get('product');
    expect($shared)->toEqual((object) ['params' => []])
        ->and($container->make('product', ['id' => 0]))->toEqual((object) ['params' => ['id' => 0]])
        ->and($container->get('product'))->toBe($shared);
});

test('a factory method pair uses its numeric keys regardless of insertion order', function (): void {
    $container = (new ContainerBuilder())
        ->addFactory('product', [1 => 'create', 0 => 'factory.owner'])
        ->addService('factory.owner', new ProductFactory())
        ->build();

    expect($container->make('product', ['id' => 17]))->toEqual((object) ['params' => ['id' => 17]]);
});

test('registration identifies an unusable object method before the product is requested', function (bool $reversed): void {
    $pair = [new stdClass(), 'create'];
    expect(fn() => (new ContainerBuilder())
        ->addFactory('product', $reversed ? array_reverse($pair, true) : $pair)
        ->build())->toThrow(InvalidConfigurationException::class, 'Factory "product" cannot resolve "stdClass::create"');
})->with([false, true]);

test('a bad deferred signature blocks creation without evicting an existing shared product', function (bool $method): void {
    $container = (new ContainerBuilder())
        ->addAlias('alias', 'product')
        ->addFactory('product', $method ? ['factory.source', '__invoke'] : 'factory.source')
        ->addService('factory.source', (new ProductFactory())->create(...))
        ->build();
    $shared = $container->get('alias');

    $container->set('factory.source', static fn(ContainerValue $context, string $params): never =>
        throw new \LogicException('An incompatible signature must be rejected before invocation.'));
    expect(fn() => $container->make('alias'))->toThrow(
        InvalidConfigurationException::class,
        'Factory "product" parameter #2 ($params) type "string" is incompatible with runtime argument array',
    )->and($container->get('product'))->toBe($shared);

    $container->set('factory.source', (new ProductFactory())->create(...));
    expect($container->make('alias', ['flag' => false]))->toEqual((object) ['params' => ['flag' => false]])
        ->and($container->get('alias'))->toBe($shared);

    $container->set('product', Definition::factory(static fn(): object => (object) ['new' => true]));
    $replacement = $container->get('alias');
    expect($replacement)->toEqual((object) ['new' => true])
        ->and($container->get('product'))->toBe($replacement)
        ->and($container->make('alias'))->toEqual((object) ['new' => true]);
})->with(['callable service' => false, 'service method' => true]);

test('an unavailable factory route can be supplied after a failed creation', function (bool $method): void {
    $container = (new ContainerBuilder())
        ->addFactory('product', $method ? ['factory.source', 'create'] : 'factory.source')
        ->build();

    try {
        $container->make('product', ['ignored' => 'private-value']);
        Assert::fail('The factory is not available yet.');
    } catch (InvalidConfigurationException $error) {
        expect($error->getMessage())->toContain('"product"', $method ? 'factory.source::create' : 'factory.source');
        expect($error->getMessage())->not->toContain('private-value');
    }

    $factory = new ProductFactory();
    $container->set('factory.source', $method ? $factory : $factory->create(...));
    expect($container->make('product', ['id' => 1]))->toEqual((object) ['params' => ['id' => 1]])
        ->and($container->get('product'))->toEqual((object) ['params' => []]);
})->with(['service' => false, 'method' => true]);

final class FactoryScope extends stdClass
{
    public static function rebind(): Closure
    {
        $factory = static fn(parent $context): object => $context;
        return $factory->bindTo(null, ProductFactory::class)
            ?? throw new \LogicException('Expected a factory bound to a class without a parent.');
    }
}

test('a factory with an unresolvable parameter type cannot displace the active registration', function (): void {
    $container = (new ContainerBuilder())
        ->addAlias('alias', 'product')
        ->addFactory('product', (new ProductFactory())->create(...))
        ->build();
    $shared = $container->get('alias');

    try {
        $container->set('alias', Definition::factory(FactoryScope::rebind()));
        Assert::fail('The new scope has no parent class.');
    } catch (InvalidConfigurationException $error) {
        expect($error->getMessage())->toContain('"product"', '#1', '$context', 'parent')
            ->and($error->getPrevious())->toBeInstanceOf(InvalidArgumentException::class);
    }

    expect($container->get('product'))->toBe($shared)
        ->and($container->get('alias'))->toBe($shared)
        ->and($container->make('alias', ['id' => 2]))->toEqual((object) ['params' => ['id' => 2]]);
});

test('a suspended factory failure preserves its cause and the replacement published through its alias', function (bool $fresh): void {
    $failure = new ForeignNotFoundException('The old factory lost a dependency.');
    $container = (new ContainerBuilder())
        ->addAlias('alias', 'product')
        ->addFactory('product', static function () use ($failure): never {
            Fiber::suspend('creating');
            throw $failure;
        })
        ->build();
    $attempt = new Fiber(static fn(): mixed => $fresh ? $container->make('alias') : $container->get('alias'));
    expect($attempt->start())->toBe('creating');

    $container->set('alias', Definition::factory((new ProductFactory())->create(...)));
    if (!$fresh) {
        expect(fn() => $container->get('product'))->toThrow(ConcurrentResolutionException::class, '"product"');
    }
    $replacement = $fresh ? $container->get('product') : null;
    try {
        $attempt->resume();
        Assert::fail('The original request must report its own failure.');
    } catch (ResolutionException $error) {
        expect($error->serviceId)->toBe($fresh ? 'product' : 'alias')
            ->and($error->getPrevious())->toBe($failure);
    }

    $replacement ??= $container->get('product');
    expect($replacement)->toEqual((object) ['params' => []])
        ->and($container->get('alias'))->toBe($replacement)
        ->and($container->get('product'))->toBe($replacement)
        ->and($container->make('alias', ['fresh' => true]))->toEqual((object) ['params' => ['fresh' => true]]);
})->with(['shared' => false, 'fresh' => true]);

test('a missing factory service is distinguishable from an unusable service value', function (): void {
    $container = (new ContainerBuilder())->addFactory('product', 'factory.source')->build();

    expect(fn() => $container->get('product'))
        ->toThrow(InvalidConfigurationException::class, 'cannot resolve "factory.source"');

    $container->set('factory.source', 'private-value');
    try {
        $container->get('product');
        Assert::fail('A string that cannot be called is not a factory.');
    } catch (InvalidConfigurationException $error) {
        expect($error->getMessage())->toContain('"product"', '"factory.source"', 'unsupported string');
        expect($error->getMessage())->not->toContain('private-value');
    }

    $container->set('factory.source', (new ProductFactory())->create(...));
    $shared = $container->get('product');
    expect($shared)->toEqual((object) ['params' => []])
        ->and($container->get('product'))->toBe($shared);
});

final class RetryingFactory
{
    public int $calls = 0;

    public function __construct(public readonly \Error $failure) {}

    /** @param list<mixed> $arguments */
    public function __call(string $method, array $arguments): object
    {
        if (++$this->calls === 1) {
            throw $this->failure;
        }
        return (object) ['method' => $method, 'params' => $arguments[1]];
    }
}

test('a failed magic factory retries on the same owner without sharing a failed attempt', function (): void {
    $owner = new RetryingFactory(new \Error('Transient factory error.'));
    $container = (new ContainerBuilder())
        ->addService('factory.owner', $owner)
        ->addFactory('product', ['factory.owner', 'create'])
        ->build();

    try {
        $container->get('product');
        Assert::fail('The first invocation must fail.');
    } catch (ResolutionException $error) {
        expect($error->serviceId)->toBe('product')
            ->and($error->getPrevious())->toBe($owner->failure);
    }

    expect($owner->calls)->toBe(1);
    $shared = $container->get('product');
    expect($shared)->toEqual((object) ['method' => 'create', 'params' => []])
        ->and($container->get('product'))->toBe($shared)
        ->and($owner->calls)->toBe(2);

    $container->set('factory.owner', new ProductFactory());
    expect($container->make('product', ['id' => 3]))->toEqual((object) ['params' => ['id' => 3]])
        ->and($container->get('product'))->toBe($shared);
});

interface AbstractFactoryDispatch
{
    /** @param array<array-key, mixed> $arguments */
    public static function __callStatic(string $name, array $arguments): mixed;
}

test('a native dispatch error retains its cause until a factory owner is registered', function (): void {
    $container = (new ContainerBuilder())
        ->addFactory('product', [AbstractFactoryDispatch::class, 'create'])
        ->build();

    try {
        $container->get('product');
        Assert::fail('The abstract dispatcher cannot run.');
    } catch (ResolutionException $error) {
        expect($error->serviceId)->toBe('product')
            ->and($error->getPrevious())->toBeInstanceOf(\Error::class)
            ->and($error->getPrevious()?->getMessage())->toContain(AbstractFactoryDispatch::class . '::create()');
    }

    $container->set(AbstractFactoryDispatch::class, new ProductFactory());
    expect($container->get('product'))->toEqual((object) ['params' => []])
        ->and($container->make('product', ['id' => 4]))->toEqual((object) ['params' => ['id' => 4]]);
});
