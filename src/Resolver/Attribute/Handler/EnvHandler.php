<?php

declare(strict_types=1);

namespace Componenta\DI\Resolver\Attribute\Handler;

use Closure;
use Componenta\Config\Config;
use Componenta\Config\Environment;
use Componenta\Config\ValueType;
use Componenta\DI\Attribute\Composition\AttributePlan;
use Componenta\DI\Attribute\Env;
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

use function Componenta\DI\Internal\env_value_type;

/** Handles #[Env] on parameters and properties. */
final class EnvHandler implements AttributeHandlerInterface, ParameterAttributeHandlerInterface
{
    public function __construct(private readonly ContainerInterface $container) {}

    public function resolveParameter(
        object $attribute,
        ParameterTarget $target,
        ParameterResolutionContext $context,
        AttributePlan $plan,
        ParameterAttributeValue $value,
    ): ParameterAttributeValue {
        if (!$attribute instanceof Env) {
            throw new LogicException('EnvHandler received an unsupported parameter attribute.');
        }
        if ($value->resolved) {
            return $value;
        }

        try {
            return ParameterAttributeValue::resolved($this->resolveEnv(
                $attribute,
                $target->name,
                env_value_type($target->type, $target->variadic),
                static fn(string $reason): ResolutionException => ParameterContextAccess::failure(
                    $context,
                    $target->reflection,
                    reason: $reason,
                ),
            ));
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
        if (!$attribute instanceof Env || !$target instanceof ReflectionProperty) {
            throw new LogicException('EnvHandler received an unsupported attribute target.');
        }
        if (!$context->claimProperty($target)) {
            return;
        }

        try {
            $context->writeProperty(
                $target,
                $this->resolveEnv(
                    $attribute,
                    $target->getName(),
                    env_value_type($target->getType()),
                    static fn(string $reason): ResolutionException => ResolutionException::forProperty(
                        $target,
                        reason: sprintf('%s (required by %s::$%s)', $reason, $target->getDeclaringClass()->getName(), $target->getName()),
                    ),
                ),
            );
        } catch (ContainerExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            throw ResolutionException::forProperty($target, previous: $e);
        }
    }

    /** @param Closure(string): ResolutionException $missing */
    private function resolveEnv(Env $attribute, string $targetName, ValueType $type, Closure $missing): mixed
    {
        $name = $attribute->nameFor($targetName);
        $environment = $this->environment();
        if ($environment->has($name)) {
            return $environment->readAs($name, $type);
        }
        if ($attribute->default !== DefaultValue::None) {
            return $attribute->default;
        }

        throw $missing(sprintf('Environment variable "%s" is not defined', $name));
    }

    private function environment(): Environment
    {
        $config = $this->container->get(Config::class);
        if (!$config instanceof Config) {
            throw new LogicException(sprintf('Container entry %s must be %s.', Config::class, Config::class));
        }

        return $config->environment;
    }
}
