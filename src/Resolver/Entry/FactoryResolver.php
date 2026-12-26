<?php

declare(strict_types=1);

namespace Componenta\DI\Resolver\Entry;

use Closure;
use Componenta\Config\ContainerValue;
use Componenta\DI\Definition\ClassDefinition;
use Componenta\DI\Definition\DefinitionInterface;
use Componenta\DI\Definition\FactoryDefinition;
use Componenta\DI\Definition\ReferenceDefinition;
use Componenta\DI\Exception\InvalidConfigurationException;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\Internal\AvailableEntryLookup;
use Componenta\DI\Internal\ResolutionDiagnostics;
use Componenta\DI\Internal\ResolutionMetadata;
use Componenta\DI\Internal\Resolver\Entry\ConfiguredFactoryDefinition;
use Componenta\DI\Internal\Resolver\Entry\FactorySpecificationValidator;
use Componenta\DI\Internal\Resolver\Entry\PreparedClassDefinition;
use Componenta\DI\Internal\Resolver\Entry\PreparedFactoryDefinition;
use Componenta\DI\Internal\Resolver\Parameter\ParameterContextAccess;
use Componenta\DI\Internal\Resolver\Parameter\ParameterResolutionBoundary;
use Componenta\DI\Internal\Resolver\Parameter\Request\MappedRequestContext;
use Componenta\DI\Internal\Resolver\Parameter\Request\MappedRequestParameterSourceGuard;
use Componenta\DI\LazyServiceFactoryInterface;
use Componenta\DI\ProxyFactoryInterface;
use Componenta\DI\Resolver\Parameter\AutowireByTypeResolver;
use Componenta\DI\Resolver\Target\ParameterTargetFactory;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionReference;
use Throwable;

use function Componenta\DI\Internal\is_public_callable;
use function Componenta\DI\Internal\snapshot_argument_slots;
use function Componenta\DI\Internal\snapshot_callable_slots;

/** Validates and executes factory definitions without owning registrations. */
final class FactoryResolver implements DefinitionResolverInterface
{
    private readonly AutowireByTypeResolver $autowire;
    private readonly ParameterTargetFactory $targets;

    public function __construct(
        private readonly ContainerInterface $container,
        private readonly ProxyFactoryInterface $proxyFactory,
    ) {
        $this->autowire = new AutowireByTypeResolver($container);
        $this->targets = new ParameterTargetFactory();

    }

    /** @param array<string|int, mixed> $params */
    public function resolveDefinition(
        string $id,
        DefinitionInterface $validated,
        array $params = [],
        ?string $requestedId = null,
    ): mixed {
        try {
            if ($validated instanceof PreparedClassDefinition) {
                return $validated->resolve($this, $params);
            }
            if (!$validated instanceof PreparedFactoryDefinition) {
                throw InvalidConfigurationException::forUnsupportedDefinition($validated, self::class);
            }

            // A captured static callable does not retain its object receiver.
            $resolvedFactory = $this->resolveFactory($id, $validated);
            $factory = $resolvedFactory;
            // Qualified ancestor arrays are native callables but cannot be
            // invoked directly. Capture their route without changing binding.
            if (is_array($factory) && str_contains($factory[1], '::')) {
                $factory = Closure::fromCallable($factory);
            }
            if ($validated->validateResolvedCallable && !$factory instanceof LazyServiceFactoryInterface) {
                FactorySpecificationValidator::assertResolvedCallable($id, $factory);
            }
            $container = $this->container->get(ContainerValue::class);
            if (!$container instanceof ContainerValue) {
                throw new InvalidConfigurationException('ContainerValue bootstrap service is unavailable.');
            }

            $factoryParams = ResolutionMetadata::publicParameters($params);

            // Resolving a factory service can load a previously unknown source.
            $validated->beforeInvocation?->__invoke();
            return $factory instanceof LazyServiceFactoryInterface
                ? $factory->lazy($container, $this->proxyFactory, $factoryParams)
                : $factory($container, $factoryParams);
        } catch (Throwable $e) {
            throw ResolutionDiagnostics::serviceFailure($id, $e, $requestedId);
        }
    }

    /**
     * @param class-string $class
     * @param array<string|int,mixed> $constructorParams
     * @param list<array{method: non-empty-string, params: array<string|int,mixed>}> $methodCalls
     * @param array<string|int,mixed> $params
     */
    private function classDefinition(
        string $class,
        array $constructorParams,
        array $methodCalls,
        bool $autowire,
        array $params,
        ?MappedRequestContext $provenance,
    ): object {
        $runtime = snapshot_argument_slots(ResolutionMetadata::publicParameters($params));
        $beforeCall = $provenance?->declaredSourceCheck;
        $implementationCheck = null;
        if ($provenance !== null) {
            // Only mapped fields belong in the explicit constructor's variadic tail.
            $runtime = $provenance->mappedArguments($runtime);
            $beforeCall?->__invoke();
            $implementationCheck = MappedRequestParameterSourceGuard::checkAndWatchClass($class, $provenance);
            if ($implementationCheck !== null) {
                $beforeCall = ParameterResolutionBoundary::withMappedSources($beforeCall, [$implementationCheck]);
            }
        }
        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        $arguments = $this->arguments($constructor, $constructorParams, $runtime, $autowire);
        $beforeCall?->__invoke();
        $entry = new $class(...$arguments);

        foreach ($methodCalls as $call) {
            $method = $reflection->hasMethod($call['method']) ? $reflection->getMethod($call['method']) : null;
            $methodParams = $method?->isPublic() === true
                ? $this->arguments($method, $call['params'], [], $autowire)
                : $this->resolveDefinitionValue($call['params']);
            if (!is_array($methodParams)) {
                throw new InvalidConfigurationException('ClassDefinition method parameters must resolve to an array.');
            }
            $beforeCall?->__invoke();
            $entry->{$call['method']}(...$methodParams);
        }

        if ($implementationCheck !== null) {
            $implementationCheck();
            $provenance?->recordPublication($entry, [$implementationCheck]);
        }
        return $entry;
    }

    /**
     * @param array<string|int,mixed> $configured
     * @param array<string|int,mixed> $runtime
     * @return array<string|int,mixed>
     */
    private function arguments(?ReflectionMethod $method, array $configured, array $runtime, bool $autowire): array
    {
        $arguments = [];
        [$context, $recordResolved] = $autowire
            ? ParameterContextAccess::begin(array_replace($configured, $runtime), [])
            : [null, null];
        $parameters = $method?->getParameters() ?? [];
        foreach ($parameters as $parameter) {
            if ($parameter->isVariadic()) {
                return $this->variadicArguments($parameters, $arguments, $configured, $runtime);
            }
            $name = $parameter->getName();
            $position = $parameter->getPosition();
            if (array_key_exists($name, $runtime)) {
                $arguments[$name] = $runtime[$name];
            } elseif (array_key_exists($position, $runtime)) {
                $arguments[$name] = $runtime[$position];
            } elseif (array_key_exists($name, $configured)) {
                $arguments[$name] = $this->resolveDefinitionValue($configured[$name]);
            } elseif (array_key_exists($position, $configured)) {
                $arguments[$name] = $this->resolveDefinitionValue($configured[$position]);
            } elseif ($context !== null) {
                $resolved = $this->autowire->resolveParameter($this->targets->create($parameter), $context);
                if ($resolved !== null) {
                    $arguments[$name] = $resolved[1];
                }
            }
            if ($recordResolved !== null && array_key_exists($name, $arguments)) {
                $recordResolved($position, $arguments[$name]);
            }
            unset($configured[$name], $configured[$position], $runtime[$name], $runtime[$position]);
        }
        if ($configured !== []) {
            throw new InvalidConfigurationException(sprintf(
                'Unknown ClassDefinition arguments for %s: %s.',
                $method === null ? 'a class without a constructor' : $method->getDeclaringClass()->getName() . '::' . $method->getName() . '()',
                implode(', ', array_map(static fn(string|int $key): string => (string) $key, array_keys($configured))),
            ));
        }
        return $arguments;
    }

    /**
     * @param list<ReflectionParameter> $parameters
     * @param array<string,mixed> $arguments
     * @param array<string|int,mixed> $configured
     * @param array<string|int,mixed> $runtime
     * @return array<string|int,mixed>
     */
    private function variadicArguments(array $parameters, array $arguments, array $configured, array $runtime): array
    {
        $positional = [];
        $named = [];
        foreach (array_replace($configured, $runtime) as $key => $value) {
            if (is_int($key)) {
                $positional[$key] = $value;
            } else {
                $named[$key] = $value;
            }
        }
        ksort($positional, SORT_NUMERIC);
        // A reference can run a factory. Resolve it in the order the target receives the arguments.
        $tail = $positional + $named;
        foreach ($tail as $key => $value) {
            if (!array_key_exists($key, $runtime)) {
                $tail[$key] = $this->resolveDefinitionValue($value);
            }
        }
        if ($positional === []) {
            return $arguments + $tail;
        }

        // Positional variadic values require the preceding arguments to occupy
        // their native positions. Evaluate omitted defaults only for this call.
        $fixed = [];
        foreach ($parameters as $parameter) {
            if ($parameter->isVariadic()) {
                break;
            }
            $name = $parameter->getName();
            if (array_key_exists($name, $arguments)) {
                $fixed[] = $arguments[$name];
            } elseif ($parameter->isDefaultValueAvailable()) {
                $fixed[] = $parameter->getDefaultValue();
            } else {
                throw ResolutionException::forParameter($parameter, reason: 'Required argument was not supplied.');
            }
        }
        return [...$fixed, ...$tail];
    }

    /** @param array<string,true> $references */
    private function resolveDefinitionValue(mixed $value, array $references = []): mixed
    {
        if ($value instanceof ReferenceDefinition) {
            return $this->container->get($value->value);
        }
        if (!is_array($value) || $value === []) {
            return $value;
        }

        $resolved = [];
        foreach ($value as $key => $item) {
            $reference = ReflectionReference::fromArrayElement($value, $key);
            if ($reference === null && !is_array($item) && !$item instanceof ReferenceDefinition) {
                continue;
            }

            $childReferences = $references;
            if ($reference !== null) {
                $referenceId = $reference->getId();
                if (isset($references[$referenceId])) {
                    throw new InvalidConfigurationException(sprintf(
                        'ClassDefinition arguments contain a recursive array at key "%s".',
                        (string) $key,
                    ));
                }
                $childReferences[$referenceId] = true;
            }
            $resolved[$key] = $this->resolveDefinitionValue($item, $childReferences);
        }

        // Preserve unchanged slots and native array state; detach only changed slots.
        return $resolved === [] ? $value : array_replace($value, $resolved);
    }

    private function resolveFactory(string $id, PreparedFactoryDefinition $definition): callable|LazyServiceFactoryInterface
    {
        $factory = $definition->factory;

        if (is_string($factory) && AvailableEntryLookup::has($this->container, $factory)) {
            $serviceId = $factory;
            $factory = AvailableEntryLookup::get($this->container, $serviceId);
            if (is_array($factory)) {
                // A service can return caller-owned routing references. Capture
                // this invocation before validation can autoload application code.
                $factory = snapshot_callable_slots($factory);
            }
        } elseif (is_array($factory)
            && !$this->isNativeFactory($factory)
            && isset($factory[0])
            && is_string($factory[0])
            && AvailableEntryLookup::has($this->container, $factory[0])
        ) {
            $serviceId = $factory[0];
            $factory[0] = AvailableEntryLookup::get($this->container, $serviceId);
        }

        if (!$factory instanceof LazyServiceFactoryInterface && !is_public_callable($factory)) {
            throw FactorySpecificationValidator::invalidRoute($id, $definition->factory, $factory, isset($serviceId));
        }
        return $factory;
    }

    public function validateDefinition(string $id, DefinitionInterface $definition): DefinitionInterface
    {
        if ($definition instanceof ClassDefinition) {
            $class = $definition->value;
            $constructorParams = $definition->constructorParams;
            $methodCalls = $definition->methodCalls;
            $autowire = $definition->autowire;
            FactorySpecificationValidator::assertClassDefinition($id, $class, $methodCalls);
            return new PreparedClassDefinition(
                static fn(self $resolver, array $params, ?MappedRequestContext $provenance): object => $resolver->classDefinition(
                    $class,
                    $constructorParams,
                    $methodCalls,
                    $autowire,
                    $params,
                    $provenance,
                ),
            );
        }
        $factory = match (true) {
            $definition instanceof FactoryDefinition => $definition->value,
            $definition instanceof ConfiguredFactoryDefinition => $definition->factory,
            default => throw InvalidConfigurationException::forUnsupportedDefinition($definition, self::class),
        };
        if (is_array($factory)) {
            // Readonly arrays can still contain caller-owned references. Snapshot
            // routing slots while preserving the factory object's business state.
            $factory = snapshot_callable_slots($factory);
        }
        $validateResolved = is_string($factory) || !$this->isNativeFactory($factory);
        FactorySpecificationValidator::assertValid($id, $factory);
        return new PreparedFactoryDefinition($factory, $validateResolved);
    }

    private function isNativeFactory(mixed $factory): bool
    {
        return is_public_callable($factory, deferAbstractDispatch: true);
    }

    public function supportsDefinition(DefinitionInterface $definition): bool
    {
        return $definition instanceof FactoryDefinition
            || $definition instanceof ClassDefinition
            || $definition instanceof ConfiguredFactoryDefinition;
    }
}
