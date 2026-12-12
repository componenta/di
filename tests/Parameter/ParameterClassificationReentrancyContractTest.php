<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Parameter\ParameterClassificationReentrancyContract;

use Attribute;
use Componenta\DI\Attribute\Composition\AttributeCompositionRuleInterface;
use Componenta\DI\Attribute\Composition\AttributeDefinition;
use Componenta\DI\Attribute\Composition\AttributeDefinitionRegistry;
use Componenta\DI\Attribute\Composition\AttributePlan;
use Componenta\DI\Attribute\Composition\AttributePlanBuilder;
use Componenta\DI\Attribute\Composition\AttributeSet;
use Componenta\DI\Attribute\Composition\AttributeUsage;
use Componenta\DI\Attribute\Composition\Capability\ValueProvider;
use Componenta\DI\Exception\InvalidConfigurationException;
use Componenta\DI\Resolver\Attribute\ParameterAttributeHandlerInterface;
use Componenta\DI\Resolver\Parameter\ArrayResolver;
use Componenta\DI\Resolver\Parameter\ParameterAttributeValue;
use Componenta\DI\Resolver\Parameter\ParameterResolutionContext;
use Componenta\DI\Resolver\Parameter\ParameterResolverInterface;
use Componenta\DI\Resolver\Parameter\ParametersResolver;
use Componenta\DI\Resolver\Target\ParameterTarget;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Fiber;
use PHPUnit\Framework\Assert;
use ReflectionFunction;

#[Attribute(Attribute::TARGET_PARAMETER)]
class DeclaredSource {}

interface ClassifiedType {}

final class NoOpRule implements AttributeCompositionRuleInterface
{
    public function validate(AttributeUsage $attribute, AttributeSet $set): void {}
}

final class TypeClassifier implements ParameterResolverInterface
{
    public bool $classifiedEnding = false;

    public function supports(ParameterTarget $target): bool
    {
        if ($target->name === 'ending') {
            $this->classifiedEnding = true;
            return true;
        }

        foreach ($target->typeNames as $type) {
            if (is_a($type, ClassifiedType::class, true)) {
                return true;
            }
        }
        return false;
    }

    public function resolveParameter(ParameterTarget $target, ParameterResolutionContext $context): ?array
    {
        return $target->name === 'ending' ? [$target->position, 'result'] : null;
    }
}

final class SourceHandler implements ParameterAttributeHandlerInterface
{
    public int $calls = 0;

    public function resolveParameter(
        object $attribute,
        ParameterTarget $target,
        ParameterResolutionContext $context,
        AttributePlan $plan,
        ParameterAttributeValue $value,
    ): ParameterAttributeValue {
        ++$this->calls;
        return ParameterAttributeValue::resolved('source-value');
    }
}

test('immutable classification tolerates metadata refreshed by nested or interleaved resolution', function (
    string $path,
    bool $uncached,
    bool $suspend,
): void {
    $suffix = bin2hex(random_bytes(5));
    $type = 'Classified_' . $suffix;
    $attribute = 'Source_' . $suffix;
    $function = 'read_' . $suffix;
    eval(sprintf(
        'namespace %s; function %s(#[%s] %s|string $value = "native-default"): mixed { return $value; }',
        __NAMESPACE__,
        $function,
        $attribute,
        $type,
    ));
    $handler = new SourceHandler();
    $classifier = new TypeClassifier();
    [$container, $runtime] = (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(
            DeclaredSource::class,
            $handler,
            [ValueProvider::class],
            rules: $uncached ? [new NoOpRule()] : [],
        ))
        ->addParameterResolver($classifier, -1000)
        ->assemble();
    $nestedResults = [];
    $nested = static fn(): mixed => $container->call(
        static fn(string $marker, string $ending): string => $marker . '-' . $ending,
        ['marker' => 'nested'],
    );
    $loader = static function (string $class) use ($type, $attribute, $nested, $suspend, &$nestedResults): void {
        if ($class !== __NAMESPACE__ . '\\' . $type) {
            return;
        }
        eval(sprintf(
            'namespace %s; final class %s {} #[\\Attribute(\\Attribute::TARGET_PARAMETER)] final class %s extends DeclaredSource {}',
            __NAMESPACE__,
            $type,
            $attribute,
        ));
        if ($suspend) {
            Fiber::suspend('metadata-loaded');
        } else {
            $nestedResults[] = $nested();
        }
    };
    spl_autoload_register($loader);

    try {
        $callable = __NAMESPACE__ . '\\' . $function;
        $resolver = $runtime->parameters;
        Assert::assertInstanceOf(ParametersResolver::class, $resolver);
        $target = $resolver->target(new ReflectionFunction($callable)->getParameters()[0]);
        $operation = $path === 'call'
            ? static fn(): mixed => $container->call($callable)
            : static fn(): mixed => $resolver->resolveParameter($target, new ParameterResolutionContext());
        $expected = $path === 'call' ? 'source-value' : [0, 'source-value'];

        if ($suspend) {
            $fiber = new Fiber($operation);
            expect($fiber->start())->toBe('metadata-loaded');
            $nestedResults[] = $nested();
            $fiber->resume();
            $result = $fiber->getReturn();
        } else {
            $result = $operation();
        }

        expect($result)->toBe($expected)
            ->and($nestedResults)->toBe(['nested-result'])
            ->and($classifier->classifiedEnding)->toBeTrue()
            ->and($handler->calls)->toBe(1)
            ->and($operation())->toBe($expected)
            ->and($handler->calls)->toBe(2);
    } finally {
        spl_autoload_unregister($loader);
    }
})->with(['call', 'single'])
    ->with(['cached' => false, 'non-memoized' => true])
    ->with(['nested autoloader call' => false, 'interleaved fiber' => true]);

test('the invocation keeps all selected parameter targets when classification rebinds a caller slot', function (int $position): void {
    [$container, $runtime] = (new ContainerBuilder())->addParameterResolver(new TypeClassifier(), -1000)->assemble();
    $resolver = $runtime->parameters;
    Assert::assertInstanceOf(ParametersResolver::class, $resolver);
    $suffix = bin2hex(random_bytes(5));
    $type = 'UnavailableTargetType_' . $suffix;
    $function = 'target_' . $suffix;
    eval(sprintf(
        'namespace %s; function %s(%s|string $value = "primary", string $next = "primary next"): mixed { return $value; }',
        __NAMESPACE__,
        $function,
        $type,
    ));
    $primary = new ReflectionFunction(__NAMESPACE__ . '\\' . $function);
    $alternate = new ReflectionFunction(static fn(string $value = 'alternate', string $next = 'alternate next'): string => $value . $next);
    [$first, $next] = $resolver->targets($primary->getParameters());
    $targets = [&$first, &$next];
    $replacement = $resolver->target($alternate->getParameters()[$position]);
    $loads = 0;
    $loader = static function (string $class) use (&$first, &$next, &$loads, $position, $replacement, $type): void {
        if ($class === __NAMESPACE__ . '\\' . $type) {
            ++$loads;
            class_alias(ClassifiedType::class, $class);
            if ($position === 0) {
                $first = $replacement;
            } else {
                $next = $replacement;
            }
        }
    };
    spl_autoload_register($loader);

    try {
        expect($resolver->resolveTargets($targets))->toBe(['primary', 'primary next'])
            ->and($targets[$position])->toBe($replacement)
            ->and($resolver->resolveTargets($targets))->toBe($position === 0 ? ['alternate', 'primary next'] : ['primary', 'alternate next'])
            ->and($loads)->toBe(1);
    } finally {
        spl_autoload_unregister($loader);
    }
})->with(['current parameter' => 0, 'later parameter' => 1]);

final class MutatingClassifier implements ParameterResolverInterface
{
    private bool $mutated = false;

    public function __construct(private readonly ParametersResolver $resolver) {}

    public function supports(ParameterTarget $target): bool
    {
        if (!$this->mutated) {
            $this->mutated = true;
            $this->resolver->add(new ArrayResolver());
        }
        return false;
    }

    public function resolveParameter(ParameterTarget $target, ParameterResolutionContext $context): ?array
    {
        return null;
    }
}

test('classification still rejects an actual resolver registration during supports', function (): void {
    $resolver = new ParametersResolver(new AttributePlanBuilder(new AttributeDefinitionRegistry()));
    $resolver->add(new MutatingClassifier($resolver));
    $parameters = new ReflectionFunction(static fn(string $value): string => $value)->getParameters();

    expect(fn() => $resolver->resolve($parameters, ['value' => 'provided']))
        ->toThrow(InvalidConfigurationException::class, 'supports() must not mutate the resolver chain');
});
