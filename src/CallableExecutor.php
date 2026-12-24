<?php

declare(strict_types=1);

namespace Componenta\DI;

use Closure;
use Componenta\DI\Exception\ExceptionInterface;
use Componenta\DI\Exception\InvalidCallableException;
use Componenta\DI\Internal\CallableInvocationResolver;
use Componenta\DI\Internal\CallableMagicInvocation;
use Componenta\DI\Internal\ResolutionMetadata;
use Componenta\DI\Internal\Resolver\Parameter\ParameterExecution;
use Componenta\DI\Internal\Resolver\Parameter\ParameterExecutionAccess;
use Componenta\DI\Internal\Resolver\Parameter\PreparedParameterPlan;
use Componenta\DI\Resolver\Parameter\ParametersResolver;
use Componenta\Reflection\CallableInspector;
use Componenta\Reflection\Reflection;
use LogicException;
use ReflectionFunction;
use ReflectionParameter;
use Throwable;

use function Componenta\DI\Internal\is_magic_closure_trampoline;
use function Componenta\DI\Internal\is_qualified_method_pair;
use function Componenta\DI\Internal\snapshot_argument_slots;
use function Componenta\DI\Internal\snapshot_callable_slots;
use function Componenta\DI\Internal\try_capture_qualified_callable;

/** DI-aware callable executor. */
final class CallableExecutor implements CallableExecutorInterface
{
    /** @var array<string, PreparedParameterPlan> */
    private array $callablePlans = [];

    private readonly ParameterExecution $parameters;

    public function __construct(
        private readonly CallableResolverInterface $callableResolver,
        ParametersResolver $parameters,
    ) {
        $this->parameters = ParameterExecutionAccess::for($parameters);
    }

    /** @param array<string|int, mixed> $params */
    public function call(mixed $callable, array $params = []): mixed
    {
        $qualified = null;
        try {
            $resolver = $this->callableResolver;
            $builtIn = $resolver::class === CallableResolver::class;
            if ($builtIn
                && (is_string($callable) || (is_array($callable) && is_qualified_method_pair($callable)))
            ) {
                // Even loading the invocation bridge can rebind the route.
                $source = is_array($callable) ? CallableInspector::snapshot($callable) : $callable;
                [$resolved, $qualified] = CallableInvocationResolver::resolve($resolver, $source);
            } else {
                // Only the built-in public resolver snapshots its own input.
                $source = !$builtIn && is_array($callable) ? CallableInspector::snapshot($callable) : $callable;
                $resolved = $resolver->resolve($source);
            }
            if (is_array($resolved)) {
                if (!$builtIn) {
                    $resolved = snapshot_callable_slots($resolved);
                }
                if (is_qualified_method_pair($resolved)) {
                    $qualified = $resolved;
                    $resolved = try_capture_qualified_callable($resolved, deferAbstractDispatch: false)
                        ?? throw InvalidCallableException::forValue($callable);
                }
            }
            $arguments = $this->resolveArguments($resolved, $params, $magicClosure);
        } catch (ExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            throw InvalidCallableException::forValue($callable, $e);
        }

        // Binding and body failures retain their native form. Retain the
        // original receiver for a qualified static route through invocation.
        // A regular method must not autoload a magic adapter after argument checks.
        if ($qualified !== null && $magicClosure && $resolved instanceof Closure
            && ($magic = CallableMagicInvocation::prepare($resolved, $arguments)) !== null
        ) {
            return call_user_func_array($magic[0], $magic[1]);
        }

        return call_user_func_array($resolved, $arguments);
    }

    public function resolve(mixed $callable): callable
    {
        try {
            return $this->callableResolver->resolve($callable);
        } catch (ExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            throw InvalidCallableException::forValue($callable, $e);
        }
    }

    /**
     * @param array<string|int,mixed> $params
     * @param-out bool $magicClosure
     * @return array<string|int,mixed>
     */
    private function resolveArguments(callable $callable, array $params, ?bool &$magicClosure): array
    {
        $magicClosure = false;
        if ($callable instanceof PreparedCallable) {
            return ResolutionMetadata::publicParameters($params);
        }
        if (is_array($callable) && $callable[0] instanceof Closure
            && strcasecmp((string) $callable[1], '__invoke') === 0
        ) {
            $callable = $callable[0];
        }

        if ($callable instanceof Closure) {
            // Prepared targets retain ReflectionParameter instances and those
            // reflectors retain their declaring Closure. Caching such a plan,
            // even behind a WeakMap key, therefore creates a value -> key strong
            // reference and keeps closure captures alive. Closures are prepared
            // per invocation; stable named/method callables remain cacheable.
            $reflection = new ReflectionFunction($callable);
            if (is_magic_closure_trampoline($reflection)) {
                $magicClosure = true;
                return ResolutionMetadata::publicParameters($params);
            }
            $params = snapshot_argument_slots($params);
            /** @var list<ReflectionParameter> $parameters */
            $parameters = array_values($reflection->getParameters());
            $plan = $this->parameters->prepare($parameters, $callable);
            return $this->parameters->resolvePrepared($plan, $params);
        }

        // Both reflection and plan validation can autoload application code.
        // Magic dispatch still needs the original reference-bearing arguments.
        $selected = snapshot_argument_slots($params);
        $key = self::cacheKey($callable);
        $cached = $this->callablePlans[$key] ?? null;
        if ($cached !== null) {
            if ($this->parameters->isCurrentPlan($cached)) {
                return $this->parameters->resolvePrepared($cached, $selected);
            }
            unset($this->callablePlans[$key]);
        }

        $reflection = Reflection::tryCallable($callable, cached: false);
        if ($reflection === null) {
            // Magic-dispatched names can vary on every call and have no signature to cache.
            return ResolutionMetadata::publicParameters($params);
        }

        /** @var list<ReflectionParameter> $parameters */
        $parameters = array_values($reflection->getParameters());
        $plan = $this->parameters->prepare($parameters);

        if ($this->parameters->isSealed && !$plan->requiresFreshValidation) {
            $this->callablePlans[$key] = $plan;
        }

        return $this->parameters->resolvePrepared($plan, $selected);
    }

    private static function cacheKey(callable $callable): string
    {
        if (is_string($callable)) {
            return 'function:' . strtolower($callable);
        }
        if (is_array($callable)) {
            [$owner, $method] = $callable;
            $class = strtolower(is_object($owner) ? $owner::class : $owner);
            // Class aliases can contain ::, so the separator alone is ambiguous.
            return 'method:' . strlen($class) . ':' . $class . '::' . strtolower((string) $method);
        }
        if (!is_object($callable)) {
            throw new LogicException('Resolved callable must be a function, method or invokable object.');
        }
        return 'invoke:' . $callable::class;
    }
}
