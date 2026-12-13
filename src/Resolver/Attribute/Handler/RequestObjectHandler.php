<?php

declare(strict_types=1);

namespace Componenta\DI\Resolver\Attribute\Handler;

use Componenta\DI\Attribute\Composition\AttributePlan;
use Componenta\DI\Attribute\Composition\Capability\AuthoritativeValueProvider;
use Componenta\DI\Internal\Resolver\Parameter\ParameterContextAccess;
use Componenta\DI\Internal\Resolver\Parameter\Request\RequestParameter;
use Componenta\DI\Resolver\Attribute\ParameterAttributeHandlerInterface;
use Componenta\DI\Resolver\Parameter\ParameterAttributeValue;
use Componenta\DI\Resolver\Parameter\ParameterResolutionContext;
use Componenta\DI\Resolver\Parameter\Request\ConstrainedRequestObjectSourceInterface;
use Componenta\DI\Resolver\Parameter\Request\RequestObjectSourceInterface;
use Componenta\DI\Resolver\Target\ParameterTarget;
use LogicException;

/** Resolves a typed object from the PSR-7 request of the current invocation. */
final readonly class RequestObjectHandler implements ParameterAttributeHandlerInterface
{
    public function __construct(private ?string $subject = null) {}

    public function resolveParameter(
        object $attribute,
        ParameterTarget $target,
        ParameterResolutionContext $context,
        AttributePlan $plan,
        ParameterAttributeValue $value,
    ): ParameterAttributeValue {
        if (!$attribute instanceof RequestObjectSourceInterface) {
            throw new LogicException('RequestObjectHandler received an unsupported parameter attribute.');
        }
        if ($value->resolved && !$plan->has(AuthoritativeValueProvider::class)) {
            return $value;
        }

        $request = RequestParameter::get(ParameterContextAccess::provided($context));
        if ($request === null) {
            throw ParameterContextAccess::failure(
                $context,
                $target->reflection,
                reason: sprintf('PSR-7 request is required for #[%s]', $attribute::class),
            );
        }

        $type = $attribute->objectType();
        $object = $request->getAttribute($type);

        if ($object === null) {
            if ($target->allowsNull) {
                return ParameterAttributeValue::resolved(null);
            }
            throw ParameterContextAccess::failure(
                $context,
                $target->reflection,
                reason: sprintf('%s is required but unavailable', $this->subject($type)),
            );
        }

        if (!$object instanceof $type) {
            throw ParameterContextAccess::failure(
                $context,
                $target->reflection,
                reason: sprintf(
                    'request attribute "%s" must %s %s; got %s',
                    $type,
                    interface_exists($type) ? 'implement' : 'be',
                    $type,
                    get_debug_type($object),
                ),
            );
        }

        $requiredType = $attribute instanceof ConstrainedRequestObjectSourceInterface
            ? $attribute->requiredType()
            : null;
        if ($requiredType !== null && !$object instanceof $requiredType) {
            throw ParameterContextAccess::failure(
                $context,
                $target->reflection,
                reason: sprintf(
                    '%s must be an instance of %s; got %s',
                    $this->subject($type),
                    $requiredType,
                    $object::class,
                ),
            );
        }

        if (!$target->accepts($object)) {
            throw ParameterContextAccess::failure(
                $context,
                $target->reflection,
                reason: sprintf(
                    'resolved #[%s] value of type %s does not satisfy declared parameter type',
                    $attribute::class,
                    $object::class,
                ),
            );
        }

        return ParameterAttributeValue::resolved($object);
    }

    private function subject(string $type): string
    {
        return $this->subject ?? sprintf('request attribute "%s"', $type);
    }
}
