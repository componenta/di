<?php

declare(strict_types=1);

namespace Componenta\DI\Internal\Resolver\Parameter;

use Closure;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\Internal\Resolver\Parameter\Request\RequestParameter;
use Componenta\DI\Resolver\Parameter\ParameterResolutionContext;
use Componenta\DI\Resolver\Target\ParameterTarget;
use ReflectionParameter;
use Throwable;

/** Starts a resolution and keeps the literal context with the argument owner. @internal */
abstract class ParameterContextAccess extends ParameterContextScope
{
    /**
     * @param array<string|int,mixed> $provided
     * @param array<int,mixed> $resolved
     * @return array{ParameterResolutionContext, Closure(int,mixed):void, ParameterResolutionContext}
     */
    public static function begin(array $provided, array $resolved): array
    {
        return ParameterResolutionContext::startInvocation($provided, $resolved);
    }

    /** @return array<string|int,mixed> */
    public static function provided(ParameterResolutionContext $context): array
    {
        return $context->invocationArguments();
    }

    /** @param array<string|int,mixed> $provided */
    public static function providedByType(ParameterTarget $target, array $provided): ?object
    {
        foreach ($target->typeNames as $typeName) {
            if (RequestParameter::isTransportType($typeName)) {
                continue;
            }
            $candidate = $provided[$typeName] ?? null;
            if ($candidate instanceof $typeName && $target->accepts($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    public static function failure(
        ParameterResolutionContext $context,
        ReflectionParameter $parameter,
        ?string $reason = null,
        ?Throwable $previous = null,
    ): ResolutionException {
        return $context->parameterFailure($parameter, $reason, $previous);
    }
}
