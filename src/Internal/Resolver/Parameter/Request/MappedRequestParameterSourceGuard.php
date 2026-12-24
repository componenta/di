<?php

declare(strict_types=1);

namespace Componenta\DI\Internal\Resolver\Parameter\Request;

use Closure;
use Componenta\DI\Exception\RequestParameterSourceConflictException;
use Componenta\DI\Internal\Resolver\Parameter\ParameterTargetAccess;
use Componenta\DI\Resolver\Parameter\ParameterSourceAttributeInterface;
use Componenta\DI\Resolver\Target\ParameterTarget;
use Componenta\DI\Resolver\TypeHints;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionFunctionAbstract;
use ReflectionParameter;

use function Componenta\DI\Internal\is_attribute_class_loaded;

/**
 * Guards mapped HTTP DTO data from shadowing explicitly declared parameter sources.
 *
 * @internal
 */
final class MappedRequestParameterSourceGuard
{
    /** @var array<class-string,list<array{parameter:string,source:class-string,keys:list<string>}>> */
    private static array $sourceCache = [];

    /**
     * Keep the first check and the selection of pending declarations together.
     * An intervening autoload could otherwise reveal an already loaded source.
     * @param class-string $class
     * @return (Closure():void)|null
     */
    public static function checkAndWatchClass(string $class, MappedRequestContext $provenance, bool $autoload = true): ?Closure
    {
        self::assertClassNoConflicts($class, $provenance, $autoload);
        return self::watchMappedClass($class, $provenance);
    }

    /**
     * A factory can narrow the same arguments several times before using them.
     * Keep only names until a consumer chooses a particular set of fields.
     * @param class-string $class
     * @return Closure():void
     */
    public static function deferredClassCheck(string $class, MappedRequestContext $provenance, bool $autoload): Closure
    {
        $fields = $provenance->namesOnly();
        return static function () use ($class, $fields, $autoload): void {
            /** @var false|(Closure():void)|null $check */
            static $check = false;
            if ($check === false) {
                if (!class_exists($class, false) && !interface_exists($class, false)) {
                    return;
                }
                $check = self::checkAndWatchClass($class, $fields, $autoload);
            }
            $check?->__invoke();
        };
    }

    /**
     * A lazy object or an explicit factory can return before the container
     * observes any constructor arguments. Watch only unresolved declarations.
     * @param class-string $class
     * @return (Closure():void)|null
     */
    public static function watchMappedClass(string $class, MappedRequestContext $provenance): ?Closure
    {
        if (isset(self::$sourceCache[$class])) {
            return null;
        }
        if (!class_exists($class, false) && !interface_exists($class, false)) {
            // An alias target may load its contract. Do not retry the missing type's loader.
            return self::deferredClassCheck($class, $provenance, autoload: true);
        }
        $constructor = new ReflectionClass($class)->getConstructor();
        return $constructor === null ? null : self::watchInvocation($constructor, $provenance, $class);
    }

    /** @param class-string $class */
    public static function assertClassNoConflicts(string $class, ?MappedRequestContext $provenance, bool $autoload = true): void
    {
        if ($provenance === null) {
            return;
        }
        foreach (self::bindings($class, $autoload) as $binding) {
            foreach ($binding['keys'] as $key) {
                if ($provenance->contains($key)) {
                    self::throwConflict($class, $binding, $key);
                }
            }
        }
    }

    /**
     * Selects potential sources without retrying autoloaders. An optional
     * provenance snapshot narrows checks to keys fixed for one invocation.
     * Loaded non-source classes cannot change their ancestry. Keep unresolved
     * declarations whenever their keys can conflict, even if loaded later.
     *
     * @internal
     * @param iterable<ParameterTarget> $targets
     * @return list<ParameterTarget>
     */
    public static function potentialSourceTargets(iterable $targets, ?MappedRequestContext $provenance = null): array
    {
        $potential = [];
        foreach ($targets as $target) {
            if ($provenance !== null) {
                $matches = $provenance->contains($target->name);
                foreach ($target->typeNames as $typeName) {
                    $matches = $matches || $provenance->contains($typeName);
                }
                if (!$matches) {
                    continue;
                }
            }
            if (self::hasLiveAttributeMetadata($target)) {
                $potential[] = $target;
                continue;
            }
            $complete = true;
            $source = self::declaredTargetSource($target, $complete, autoload: false);
            if ($source !== null || !$complete) {
                $potential[] = $target;
            }
        }
        return $potential;
    }

    /**
     * @internal
     * @param iterable<ParameterTarget> $targets
     * @param class-string|null $diagnosticOwner
     */
    public static function assertTargetsProvenanceNoConflicts(
        iterable $targets,
        ?MappedRequestContext $provenance,
        ?string $diagnosticOwner = null,
        bool $autoload = true,
    ): void {
        if ($provenance === null) {
            return;
        }
        foreach ($autoload ? [true, false] : [false] as $discover) {
            $pending = [];
            foreach ($targets as $target) {
                $complete = true;
                $binding = self::targetBinding($target, $complete, $discover);
                if (!$complete) {
                    $pending[] = $target;
                }
                if ($binding === null) {
                    continue;
                }
                foreach ($binding['keys'] as $key) {
                    if ($provenance->contains($key)) {
                        // Diagnostic metadata may execute custom reflector code.
                        // Do not run it for a target with no conflicting key.
                        $class = $diagnosticOwner ?? ParameterTargetAccess::declaration($target)->metadataDeclaringClassName;
                        if ($class === null) {
                            break;
                        }
                        self::throwConflict($class, $binding, $key);
                    }
                }
            }
            // Later discovery may reveal an earlier skipped source. Only keep
            // incomplete targets, and never rewind a caller's iterable or retry loaders.
            $targets = $pending;
        }
    }

    /**
     * Retains only unresolved declarations whose parameter keys were mapped.
     *
     * @param class-string $owner
     * @param array<int,array<int,ReflectionAttribute<object>>>|null $selectedDeclarations
     * @return (Closure():void)|null
     */
    public static function watchInvocation(
        ReflectionFunctionAbstract $callable,
        MappedRequestContext $provenance,
        string $owner,
        bool $skipFirst = false,
        ?array $selectedDeclarations = null,
    ): ?Closure {
        $checks = [];
        foreach ($callable->getParameters() as $parameter) {
            $position = $parameter->getPosition();
            if ($skipFirst && $position === 0) {
                continue;
            }
            $attributes = $selectedDeclarations === null ? $parameter->getAttributes() : ($selectedDeclarations[$position] ?? []);
            if ($attributes === []) {
                continue;
            }
            $name = $parameter->getName();
            $keys = self::bindingKeys($name, TypeHints::classNames($parameter->getType(), $parameter->getDeclaringClass()));
            $key = array_find($keys, $provenance->contains(...));
            if ($key === null) {
                continue;
            }

            $pending = [];
            foreach ($attributes as $attribute) {
                $attributeClass = $attribute->getName();
                if (!is_attribute_class_loaded($attributeClass)) {
                    $pending[] = $attributeClass;
                }
            }
            if ($pending !== []) {
                $checks[] = [$name, $key, $pending];
            }
        }
        if ($checks === []) {
            return null;
        }

        // The completion check must let callback captures and reflectors retire.
        return static function () use ($checks, $owner): void {
            foreach ($checks as [$name, $key, $pending]) {
                foreach ($pending as $attribute) {
                    if (is_attribute_class_loaded($attribute) && is_a($attribute, ParameterSourceAttributeInterface::class, true)) {
                        throw new RequestParameterSourceConflictException($owner, $key, $attribute, $name);
                    }
                }
            }
        };
    }

    /**
     * @param class-string $class
     * @return list<array{parameter:string,source:class-string,keys:list<string>}>
     */
    public static function bindings(string $class, bool $autoload = true): array
    {
        if (!class_exists($class, $autoload) && !interface_exists($class, $autoload) && !class_exists($class, false)) {
            return [];
        }
        if (array_key_exists($class, self::$sourceCache)) {
            return self::$sourceCache[$class];
        }

        /** @var ReflectionClass<object> $reflection */
        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            return self::$sourceCache[$class] = [];
        }

        foreach ($autoload ? [true, false] : [false] as $discover) {
            /** @var list<array{parameter:string,source:class-string,keys:list<string>}> $bindings */
            $bindings = [];
            $complete = true;
            foreach ($constructor->getParameters() as $parameter) {
                /** @var list<class-string> $typeNames */
                $typeNames = TypeHints::classNames($parameter->getType(), $parameter->getDeclaringClass());
                $source = self::declaredSource($parameter, $complete, $discover);
                if ($source !== null) {
                    $bindings[] = self::binding($parameter->getName(), $source, $typeNames);
                }
            }
            if ($complete) {
                self::$sourceCache[$class] = $bindings;
                break;
            }
            // A later attribute can load an earlier skipped source, including
            // on another parameter. Reinspect the loaded declarations without
            // retrying unavailable names or executing another autoloader.
        }

        return $bindings;
    }

    /** @return array{parameter:string,source:class-string,keys:list<string>}|null */
    private static function targetBinding(ParameterTarget $target, bool &$complete, bool $autoload): ?array
    {
        $source = self::declaredTargetSource($target, $complete, $autoload);
        return $source === null ? null : self::binding($target->name, $source, $target->typeNames);
    }

    /**
     * @param class-string $source
     * @param list<class-string> $typeNames
     * @return array{parameter:string,source:class-string,keys:list<string>}
     */
    private static function binding(string $parameter, string $source, array $typeNames): array
    {
        return [
            'parameter' => $parameter,
            'source' => $source,
            'keys' => self::bindingKeys($parameter, $typeNames),
        ];
    }

    /**
     * @param list<class-string> $typeNames
     * @return list<string>
     */
    private static function bindingKeys(string $parameter, array $typeNames): array
    {
        /** @var list<string> $keys */
        $keys = [$parameter];
        foreach ($typeNames as $typeName) {
            if (!in_array($typeName, $keys, true)) {
                $keys[] = $typeName;
            }
        }

        return $keys;
    }

    /** @return class-string|null */
    private static function declaredSource(ReflectionParameter $parameter, bool &$complete, bool $autoload): ?string
    {
        foreach ($parameter->getAttributes() as $attribute) {
            /** @var class-string $attributeClass */
            $attributeClass = $attribute->getName();
            if (!class_exists($attributeClass, $autoload) && !interface_exists($attributeClass, $autoload) && !class_exists($attributeClass, false)) {
                $complete = false;
                continue;
            }
            if (is_a($attributeClass, ParameterSourceAttributeInterface::class, true)) {
                return $attributeClass;
            }
        }
        return null;
    }

    /** @return class-string|null */
    private static function declaredTargetSource(ParameterTarget $target, bool &$complete, bool $autoload): ?string
    {
        if (self::hasLiveAttributeMetadata($target)) {
            $target = ParameterTargetAccess::forResolution($target);
        }
        foreach ($target->attributeClasses as $attributeClass) {
            if (!$autoload && !is_attribute_class_loaded($attributeClass)) {
                $complete = false;
                continue;
            }
            if (is_a($attributeClass, ParameterSourceAttributeInterface::class, true)) {
                return $attributeClass;
            }
            if (!is_attribute_class_loaded($attributeClass)) {
                $complete = false;
            }
        }
        return null;
    }

    private static function hasLiveAttributeMetadata(ParameterTarget $target): bool
    {
        $declaration = ParameterTargetAccess::declaration($target);
        return $declaration->borrowedMetadata !== null && $declaration->resolutionAttributes === null;
    }

    /**
     * @param class-string $class
     * @param array{parameter:string,source:class-string,keys:list<string>} $binding
     */
    private static function throwConflict(string $class, array $binding, string $key): never
    {
        throw new RequestParameterSourceConflictException(
            dtoClass: $class,
            key: $key,
            source: $binding['source'],
            parameter: $binding['parameter'],
        );
    }
}
