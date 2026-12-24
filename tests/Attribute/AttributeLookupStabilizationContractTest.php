<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Attribute\AttributeLookupStabilizationContract;

use Attribute;
use Componenta\DI\Attribute\Composition\AttributeCompositionRuleInterface;
use Componenta\DI\Attribute\Composition\AttributeDefinition;
use Componenta\DI\Attribute\Composition\AttributeDefinitionRegistry;
use Componenta\DI\Attribute\Composition\AttributePlanBuilder;
use Componenta\DI\Attribute\Composition\AttributeSet;
use Componenta\DI\Attribute\Composition\AttributeUsage;
use Componenta\DI\Container;
use Componenta\DI\Exception\AttributeCompositionException;
use Componenta\DI\Exception\InvalidConfigurationException;
use Componenta\DI\Resolver\Attribute\AttributeHandlerInterface;
use Componenta\DI\Resolver\Entry\ObjectCreationContext;
use Componenta\DI\Tests\Support\ContainerBuilder;
use LogicException;
use ReflectionClass;
use Reflector;

interface GenericMarker {}

interface OtherGenericMarker {}

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class SpecificMarker implements GenericMarker, OtherGenericMarker {}

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class UnrelatedMarker {}

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class CacheControl {}

final readonly class NoOpRule implements AttributeCompositionRuleInterface
{
    public function validate(AttributeUsage $attribute, AttributeSet $set): void {}
}

abstract class Owner
{
    /** @var list<string> */
    public array $events = [];
}

final class RecordHandler implements AttributeHandlerInterface
{
    public int $calls = 0;

    public function __construct(private readonly string $label) {}

    public function handle(object $attribute, Reflector $target, ObjectCreationContext $context): void
    {
        ++$this->calls;
        if (!$context->entry instanceof Owner) {
            throw new LogicException('Expected the attribute lookup fixture.');
        }
        $context->entry->events[] = $this->label;
    }
}

/** @return array{class:class-string<Owner>,attribute:string} */
function fixture(): array
{
    $suffix = bin2hex(random_bytes(5));
    $attribute = 'DelayedMarker_' . $suffix;
    $shortClass = 'Target_' . $suffix;
    eval(sprintf('namespace %s; #[%s] final class %s extends Owner {}', __NAMESPACE__, $attribute, $shortClass));
    $class = __NAMESPACE__ . '\\' . $shortClass;
    if (!is_a($class, Owner::class, true)) {
        throw new LogicException('Expected the generated attribute lookup fixture.');
    }
    return ['class' => $class, 'attribute' => __NAMESPACE__ . '\\' . $attribute];
}

/** @param list<AttributeDefinition> $definitions */
function container(array $definitions, bool $customRule = false): Container
{
    $builder = (new ContainerBuilder())->replaceAttributeDefinitions();
    foreach ($definitions as $definition) {
        $builder->addAttributeDefinition($definition);
    }
    if ($customRule) {
        $builder->addAttributeDefinition(new AttributeDefinition(CacheControl::class, rules: [new NoOpRule()]));
    }
    return $builder->build();
}

final class DelayedLoader
{
    public int $attempts = 0;

    public function __construct(private readonly string $attribute, private readonly bool $available = true) {}

    public function __invoke(string $requested): void
    {
        if ($requested === $this->attribute && ++$this->attempts === 2 && $this->available) {
            class_alias(SpecificMarker::class, $requested);
        }
    }
}

test('attribute lookup revisits earlier definitions when a later probe makes the class available', function (
    string $registration,
    bool $warm,
): void {
    $target = fixture();
    $specific = new AttributeDefinition(SpecificMarker::class, new RecordHandler('specific'));
    $generic = new AttributeDefinition(GenericMarker::class, new RecordHandler('generic'));
    $definitions = match ($registration) {
        'unrelated after' => [$specific, new AttributeDefinition(UnrelatedMarker::class)],
        'generic after' => [$specific, $generic],
        'generic before' => [$generic, $specific],
        default => throw new LogicException('Unexpected registration fixture.'),
    };
    $container = container($definitions);
    $loader = new DelayedLoader($target['attribute']);
    spl_autoload_register($loader);

    try {
        if ($warm) {
            expect($container->has($target['class']))->toBeTrue();
        }
        foreach ([1, 2] as $_attempt) {
            $entry = $container->make($target['class']);
            if (!$entry instanceof Owner) {
                throw new LogicException('Expected the attribute lookup owner.');
            }
            expect($entry->events)->toBe(['specific']);
        }
        expect($loader->attempts)->toBe(2);
    } finally {
        spl_autoload_unregister($loader);
    }
})->with(['unrelated after', 'generic after', 'generic before'])
    ->with(['cold metadata' => false, 'warm metadata' => true]);

test('a late declaration selects its definition registered during the current lookup', function (): void {
    $registry = new AttributeDefinitionRegistry();
    $registry->register(new AttributeDefinition(GenericMarker::class));
    $registry->register(new AttributeDefinition(OtherGenericMarker::class));
    $marker = 'ReentrantMarker_' . bin2hex(random_bytes(5));
    /** @var class-string $attribute */
    $attribute = __NAMESPACE__ . '\\' . $marker;
    $attempts = 0;
    $definition = null;
    $loader = static function (string $requested) use ($attribute, $marker, $registry, &$attempts, &$definition): void {
        if ($requested === $attribute && ++$attempts === 2) {
            eval(sprintf(
                'namespace %s; #[\\Attribute] final readonly class %s implements GenericMarker, OtherGenericMarker {}',
                __NAMESPACE__,
                $marker,
            ));
            $definition = new AttributeDefinition($attribute);
            $registry->register($definition);
        }
    };
    spl_autoload_register($loader);

    try {
        $selected = $registry->definition($attribute);
        expect($selected)->toBeInstanceOf(AttributeDefinition::class)->toBe($definition)
            ->and($attempts)->toBe(2);
    } finally {
        spl_autoload_unregister($loader);
    }
});

test('a late ambiguous declaration fails composition until an exact definition is registered', function (bool $targeted): void {
    $target = fixture();
    $reflection = new ReflectionClass($target['class']);
    $registry = new AttributeDefinitionRegistry(targetedDiscovery: $targeted);
    $registry->register(new AttributeDefinition(GenericMarker::class));
    $registry->register(new AttributeDefinition(OtherGenericMarker::class));
    $plans = new AttributePlanBuilder($registry);

    expect($plans->build($reflection)->usages)->toBe([]);
    class_alias(SpecificMarker::class, $target['attribute']);

    try {
        $plans->build($reflection);
        \PHPUnit\Framework\Assert::fail('Neither inherited definition may win the tie.');
    } catch (AttributeCompositionException $failure) {
        expect($failure->getMessage())->toContain($target['attribute'], GenericMarker::class, OtherGenericMarker::class);
    }

    $exact = new AttributeDefinition(SpecificMarker::class);
    $registry->register($exact);
    $usages = $plans->build($reflection)->usages;
    expect($usages)->toHaveCount(1)
        ->and($usages[0]->definition)->toBe($exact);
})->with(['default discovery' => false, 'targeted discovery' => true]);

test('attribute lookup retains ambiguity when a later probe reveals two equally specific definitions', function (bool $warm): void {
    $target = fixture();
    $first = new RecordHandler('first');
    $second = new RecordHandler('second');
    $container = container([
        new AttributeDefinition(GenericMarker::class, $first),
        new AttributeDefinition(OtherGenericMarker::class, $second),
    ]);
    $loader = new DelayedLoader($target['attribute']);
    spl_autoload_register($loader);

    try {
        if ($warm) {
            expect($container->has($target['class']))->toBeTrue();
        }
        try {
            $container->make($target['class']);
            \PHPUnit\Framework\Assert::fail('Expected an ambiguous late attribute.');
        } catch (InvalidConfigurationException $failure) {
            expect($failure->getMessage())->toContain('matches multiple equally specific semantic definitions')
                ->toContain($target['attribute'])
                ->toContain(GenericMarker::class)
                ->toContain(OtherGenericMarker::class)
                ->and($first->calls)->toBe(0)
                ->and($second->calls)->toBe(0)
                ->and($loader->attempts)->toBe(2);
        }
    } finally {
        spl_autoload_unregister($loader);
    }
})->with(['cold metadata' => false, 'warm metadata' => true]);

test('an unavailable attribute waits for a new lookup before retrying discovery', function (): void {
    $registry = new AttributeDefinitionRegistry();
    $definition = new AttributeDefinition(SpecificMarker::class);
    $registry->register($definition);
    $registry->register(new AttributeDefinition(UnrelatedMarker::class));

    /** @var class-string $attribute */
    $attribute = __NAMESPACE__ . '\\DeferredUntilNextLookup_' . bin2hex(random_bytes(5));
    $attempts = 0;
    $loader = static function (string $requested) use ($attribute, &$attempts): void {
        if ($requested === $attribute && ++$attempts === 3) {
            class_alias(SpecificMarker::class, $requested);
        }
    };
    spl_autoload_register($loader);

    try {
        expect($registry->definition($attribute))->toBeNull()->and($attempts)->toBe(2);
        expect($registry->definition($attribute))->toBe($definition)->and($attempts)->toBe(3);
    } finally {
        spl_autoload_unregister($loader);
    }
});

test('attribute lookup terminates while an unregistered class remains unavailable', function (bool $customRule): void {
    $target = fixture();
    $container = container([
        new AttributeDefinition(SpecificMarker::class, new RecordHandler('specific')),
        new AttributeDefinition(UnrelatedMarker::class),
    ], $customRule);
    $loader = new DelayedLoader($target['attribute'], available: false);
    spl_autoload_register($loader);

    try {
        foreach ([1, 2] as $_attempt) {
            $entry = $container->make($target['class']);
            if (!$entry instanceof Owner) {
                throw new LogicException('Expected the attribute lookup owner.');
            }
            expect($entry->events)->toBe([]);
        }
        expect(class_exists($target['attribute'], false))->toBeFalse()
            ->and($loader->attempts)->toBeGreaterThan(0);
    } finally {
        spl_autoload_unregister($loader);
    }
})->with(['default discovery' => false, 'revalidate pending declarations' => true]);
