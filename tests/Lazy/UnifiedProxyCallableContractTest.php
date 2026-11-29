<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Lazy\UnifiedProxyCallableContract;

use Componenta\DI\ProxyFactory;
use ReflectionClass;
use RuntimeException;
use TypeError;

final class Product
{
    public string $value;
}

class Original
{
    public static function initialize(Product $product): void
    {
        $product->value = 'original';
    }

    public static function create(Product $proxy): Product
    {
        $product = new Product();
        $product->value = 'original';
        return $product;
    }

    public static function otherInitializer(Product $product): void
    {
        $product->value = 'wrong method';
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

test('native lazy adapters select callable arrays before autoload can rebind their slots', function (bool $proxy, bool $reversed): void {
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
        $factory = new ProxyFactory();
        // @phpstan-ignore argument.type, argument.type (The late native callable is established by autoload.)
        $object = $proxy ? $factory->makeProxy(Product::class, $route) : $factory->makeLazy(Product::class, $route);
        $reflection = new ReflectionClass(Product::class);
        expect($reflection->isUninitializedLazyObject($object))->toBeTrue()
            ->and($loads)->toBe(1)
            ->and($owner)->toBe(Replacement::class)
            ->and($object->value)->toBe('original')
            ->and($reflection->isUninitializedLazyObject($object))->toBeFalse();
    } finally {
        spl_autoload_unregister($loader);
    }
})->with([false, true])->with([false, true]);

test('invalid lazy callbacks retain their native argument-error boundary', function (bool $proxy): void {
    $factory = new ProxyFactory();
    $invalid = [Original::class, 'missing'];
    // @phpstan-ignore argument.type, argument.type (Intentionally invalid native callable.)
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
            // @phpstan-ignore argument.type, argument.type (Intentionally unresolved native callable.)
            $proxy ? $factory->makeProxy(Product::class, [$name, 'create']) : $factory->makeLazy(Product::class, [$name, 'initialize']);
            \PHPUnit\Framework\Assert::fail('Expected the original application exception.');
        } catch (RuntimeException $error) {
            expect($error)->toBe($failure);
        }
    } finally {
        spl_autoload_unregister($loader);
    }
})->with([false, true]);
