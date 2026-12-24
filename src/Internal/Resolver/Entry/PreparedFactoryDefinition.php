<?php

declare(strict_types=1);

namespace Componenta\DI\Internal\Resolver\Entry;

use Closure;
use Componenta\DI\Definition\DefinitionInterface;

/**
 * Factory specification and its validation policy captured as one snapshot.
 *
 * @internal
 */
final readonly class PreparedFactoryDefinition implements DefinitionInterface
{
    /** @param (Closure():void)|null $beforeInvocation */
    public function __construct(
        public mixed $factory,
        public bool $validateResolvedCallable,
        public ?Closure $beforeInvocation = null,
    ) {}

    /** @param Closure():void $check */
    public function forRequest(Closure $check): self
    {
        return new self($this->factory, $this->validateResolvedCallable, $check);
    }
}
