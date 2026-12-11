<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Attribute\AttributeCallbackInvocationContract;

use Attribute;
use Closure;
use Componenta\DI\Attribute\Composition\AttributeCompositionRuleInterface;
use Componenta\DI\Attribute\Composition\AttributeDefinition;
use Componenta\DI\Attribute\Composition\AttributePlan;
use Componenta\DI\Attribute\Composition\AttributeSet;
use Componenta\DI\Attribute\Composition\AttributeUsage;
use Componenta\DI\Attribute\Composition\Capability\ValueTransformer;
use Componenta\DI\Attribute\EntryId;
use Componenta\DI\CallableInvokerInterface;
use Componenta\DI\Exception\AttributeCompositionException;
use Componenta\DI\Exception\InvalidConfigurationException;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\Internal\AttributeCallbackInvoker;
use Componenta\DI\PreparedCallable;
use Componenta\DI\Resolver\Attribute\ParameterAttributeHandlerInterface;
use Componenta\DI\Resolver\Parameter\ParameterAttributeValue;
use Componenta\DI\Resolver\Parameter\ParameterResolutionContext;
use Componenta\DI\Resolver\Parameter\ParameterResolverInterface;
use Componenta\DI\Resolver\Target\ParameterTarget;
use Componenta\DI\Tests\Support\ContainerBuilder;
use SensitiveParameter;
use WeakReference;

#[Attribute(Attribute::TARGET_PARAMETER)]
class ReservedMetadata {}

final class NoOpRule implements AttributeCompositionRuleInterface
{
    public function validate(AttributeUsage $attribute, AttributeSet $set): void {}
}

final readonly class Dependency
{
    public function __construct(public string $value = 'injected') {}
}

interface Unbound {}

final class SuffixStateResolver implements ParameterResolverInterface
{
    /** @var list<int> */
    public array $classified = [];

    public function supports(ParameterTarget $target): bool
    {
        if ($target->name === 'semantic') {
            throw new \LogicException('The semantic argument must never be classified.');
        }
        $this->classified[] = $target->position;
        return $target->name === 'suffixState';
    }

    public function resolveParameter(ParameterTarget $target, ParameterResolutionContext $context): array
    {
        return [$target->position, $context->resolved[0]];
    }
}

final class ObservedInvoker implements CallableInvokerInterface
{
    public int $calls = 0;
    public bool $prepared = false;
    /** @var array<string|int,mixed> */
    public array $arguments = [];

    public function __construct(private readonly CallableInvokerInterface $next) {}

    public function call(mixed $callable, array $params = []): mixed
    {
        ++$this->calls;
        $this->prepared = $callable instanceof PreparedCallable;
        $this->arguments = $params;
        return $this->next->call($callable, $params);
    }
}

test('semantic callback input bypasses resolver classification and remains visible to its suffix', function (): void {
    $probe = new SuffixStateResolver();
    [$container, $runtime] = (new ContainerBuilder())
        ->addParameterResolver($probe, 2000)
        ->assemble();
    $callbacks = new AttributeCallbackInvoker($runtime->parameters, $container);
    $callback = static fn(int $semantic = 99, int $suffixState = 0): array => [$semantic, $suffixState];

    expect($callbacks->invoke($callback, 7, [0 => 80, 'semantic' => 90]))->toBe([7, 7])
        ->and($callbacks->invoke($callback, 8))->toBe([8, 8])
        ->and($probe->classified)->not->toContain(0);
});

test('semantic callbacks resolve full suffix signatures and current services', function (): void {
    [$container, $runtime] = (new ContainerBuilder())
        ->addService('callback.dependency', new Dependency('first'))
        ->assemble();
    $callbacks = new AttributeCallbackInvoker($runtime->parameters, $container);
    $callback = static fn(
        array $whole,
        #[EntryId('callback.dependency')] Dependency $dependency,
        Dependency $autowired,
        ?Unbound $nullable,
        string $label = 'default',
        int ...$tail,
    ): array => [$whole, $dependency->value, $autowired->value, $nullable, $label, $tail];

    expect($callbacks->invoke($callback, ['key' => 1], ['tail' => [2, 'named' => 3]]))
        ->toBe([['key' => 1], 'first', 'injected', null, 'default', [2, 'named' => 3]]);
    $container->set('callback.dependency', new Dependency('second'));
    expect($callbacks->invoke($callback, [], [4 => 'position', 5 => 4]))
        ->toBe([[], 'second', 'injected', null, 'position', [4]]);
});

test('empty callbacks receive zero native arguments through one prepared decorator call', function (): void {
    [$container, $runtime] = (new ContainerBuilder())->assemble();
    $observed = new ObservedInvoker($container);
    $callbacks = new AttributeCallbackInvoker($runtime->parameters, $observed);

    expect($callbacks->invoke(static fn(): int => func_num_args(), ['whole' => 'value'], ['unused' => 42]))->toBe(0)
        ->and($observed->calls)->toBe(1)
        ->and($observed->prepared)->toBeTrue()
        ->and($observed->arguments)->toBe([]);
});

test('semantic callbacks preserve native omitted defaults and a single prepared invocation', function (): void {
    [$container, $runtime] = (new ContainerBuilder())->assemble();
    $observed = new ObservedInvoker($container);
    $callbacks = new AttributeCallbackInvoker($runtime->parameters, $observed);

    expect($callbacks->invoke(array_keys(...), ['nil' => null, 'one' => 1]))->toBe(['nil', 'one'])
        ->and($observed->calls)->toBe(1)
        ->and($observed->prepared)->toBeTrue()
        ->and($observed->arguments)->toBe([['nil' => null, 'one' => 1]])
        ->and(fn() => $callbacks->invoke(array_keys(...), ['nil' => null, 'one' => 1], ['strict' => true]))
        ->toThrow(\ArgumentCountError::class)
        ->and($observed->arguments)->toBe([['nil' => null, 'one' => 1], 'strict' => true]);
});

test('semantic callbacks allow ordinary metadata and optional nullable first arguments', function (): void {
    [$container, $runtime] = (new ContainerBuilder())->assemble();
    $callbacks = new AttributeCallbackInvoker($runtime->parameters, $container);

    expect($callbacks->invoke(static fn(#[SensitiveParameter] ?string $value = 'default'): ?string => $value, null))->toBeNull()
        ->and($callbacks->invoke(static fn(?string $arbitrary = 'default'): ?string => $arbitrary, 'actual'))->toBe('actual');
});

test('semantic callback first arguments reject incompatible types', function (): void {
    [$container, $runtime] = (new ContainerBuilder())->assemble();
    $callbacks = new AttributeCallbackInvoker($runtime->parameters, $container);

    try {
        $callbacks->invoke(static fn(int $semantic): int => $semantic, '7');
        \PHPUnit\Framework\Assert::fail('The incompatible semantic argument must be rejected.');
    } catch (ResolutionException $exception) {
        expect($exception->getMessage())->toContain('$semantic')
            ->and($exception->parameterName)->toBe('semantic')
            ->and($exception->parameterPosition)->toBe(0)
            ->and($exception->parameterType)->toBe('int')
            ->and($exception->resolvedParameterTypes)->toBe([0 => 'string']);
    }
});

test('semantic callbacks reject unsupported first parameter ABI', function (Closure $callback): void {
    [$container, $runtime] = (new ContainerBuilder())->assemble();
    $callbacks = new AttributeCallbackInvoker($runtime->parameters, $container);

    expect(fn() => $callbacks->invoke($callback, 7))->toThrow(InvalidConfigurationException::class);
})->with([
    'reference' => [static function (int &$value): int {
        return $value;
    }],
    'variadic' => [static fn(int ...$values): array => $values],
]);

test('semantic callbacks reject registered first parameter DI metadata', function (Closure $callback): void {
    [$container, $runtime] = (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(ReservedMetadata::class))
        ->assemble();
    $callbacks = new AttributeCallbackInvoker($runtime->parameters, $container);

    expect(fn() => $callbacks->invoke($callback, 'actual'))->toThrow(InvalidConfigurationException::class);
})->with([
    'source' => [static fn(#[EntryId('never-resolved')] string $value): string => $value],
    'metadata only' => [static fn(#[ReservedMetadata] string $value): string => $value],
]);

test('semantic callbacks preserve target failures and release invocation values and closures', function (): void {
    [$container, $runtime] = (new ContainerBuilder())->assemble();
    $callbacks = new AttributeCallbackInvoker($runtime->parameters, $container);
    $value = new \stdClass();
    $capture = new \stdClass();
    $callback = static fn(object $semantic, Dependency $dependency): array => [$semantic, $capture, $dependency->value];
    $references = array_map(WeakReference::create(...), [$value, $capture, $callback]);

    expect($callbacks->invoke($callback, $value))->toBe([$value, $capture, 'injected']);
    unset($value, $capture, $callback);
    gc_collect_cycles();
    foreach ($references as $reference) {
        expect($reference->get())->toBeNull();
    }

    $cause = new \DomainException('Callback failed.');
    try {
        $callbacks->invoke(static function (mixed $value) use ($cause): never {
            throw $cause;
        }, null);
        \PHPUnit\Framework\Assert::fail('The original callback failure must propagate.');
    } catch (\DomainException $actual) {
        expect($actual)->toBe($cause);
    }
});

#[Attribute(Attribute::TARGET_PARAMETER)]
class CompletedTransformer {}

#[Attribute(Attribute::TARGET_PARAMETER)]
class LateTransformer {}

final class CountedTransformer implements ParameterAttributeHandlerInterface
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
        return ParameterAttributeValue::resolved('transformed');
    }
}

final class InvocationLog
{
    public static int $calls = 0;
}

final class LoadingDependency {}

test('late DI metadata on the reserved callback argument rejects completed suffix work without replay', function (bool $customRule): void {
    $attribute = 'ReservedAfterSuffix_' . bin2hex(random_bytes(5));
    $counter = new CountedTransformer();
    [$container, $runtime] = (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(ReservedMetadata::class, rules: $customRule ? [new NoOpRule()] : []))
        ->addAttributeDefinition(new AttributeDefinition(CompletedTransformer::class, $counter, [ValueTransformer::class]))
        ->addFactory(LoadingDependency::class, static function () use ($attribute): LoadingDependency {
            eval(sprintf('namespace %s; #[\\Attribute(\\Attribute::TARGET_PARAMETER)] final class %s extends ReservedMetadata {}', __NAMESPACE__, $attribute));
            return new LoadingDependency();
        })
        ->assemble();
    $callback = eval(sprintf(
        'namespace %s; return static function (#[%s] object $semantic, #[CompletedTransformer] string $value, LoadingDependency $dependency): void { ++InvocationLog::$calls; };',
        __NAMESPACE__,
        $attribute,
    ));
    if (!$callback instanceof Closure) {
        throw new \LogicException('Expected the late-metadata callback fixture.');
    }
    $callbacks = new AttributeCallbackInvoker($runtime->parameters, $container);
    InvocationLog::$calls = 0;

    expect(fn() => $callbacks->invoke($callback, new \stdClass()))
        ->toThrow(AttributeCompositionException::class)
        ->and($counter->calls)->toBe(1)
        ->and(InvocationLog::$calls)->toBe(0);
})->with(['late metadata has no rule' => false, 'rule on late metadata' => true]);

test('reserved-target discovery cannot change an already completed callback suffix silently', function (bool $customRule): void {
    $id = bin2hex(random_bytes(5));
    $first = 'NeutralFirst_' . $id;
    $last = 'LateSuffix_' . $id;
    $counter = new CountedTransformer();
    $late = new CountedTransformer();
    $armed = false;
    [$container, $runtime] = (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(CompletedTransformer::class, $counter, [ValueTransformer::class], rules: $customRule ? [new NoOpRule()] : []))
        ->addAttributeDefinition(new AttributeDefinition(LateTransformer::class, $late, [ValueTransformer::class]))
        ->addFactory(LoadingDependency::class, static function () use (&$armed): LoadingDependency {
            $armed = true;
            return new LoadingDependency();
        })
        ->assemble();
    $callback = eval(sprintf(
        'namespace %s; return static function (#[%s] object $semantic, #[CompletedTransformer, %s] string $value, LoadingDependency $trigger): void { ++InvocationLog::$calls; };',
        __NAMESPACE__,
        $first,
        $last,
    ));
    if (!$callback instanceof Closure) {
        throw new \LogicException('Expected the completion-order callback fixture.');
    }
    $autoload = static function (string $class) use ($first, $last, &$armed): void {
        if ($class === __NAMESPACE__ . '\\' . $first && $armed) {
            eval(sprintf(
                'namespace %s; #[\\Attribute(\\Attribute::TARGET_PARAMETER)] final class %s {} #[\\Attribute(\\Attribute::TARGET_PARAMETER)] final class %s extends LateTransformer {}',
                __NAMESPACE__,
                $first,
                $last,
            ));
        }
    };
    spl_autoload_register($autoload);
    $callbacks = new AttributeCallbackInvoker($runtime->parameters, $container);
    InvocationLog::$calls = 0;

    try {
        expect(fn() => $callbacks->invoke($callback, new \stdClass()))
            ->toThrow(AttributeCompositionException::class)
            ->and($counter->calls)->toBe(1)
            ->and($late->calls)->toBe(0)
            ->and(InvocationLog::$calls)->toBe(0);
    } finally {
        spl_autoload_unregister($autoload);
    }
})->with(['completed transformer has no rule' => false, 'rule on completed transformer' => true]);

test('reserved-only callback calls retain boundary order, native arguments and no invocation values', function (): void {
    $probe = new SuffixStateResolver();
    [$container, $runtime] = (new ContainerBuilder())
        ->addParameterResolver($probe, 2000)
        ->assemble();
    $observed = new ObservedInvoker($container);
    $callbacks = new AttributeCallbackInvoker($runtime->parameters, $observed);
    $events = [];
    $value = new \stdClass();
    $capture = new \stdClass();
    $callback = static function (object $semantic) use (&$events, $capture): object {
        $events[] = $capture;
        return $semantic;
    };
    $boundary = static function () use (&$events): void {
        $events[] = 'boundary';
    };
    $references = array_map(WeakReference::create(...), [$value, $capture, $callback]);

    foreach ([[], [], ['unused' => 7], []] as $provided) {
        $events = [];
        expect($callbacks->invoke($callback, $value, $provided, beforeInvocation: $boundary))->toBe($value)
            ->and($events)->toBe(['boundary', 'boundary', $capture])
            ->and($observed->arguments)->toBe([$value])
            ->and($observed->prepared)->toBeTrue()
            ->and($probe->classified)->not->toContain(0);
    }

    $events = [];
    $failure = new \DomainException('Boundary failed.');
    try {
        $callbacks->invoke($callback, $value, beforeInvocation: static function () use ($failure): never {
            throw $failure;
        });
        \PHPUnit\Framework\Assert::fail('A rejected boundary must not dispatch the callback.');
    } catch (\DomainException $actual) {
        expect($actual)->toBe($failure)
            ->and($observed->calls)->toBe(4)
            ->and($events)->toBe([]);
    }

    $events = [];
    $observed->arguments = [];
    unset($value, $capture, $callback);
    gc_collect_cycles();
    foreach ($references as $reference) {
        expect($reference->get())->toBeNull();
    }
});

test('warm reserved-only calls revalidate metadata discovered between invocations', function (): void {
    $name = 'LateReservedOnly_' . bin2hex(random_bytes(5));
    [$container, $runtime] = (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(ReservedMetadata::class))
        ->assemble();
    $observed = new ObservedInvoker($container);
    $callbacks = new AttributeCallbackInvoker($runtime->parameters, $observed);
    $callback = eval(sprintf(
        'namespace %s; return static function (#[%s] string $semantic): string { return $semantic; };',
        __NAMESPACE__,
        $name,
    ));
    if (!$callback instanceof Closure) {
        throw new \LogicException('Expected the reserved-only metadata fixture.');
    }

    expect($callbacks->invoke($callback, 'first'))->toBe('first')
        ->and($callbacks->invoke($callback, 'second'))->toBe('second');

    eval(sprintf('namespace %s; #[\\Attribute(\\Attribute::TARGET_PARAMETER)] final class %s extends ReservedMetadata {}', __NAMESPACE__, $name));
    expect(fn() => $callbacks->invoke($callback, 'rejected'))->toThrow(InvalidConfigurationException::class, 'must not declare DI attributes')
        ->and($observed->calls)->toBe(2);
});
