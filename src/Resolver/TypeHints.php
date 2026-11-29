<?php

declare(strict_types=1);

namespace Componenta\DI\Resolver;

use Closure;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;

/** Canonical contextual type inspection for parameter and property injection. */
final class TypeHints
{
    /**
     * @param ReflectionClass<covariant object>|null $declaringClass
     * @return class-string|null
     */
    public static function classOf(
        ?ReflectionType $type,
        ?ReflectionClass $declaringClass = null,
    ): ?string {
        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }

        return self::resolveClassName($type->getName(), $declaringClass);
    }

    /**
     * @param ReflectionClass<covariant object>|null $declaringClass
     * @return list<class-string>
     */
    public static function classNames(
        ?ReflectionType $type,
        ?ReflectionClass $declaringClass = null,
    ): array {
        if ($type instanceof ReflectionNamedType) {
            $class = self::classOf($type, $declaringClass);

            return $class === null ? [] : [$class];
        }

        if (!$type instanceof ReflectionUnionType
            && !$type instanceof ReflectionIntersectionType
        ) {
            return [];
        }

        $classes = [];

        foreach ($type->getTypes() as $nested) {
            foreach (self::classNames($nested, $declaringClass) as $class) {
                $classes[$class] = true;
            }
        }

        return array_keys($classes);
    }

    /**
     * Returns stable service candidates only for unions of named types.
     * Intersections retain their separate explicit-value contract.
     *
     * @param ReflectionClass<covariant object>|null $declaringClass
     * @return list<class-string>
     */
    public static function simpleUnionClassNames(
        ?ReflectionType $type,
        ?ReflectionClass $declaringClass = null,
    ): array {
        if (!$type instanceof ReflectionUnionType) {
            return [];
        }

        $candidates = [];
        foreach ($type->getTypes() as $member) {
            if (!$member instanceof ReflectionNamedType) {
                return [];
            }
            $class = self::classOf($member, $declaringClass);
            if ($class !== null) {
                $candidates[] = $class;
            }
        }

        sort($candidates, SORT_STRING);
        $unique = [];
        foreach ($candidates as $candidate) {
            $unique[strtolower($candidate)] ??= $candidate;
        }
        return array_values($unique);
    }

    /** @param ReflectionClass<covariant object>|null $declaringClass */
    public static function matches(
        ?ReflectionType $type,
        mixed $value,
        ?ReflectionClass $declaringClass = null,
    ): bool {
        if ($type === null) {
            return true;
        }

        if ($value === null && $type->allowsNull()) {
            return true;
        }

        if ($type instanceof ReflectionNamedType) {
            if (!$type->isBuiltin()) {
                $class = self::resolveClassName($type->getName(), $declaringClass);

                return $class !== null
                    && is_object($value)
                    && $value instanceof $class;
            }

            return self::matchesBuiltin($type->getName(), $value, $declaringClass);
        }

        if ($type instanceof ReflectionUnionType) {
            $callableType = null;
            foreach ($type->getTypes() as $nested) {
                // Native unions accept ordinary types before inspecting callable
                // syntax, which can autoload application code unnecessarily.
                if ($nested instanceof ReflectionNamedType
                    && $nested->isBuiltin()
                    && $nested->getName() === 'callable'
                ) {
                    $callableType = $nested;
                    continue;
                }
                if (self::matches($nested, $value, $declaringClass)) {
                    return true;
                }
            }

            return $callableType !== null && self::matches($callableType, $value, $declaringClass);
        }

        if ($type instanceof ReflectionIntersectionType) {
            foreach ($type->getTypes() as $nested) {
                if (!self::matches($nested, $value, $declaringClass)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Tests an already inspected native builtin name without rereading Reflection.
     * The caller handles nullability before selecting this predicate.
     * @internal
     * @param ReflectionClass<covariant object>|null $declaringClass
     */
    public static function matchesBuiltin(string $name, mixed $value, ?ReflectionClass $declaringClass = null): bool
    {
        return match ($name) {
            'mixed' => true,
            'null' => $value === null,
            'true' => $value === true,
            'false' => $value === false,
            'bool' => is_bool($value),
            'int' => is_int($value),
            'float' => is_float($value) || is_int($value),
            'string' => is_string($value),
            'array' => is_array($value),
            'object' => is_object($value),
            'callable' => self::matchesCallable($value, $declaringClass),
            'iterable' => is_iterable($value),
            default => false,
        };
    }

    /** @param ReflectionClass<covariant object>|null $declaringClass */
    private static function matchesCallable(mixed $value, ?ReflectionClass $declaringClass): bool
    {
        if ($value instanceof Closure) {
            return true;
        }

        // PHP checks userland callable parameters in the receiving declaration's
        // scope. Global and internal targets must not inherit TypeHints' access.
        $scope = $declaringClass?->isUserDefined() === true ? $declaringClass->getName() : null;

        // Cache only the scope-bound predicate, never a tested callback or its
        // result. The native declaration's scope is immutable; derived readers
        // can advertise a different class or trigger observable binding errors.
        /** @var array<string, Closure(mixed):bool> $checks */
        static $checks = [];
        $cacheable = $declaringClass === null || $declaringClass::class === ReflectionClass::class;
        $key = $scope ?? '';
        if ($cacheable && isset($checks[$key])) {
            return $checks[$key]($value);
        }

        $check = Closure::bind(static fn(mixed $callback): bool => is_callable($callback), null, $scope);
        if ($check === null) {
            return false;
        }
        if ($cacheable) {
            $checks[$key] = $check;
        }

        return $check($value);
    }

    /**
     * @param ReflectionClass<covariant object>|null $declaringClass
     * @return class-string|null
     */
    private static function resolveClassName(
        string $name,
        ?ReflectionClass $declaringClass,
    ): ?string {
        if ($name === 'self' || $name === 'static') {
            return $declaringClass?->getName();
        }

        if ($name === 'parent') {
            $parent = $declaringClass?->getParentClass();

            return $parent === false ? null : $parent?->getName();
        }

        /** @var class-string $name */
        return $name;
    }

    private function __construct() {}
}
