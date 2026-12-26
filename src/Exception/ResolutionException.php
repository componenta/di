<?php

declare(strict_types=1);

namespace Componenta\DI\Exception;

use Componenta\DI\Internal\ResolutionDiagnostics;
use ReflectionParameter;
use ReflectionProperty;
use RuntimeException;
use Throwable;

use function Componenta\DI\Internal\snapshot_argument_slots;

/**
 * Raised when the container cannot produce a value for a service, a parameter,
 * or a property.
 *
 * DI diagnostics are copied to scalar metadata rather than storing live
 * reflection/request/service objects. The ordinary Throwable stack trace is
 * still owned by PHP and follows the runtime's exception-trace configuration;
 * callers that retain an exception therefore retain whatever PHP itself keeps
 * in that trace until the exception is released.
 */
final class ResolutionException extends RuntimeException implements ExceptionInterface
{
    /** @var array<string|int, string> */
    public readonly array $providedParameterTypes;

    /** @var array<int, string> */
    public readonly array $resolvedParameterTypes;

    /**
     * @param array<string|int, string> $providedParameterTypes
     * @param array<int, string> $resolvedParameterTypes
     */
    public function __construct(
        string $message,
        public readonly ?ParameterDiagnostic $parameter = null,
        public readonly ?PropertyDiagnostic $property = null,
        public readonly ?string $parameterName = null,
        public readonly ?int $parameterPosition = null,
        public readonly ?string $parameterType = null,
        public readonly ?string $parameterContext = null,
        public readonly ?string $propertyName = null,
        public readonly ?string $propertyClass = null,
        public readonly ?string $propertyType = null,
        public readonly ?string $serviceId = null,
        array $providedParameterTypes = [],
        array $resolvedParameterTypes = [],
        public readonly ?string $actualType = null,
        ?Throwable $previous = null,
    ) {
        $this->providedParameterTypes = snapshot_argument_slots($providedParameterTypes);
        $this->resolvedParameterTypes = snapshot_argument_slots($resolvedParameterTypes);
        parent::__construct($message, 0, $previous);
    }

    /**
     * Parameter could not be resolved.
     *
     * @param array<string|int, mixed> $providedParameters
     * @param array<int, mixed> $resolvedParameters
     */
    public static function forParameter(
        ReflectionParameter $parameter,
        ?string $reason = null,
        array $providedParameters = [],
        array $resolvedParameters = [],
        ?Throwable $previous = null,
    ): self {
        return ResolutionDiagnostics::parameter(
            $parameter,
            $reason,
            ResolutionDiagnostics::argumentTypes($providedParameters),
            ResolutionDiagnostics::argumentTypes($resolvedParameters),
            $previous,
        );
    }

    /** Property could not be resolved. */
    public static function forProperty(
        ReflectionProperty $property,
        ?string $reason = null,
        ?Throwable $previous = null,
    ): self {
        $class = $property->getDeclaringClass()->getName();
        $type = $property->getType();
        $diagnostic = new PropertyDiagnostic(
            $property->getName(),
            $class,
            $type === null ? null : (string) $type,
        );

        return new self(
            sprintf(
                'Cannot resolve property "%s::$%s"%s',
                $class,
                $property->getName(),
                ResolutionDiagnostics::suffix($reason, $previous),
            ),
            property: $diagnostic,
            propertyName: $diagnostic->name,
            propertyClass: $diagnostic->class,
            propertyType: $diagnostic->type,
            previous: $previous,
        );
    }

    /** A resolver failed while producing an entry. */
    public static function forService(string $id, Throwable $previous): self
    {
        return new self(
            sprintf('Failed to resolve service "%s": %s', $id, $previous->getMessage()),
            serviceId: $id,
            previous: $previous,
        );
    }

    /** The id refers to a class that does not exist and cannot be autowired. */
    public static function forMissingService(string $id): self
    {
        return new self(
            sprintf('Class "%s" does not exist and cannot be autowired.', $id),
            serviceId: $id,
        );
    }

    /** A resolver produced a non-object where an instance was expected. */
    public static function forNonObject(string $id, string $actualType): self
    {
        return new self(
            sprintf(
                'Service "%s" resolved to non-object of type "%s".',
                $id,
                $actualType,
            ),
            serviceId: $id,
            actualType: $actualType,
        );
    }

}
