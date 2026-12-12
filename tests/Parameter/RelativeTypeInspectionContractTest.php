<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Parameter\RelativeTypeInspectionContract;

use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\Resolver\TypeHints;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Error;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionProperty;

class RelativeTypeParent
{
    public function copy(): static
    {
        return clone $this;
    }
}

final class RelativeTypeChild extends RelativeTypeParent
{
    public self $same;
    public parent $ancestor;
}

interface IntersectionLeft {}
interface IntersectionRight {}
final class IntersectionValue implements IntersectionLeft, IntersectionRight {}

test('type inspection recognizes canonical relative class types with and without context', function (): void {
    $self = new ReflectionProperty(RelativeTypeChild::class, 'same')->getType();
    $parent = new ReflectionProperty(RelativeTypeChild::class, 'ancestor')->getType();
    $childContext = contextualTypeReflection(RelativeTypeChild::class);
    $rootContext = contextualTypeReflection(RelativeTypeParent::class);

    expect(TypeHints::classOf($self))->toBe(RelativeTypeChild::class)
        ->and(TypeHints::classOf($parent))->toBe(RelativeTypeParent::class)
        ->and(TypeHints::classOf($self, $childContext))->toBe(RelativeTypeChild::class)
        ->and(TypeHints::classOf($parent, $childContext))->toBe(RelativeTypeParent::class)
        ->and(TypeHints::classOf($parent, $rootContext))->toBe(RelativeTypeParent::class)
        ->and(TypeHints::matches($self, new RelativeTypeChild()))->toBeTrue()
        ->and(TypeHints::matches($self, new RelativeTypeChild(), $childContext))->toBeTrue()
        ->and(TypeHints::matches($parent, new RelativeTypeParent(), $childContext))->toBeTrue();
});

test('intersection parameters accept type-keyed objects only when every component matches', function (): void {
    $container = (new ContainerBuilder())->build();
    $value = new IntersectionValue();
    $partial = new class () implements IntersectionLeft {};
    $rightOnly = new class () implements IntersectionRight {};
    $calls = 0;
    $callback = static function (IntersectionLeft&IntersectionRight $value) use (&$calls): object {
        ++$calls;
        return $value;
    };

    foreach ([IntersectionLeft::class => $partial, IntersectionRight::class => $rightOnly] as $key => $candidate) {
        try {
            $container->call($callback, [$key => $candidate]);
            \PHPUnit\Framework\Assert::fail('A single interface cannot satisfy the intersection.');
        } catch (ResolutionException $failure) {
            expect($failure->parameterName)->toBe('value')
                ->and($failure->parameterPosition)->toBe(0)
                ->and($failure->providedParameterTypes)->toBe([$key => get_debug_type($candidate)])
                ->and($calls)->toBe(0);
        }
    }

    expect($container->call($callback, [IntersectionLeft::class => $value]))->toBe($value)
        ->and($container->call($callback, [IntersectionRight::class => $value]))->toBe($value)
        ->and($container->call($callback, [
            IntersectionLeft::class => $partial,
            IntersectionRight::class => $value,
        ]))->toBe($value)
        ->and($calls)->toBe(3);
});

test('native static types use the provided late static context', function (): void {
    $value = new RelativeTypeChild();
    $type = new ReflectionMethod($value, 'copy')->getReturnType();
    $inspect = static fn(?ReflectionClass $context): array => [
        TypeHints::classOf($type, $context),
        TypeHints::matches($type, $value, $context),
    ];

    expect(fn() => $inspect(null))->not->toThrow(Error::class)
        ->and($inspect(null))->toBe([null, false])
        ->and($inspect(contextualTypeReflection(RelativeTypeChild::class)))->toBe([RelativeTypeChild::class, true]);
});

test('native never types do not accept runtime values', function (): void {
    $type = new ReflectionFunction(static fn(): never => throw new \LogicException('Type declaration fixture.'))->getReturnType();

    expect(TypeHints::matches($type, null))->toBeFalse()
        ->and(TypeHints::matches($type, new \stdClass()))->toBeFalse();
});

/**
 * @param class-string $class
 * @return ReflectionClass<object>
 */
function contextualTypeReflection(string $class): ReflectionClass
{
    return new ReflectionClass($class);
}
