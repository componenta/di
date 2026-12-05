<?php

declare(strict_types=1);

namespace Componenta\DI\Definition;

use function Componenta\DI\Internal\require_public_callable;
use function Componenta\DI\Internal\snapshot_callable_slots;

/**
 * Entry produced by a factory callable.
 *
 * Factory callables may declare any 0/1/2-argument prefix compatible with the
 * runtime `(ContainerValue, array)` invocation ABI.
 *
 * @example
 * ```php
 * new FactoryDefinition(fn(ContainerValue $c, array $params) => new Service($c->container->get(Dep::class)))
 * ```
 */
final readonly class FactoryDefinition implements DefinitionInterface
{
    /** @var callable */
    public mixed $value;

    /** @param callable|array{0:non-empty-string|object,1:non-empty-string} $value */
    public function __construct(callable|array $value)
    {
        // The array branch defers callable validation until its slots are copied.
        if (is_array($value)) {
            $detached = snapshot_callable_slots($value);
            // @phpstan-ignore argument.type (The native parameter validates the detached route, including unresolved class names.)
            $this->value = require_public_callable($detached);
        } else {
            $this->value = $value;
        }
    }
}
