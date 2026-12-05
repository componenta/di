<?php

declare(strict_types=1);

namespace Componenta\DI;

use Closure;

use function Componenta\DI\Internal\require_public_callable;
use function Componenta\DI\Internal\snapshot_callable_slots;

/**
 * A native callable whose arguments have already been resolved.
 *
 * Pass this adapter to CallableExecutorInterface::call() with a native argument
 * list. DI must not inject or transform those arguments again. Executor
 * decorators can forward the adapter normally; intercepting executors can
 * inspect the original callable without losing its attributes.
 *
 * Arguments cross this adapter by value. For by-reference parameters, pass the
 * original callable directly to CallableInvoker with a reference-bearing array.
 */
final readonly class PreparedCallable
{
    /** @var callable */
    public mixed $callable;

    /** @param callable|array{0:non-empty-string|object,1:non-empty-string} $callable */
    public function __construct(callable|array $callable)
    {
        // Native callable parameter validation can autoload before this body.
        // Accept arrays separately so their slots are captured before validation.
        if (is_array($callable)) {
            $callable = snapshot_callable_slots($callable);
        }
        // @phpstan-ignore argument.type (The native parameter validates the detached route, including unresolved class names.)
        $this->callable = $callable instanceof Closure ? $callable : require_public_callable($callable);
    }

    public function __invoke(mixed ...$arguments): mixed
    {
        return call_user_func_array($this->callable, $arguments);
    }
}
