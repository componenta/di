<?php

declare(strict_types=1);

namespace Componenta\DI\Internal\Resolver\Entry;

use Closure;
use Componenta\DI\Internal\CompletedAttributeGuard;
use Componenta\DI\Internal\Resolver\Parameter\ParameterResolutionBoundary;
use Componenta\DI\Internal\Resolver\Parameter\Request\MappedRequestContext;
use Componenta\DI\Resolver\Entry\EntryParameters;
use Componenta\DI\Resolver\Entry\ObjectCreationContext;
use LogicException;
use WeakMap;

/**
 * Keeps raw internal resolution parameters outside extension-facing object contexts.
 *
 * @internal
 */
final class ObjectResolutionParameterStore
{
    /** @var WeakMap<ObjectCreationContext, EntryParameters|(Closure():EntryParameters)> */
    private WeakMap $parameters;
    /** @var WeakMap<ObjectCreationContext,list<Closure():void>>|null */
    private ?WeakMap $setupSourceChecks = null;
    /** @var WeakMap<ObjectCreationContext,CompletedAttributeGuard>|null */
    private ?WeakMap $constructorProofs = null;
    /** @var WeakMap<ObjectCreationContext,ObjectMetadata>|null */
    private ?WeakMap $skippedConstructors = null;

    public function __construct()
    {
        $this->parameters = new WeakMap();
    }

    /** @param array<string|int, mixed>|EntryParameters|(Closure():EntryParameters) $parameters */
    public function attach(ObjectCreationContext $context, array|Closure|EntryParameters $parameters): void
    {
        if (isset($this->parameters[$context])) {
            throw new LogicException('This object creation attempt already owns its parameters.');
        }
        $this->parameters[$context] = $parameters instanceof Closure ? $parameters : ConstructionParameters::from($parameters);
    }

    public function get(ObjectCreationContext $context): EntryParameters
    {
        $parameters = $this->parameters[$context] ?? ConstructionParameters::from([]);
        if ($parameters instanceof Closure) {
            $parameters = $parameters();
            $this->parameters[$context] = $parameters;
            if (isset($this->skippedConstructors[$context])) {
                $this->watchSkippedConstructor($context, $this->skippedConstructors[$context]);
                unset($this->skippedConstructors[$context]);
            }
        }

        return $parameters;
    }

    public function watchSkippedConstructor(ObjectCreationContext $context, ObjectMetadata $metadata): void
    {
        // Setup or a property can be the first consumer. Do not fetch an
        // unused supplier merely to discover whether it carries mapped fields.
        if (($this->parameters[$context] ?? null) instanceof Closure) {
            $pending = $this->skippedConstructors ??= new WeakMap();
            $pending[$context] = $metadata;
            return;
        }
        $provenance = $this->resolvedProvenance($context);
        if ($provenance !== null) {
            $check = ParameterResolutionBoundary::beforeConsumption(
                $metadata->constructorTargets,
                $provenance->namesOnly(),
                $metadata->class->getName(),
                $provenance->declaredSourceCheck,
            );
            if ($check !== null) {
                $this->retainSetupSourceCheck($context, $check);
            }
        }
    }

    public function copy(ObjectCreationContext $from, ObjectCreationContext $to): void
    {
        if (isset($this->parameters[$from])) {
            $this->attach($to, $this->parameters[$from]);
        }
    }

    public function resolvedProvenance(ObjectCreationContext $context): ?MappedRequestContext
    {
        $parameters = $this->parameters[$context] ?? null;
        return $parameters instanceof EntryParameters ? ConstructionParameters::provenance($parameters) : null;
    }

    public function hasUnreadSupplier(ObjectCreationContext $context): bool
    {
        return ($this->parameters[$context] ?? null) instanceof Closure;
    }

    public function setConstructorProof(ObjectCreationContext $context, ?CompletedAttributeGuard $proof): void
    {
        if ($proof === null) {
            unset($this->constructorProofs[$context]);
            return;
        }
        $proofs = $this->constructorProofs ??= new WeakMap();
        $proofs[$context] = $proof;
    }

    /** @return (Closure():void)|null */
    public function beforeSetup(ObjectCreationContext $context): ?Closure
    {
        $proof = $this->constructorProofs[$context] ?? null;
        return ParameterResolutionBoundary::withMappedSources(
            $proof === null ? null : $proof->assertParameterSourcesUnchanged(...),
            $this->setupSourceChecks($context),
        );
    }

    /** @param Closure():void $check */
    public function retainSetupSourceCheck(ObjectCreationContext $context, Closure $check): void
    {
        $checks = $this->setupSourceChecks ??= new WeakMap();
        $checks[$context] ??= [];
        $checks[$context][] = $check;
    }

    public function assertHandlerSourcesUnchanged(ObjectCreationContext $context): void
    {
        $proof = $this->constructorProofs[$context] ?? null;
        $proof?->assertParameterSourcesUnchanged();
        $this->assertSetupSourcesUnchanged($context);
    }

    public function assertSetupSourcesUnchanged(ObjectCreationContext $context): void
    {
        foreach ($this->setupSourceChecks($context) as $check) {
            $check();
        }
    }

    /** @return list<Closure():void> */
    public function setupSourceChecks(ObjectCreationContext $context): array
    {
        return $this->setupSourceChecks[$context] ?? [];
    }
}
