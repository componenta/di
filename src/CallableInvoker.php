<?php

declare(strict_types=1);

namespace Componenta\DI;

use Closure;
use Componenta\DI\Exception\ExceptionInterface;
use Componenta\DI\Exception\InvalidCallableException;
use Componenta\DI\Internal\CallableMagicInvocation;
use Componenta\Reflection\CallableInspector;
use ReflectionReference;
use Throwable;

/**
 * Thin callable-invocation wrapper.
 *
 * Minimal implementation over {@see call_user_func_array()} - performs no
 * dependency injection. Callers normally hand in a callable obtained from
 * {@see CallableResolver} along with the complete, ordered parameter list.
 *
 * Invalid callable values are normalized to {@see InvalidCallableException}.
 * Once invocation begins, throwables raised by PHP or by the target callable
 * propagate unchanged. The invoker cannot reliably distinguish an argument
 * binding TypeError from a TypeError raised inside the callable body without
 * reimplementing PHP's invocation semantics.
 */
final class CallableInvoker implements CallableInvokerInterface
{
    /**
     * Invokes a callable with the given parameters.
     *
     * @param mixed $callable A valid callable ready for invocation.
     * @param array<int|string, mixed> $params Complete, ordered parameter list.
     *
     * @throws ExceptionInterface If callable validation fails.
     * @throws Throwable Anything thrown by the target after invocation begins.
     */
    public function call(mixed $callable, array $params = []): mixed
    {
        if ($callable instanceof Closure) {
            return call_user_func_array($callable, $params);
        }

        try {
            // Capture in application scope once, before argument binding.
            $resolved = CallableInspector::tryCapture($callable, deferAbstractDispatch: false)
                ?? throw InvalidCallableException::forValue($callable);
        } catch (ExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            throw InvalidCallableException::forValue($callable, $e);
        }

        if ($params !== [] && (is_array($callable) || (is_string($callable) && str_contains($callable, '::')))) {
            $prepareMagic = !array_is_list($params);
            if (!$prepareMagic) {
                $count = count($params);
                for ($position = 0; $position < $count; ++$position) {
                    if (ReflectionReference::fromArrayElement($params, $position) !== null) {
                        $prepareMagic = true;
                        break;
                    }
                }
            }
            if ($prepareMagic && ($magic = CallableMagicInvocation::prepare($resolved, $params)) !== null) {
                return call_user_func_array($magic[0], $magic[1]);
            }
        }

        return call_user_func_array($resolved, $params);
    }
}
