<?php

declare(strict_types=1);

namespace Componenta\DI\Resolver\Parameter;

use Componenta\DI\Internal\Resolver\Parameter\ParameterContextAccess;
use Componenta\DI\Resolver\Target\ParameterTarget;

/** Resolves an explicit object registered under its declared class/interface type. */
final class ArrayTypedResolver implements ParameterResolverInterface
{
    public function supports(ParameterTarget $target): bool
    {
        return !$target->variadic && $target->typeNames !== [];
    }

    public function resolveParameter(
        ParameterTarget $target,
        ParameterResolutionContext $context,
    ): ?array {
        if ($target->variadic) {
            return null;
        }

        $value = ParameterContextAccess::providedByType($target, ParameterContextAccess::provided($context));
        return $value === null ? null : [$target->position, $value];
    }
}
