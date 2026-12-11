<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Attribute\AttributeRuntimeIsolation;

use Attribute;
use Componenta\Config\Config;
use Componenta\Config\Environment;
use Componenta\DI\Attribute\Composition\AttributeDefinition;
use Componenta\DI\Attribute\Composition\AttributePlan;
use Componenta\DI\Attribute\Composition\Capability\ValueProvider;
use Componenta\DI\Resolver\Attribute\AttributeHandlerInterface;
use Componenta\DI\Resolver\Attribute\ParameterAttributeHandlerInterface;
use Componenta\DI\Resolver\Entry\ObjectCreationContext;
use Componenta\DI\Resolver\Parameter\ParameterAttributeValue;
use Componenta\DI\Resolver\Parameter\ParameterResolutionContext;
use Componenta\DI\Resolver\Target\ParameterTarget;
use Componenta\DI\Tests\Support\ContainerBuilder;
use LogicException;
use ReflectionClass;
use Reflector;

#[Attribute(Attribute::TARGET_PARAMETER)]
final class AuditStatefulParameterAttribute
{
    public ?object $runtimeState = null;
}

final class AuditStatefulParameterHandler implements ParameterAttributeHandlerInterface
{
    /** @var list<AuditStatefulParameterAttribute> */
    public array $observed = [];

    public function resolveParameter(
        object $attribute,
        ParameterTarget $target,
        ParameterResolutionContext $context,
        AttributePlan $plan,
        ParameterAttributeValue $value,
    ): ParameterAttributeValue {
        if (!$attribute instanceof AuditStatefulParameterAttribute) {
            throw new LogicException('Unexpected attribute.');
        }
        if ($attribute->runtimeState !== null) {
            throw new LogicException('Parameter attribute runtime state leaked between resolutions.');
        }
        $attribute->runtimeState = new \stdClass();
        $this->observed[] = $attribute;
        return ParameterAttributeValue::resolved('isolated');
    }
}

#[Attribute(Attribute::TARGET_CLASS)]
final class AuditStatefulObjectAttribute
{
    public ?object $runtimeState = null;
}

#[AuditStatefulObjectAttribute]
final class AuditStatefulObjectTarget {}

final class AuditStatefulObjectHandler implements AttributeHandlerInterface
{
    public int $calls = 0;

    /** @var list<AuditStatefulObjectAttribute> */
    public array $observed = [];

    public function handle(object $attribute, Reflector $target, ObjectCreationContext $context): void
    {
        if (!$attribute instanceof AuditStatefulObjectAttribute || !$target instanceof ReflectionClass) {
            throw new LogicException('Unexpected attribute target.');
        }
        if ($attribute->runtimeState !== null) {
            throw new LogicException('Object attribute runtime state leaked between resolutions.');
        }
        $attribute->runtimeState = new \stdClass();
        $this->observed[] = $attribute;
        ++$this->calls;
    }
}

#[Attribute(Attribute::TARGET_CLASS)]
final class AuditConstructorLifecycleAttribute
{
    public static int $constructions = 0;

    public function __construct(public readonly string $label)
    {
        ++self::$constructions;
    }
}

#[AuditConstructorLifecycleAttribute('declared')]
final class AuditConstructorLifecycleTarget {}

final class AuditConstructorLifecycleHandler implements AttributeHandlerInterface
{
    /** @var list<string> */
    public array $labels = [];

    public function handle(object $attribute, Reflector $target, ObjectCreationContext $context): void
    {
        if (!$attribute instanceof AuditConstructorLifecycleAttribute || !$target instanceof ReflectionClass) {
            throw new LogicException('Unexpected attribute invocation.');
        }

        $this->labels[] = $attribute->label;
    }
}

test('parameter attribute runtime instances are isolated between calls', function (): void {
    $handler = new AuditStatefulParameterHandler();
    $container = (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(
            AuditStatefulParameterAttribute::class,
            $handler,
            capabilities: [ValueProvider::class],
        ))
        ->build();

    $callable = static fn(#[AuditStatefulParameterAttribute] string $value): string => $value;

    expect($container->call($callable))->toBe('isolated')
        ->and($handler->observed)->toHaveCount(1)
        ->and($container->call($callable))->toBe('isolated')
        ->and($handler->observed)->toHaveCount(2)
        ->and($handler->observed[1])->not->toBe($handler->observed[0]);
});

test('object attribute runtime instances are isolated between object creations', function (): void {
    $handler = new AuditStatefulObjectHandler();
    $container = (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(
            AuditStatefulObjectAttribute::class,
            $handler,
        ))
        ->build();

    expect($container->make(AuditStatefulObjectTarget::class))->toBeInstanceOf(AuditStatefulObjectTarget::class)
        ->and($handler->calls)->toBe(1)
        ->and($container->make(AuditStatefulObjectTarget::class))->toBeInstanceOf(AuditStatefulObjectTarget::class)
        ->and($handler->calls)->toBe(2)
        ->and($handler->observed)->toHaveCount(2)
        ->and($handler->observed[1])->not->toBe($handler->observed[0]);
});

test('attribute constructors run once per actual handler invocation and never for plan metadata in every environment', function (string $environment): void {
    AuditConstructorLifecycleAttribute::$constructions = 0;
    $handler = new AuditConstructorLifecycleHandler();
    $container = ContainerBuilder::configure(new Config([], new Environment([
        'APP_ENV' => $environment,
    ])))
        ->addAttributeDefinition(new AttributeDefinition(
            AuditConstructorLifecycleAttribute::class,
            $handler,
        ))
        ->build();

    $first = $container->make(AuditConstructorLifecycleTarget::class);

    expect($first)->toBeInstanceOf(AuditConstructorLifecycleTarget::class)
        ->and(AuditConstructorLifecycleAttribute::$constructions)->toBe(1)
        ->and($handler->labels)->toBe(['declared']);

    $second = $container->make(AuditConstructorLifecycleTarget::class);

    expect($second)->toBeInstanceOf(AuditConstructorLifecycleTarget::class)
        ->and($second)->not->toBe($first)
        ->and(AuditConstructorLifecycleAttribute::$constructions)->toBe(2)
        ->and($handler->labels)->toBe(['declared', 'declared']);
})->with(['development', 'production']);
