<?php

declare(strict_types=1);

namespace Componenta\DI\Internal\Resolver\Entry;

use Closure;
use Componenta\DI\Definition\DefinitionInterface;
use Componenta\DI\Internal\Resolver\Parameter\Request\MappedRequestContext;
use Componenta\DI\Resolver\Entry\FactoryResolver;

/** Owns the validated class arguments without publishing their reference graph. @internal */
final readonly class PreparedClassDefinition implements DefinitionInterface
{
    /** @param Closure(FactoryResolver,array<string|int,mixed>,?MappedRequestContext):object $create */
    public function __construct(
        private Closure $create,
        private ?MappedRequestContext $provenance = null,
    ) {}

    public function forRequest(MappedRequestContext $provenance): self
    {
        return new self($this->create, $provenance);
    }

    /** @param array<string|int,mixed> $params */
    public function resolve(FactoryResolver $resolver, array $params): object
    {
        return ($this->create)($resolver, $params, $this->provenance);
    }
}
