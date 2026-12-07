<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Parameter\TypedResolverVariadicContract;

use Componenta\DI\Resolver\Parameter\ArrayTypedResolver;
use Componenta\DI\Resolver\Parameter\AutowireByTypeResolver;
use Componenta\DI\Resolver\Parameter\ParameterResolutionContext;
use Componenta\DI\Resolver\Target\ParameterTarget;
use Componenta\DI\Tests\Support\ContainerBuilder;
use ReflectionParameter;

final class Item {}

test('a type resolver resolves a single item and declines variadic items', function (bool $autowire): void {
    $item = new Item();
    $resolver = $autowire
        ? new AutowireByTypeResolver((new ContainerBuilder())->addService(Item::class, $item)->build())
        : new ArrayTypedResolver();
    $context = new ParameterResolutionContext($autowire ? [] : [Item::class => $item]);
    $single = new ParameterTarget(new ReflectionParameter(static fn(Item $item): Item => $item, 'item'));
    $variadic = new ParameterTarget(new ReflectionParameter(static fn(Item ...$items): array => $items, 'items'));

    expect($resolver->supports($single))->toBeTrue()
        ->and($resolver->resolveParameter($single, $context))->toBe([0, $item])
        ->and($resolver->supports($variadic))->toBeFalse()
        ->and($resolver->resolveParameter($variadic, $context))->toBeNull();
})->with(['explicit type' => false, 'container type' => true]);
