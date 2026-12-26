<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Lazy\UnifiedProxyCallableContract;

use Componenta\Config\ContainerValue;
use Componenta\DI\Container;
use Componenta\DI\LazyServiceFactoryInterface;
use Componenta\DI\ProxyFactory;
use Componenta\DI\ProxyFactoryInterface;
use Componenta\DI\Tests\Support\ContainerBuilder;
use PHPUnit\Framework\Assert;
use ReflectionClass;
use RuntimeException;
use TypeError;
use WeakReference;

use function Componenta\DI\Tests\Support\runContainerFixture;

final class Product
{
    public string $value;
    public string $calledClass;
}

class Original
{
    public static function initialize(Product $product): void
    {
        $product->value = 'original';
        $product->calledClass = static::class;
    }

    public static function create(Product $proxy): Product
    {
        $product = new Product();
        $product->value = 'original';
        $product->calledClass = static::class;
        return $product;
    }

    public static function otherInitializer(Product $product): void
    {
        $product->value = 'wrong method';
    }

    public static function initializeByReference(Product &$product): void
    {
        self::initialize($product);
    }

    public static function createByReference(Product &$product): Product
    {
        return self::create($product);
    }

    public static function otherFactory(Product $proxy): Product
    {
        $product = new Product();
        $product->value = 'wrong method';
        return $product;
    }
}

final class Replacement extends Original
{
    public static function initialize(Product $product): void
    {
        $product->value = 'wrong receiver';
    }

    public static function create(Product $proxy): Product
    {
        $product = new Product();
        $product->value = 'wrong receiver';
        return $product;
    }
}

function injectedFactory(): ProxyFactoryInterface
{
    $provider = new class () implements LazyServiceFactoryInterface {
        public function lazy(ContainerValue $container, ProxyFactoryInterface $proxyFactory, array $context = []): object
        {
            return $proxyFactory;
        }
    };
    $factory = (new ContainerBuilder())->addFactory('factory', $provider)->build()->get('factory');
    Assert::assertInstanceOf(ProxyFactoryInterface::class, $factory);
    return $factory;
}

test('the injected proxy factory owns the receiver and method selected at allocation', function (bool $proxy, bool $receiver): void {
    $factory = injectedFactory();
    $owner = new Original();
    $method = $proxy ? 'create' : 'initialize';
    $route = [&$owner, &$method];
    $object = $proxy ? $factory->makeProxy(Product::class, $route) : $factory->makeLazy(Product::class, $route);
    if ($receiver) {
        $owner = new Replacement();
    } else {
        $method = $proxy ? 'otherFactory' : 'otherInitializer';
    }

    expect(new ReflectionClass(Product::class)->isUninitializedLazyObject($object))->toBeTrue()
        ->and($object->value)->toBe('original');
})->with(['ghost' => false, 'proxy' => true])->with(['method' => false, 'receiver' => true]);

test('lazy adapters report a qualified parent method once at allocation', function (string $method, string $entry): void {
    $factory = match ($entry) {
        'injected' => injectedFactory(),
        'factory' => new ProxyFactory(),
        default => (new ContainerBuilder())->build(),
    };
    $owner = new Replacement();
    $name = Original::class . '::' . $method;
    /** @var callable $route A runtime callable check would emit a deprecation of its own. */
    $route = [1 => &$name, 0 => &$owner];
    $deprecations = 0;
    set_error_handler(static function () use (&$deprecations, &$name, &$owner): bool {
        ++$deprecations;
        $name = 'unexpected';
        $owner = new Original();
        return true;
    }, E_DEPRECATED);
    try {
        $object = $method === 'create' ? $factory->makeProxy(Product::class, $route) : $factory->makeLazy(Product::class, $route);
        expect($deprecations)->toBe(1)
            ->and(new ReflectionClass(Product::class)->isUninitializedLazyObject($object))->toBeTrue()
            ->and($object->value)->toBe('original')
            ->and($object->calledClass)->toBe(Replacement::class)
            ->and($deprecations)->toBe(1);
    } finally {
        restore_error_handler();
    }
})->with(['initialize', 'create'])->with(['container', 'injected', 'factory']);

test('lazy allocation keeps a qualified static callback owner until initialization or discard', function (
    string $entry,
    string $method,
    bool $initialize,
): void {
    $factory = match ($entry) {
        'injected' => injectedFactory(),
        'factory' => new ProxyFactory(),
        default => (new ContainerBuilder())->build(),
    };
    $owner = new Replacement();
    $reference = WeakReference::create($owner);
    $route = [$owner, Original::class . '::' . $method];
    set_error_handler(static fn(): bool => true, E_DEPRECATED);
    try {
        if (!is_callable($route)) {
            throw new \LogicException('Expected a valid qualified static callback.');
        }
        $object = $method === 'create' ? $factory->makeProxy(Product::class, $route) : $factory->makeLazy(Product::class, $route);
    } finally {
        restore_error_handler();
    }
    unset($owner, $route);
    expect($reference->get())->not->toBeNull();
    if ($initialize) {
        expect($object->value)->toBe('original');
    } else {
        unset($object);
    }
    expect($reference->get())->toBeNull();
})->with(['container', 'injected', 'factory'])
    ->with(['ghost' => 'initialize', 'proxy' => 'create'])
    ->with(['initialize' => true, 'discard' => false]);

test('a qualified native callback keeps PHP reference diagnostics at first access', function (bool $proxy): void {
    $method = $proxy ? 'createByReference' : 'initializeByReference';
    $route = [new Replacement(), Original::class . '::' . $method];
    $factory = new ProxyFactory();
    $diagnostics = [];
    set_error_handler(static function (int $level, string $message) use (&$diagnostics): bool {
        $diagnostics[] = [$level, $message];
        return true;
    }, E_DEPRECATED | E_WARNING);
    try {
        $object = $proxy ? $factory->makeProxy(Product::class, $route) : $factory->makeLazy(Product::class, $route);
        expect(array_column($diagnostics, 0))->toBe([E_DEPRECATED])
            ->and($object->value)->toBe('original')
            ->and(array_column($diagnostics, 0))->toBe([E_DEPRECATED, E_WARNING])
            ->and($diagnostics[1][1])->toContain($method, 'must be passed by reference');
    } finally {
        restore_error_handler();
    }
})->with(['ghost' => false, 'proxy' => true]);

test('native lazy adapters select callable arrays before autoload can rebind their slots', function (bool $proxy, bool $reversed, bool $container): void {
    $alias = __NAMESPACE__ . '\\Pending_' . bin2hex(random_bytes(6));
    $owner = $alias;
    $method = $proxy ? 'create' : 'initialize';
    $route = $reversed ? [1 => &$method, 0 => &$owner] : [&$owner, &$method];
    $loads = 0;
    $loader = static function (string $class) use ($alias, $proxy, &$owner, &$method, &$loads): void {
        if ($class === $alias) {
            ++$loads;
            class_alias(Original::class, $alias);
            $owner = Replacement::class;
            $method = $proxy ? 'otherFactory' : 'otherInitializer';
        }
    };
    spl_autoload_register($loader);
    try {
        $factory = $container ? (new ContainerBuilder())->build() : new ProxyFactory();
        // The late native callable is established by autoload.
        $object = $proxy ? $factory->makeProxy(Product::class, $route) : $factory->makeLazy(Product::class, $route);
        $reflection = new ReflectionClass(Product::class);
        expect($reflection->isUninitializedLazyObject($object))->toBeTrue()
            ->and($loads)->toBe(1)
            ->and($owner)->toBe(Replacement::class)
            ->and($method)->toBe($proxy ? 'otherFactory' : 'otherInitializer')
            ->and($object->value)->toBe('original')
            ->and($owner)->toBe(Replacement::class)
            ->and($method)->toBe($proxy ? 'otherFactory' : 'otherInitializer')
            ->and($reflection->isUninitializedLazyObject($object))->toBeFalse();
    } finally {
        spl_autoload_unregister($loader);
    }
})->with(['ghost' => false, 'proxy' => true])
    ->with(['ordered slots' => false, 'reversed slots' => true])
    ->with(['factory' => false, 'container' => true]);

test('the first lazy call preserves its method through every autoload in a fresh process', function (string $strategy, string $value, string $entry): void {
    expect(runContainerFixture('CallableCold.php', $strategy, $entry))->toBe([$value, 'unexpected']);
})->with([
    'ghost' => ['ghost', 'initialized'],
    'proxy' => ['proxy', 'created'],
])->with(['container', 'factory']);

test('lazy callback validation precedes initialization of the container itself', function (bool $proxy): void {
    $container = new ProxyFactory()->makeProxy(Container::class, static function (): never {
        throw new RuntimeException('Unexpected container initialization.');
    });
    $invalid = [Original::class, 'missing'];

    expect(fn() => $proxy ? $container->makeProxy(Product::class, $invalid) : $container->makeLazy(Product::class, $invalid))
        ->toThrow(TypeError::class)
        ->and(new ReflectionClass(Container::class)->isUninitializedLazyObject($container))->toBeTrue();
})->with(['ghost' => false, 'proxy' => true]);

test('invalid lazy callbacks retain their native argument-error boundary', function (bool $proxy, bool $container): void {
    $factory = $container ? (new ContainerBuilder())->build() : new ProxyFactory();
    $invalid = [Original::class, 'missing'];
    expect(fn() => $proxy ? $factory->makeProxy(Product::class, $invalid) : $factory->makeLazy(Product::class, $invalid))
        ->toThrow(TypeError::class);

    $name = __NAMESPACE__ . '\\Failed_' . bin2hex(random_bytes(6));
    $failure = new RuntimeException('callback autoload failed');
    $loader = static function (string $class) use ($name, $failure): void {
        if ($class === $name) {
            throw $failure;
        }
    };
    spl_autoload_register($loader);
    try {
        try {
            $proxy ? $factory->makeProxy(Product::class, [$name, 'create']) : $factory->makeLazy(Product::class, [$name, 'initialize']);
            \PHPUnit\Framework\Assert::fail('Expected the original application exception.');
        } catch (RuntimeException $error) {
            expect($error)->toBe($failure);
        }
    } finally {
        spl_autoload_unregister($loader);
    }
})->with(['ghost' => false, 'proxy' => true])
    ->with(['factory' => false, 'container' => true]);
