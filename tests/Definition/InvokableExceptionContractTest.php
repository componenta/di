<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Definition\InvokableExceptionContract;

use Closure;
use Componenta\DI\Definition\Definition;
use Componenta\DI\Exception\CircularDependencyException;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\Tests\Support\ForeignNotFoundException;
use LogicException;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Throwable;

use function Componenta\DI\Tests\Support\container;

final class Product
{
    public static ?Closure $construct = null;
    public static int $constructions = 0;

    public function __construct()
    {
        ++self::$constructions;
        if (self::$construct !== null) {
            (self::$construct)();
        }
    }
}

final class ConstructionState
{
    public ?Throwable $cause = null;
}

test('invokable constructor recursion preserves the original cycle diagnostic and permits recovery', function (bool $fresh): void {
    $di = container();
    $di->set('product', Definition::invokable(Product::class));
    $read = static fn(): mixed => $fresh ? $di->make('product') : $di->get('product');
    $state = new ConstructionState();
    Product::$constructions = 0;
    Product::$construct = static function () use ($read, $state): void {
        if (Product::$constructions > 1) {
            throw new LogicException('The recursive invokable constructor was executed again.');
        }
        try {
            $read();
        } catch (Throwable $exception) {
            $state->cause = $exception;
            throw $exception;
        }
    };

    try {
        $failure = null;
        try {
            $read();
        } catch (Throwable $exception) {
            $failure = $exception;
        }

        $cause = $state->cause;
        expect($cause)->toBeInstanceOf(CircularDependencyException::class);
        if (!$cause instanceof CircularDependencyException) {
            throw new LogicException('The recursive constructor must reach the cycle guard.');
        }
        expect($failure)->toBeInstanceOf(CircularDependencyException::class)
            ->toBe($cause)
            ->and($cause->chain)->toBe(['product', 'product'])
            ->and($cause->getPrevious())->toBeNull()
            ->and(Product::$constructions)->toBe(1);

        Product::$construct = null;

        $recovered = $read();
        expect($recovered)->toBeInstanceOf(Product::class)
            ->and(Product::$constructions)->toBe(2);

        if ($fresh) {
            expect($read())->not->toBe($recovered)
                ->and(Product::$constructions)->toBe(3);
        } else {
            expect($read())->toBe($recovered)
                ->and(Product::$constructions)->toBe(2);
        }
    } finally {
        Product::$construct = null;
    }
})->with(['shared get' => false, 'fresh make' => true]);

test('a missing PSR dependency in a constructor identifies the exact requested id', function (string $id, bool $alias, bool $invokable): void {
    $di = container();
    if ($id === __NAMESPACE__ . '\AlternateProduct' && !class_exists($id, false)) {
        class_alias(Product::class, $id);
    }
    if ($invokable) {
        $di->set($id, Definition::invokable(Product::class));
    }
    if ($alias) {
        $di->alias('requested', $id);
    }
    $requested = $alias ? 'requested' : $id;
    $cause = new ForeignNotFoundException('Missing dependency.');
    Product::$construct = static fn(): never => throw $cause;
    try {
        $di->get($requested);
        Assert::fail('Expected the constructor failure.');
    } catch (ResolutionException $error) {
        expect($error->serviceId)->toBe($requested)
            ->and($error->getPrevious())->toBe($cause);
    } finally {
        Product::$construct = null;
    }

    $product = $di->get($requested);
    expect($product)->toBeInstanceOf(Product::class)
        ->and($di->get($id))->toBe($product);
})->with([
    'invokable definition' => [Product::class, true, true],
    'autowired class' => [Product::class, true, false],
    'fully qualified' => ['\\' . Product::class, false, false],
    'different case' => [strtolower(Product::class), false, false],
    'class alias' => [__NAMESPACE__ . '\AlternateProduct', false, false],
    'alias to fully qualified' => ['\\' . Product::class, true, false],
    'alias to different case' => [strtolower(Product::class), true, false],
    'alias to class alias' => [__NAMESPACE__ . '\AlternateProduct', true, false],
]);

test('foreign invokable constructor failures retain their original cause and permit recovery', function (bool $fresh): void {
    $di = container();
    $di->set('product', Definition::invokable(Product::class));
    $read = static fn(): mixed => $fresh ? $di->make('product') : $di->get('product');
    $cause = new RuntimeException('invokable constructor unavailable');
    Product::$constructions = 0;
    Product::$construct = static fn(): never => throw $cause;

    try {
        $failure = null;
        try {
            $read();
        } catch (Throwable $exception) {
            $failure = $exception;
        }

        expect($failure)->toBeInstanceOf(ResolutionException::class);
        if (!$failure instanceof ResolutionException) {
            throw new LogicException('The foreign constructor failure must be normalized.');
        }
        expect($failure->serviceId)->toBe('product')
            ->and($failure->getPrevious())->toBe($cause)
            ->and(Product::$constructions)->toBe(1);

        Product::$construct = null;

        $recovered = $read();
        expect($recovered)->toBeInstanceOf(Product::class)
            ->and(Product::$constructions)->toBe(2);

        if ($fresh) {
            expect($read())->not->toBe($recovered)
                ->and(Product::$constructions)->toBe(3);
        } else {
            expect($read())->toBe($recovered)
                ->and(Product::$constructions)->toBe(2);
        }
    } finally {
        Product::$construct = null;
    }
})->with(['shared get' => false, 'fresh make' => true]);
