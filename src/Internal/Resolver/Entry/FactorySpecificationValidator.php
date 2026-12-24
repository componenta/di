<?php

declare(strict_types=1);

namespace Componenta\DI\Internal\Resolver\Entry;

use Closure;
use Componenta\Config\ContainerValue;
use Componenta\DI\Definition\FactoryDefinition;
use Componenta\DI\Exception\InvalidConfigurationException;
use Componenta\DI\LazyServiceFactoryInterface;
use Componenta\Reflection\CallableInspector;
use Componenta\Reflection\Reflection;
use Componenta\Reflection\ReflectionType;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionParameter;
use WeakMap;

use function Componenta\DI\Internal\is_entry_class_eligible;
use function Componenta\DI\Internal\is_magic_closure_trampoline;
use function Componenta\DI\Internal\is_method_pair;

/**
 * Validates factory forms and their runtime `(ContainerValue, array)` ABI.
 *
 * @internal
 */
final class FactorySpecificationValidator
{
    /** @var WeakMap<Closure,true>|null */
    private static ?WeakMap $validatedClosures = null;
    /** @var array<string,true> */
    private static array $validatedDeclarations = [];
    private static ?ContainerValue $containerArgument = null;

    public static function assertValid(string $id, mixed $factory): void
    {
        if ($factory instanceof FactoryDefinition) {
            self::assertKnownCallable($id, $factory->value);
            return;
        }
        if ($factory instanceof LazyServiceFactoryInterface) {
            return;
        }

        if (is_string($factory) && $factory !== '') {
            return;
        }
        $selected = CallableInspector::tryInspect($factory);
        if ($selected !== null) {
            self::assertResolvedCallable($id, $selected);
            return;
        }
        if (is_method_pair($factory)) {
            if (is_string($factory[0])) {
                return;
            }
            throw self::invalidRoute($id, $factory, $factory, fromService: false);
        }

        throw new InvalidConfigurationException(sprintf(
            'Factory "%s" has unsupported type %s.',
            $id,
            get_debug_type($factory),
        ));
    }

    public static function invalidRoute(
        string $id,
        mixed $specification,
        mixed $factory,
        bool $fromService,
    ): InvalidConfigurationException {
        // Only the configured route is diagnostic. A service may return arbitrary application data.
        if (is_method_pair($specification) && is_array($factory)) {
            $owner = $specification[0];
            $route = (is_string($owner) ? $owner : get_debug_type($owner)) . '::' . $specification[1];
            $type = 'receiver of type ' . get_debug_type($factory[0]);
        } else {
            $route = is_string($specification) ? $specification : get_debug_type($specification);
            $type = get_debug_type($factory);
        }

        return new InvalidConfigurationException($fromService
            ? sprintf('Factory service for "%s" resolved to unsupported %s (configured as "%s").', $id, $type, $route)
            : sprintf('Factory "%s" cannot resolve "%s".', $id, $route));
    }

    public static function assertResolvedCallable(string $id, callable $factory): void
    {
        if ($factory instanceof LazyServiceFactoryInterface) {
            return;
        }

        if (is_array($factory)) {
            if ($factory[0] instanceof Closure && strcasecmp($factory[1], '__invoke') === 0) {
                $factory = $factory[0];
            } elseif (str_contains($factory[1], '::')) {
                $factory = CallableInspector::tryCapture($factory, deferAbstractDispatch: false)
                ?? throw new InvalidConfigurationException(sprintf('Factory "%s" has an invalid callable route.', $id));
            }
        } elseif (is_string($factory) && substr_count($factory, '::') > 1) {
            // PHP permits class aliases that contain the method separator.
            $factory = CallableInspector::tryCapture($factory, deferAbstractDispatch: false)
                ?? throw new InvalidConfigurationException(sprintf('Factory "%s" has an invalid callable route.', $id));
        }

        if ($factory instanceof Closure) {
            $validated = self::$validatedClosures ??= new WeakMap();
            if (!isset($validated[$factory])) {
                $reflection = new ReflectionFunction($factory);
                if (!is_magic_closure_trampoline($reflection)) {
                    self::assertSignature($id, $reflection);
                }
                $validated[$factory] = true;
            }
            return;
        }

        $reflection = Reflection::tryCallable($factory, cached: false);
        if ($reflection === null) {
            return;
        }
        $key = $reflection instanceof ReflectionMethod
            ? $reflection->getDeclaringClass()->getName() . '::' . $reflection->getName()
            : $reflection->getName();
        if (!isset(self::$validatedDeclarations[$key])) {
            self::assertSignature($id, $reflection);
            self::$validatedDeclarations[$key] = true;
        }
    }

    private static function assertSignature(string $id, ReflectionFunctionAbstract $reflection): void
    {
        self::assertArgumentCount($id, $reflection);

        /** @var list<ReflectionParameter> $parameters */
        $parameters = array_values($reflection->getParameters());
        $scope = self::callableScope($reflection);
        self::assertArgument($id, $parameters, 0, self::containerArgument(), $scope);
        self::assertArgument($id, $parameters, 1, [], $scope);
    }

    private static function assertKnownCallable(string $id, callable $factory): void
    {
        if (!is_string($factory)) {
            self::assertResolvedCallable($id, $factory);
        }
    }

    private static function assertArgumentCount(string $id, ReflectionFunctionAbstract $reflection): void
    {
        $required = $reflection->getNumberOfRequiredParameters();
        if ($required > 2) {
            throw new InvalidConfigurationException(sprintf(
                'Factory "%s" requires %d arguments, but the factory runtime supplies 2.',
                $id,
                $required,
            ));
        }

        if ($reflection->isInternal()
            && !$reflection->isVariadic()
            && $reflection->getNumberOfParameters() < 2
        ) {
            throw new InvalidConfigurationException(sprintf(
                'Factory "%s" internal callable accepts at most %d arguments, but the factory runtime supplies 2.',
                $id,
                $reflection->getNumberOfParameters(),
            ));
        }
    }

    /**
     * @param list<ReflectionParameter> $parameters
     * @param ReflectionClass<object>|null $scope
     */
    private static function assertArgument(
        string $id,
        array $parameters,
        int $position,
        mixed $argument,
        ?ReflectionClass $scope,
    ): void {
        $parameter = self::parameterAt($parameters, $position);
        $type = $parameter?->getType();
        if ($parameter === null || $type === null) {
            return;
        }

        try {
            $valid = ReflectionType::match(
                $type,
                $argument,
                strict: true,
                scope: $scope,
            );
        } catch (InvalidArgumentException $e) {
            throw new InvalidConfigurationException(sprintf(
                '%s cannot be validated: %s',
                self::parameterDescription($id, $position, $parameter),
                $e->getMessage(),
            ), previous: $e);
        }

        if (!$valid) {
            throw new InvalidConfigurationException(sprintf(
                '%s is incompatible with runtime argument %s.',
                self::parameterDescription($id, $position, $parameter),
                get_debug_type($argument),
            ));
        }
    }

    private static function parameterDescription(string $id, int $position, ReflectionParameter $parameter): string
    {
        return sprintf(
            'Factory "%s" parameter #%d ($%s) type "%s"',
            $id,
            $position + 1,
            $parameter->getName(),
            (string) $parameter->getType(),
        );
    }

    /** @param list<ReflectionParameter> $parameters */
    private static function parameterAt(array $parameters, int $position): ?ReflectionParameter
    {
        if (isset($parameters[$position])) {
            return $parameters[$position];
        }
        if ($parameters === []) {
            return null;
        }

        $last = $parameters[count($parameters) - 1];
        return $last->isVariadic() ? $last : null;
    }

    /** @return ReflectionClass<object>|null */
    private static function callableScope(ReflectionFunctionAbstract $reflection): ?ReflectionClass
    {
        if ($reflection instanceof ReflectionMethod) {
            return $reflection->getDeclaringClass();
        }
        if ($reflection instanceof ReflectionFunction) {
            return $reflection->getClosureScopeClass();
        }
        return null;
    }

    private static function containerArgument(): ContainerValue
    {
        if (self::$containerArgument !== null) {
            return self::$containerArgument;
        }

        /** @var ReflectionClass<ContainerValue> $class */
        $class = new ReflectionClass(ContainerValue::class);

        return self::$containerArgument = $class->newInstanceWithoutConstructor();
    }

    /** @param list<array{method: non-empty-string, params: array<string|int,mixed>}> $methodCalls */
    public static function assertClassDefinition(string $id, string $className, array $methodCalls): void
    {
        // The interface probe can autoload a class after the first probe failed.
        if (!class_exists($className) && !interface_exists($className) && !class_exists($className, false)) {
            throw new InvalidConfigurationException(sprintf(
                'ClassDefinition for "%s" references unknown class "%s".',
                $id,
                $className,
            ));
        }

        /** @var class-string $className */
        /** @var ReflectionClass<object> $class */
        $class = new ReflectionClass($className);
        if (!is_entry_class_eligible($class) || !$class->isInstantiable()) {
            throw new InvalidConfigurationException(sprintf(
                'ClassDefinition for "%s" targets runtime-ineligible class "%s".',
                $id,
                $className,
            ));
        }

        $magicCall = $class->hasMethod('__call') && $class->getMethod('__call')->isPublic();
        foreach ($methodCalls as $index => $call) {
            if (!is_array($call)
                || !array_key_exists('method', $call)
                || !is_string($call['method'])
                || $call['method'] === ''
                || !array_key_exists('params', $call)
                || !is_array($call['params'])
            ) {
                throw new InvalidConfigurationException(sprintf(
                    'ClassDefinition for "%s" contains malformed method call #%d.',
                    $id,
                    $index,
                ));
            }

            $method = $call['method'];
            if (!$class->hasMethod($method)) {
                if ($magicCall) {
                    continue;
                }
                throw new InvalidConfigurationException(sprintf(
                    'ClassDefinition for "%s" calls missing method "%s::%s".',
                    $id,
                    $className,
                    $method,
                ));
            }

            if (!$class->getMethod($method)->isPublic() && !$magicCall) {
                throw new InvalidConfigurationException(sprintf(
                    'ClassDefinition for "%s" calls non-public method "%s::%s".',
                    $id,
                    $className,
                    $method,
                ));
            }
        }
    }

    private function __construct() {}
}
