<?php

declare(strict_types=1);

namespace Componenta\DI\Internal;

use Closure;
use Componenta\DI\Exception\AttributeCompositionException;
use Componenta\Reflection\CallableInspector;
use Componenta\Reflection\ReflectorSnapshot;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use ReflectionObject;
use ReflectionParameter;
use ReflectionProperty;

/** Detaches native reflectors from caches and from inputs owned by callers. @internal */
final class ReflectionSnapshot
{
    private function __construct() {}

    /** @param ReflectionAttribute<object> $attribute */
    public static function assertNativeAttribute(ReflectionAttribute $attribute): void
    {
        if ($attribute::class !== ReflectionAttribute::class) {
            throw new AttributeCompositionException(sprintf(
                'Attribute plans require native ReflectionAttribute declarations. Received %s.',
                $attribute::class,
            ));
        }
    }

    /**
     * @template T of object
     * @param ReflectionClass<covariant T> $class
     * @return ReflectionClass<covariant T>
     */
    public static function class(ReflectionClass $class): ReflectionClass
    {
        // ReflectionObject and derived reflectors can describe instance-specific metadata.
        return $class::class === ReflectionClass::class ? ReflectorSnapshot::classDeclaration($class) : $class;
    }

    /**
     * Owns the declaration used to allocate a reflected class.
     * @template T of object
     * @param ReflectionClass<covariant T> $class
     * @return ReflectionClass<covariant T>
     */
    public static function forConstruction(ReflectionClass $class): ReflectionClass
    {
        // Custom metadata sources may expose a DI-specific construction class.
        return $class::class === ReflectionClass::class || $class::class === ReflectionObject::class
            ? ReflectorSnapshot::classDeclaration($class)
            : new ReflectionClass($class->getName());
    }

    public static function parameter(ReflectionParameter $parameter, bool $forPublication = false): ReflectionParameter
    {
        if (!$forPublication && $parameter::class !== ReflectionParameter::class) {
            return $parameter;
        }

        // Obtain an independent parameter of the same native declaration, including
        // bound closures and instance-specific Closure::__invoke reflectors.
        return ReflectorSnapshot::parameterDeclaration($parameter);
    }

    /**
     * Checks whether a borrowed parameter reflector still supplies metadata for its owned declaration.
     * @phpstan-impure
     */
    public static function sameParameter(ReflectionParameter $source, ReflectionParameter $declaration): bool
    {
        return ReflectorSnapshot::sameDeclaration($source, $declaration);
    }

    /** @param ReflectionClass<covariant object>|ReflectionMethod|ReflectionParameter|ReflectionProperty $source */
    public static function hasBorrowedMetadata(ReflectionClass|ReflectionMethod|ReflectionParameter|ReflectionProperty $source): bool
    {
        return match ($source::class) {
            ReflectionClass::class, ReflectionMethod::class, ReflectionParameter::class, ReflectionProperty::class => false,
            default => true,
        };
    }

    /**
     * A caller-owned reflector can change its declaration between metadata reads.
     * @phpstan-impure
     * @param ReflectionClass<covariant object>|ReflectionMethod|ReflectionParameter|ReflectionProperty $source
     * @param ReflectionClass<covariant object>|ReflectionMethod|ReflectionParameter|ReflectionProperty $declaration
     */
    public static function sameDeclaration(
        ReflectionClass|ReflectionMethod|ReflectionParameter|ReflectionProperty $source,
        ReflectionClass|ReflectionMethod|ReflectionParameter|ReflectionProperty $declaration,
    ): bool {
        if ($source instanceof ReflectionClass && $declaration instanceof ReflectionClass) {
            // DI's borrowed metadata contract observes its advertised class.
            if (self::hasBorrowedMetadata($source) || self::hasBorrowedMetadata($declaration)) {
                return $source->getName() === $declaration->getName();
            }
        }
        return ReflectorSnapshot::sameDeclaration($source, $declaration);
    }

    /**
     * @param Closure|ReflectionClass<covariant object>|ReflectionMethod|ReflectionParameter|ReflectionProperty $target
     */
    public static function assertPlanTarget(
        Closure|ReflectionClass|ReflectionMethod|ReflectionParameter|ReflectionProperty $target,
    ): void {
        if ($target instanceof ReflectionMethod && CallableInspector::isClosureDeclaration($target)) {
            throw new AttributeCompositionException('Pass the Closure object to plan attributes on Closure::__invoke or a captured method.');
        }
        if ($target instanceof ReflectionProperty
            && ($target::class === ReflectionProperty::class
                ? !$target->isDefault()
                : ReflectorSnapshot::propertyDeclaration($target) === null)
        ) {
            throw new AttributeCompositionException('An attribute plan requires a declared property.');
        }
    }

    /**
     * @param Closure|ReflectionClass<covariant object>|ReflectionMethod|ReflectionParameter|ReflectionProperty $target
     * @return ($target is Closure ? Closure : ReflectionClass<covariant object>|ReflectionMethod|ReflectionParameter|ReflectionProperty)
     */
    public static function planDeclaration(
        Closure|ReflectionClass|ReflectionMethod|ReflectionParameter|ReflectionProperty $target,
    ): Closure|ReflectionClass|ReflectionMethod|ReflectionParameter|ReflectionProperty {
        self::assertPlanTarget($target);
        // Keep the closure itself so each read can reconstruct its invocation method.
        return $target instanceof Closure ? $target : self::target($target, forPublication: true);
    }

    /**
     * @param Closure|ReflectionClass<covariant object>|ReflectionMethod|ReflectionParameter|ReflectionProperty $target
     * @param ReflectionClass<covariant object>|null $lookupClass
     * @return ReflectionClass<covariant object>|ReflectionMethod|ReflectionParameter|ReflectionProperty
     */
    public static function target(
        Closure|ReflectionClass|ReflectionMethod|ReflectionParameter|ReflectionProperty $target,
        ?ReflectionClass $lookupClass = null,
        bool $forPublication = false,
    ): ReflectionClass|ReflectionMethod|ReflectionParameter|ReflectionProperty {
        if ($target instanceof Closure) {
            return new ReflectionMethod($target, '__invoke');
        }
        if ($target instanceof ReflectionClass) {
            return $forPublication || $target::class === ReflectionObject::class
                ? self::forConstruction($target)
                : self::class($target);
        }
        if ($target instanceof ReflectionParameter) {
            return self::parameter($target, $forPublication);
        }
        if ($target instanceof ReflectionMethod && ($forPublication || $target::class === ReflectionMethod::class)) {
            // Only DI's original public/non-private static lookup may retain
            // the requested called class. The shared snapshot checks identity.
            $lookup = $lookupClass !== null && $target->isStatic() && !$target->isPrivate()
                ? $lookupClass
                : null;
            $declaration = ReflectorSnapshot::methodDeclaration($target, $lookup);
            if ($declaration === null && $forPublication) {
                throw new AttributeCompositionException('Pass the Closure object to plan attributes on a captured method.');
            }
            return $declaration ?? $target;
        }
        if ($target instanceof ReflectionProperty
            && ($forPublication || $target::class === ReflectionProperty::class)
        ) {
            $declaration = ReflectorSnapshot::propertyDeclaration($target);
            if ($declaration === null && $forPublication) {
                throw new AttributeCompositionException('An attribute plan requires a declared property.');
            }
            return $declaration ?? $target;
        }

        return $target;
    }
}
