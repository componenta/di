<?php

declare(strict_types=1);

namespace Componenta\DI\Internal\Resolver\Parameter;

use Closure;
use Componenta\DI\Attribute\Composition\AttributePlan;
use Componenta\DI\Internal\AttributePlans;
use Componenta\DI\Resolver\Parameter\AttributeParameterResolver;
use Componenta\DI\Resolver\Parameter\ParameterResolutionContext;
use Componenta\DI\Resolver\Target\ParameterTarget;

/** Executes parameter handlers and reports the plan consumed by their resolver. @internal */
abstract class ParameterAttributeAccess extends ParameterAttributeScope
{
    public static function usesAttributePlans(AttributeParameterResolver $resolver, AttributePlans $plans): bool
    {
        return $resolver->execution->usesAttributePlans($plans);
    }

    public static function usesAttributeRegistry(AttributeParameterResolver $resolver, AttributePlans $plans): bool
    {
        return $resolver->execution->usesAttributeRegistry($plans);
    }

    /**
     * @param (Closure():void)|null $beforeConsumption
     * @return array{result:array{0:int,1:mixed}|null,plan:AttributePlan,sourceChecks:list<Closure():void>}
     */
    public static function resolveWithPlan(
        AttributeParameterResolver $resolver,
        ParameterTarget $target,
        ParameterResolutionContext $context,
        ?Closure $beforeConsumption,
        ?ParameterResolutionContext $literalContext = null,
    ): array {
        return $resolver->execution->resolveParameterWithPlan($target, $context, $beforeConsumption, $literalContext);
    }
}
