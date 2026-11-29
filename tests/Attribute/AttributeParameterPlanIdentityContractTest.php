<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Attribute\AttributeParameterPlanIdentityContract;

use Attribute;
use Componenta\DI\Attribute\Composition\AttributeDefinition;
use Componenta\DI\Attribute\Composition\AttributeDefinitionRegistry;
use Componenta\DI\Attribute\Composition\AttributePlanBuilder;
use Componenta\DI\Internal\AttributePlanAccess;
use Componenta\DI\Internal\Resolver\Parameter\ParameterTargetAccess;
use Componenta\DI\Resolver\Target\ParameterTarget;
use ReflectionMethod;
use ReflectionParameter;

#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class Marker
{
    public function __construct(public string $owner) {}
}

final class A
{
    public function Bc(#[Marker('owner A')] string $value): void {}
}

final class AB
{
    public function c(#[Marker('owner AB')] string $value): void {}
}

test('parameter attribute plans keep class and method boundaries distinct in either warmup order', function (bool $reverse): void {
    $registry = new AttributeDefinitionRegistry();
    $registry->register(new AttributeDefinition(Marker::class));
    $builder = new AttributePlanBuilder($registry);
    $cases = [[A::class, 'Bc', 'owner A'], [AB::class, 'c', 'owner AB']];
    if ($reverse) {
        $cases = array_reverse($cases);
    }

    foreach ([1, 2] as $_round) {
        foreach ($cases as [$class, $method, $owner]) {
            $parameter = (new ReflectionMethod($class, $method))->getParameters()[0];
            $usages = $builder->build($parameter)->attributes(Marker::class);
            expect($usages)->toHaveCount(1)
                ->and($usages[0]->arguments)->toBe([$owner]);
        }
    }
})->with(['forward' => false, 'reverse' => true]);

test('owned parameter keys reuse canonical plans without crossing registries or retaining borrowed identity', function (bool $targeted): void {
    $registry = new AttributeDefinitionRegistry($targeted);
    $otherRegistry = new AttributeDefinitionRegistry($targeted);
    $registry->register(new AttributeDefinition(Marker::class));
    $builder = new AttributePlanBuilder($registry);
    $otherBuilder = new AttributePlanBuilder($otherRegistry);
    $source = new ReflectionParameter([A::class, 'Bc'], 0);
    $target = new ParameterTarget($source);
    $declaration = ParameterTargetAccess::declaration($target);
    $plans = AttributePlanAccess::plans($builder);
    $otherPlans = AttributePlanAccess::plans($otherBuilder);

    $first = $declaration->attributePlan($plans);
    expect($first)->toBe($builder->build($source))
        ->and($first->attributes(Marker::class)[0]->arguments)->toBe(['owner A'])
        ->and($declaration->attributePlan($plans))->toBe($first);

    $source->__construct([AB::class, 'c'], 0);
    expect($declaration->attributePlan($plans))->toBe($first)
        ->and($builder->build($source)->attributes(Marker::class)[0]->arguments)->toBe(['owner AB']);

    $empty = $declaration->attributePlan($otherPlans);
    expect($empty->usages)->toBe([])
        ->and($declaration->attributePlan($otherPlans))->toBe($empty);

    $otherRegistry->register(new AttributeDefinition(Marker::class));
    $updated = $declaration->attributePlan($otherPlans);
    expect($updated)->not->toBe($empty)
        ->and($updated)->not->toBe($first)
        ->and($updated->attributes(Marker::class)[0]->arguments)->toBe(['owner A'])
        ->and($declaration->attributePlan($plans))->toBe($first);
})->with(['compatible discovery' => false, 'targeted discovery' => true]);
