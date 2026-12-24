<?php

declare(strict_types=1);

namespace Componenta\DI\Internal;

use Closure;
use Componenta\Caster\CasterNotFoundException;
use Componenta\Caster\CasterProviderInterface;
use Componenta\Config\ValueType;
use Componenta\DI\Internal\Resolver\Parameter\ParameterContextAccess;
use Componenta\DI\Internal\Resolver\Parameter\VariadicArguments;
use Componenta\DI\Resolver\Parameter\ParameterResolutionContext;
use Componenta\DI\Resolver\Parameter\ParameterResolverInterface;
use Componenta\DI\Resolver\Target\ParameterTarget;
use Componenta\Reflection\CallableInspector;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionReference;
use ReflectionType;
use Throwable;
use TypeError;

/**
 * Detach argument slots before even the first metadata autoload. Keep nested
 * references, object identity, order and the next numeric index unchanged.
 * @internal
 * @template TKey of array-key
 * @template TValue
 * @param array<TKey,TValue> $parameters
 * @return array<TKey,TValue>
 */
function snapshot_argument_slots(array $parameters): array
{
    $referenced = [];
    foreach ($parameters as $key => $value) {
        if (ReflectionReference::fromArrayElement($parameters, $key) !== null) {
            $referenced[$key] = $value;
        }
    }
    return $referenced === [] ? $parameters : array_replace($parameters, $referenced);
}

/**
 * DI's probe preserves its strict-by-default abstract-dispatch policy.
 * @internal
 * @phpstan-assert-if-true callable $candidate
 */
function is_public_callable(mixed $candidate, bool $deferAbstractDispatch = false): bool
{
    return CallableInspector::tryInspect($candidate, $deferAbstractDispatch) !== null;
}

/**
 * Method pairs use numeric keys regardless of insertion order.
 * @internal
 * @phpstan-assert-if-true array{1:non-empty-string,0:non-empty-string|object} $candidate
 */
function is_method_pair(mixed $candidate): bool
{
    return is_array($candidate)
        && count($candidate) === 2
        && isset($candidate[0], $candidate[1])
        && (is_object($candidate[0]) || (is_string($candidate[0]) && $candidate[0] !== ''))
        && is_string($candidate[1])
        && $candidate[1] !== '';
}

/**
 * @internal
 * @phpstan-assert-if-true array{1:non-empty-string,0:non-empty-string} $candidate
 */
function is_service_method_pair(mixed $candidate): bool
{
    return is_method_pair($candidate) && is_string($candidate[0]);
}

/**
 * Preserve the statically known array shape while detaching its slots.
 * @internal
 * @template T of array<array-key,mixed>
 * @param T $value
 * @return T
 */
function snapshot_callable_slots(array $value): array
{
    /** @var T $snapshot */
    $snapshot = CallableInspector::snapshot($value);
    return $snapshot;
}

/**
 * Validates the native callable parameter in application scope.
 * @internal
 * @return callable
 */
function require_public_callable(callable $callable): mixed
{
    return $callable;
}

/**
 * @internal
 * @param array<array-key, mixed> $callback
 * @return callable
 */
function require_lazy_callback(array $callback, string $role, bool $retainReceiver = false): mixed
{
    if (is_qualified_method_pair($callback)) {
        // Capture once. Native allocation would validate the qualified array
        // again, and a userland adapter would try to invoke a literal method name.
        $receiver = $callback[0];
        $selected = try_capture_qualified_callable($callback, deferAbstractDispatch: false);
        if ($retainReceiver && is_object($receiver) && $selected !== null) {
            // @phpstan-ignore closure.unusedUse (Keep the receiver alive until native initialization even for static methods.)
            return static function (object $entry) use ($selected, $receiver): mixed {
                // Native initialization passes the instance by value, even to a reference parameter.
                return call_user_func($selected, $entry);
            };
        }
    } else {
        $selected = CallableInspector::tryInspect($callback, deferAbstractDispatch: false);
    }
    return $selected ?? throw new TypeError($role . ' must be a valid PHP callable.');
}

/**
 * @internal
 * @param array<array-key,mixed> $candidate
 */
function is_qualified_method_pair(array $candidate): bool
{
    $method = $candidate[1] ?? null;
    return is_string($method)
        && str_contains($method, '::')
        && count($candidate) === 2
        && array_key_exists(0, $candidate);
}

/**
 * Captures a qualified route while retaining DI's abstract-dispatch policy.
 * @internal
 * @param array<array-key,mixed> $candidate
 */
function try_capture_qualified_callable(array $candidate, bool $deferAbstractDispatch): ?Closure
{
    return CallableInspector::tryCapture($candidate, $deferAbstractDispatch);
}

/** @internal */
function is_native_callable_capture_error(Throwable $error, string $source, int $line): bool
{
    $origin = $error->getTrace()[0] ?? [];
    return $error->getFile() === $source
        && $error->getLine() === $line
        && ($origin['class'] ?? null) === Closure::class
        && ($origin['function'] ?? null) === 'fromCallable'
        && ($origin['file'] ?? null) === $source
        && ($origin['line'] ?? null) === $line;
}

/** @internal */
function is_closure_reflector(ReflectionFunctionAbstract $reflection): bool
{
    return CallableInspector::isClosureDeclaration($reflection);
}

/** @internal Observes availability without invoking an autoloader. */
function is_attribute_class_loaded(string $attributeClass): bool
{
    return \class_exists($attributeClass, false)
        || \interface_exists($attributeClass, false)
        || \trait_exists($attributeClass, false);
}

/** @internal */
function is_magic_closure_trampoline(ReflectionFunctionAbstract $reflection): bool
{
    return CallableInspector::isMagicClosure($reflection);
}

/**
 * @internal
 * @param ReflectionClass<covariant object>|ReflectionMethod|ReflectionParameter|ReflectionProperty $target
 */
function describe_attribute_target(
    ReflectionClass|ReflectionMethod|ReflectionParameter|ReflectionProperty $target,
): string {
    return match (true) {
        $target instanceof ReflectionParameter => sprintf(
            '$%s of %s',
            $target->getName(),
            $target->getDeclaringClass() !== null
                ? $target->getDeclaringClass()->getName() . '::' . $target->getDeclaringFunction()->getName() . '()'
                : $target->getDeclaringFunction()->getName() . '()',
        ),
        $target instanceof ReflectionProperty => sprintf(
            '%s::$%s',
            $target->getDeclaringClass()->getName(),
            $target->getName(),
        ),
        $target instanceof ReflectionMethod => sprintf(
            '%s::%s()',
            $target->getDeclaringClass()->getName(),
            $target->getName(),
        ),
        default => $target->getName(),
    };
}

/** @internal */
function env_value_type(?ReflectionType $type, bool $variadic = false): ValueType
{
    if ($variadic) {
        return ValueType::Array;
    }
    if (!$type instanceof ReflectionNamedType) {
        return ValueType::Mixed;
    }

    return ValueType::tryFrom($type->getName()) ?? ValueType::Mixed;
}

/**
 * @internal
 * @param ReflectionClass<object> $class
 */
function is_entry_class_eligible(ReflectionClass $class): bool
{
    if ($class->isAnonymous()
        || $class->isInterface()
        || $class->isTrait()
        || $class->isAbstract()
        || $class->isEnum()
    ) {
        return false;
    }

    return $class->isInstantiable() || $class->isUserDefined();
}

/**
 * @internal
 * @param array<mixed> $result
 * @return array{0:int,1:mixed}
 */
function validate_parameter_resolution_result(
    array $result,
    ParameterResolverInterface $resolver,
    ParameterTarget $target,
    ParameterResolutionContext $context,
): array {
    if (count($result) !== 2 || !array_is_list($result)
        || !is_int($result[0])
        || $result[0] !== $target->position
    ) {
        throw ParameterContextAccess::failure(
            $context,
            $target->reflection,
            reason: sprintf(
                'resolver "%s" returned an invalid result; expected [position %d, value]',
                $resolver::class,
                $target->position,
            ),
        );
    }

    // Callable validation can autoload code that changes referenced tuple slots.
    // Keep the position and value that were selected for this validation.
    [$position, $value] = $result;

    if ($target->variadic) {
        return [$position, VariadicArguments::validate($target, $value, $context)];
    }

    if (!$target->accepts($value)) {
        throw ParameterContextAccess::failure(
            $context,
            $target->reflection,
            reason: sprintf(
                'resolver "%s" returned a value that does not satisfy the declared type',
                $resolver::class,
            ),
        );
    }

    return [$position, $value];
}

/**
 * @internal
 * @param array<string|int,mixed> $data
 * @param array<string|int,string> $map
 * @param array<string,mixed> $defaults
 * @param array<string,string> $cast
 * @param array<string,array<string,mixed>> $sortMap
 * @param list<string> $exclude
 * @return array<string|int,mixed>
 */
function transform_request_mapper_data(
    array $data,
    array $map,
    array $defaults,
    array $cast,
    array $sortMap,
    array $exclude,
    CasterProviderInterface $provider,
): array {
    if ($map !== []) {
        $moves = [];
        $mappedSources = [];
        $targetOwners = [];

        foreach ($map as $rawFrom => $rawTo) {
            $from = (string) $rawFrom;
            $to = $rawTo;
            $optional = $from !== '' && $from[0] === '?';
            if ($optional) {
                $from = substr($from, 1);
            }
            if ($to === '') {
                throw new InvalidArgumentException('Mapped target key cannot be empty');
            }
            if (!array_key_exists($from, $data)) {
                if ($optional) {
                    continue;
                }
                throw new InvalidArgumentException(sprintf('Required key "%s" is missing', $from));
            }
            if (isset($targetOwners[$to]) && $targetOwners[$to] !== $from) {
                throw new InvalidArgumentException(sprintf(
                    'Mapped target key "%s" is produced by both "%s" and "%s"',
                    $to,
                    $targetOwners[$to],
                    $from,
                ));
            }
            $targetOwners[$to] = $from;
            $mappedSources[$from] = true;
            $moves[] = ['from' => $from, 'to' => $to, 'value' => $data[$from]];
        }

        foreach ($moves as $move) {
            if ($move['from'] !== $move['to']
                && array_key_exists($move['to'], $data)
                && !isset($mappedSources[$move['to']])
            ) {
                throw new InvalidArgumentException(sprintf(
                    'Mapped target key "%s" already exists in input',
                    $move['to'],
                ));
            }
        }

        foreach ($moves as $move) {
            if ($move['from'] !== $move['to']) {
                unset($data[$move['from']]);
            }
        }
        foreach ($moves as $move) {
            $data[$move['to']] = $move['value'];
        }
    }

    if ($cast !== [] || $sortMap !== []) {
        // Array copies retain referenced cells. Own the slots before replacing
        // values so transformation cannot write through to caller-owned data.
        $values = [];
        foreach ($data as $key => $value) {
            $values[$key] = $value;
        }
        // Preserve the original next append key while replacing referenced slots.
        $data = array_replace($data, $values);
        unset($values, $value);
    }

    foreach ($cast as $key => $casterName) {
        if (array_key_exists($key, $data)) {
            $caster = $provider->provide($casterName)
                ?? throw CasterNotFoundException::forName($casterName);
            $data[$key] = $caster->cast($data[$key]);
        }
    }

    if ($defaults !== []) {
        // Keep each result's default graph independent of the mapper and other results.
        foreach (ResolutionMetadata::snapshot(array_diff_key($defaults, $data)) as $key => $value) {
            $data[$key] = $value;
        }
    }

    if ($sortMap !== []) {
        if (!array_key_exists('sort', $data)) {
            $data['orderBy'] = null;
        } else {
            $sort = $data['sort'];
            if (!is_string($sort) && !is_int($sort)) {
                throw new InvalidArgumentException(sprintf(
                    'Sort alias must be a string or integer; got %s.',
                    get_debug_type($sort),
                ));
            }
            $order = $sortMap[(string) $sort] ?? null;
            $data['orderBy'] = is_array($order) ? ResolutionMetadata::snapshot($order) : $order;
        }
        unset($data['sort'], $data['order']);
    }

    foreach ($exclude as $key) {
        unset($data[$key]);
    }

    return $data;
}
