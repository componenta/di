<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Callable\UnifiedReflectionBoundary;

use Closure;
use Componenta\Config\ContainerValue;
use Componenta\DI\Attribute\Composition\AttributePlan;
use Componenta\DI\Definition\FactoryDefinition;
use Componenta\DI\Exception\AttributeCompositionException;
use Componenta\DI\Exception\InvalidConfigurationException;
use Componenta\DI\Internal\ReflectionSnapshot;
use Componenta\DI\Internal\Resolver\Entry\FactorySpecificationValidator;
use LogicException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionObject;
use ReflectionParameter;
use ReflectionProperty;
use stdClass;

use function Componenta\DI\Internal\is_public_callable;
use function Componenta\DI\Internal\is_qualified_method_pair;
use function Componenta\DI\Internal\try_capture_qualified_callable;

class Owner
{
    public string $value = 'value';
    public string $secret = 'secret';

    /** @param array<array-key,mixed> $parameters */
    public static function factory(ContainerValue $container, array $parameters): object
    {
        return new stdClass();
    }

    /** @param array<array-key,mixed> $parameters */
    public static function incompatible(string $value, array $parameters): object
    {
        return new stdClass();
    }

    public static function scope(): string
    {
        return self::hidden();
    }

    public function instance(): string
    {
        return static::class;
    }

    private static function hidden(): string
    {
        return static::class;
    }
}

final class Child extends Owner {}
final class Other {}

/** @extends ReflectionClass<object> */
final class DerivedClass extends ReflectionClass
{
    public function getName(): string
    {
        return Other::class;
    }
}

final class DerivedProperty extends ReflectionProperty
{
    public function getName(): string
    {
        throw new LogicException('Native declaration selection must bypass this method.');
    }

    /** @return ReflectionClass<object> */
    public function getDeclaringClass(): ReflectionClass
    {
        throw new LogicException('Native declaration selection must bypass this method.');
    }
}

test('DI snapshot boundaries retain borrowed metadata and publish native declarations independently', function (): void {
    $native = new ReflectionClass(Owner::class);
    $object = new ReflectionObject(new Owner());
    $custom = new DerivedClass(Owner::class);
    expect(ReflectionSnapshot::class($native))->not->toBe($native)
        ->and(ReflectionSnapshot::class($object))->toBe($object)
        ->and(ReflectionSnapshot::class($custom))->toBe($custom)
        ->and(ReflectionSnapshot::forConstruction($native)->getName())->toBe(Owner::class)
        ->and(ReflectionSnapshot::forConstruction($object)->getName())->toBe(Owner::class)
        ->and(ReflectionSnapshot::forConstruction($custom)->getName())->toBe(Other::class)
        ->and(ReflectionSnapshot::sameDeclaration($custom, new ReflectionClass(Other::class)))->toBeTrue()
        ->and(ReflectionSnapshot::sameDeclaration($native, $custom))->toBeFalse()
        ->and(ReflectionSnapshot::sameDeclaration($native, new ReflectionClass(Owner::class)))->toBeTrue()
        ->and(ReflectionSnapshot::hasBorrowedMetadata($native))->toBeFalse()
        ->and(ReflectionSnapshot::hasBorrowedMetadata($object))->toBeTrue();
});

test('DI method snapshots keep static lookup scope without changing private or instance declaration ownership', function (): void {
    $lookup = new ReflectionClass(Child::class);
    $static = new ReflectionMethod(Owner::class, 'scope');
    $hidden = new ReflectionMethod(Owner::class, 'hidden');
    $instance = new ReflectionMethod(Owner::class, 'instance');
    $public = ReflectionSnapshot::target($static, $lookup);
    $private = ReflectionSnapshot::target($hidden, $lookup);
    $ordinary = ReflectionSnapshot::target($instance, $lookup);
    if (!$public instanceof ReflectionMethod || !$private instanceof ReflectionMethod || !$ordinary instanceof ReflectionMethod) {
        throw new LogicException('Expected native method snapshots.');
    }
    expect($public)->not->toBe($static)
        ->and(ReflectionSnapshot::sameDeclaration($public, $static))->toBeTrue()
        ->and($public->invoke(null))->toBe(Child::class)
        ->and($private->invoke(null))->toBe(Owner::class)
        ->and($ordinary->getDeclaringClass()->getName())->toBe(Owner::class)
        ->and(ReflectionSnapshot::sameDeclaration($static, $instance))->toBeFalse();
});

test('DI publication rejects dynamic property declarations but leaves borrowed reflectors intact', function (): void {
    $object = new stdClass();
    $object->dynamic = 'dynamic';
    $dynamic = new ReflectionProperty($object, 'dynamic');
    $derivedDynamic = new DerivedProperty($object, 'dynamic');
    $declared = new DerivedProperty(Owner::class, 'value');
    $native = new ReflectionProperty(Owner::class, 'value');
    expect(ReflectionSnapshot::target($dynamic))->toBe($dynamic)
        ->and(ReflectionSnapshot::target($derivedDynamic))->toBe($derivedDynamic)
        ->and(ReflectionSnapshot::target($declared))->toBe($declared)
        ->and(ReflectionSnapshot::sameDeclaration($declared, $native))->toBeTrue()
        ->and(ReflectionSnapshot::sameDeclaration($declared, new ReflectionProperty(Owner::class, 'secret')))->toBeFalse()
        ->and(ReflectionSnapshot::sameDeclaration($native, $dynamic))->toBeFalse();
    foreach ([$dynamic, $derivedDynamic] as $property) {
        expect(fn() => new AttributePlan($property, []))->toThrow(AttributeCompositionException::class, 'requires a declared property')
            ->and(fn() => ReflectionSnapshot::target($property, forPublication: true))->toThrow(AttributeCompositionException::class, 'requires a declared property');
    }
    expect(ReflectionSnapshot::target($declared, forPublication: true))->toBeInstanceOf(ReflectionProperty::class)
        ->and(ReflectionSnapshot::target($declared, forPublication: true)->getName())->toBe('value');
});

test('DI snapshot parameter ownership is independent of overridden readers', function (): void {
    $original = new ReflectionParameter([Owner::class, 'factory'], 0);
    $derived = new class ([Owner::class, 'factory'], 0) extends ReflectionParameter {
        public function getPosition(): int
        {
            throw new LogicException('Native identity must bypass this reader.');
        }
    };
    $other = new ReflectionParameter([Owner::class, 'factory'], 1);
    expect(ReflectionSnapshot::parameter($derived))->toBe($derived)
        ->and(ReflectionSnapshot::parameter($original))->not->toBe($original)
        ->and(ReflectionSnapshot::parameter($derived, forPublication: true)->getName())->toBe('container')
        ->and(ReflectionSnapshot::sameParameter($derived, $original))->toBeTrue()
        ->and(ReflectionSnapshot::sameParameter($derived, $other))->toBeFalse();
});

test('qualified route selection does not confuse malformed and ordinary pairs', function (): void {
    $method = Owner::class . '::factory';
    expect(is_qualified_method_pair([Child::class, $method]))->toBeTrue()
        ->and(is_qualified_method_pair([1 => $method, 0 => Child::class]))->toBeTrue()
        ->and(is_qualified_method_pair([Child::class, 'factory']))->toBeFalse()
        ->and(is_qualified_method_pair([Child::class, $method, 'extra']))->toBeFalse()
        ->and(is_qualified_method_pair([1 => $method, 2 => Child::class]))->toBeFalse()
        ->and(is_qualified_method_pair([Child::class, null]))->toBeFalse()
        ->and(is_qualified_method_pair([Child::class, 123]))->toBeFalse()
        ->and(is_qualified_method_pair([]))->toBeFalse()
        ->and(is_qualified_method_pair([1 => $method]))->toBeFalse()
        ->and(is_qualified_method_pair([0 => null, 1 => $method]))->toBeTrue()
        ->and(is_qualified_method_pair([new Child(), '::']))->toBeTrue()
        ->and(is_qualified_method_pair([Child::class, ['::']]))->toBeFalse()
        ->and(is_qualified_method_pair(['owner' => Child::class, 1 => $method]))->toBeFalse();

    $owner = Child::class;
    $selected = $method;
    $pair = [1 => &$selected, 0 => &$owner];
    expect(is_qualified_method_pair($pair))->toBeTrue()
        ->and($pair)->toBe([1 => $method, 0 => Child::class]);
    $selected = 'factory';
    expect(is_qualified_method_pair($pair))->toBeFalse();
    set_error_handler(static fn(int $level): bool => $level === E_DEPRECATED);
    try {
        expect(try_capture_qualified_callable([Child::class, $method], false))->toBeInstanceOf(Closure::class)
            ->and(try_capture_qualified_callable([Child::class, Owner::class . '::missing'], true))->toBeNull();
    } finally {
        restore_error_handler();
    }
});

test('DI callable inspection observes application visibility rather than library scope', function (string $method, bool $expected): void {
    expect(is_public_callable([Owner::class, $method]))->toBe($expected);
})->with([
    'public' => ['factory', true],
    'private' => ['hidden', false],
    'missing' => ['missing', false],
]);

test('factory admission preserves native signature validation for definitions, closure pairs and separator aliases', function (): void {
    $valid = Owner::factory(...);
    $invalid = Owner::incompatible(...);
    $alias = Owner::class . '::' . bin2hex(random_bytes(4));
    class_alias(Owner::class, $alias);
    $specifications = [
        $valid,
        [$valid, '__invoke'],
        [Owner::class, 'factory'],
        [$alias, 'factory'],
        new FactoryDefinition($valid),
    ];
    foreach ($specifications as $specification) {
        FactorySpecificationValidator::assertValid('valid', $specification);
    }
    foreach ([$invalid, [$invalid, '__invoke'], [Owner::class, 'incompatible'], [$alias, 'incompatible'], new FactoryDefinition($invalid)] as $specification) {
        expect(fn() => FactorySpecificationValidator::assertValid('invalid', $specification))
            ->toThrow(InvalidConfigurationException::class, 'parameter #1');
    }

    // Strings are deferred during admission; resolved validation must inspect
    // the actual class alias rather than split it at the first separator.
    $validString = $alias . '::factory';
    $invalidString = $alias . '::incompatible';
    if (!is_callable($validString) || !is_callable($invalidString)) {
        throw new LogicException('Expected native separator aliases.');
    }
    FactorySpecificationValidator::assertResolvedCallable('valid', $validString);
    expect(fn() => FactorySpecificationValidator::assertResolvedCallable('invalid', $invalidString))
        ->toThrow(InvalidConfigurationException::class, 'parameter #1');
});
