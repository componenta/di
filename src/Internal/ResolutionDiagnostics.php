<?php

declare(strict_types=1);

namespace Componenta\DI\Internal;

use Componenta\DI\Exception\ExceptionInterface;
use Componenta\DI\Exception\ParameterDiagnostic;
use Componenta\DI\Exception\ResolutionException;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionParameter;
use Throwable;

/** Builds detached diagnostic records for resolution failures. @internal */
final class ResolutionDiagnostics
{
    public static function rejectProxyResult(string $id, mixed &$result, ResolutionException $reason): never
    {
        try {
            try {
                throw $reason;
            } finally {
                // Release while the original failure is active so PHP chains it
                // to any exception thrown by the backing object's destructor.
                $result = null;
            }
        } catch (Throwable $failure) {
            throw self::serviceFailure($id, $failure, null);
        }
    }

    public static function serviceFailure(string $id, Throwable $cause, ?string $requestedId): ExceptionInterface
    {
        if ($cause instanceof ExceptionInterface) {
            return $cause;
        }
        // Attribute a missing dependency at the point that caught it. A later
        // lookup can receive the same exception object from application code.
        if ($cause instanceof NotFoundExceptionInterface && $requestedId !== null) {
            $id = $requestedId;
        }
        return ResolutionException::forService($id, $cause);
    }

    /**
     * @template TKey of array-key
     * @param array<TKey,mixed> $arguments
     * @return array<TKey,string>
     */
    public static function argumentTypes(array $arguments): array
    {
        $types = [];
        foreach ($arguments as $key => $value) {
            $types[$key] = get_debug_type($value);
        }
        return $types;
    }

    /**
     * @param array<string|int,string> $providedTypes
     * @param array<int,string> $resolvedTypes
     */
    public static function parameter(
        ReflectionParameter $parameter,
        ?string $reason,
        array $providedTypes,
        array $resolvedTypes,
        ?Throwable $previous,
    ): ResolutionException {
        $context = self::formatFunctionName($parameter);
        $type = $parameter->getType();
        $diagnostic = new ParameterDiagnostic(
            $parameter->getName(),
            $parameter->getPosition(),
            $type === null ? null : (string) $type,
            $context,
        );

        return new ResolutionException(
            sprintf(
                'Cannot resolve parameter "$%s" of %s%s',
                $diagnostic->name,
                $context,
                self::suffix($reason, $previous),
            ),
            parameter: $diagnostic,
            parameterName: $diagnostic->name,
            parameterPosition: $diagnostic->position,
            parameterType: $diagnostic->type,
            parameterContext: $diagnostic->context,
            providedParameterTypes: $providedTypes,
            resolvedParameterTypes: $resolvedTypes,
            previous: $previous,
        );
    }

    public static function suffix(?string $reason, ?Throwable $previous): string
    {
        if ($reason !== null && $previous !== null) {
            return sprintf(': %s (%s: %s).', $reason, $previous::class, $previous->getMessage());
        }
        if ($reason !== null) {
            return ': ' . $reason . '.';
        }
        if ($previous !== null) {
            return ': ' . $previous->getMessage();
        }

        return '.';
    }

    private static function formatFunctionName(ReflectionParameter $parameter): string
    {
        $function = $parameter->getDeclaringFunction();
        if ($function->isClosure()) {
            return 'Closure';
        }
        $class = $parameter->getDeclaringClass();
        if ($class !== null) {
            return sprintf('%s::%s()', $class->getName(), $function->getName());
        }

        return sprintf('%s()', $function->getName());
    }

    private function __construct() {}
}
