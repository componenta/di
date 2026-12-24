<?php

declare(strict_types=1);

namespace Componenta\DI\Internal\Resolver\Parameter;

use Closure;
use Componenta\DI\Internal\Resolver\Parameter\Request\MappedRequestContext;
use Componenta\DI\Internal\Resolver\Parameter\Request\MappedRequestParameterSourceGuard;
use Componenta\DI\Resolver\Target\ParameterTarget;

/**
 * Checks mapped sources again before extensions consume invocation values.
 *
 * @internal
 */
final class ParameterResolutionBoundary
{
    /**
     * Capture the checks selected for this input, independently of later handlers.
     * @param (Closure():void)|null $before
     * @param list<Closure():void> $checks
     * @return (Closure():void)|null
     */
    public static function withMappedSources(?Closure $before, array $checks): ?Closure
    {
        if ($checks === []) {
            return $before;
        }

        return static function () use ($before, $checks): void {
            $before?->__invoke();
            foreach ($checks as $check) {
                $check();
            }
        };
    }

    /**
     * @param iterable<ParameterTarget> $targets
     * @param class-string|null $diagnosticOwner
     * @param (Closure():void)|null $beforeInvocation
     * @return (Closure():void)|null
     */
    public static function beforeConsumption(
        iterable $targets,
        MappedRequestContext $provenance,
        ?string $diagnosticOwner,
        ?Closure $beforeInvocation,
    ): ?Closure {
        $targets = MappedRequestParameterSourceGuard::potentialSourceTargets($targets, $provenance);
        if ($targets === []) {
            return $beforeInvocation;
        }

        return static function () use ($targets, $provenance, $diagnosticOwner, $beforeInvocation): void {
            $beforeInvocation?->__invoke();
            MappedRequestParameterSourceGuard::assertTargetsProvenanceNoConflicts(
                $targets,
                $provenance,
                $diagnosticOwner,
                autoload: false,
            );
        };
    }

    private function __construct() {}
}
