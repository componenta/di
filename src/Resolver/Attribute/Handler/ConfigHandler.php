<?php

declare(strict_types=1);

namespace Componenta\DI\Resolver\Attribute\Handler;

use Componenta\Config\Config;
use Componenta\DI\Attribute\Composition\AttributePlan;
use Componenta\DI\Attribute\Config as ConfigAttribute;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\Internal\Resolver\Parameter\ParameterContextAccess;
use Componenta\DI\Resolver\Attribute\AttributeHandlerInterface;
use Componenta\DI\Resolver\Attribute\ParameterAttributeHandlerInterface;
use Componenta\DI\Resolver\Entry\ObjectCreationContext;
use Componenta\DI\Resolver\Parameter\ParameterAttributeValue;
use Componenta\DI\Resolver\Parameter\ParameterResolutionContext;
use Componenta\DI\Resolver\Target\ParameterTarget;
use Componenta\Stdlib\DefaultValue;
use LogicException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use ReflectionProperty;
use Reflector;
use Throwable;

/** Handles #[Config] on parameters and properties. */
final class ConfigHandler implements AttributeHandlerInterface, ParameterAttributeHandlerInterface
{
    public function __construct(private readonly ContainerInterface $container) {}

    public function resolveParameter(
        object $attribute,
        ParameterTarget $target,
        ParameterResolutionContext $context,
        AttributePlan $plan,
        ParameterAttributeValue $value,
    ): ParameterAttributeValue {
        if (!$attribute instanceof ConfigAttribute) {
            throw new LogicException('ConfigHandler received an unsupported parameter attribute.');
        }
        if ($value->resolved) {
            return $value;
        }

        try {
            return ParameterAttributeValue::resolved($this->read($attribute, $target->name));
        } catch (ContainerExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            throw ParameterContextAccess::failure(
                $context,
                $target->reflection,
                previous: $e,
            );
        }
    }

    public function handle(object $attribute, Reflector $target, ObjectCreationContext $context): void
    {
        if (!$attribute instanceof ConfigAttribute || !$target instanceof ReflectionProperty) {
            throw new LogicException('ConfigHandler received an unsupported attribute target.');
        }
        if (!$context->claimProperty($target)) {
            return;
        }

        try {
            $context->writeProperty($target, $this->read($attribute, $target->getName()));
        } catch (ContainerExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            throw ResolutionException::forProperty($target, previous: $e);
        }
    }

    private function read(ConfigAttribute $attribute, string $fallbackName): mixed
    {
        $config = $this->container->get(Config::class);
        if (!$config instanceof Config) {
            throw new LogicException(sprintf('Container entry %s must be %s.', Config::class, Config::class));
        }

        $path = $attribute->path ?? $fallbackName;

        return $attribute->default === DefaultValue::None
            ? $config->get($path)
            : $config->get($path, $attribute->default);
    }
}
