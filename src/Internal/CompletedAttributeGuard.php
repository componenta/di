<?php

declare(strict_types=1);

namespace Componenta\DI\Internal;

use Closure;
use Componenta\DI\Attribute\Composition\AttributeDefinition;
use Componenta\DI\Attribute\Composition\AttributePlan;
use Componenta\DI\Attribute\Composition\AttributeUsage;
use Componenta\DI\Attribute\Proxy;
use Componenta\DI\Exception\AttributeCompositionException;
use Componenta\DI\Internal\Resolver\Parameter\ParameterResolutionBoundary;
use Componenta\DI\Internal\Resolver\Parameter\Request\MappedRequestContext;
use Componenta\DI\Internal\Resolver\Parameter\Request\MappedRequestParameterSourceGuard;
use Componenta\DI\Resolver\Attribute\AttributeHandlerInterface;
use Componenta\DI\Resolver\Attribute\AttributePhase;
use Componenta\DI\Resolver\Attribute\Handler\MakeHandler;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionProperty;

/**
 * Retains completed metadata only for the current resolution.
 *
 * @internal
 * @phpstan-import-type ReflectionTarget from AttributeMetadataSource
 * @phpstan-type CompletedPhase array{source:AttributeMetadataSource,plan:AttributePlan,phase:?AttributePhase,observed:array<int,ReflectionAttribute<object>>}
 */
final class CompletedAttributeGuard
{
    /** @var list<CompletedPhase> */
    private array $completed = [];
    /** @var list<Closure(bool=):bool> */
    private array $parameterClassifications = [];
    /** @var (Closure():void)|null */
    private ?Closure $checkParameterSources = null;
    /** @var list<Closure():void> */
    private array $retiredSourceChecks = [];
    /** @var list<Closure():void> */
    private array $mappedSourceChecks = [];

    public function __construct(
        private readonly AttributePlans $plans,
        private int $verifiedRevision = -1,
    ) {}

    /**
     * @param ReflectionTarget $target
     * @param list<ReflectionAttribute<object>>|null $captured
     * @param array<int,ReflectionAttribute<object>>|null $consumed
     */
    public function record(
        ReflectionClass|ReflectionMethod|ReflectionParameter|ReflectionProperty $target,
        AttributePlan $plan,
        ?AttributePhase $phase = null,
        ?array $captured = null,
        ?array $consumed = null,
    ): void {
        $source = $this->plans->consumedSource($target, $plan, $captured, $consumed);
        $attributes = $consumed ?? $source->attributes();
        // A derived reflector can omit a declaration after the plan has been consumed.
        if ($attributes === [] && $plan->usages === []) {
            return;
        }
        $this->completed[] = [
            'source' => $source,
            'plan' => $plan,
            'phase' => $phase,
            'observed' => $attributes,
        ];
    }

    /** @param Closure(bool=):bool $check Returns true if a newly available name was checked. */
    public function recordParameterClassification(Closure $check): void
    {
        $this->parameterClassifications[] = $check;
    }

    /** @param list<Closure():void> $checks */
    public function recordMappedSources(array $checks): void
    {
        array_push($this->mappedSourceChecks, ...$checks);
    }

    /** Later arguments can reveal a source on an already mapped DTO. */
    private function assertMappedSourcesUnchanged(): void
    {
        foreach ($this->mappedSourceChecks as $check) {
            $check();
        }
    }

    public function hasMappedSources(): bool
    {
        return $this->mappedSourceChecks !== [];
    }

    /**
     * @param (Closure():void)|null $before
     * @return (Closure():void)|null
     */
    public function beforeConsumingParameters(?Closure $before): ?Closure
    {
        return $this->hasMappedSources()
            ? ParameterResolutionBoundary::withMappedSources($before, $this->mappedSourceChecks)
            : $before;
    }

    private function isEmpty(): bool
    {
        return $this->completed === [] && $this->parameterClassifications === [] && $this->mappedSourceChecks === [];
    }

    /** Combines completed phases for one attempt without changing a reusable earlier guard. */
    public function with(self $other): self
    {
        if ($this->plans !== $other->plans) {
            throw new \LogicException('Completed attribute guards must belong to the same plan builder.');
        }
        if ($other->isEmpty()) {
            return $this;
        }
        if ($this->isEmpty()) {
            return $other;
        }

        $combined = clone $this;
        $combined->completed = [...$this->completed, ...$other->completed];
        $combined->parameterClassifications = [...$this->parameterClassifications, ...$other->parameterClassifications];
        $combined->mappedSourceChecks = [...$this->mappedSourceChecks, ...$other->mappedSourceChecks];
        // Combining proofs of the same generation does not invalidate them.
        // The next assertion still polls and validates both if it changes.
        $combined->verifiedRevision = $this->verifiedRevision === $other->verifiedRevision
            ? $this->verifiedRevision
            : -1;
        return $combined;
    }

    public function assertUnchanged(): void
    {
        do {
            while (($revision = $this->plans->refreshAvailability()) !== $this->verifiedRevision) {
                foreach ($this->completed as $completed) {
                    $source = $completed['source'];
                    $target = $source->target;
                    $current = $this->plans->build($target, $source->attributeOverride($completed['observed']));
                    $phase = $completed['phase'];
                    $property = $target instanceof ReflectionProperty;
                    if (self::semantics($completed['plan'], $phase, $property) !== self::semantics($current, $phase, $property)) {
                        self::throwChanged($target, $completed['phase']);
                    }
                }
                $this->verifiedRevision = $revision;
            }
        } while ($this->parameterClassifications !== [] && $this->recheckParameterClassifications());
        $this->assertMappedSourcesUnchanged();
    }

    /** Revalidates a completed phase after a metadata read has revealed new declarations. */
    public function revalidateLoadedChanges(): bool
    {
        if ($this->plans->refreshLoaded() === $this->verifiedRevision) {
            return false;
        }
        $this->assertUnchanged();
        return true;
    }

    /** @param list<Closure():void> $setupChecks */
    public function withRetirementSourceChecks(?ReflectionMethod $constructor, ?MappedRequestContext $provenance, array $setupChecks): self
    {
        $checks = $this->sourceChecksForRelease($constructor, $provenance, $setupChecks);
        // A temporary argument can load an interface source after the
        // constructor has returned, even after the mapper finished its work.
        if ($provenance?->declaredSourceCheck !== null) {
            $checks[] = $provenance->declaredSourceCheck;
        }
        if ($checks === []) {
            return $this;
        }
        $completion = clone $this;
        $completion->retiredSourceChecks = $checks;
        return $completion;
    }

    /**
     * @param list<Closure():void> $setupChecks
     * @return list<Closure():void>
     */
    public function sourceChecksForRelease(?ReflectionMethod $constructor, ?MappedRequestContext $provenance, array $setupChecks): array
    {
        if ($constructor !== null && $provenance !== null) {
            $selected = [];
            foreach ($this->completed as $completed) {
                $target = $completed['source']->target;
                if ($target instanceof ReflectionParameter) {
                    $selected[$target->getPosition()] = $completed['observed'];
                }
            }
            $check = MappedRequestParameterSourceGuard::watchInvocation(
                $constructor,
                $provenance,
                $constructor->getDeclaringClass()->getName(),
                selectedDeclarations: $selected,
            );
            if ($check !== null) {
                array_unshift($setupChecks, $check);
            }
        }
        return [...$this->mappedSourceChecks, ...$setupChecks];
    }

    /** Checks declarations and resolver selections affected by release of owned input. */
    public function assertLoadedAfterArgumentRetirement(): void
    {
        $verifiedRevision = $this->verifiedRevision;
        do {
            foreach ($this->retiredSourceChecks as $check) {
                $check();
            }
            $revision = $this->plans->refreshLoaded();
            if ($revision !== $verifiedRevision) {
                $this->assertCapturedDeclarationsUnchanged();
                $verifiedRevision = $revision;
            }
        } while ($this->parameterClassifications !== [] && $this->recheckParameterClassifications(checkedDeclarations: true));
    }

    private function assertCapturedDeclarationsUnchanged(): void
    {
        foreach ($this->completed as $completed) {
            $target = $completed['source']->target;
            $phase = $completed['phase'];
            $property = $target instanceof ReflectionProperty;
            $included = $phase === null ? null : static fn(AttributeUsage $usage): bool => self::appliesToPhase(
                $usage->definition,
                $usage->attributeClass,
                $phase,
                $property,
            );
            if (!$this->plans->hasSameLoadedDeclarations($target, $completed['plan'], $completed['observed'], $included)) {
                self::throwChanged($target, $phase);
            }
        }
    }

    /** Checks loaded declarations, and classifications that may have changed during a completed before phase. */
    public function assertLoadedParametersUnchanged(?self $completedBefore = null): void
    {
        do {
            $this->assertLoadedParameterDeclarationsUnchanged();
            $this->assertMappedSourcesUnchanged();
            if ($completedBefore === null) {
                return;
            }

            $reclassified = $this->parameterClassifications !== [] && $this->recheckParameterClassifications();
            // A metadata read or watched classifier can load a constructor policy.
            $newDeclarations = $completedBefore->revalidateLoadedChanges();
            $checked = $reclassified || $newDeclarations;
            if ($checked) {
                $this->checkParameterSources?->__invoke();
            }
        } while ($checked);
    }

    private function assertLoadedParameterDeclarationsUnchanged(): void
    {
        if ($this->plans->refreshLoaded() === $this->verifiedRevision) {
            return;
        }
        foreach ($this->completed as $completed) {
            $source = $completed['source'];
            $target = $source->target;
            if (!$target instanceof ReflectionParameter) {
                throw new \LogicException('Expected a consumed parameter plan.');
            }
            if (!$this->plans->hasSameLoadedDeclarations($target, $completed['plan'], $source->attributeOverride($completed['observed']))) {
                self::throwChanged($target, null);
            }
        }
    }

    private function recheckParameterClassifications(bool $checkedDeclarations = false): bool
    {
        $checked = false;
        foreach ($this->parameterClassifications as $check) {
            $checked = $check($checkedDeclarations) || $checked;
        }
        return $checked;
    }

    /** @param (Closure():void)|null $checkSources Loaded-only provenance check for the consumed arguments. */
    public function retainCompletedParameters(?Closure $checkSources): ?self
    {
        $this->checkParameterSources = $checkSources;
        return $this->isEmpty() && $checkSources === null ? null : $this;
    }

    public function assertParameterSourcesUnchanged(): void
    {
        $this->checkParameterSources?->__invoke();
        while ($this->parameterClassifications !== [] && $this->recheckParameterClassifications()) {
            $this->assertLoadedParameterDeclarationsUnchanged();
            $this->checkParameterSources?->__invoke();
        }
    }

    /** @param ReflectionClass<covariant object>|ReflectionMethod|ReflectionParameter|ReflectionProperty $target */
    private static function throwChanged(
        ReflectionClass|ReflectionMethod|ReflectionParameter|ReflectionProperty $target,
        ?AttributePhase $phase,
    ): never {
        throw new AttributeCompositionException(sprintf(
            'Attribute composition for %s changed after %s completed. Load its attributes before execution.',
            self::targetName($target),
            $phase->name ?? 'parameter resolution',
        ));
    }

    /** @return list<array{AttributeDefinition,class-string,int}> */
    public static function semantics(AttributePlan $plan, ?AttributePhase $phase, bool $property): array
    {
        return array_map(
            static fn(AttributeUsage $usage): array => [
                $usage->definition,
                $usage->attributeClass,
                $usage->declarationOrder,
            ],
            self::usages($plan, $phase, $property),
        );
    }

    /** @return list<AttributeUsage> */
    private static function usages(AttributePlan $plan, ?AttributePhase $phase, bool $property): array
    {
        if ($phase === null || $plan->usages === []) {
            return $plan->usages;
        }
        return array_values(array_filter($plan->usages, static fn(AttributeUsage $usage): bool => self::appliesToPhase(
            $usage->definition,
            $usage->attributeClass,
            $phase,
            $property,
        )));
    }

    /** @param class-string $attribute */
    public static function appliesToPhase(AttributeDefinition $definition, string $attribute, ?AttributePhase $phase, bool $property): bool
    {
        if ($phase === null) {
            return true;
        }
        // Proxy's property handler has no before-instantiation action.
        if ($phase === AttributePhase::BeforeInstantiation
            && $property
            && $definition->handler instanceof MakeHandler
            && is_a($attribute, Proxy::class, true)
        ) {
            return false;
        }
        if (!$definition->handler instanceof AttributeHandlerInterface) {
            return $phase === AttributePhase::AfterInstantiation;
        }
        return $definition->phase === $phase || $definition->phase === AttributePhase::Both;
    }

    /** @param ReflectionClass<covariant object>|ReflectionMethod|ReflectionParameter|ReflectionProperty $target */
    private static function targetName(ReflectionClass|ReflectionMethod|ReflectionParameter|ReflectionProperty $target): string
    {
        if ($target instanceof ReflectionClass) {
            return $target->getName();
        }
        if ($target instanceof ReflectionParameter) {
            $class = $target->getDeclaringClass();
            return sprintf('parameter $%s of %s%s()', $target->getName(), $class === null ? '' : $class->getName() . '::', $target->getDeclaringFunction()->getName());
        }
        return $target->getDeclaringClass()->getName() . '::' . $target->getName();
    }
}
