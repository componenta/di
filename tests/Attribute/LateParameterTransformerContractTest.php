<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Attribute\LateParameterTransformerContract;

use Attribute;
use Closure;
use Componenta\DI\Attribute\Composition\AttributeDefinition;
use Componenta\DI\Attribute\Composition\AttributePlan;
use Componenta\DI\Attribute\Composition\Capability\ValueProvider;
use Componenta\DI\Attribute\Composition\Capability\ValueTransformer;
use Componenta\DI\Container;
use Componenta\DI\Resolver\Attribute\AttributeHandlerInterface;
use Componenta\DI\Resolver\Attribute\ParameterAttributeHandlerInterface;
use Componenta\DI\Resolver\Entry\ObjectCreationContext;
use Componenta\DI\Resolver\Parameter\ParameterAttributeValue;
use Componenta\DI\Resolver\Parameter\ParameterResolutionContext;
use Componenta\DI\Resolver\Target\ParameterTarget;
use Componenta\DI\Tests\Support\ContainerBuilder;
use LogicException;
use ReflectionProperty;
use Reflector;

#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
class AppendValue
{
    public function __construct(public string $suffix) {}
}

#[Attribute(Attribute::TARGET_PARAMETER | Attribute::IS_REPEATABLE)]
final class OrderedAppendValue extends AppendValue
{
    /** @var list<string> */
    public static array $materialized = [];

    public function __construct(string $suffix, ?string $alias = null)
    {
        parent::__construct($suffix);
        self::$materialized[] = $suffix;
        if ($alias !== null && !class_exists($alias, false)) {
            class_alias(self::class, $alias, false);
        }
    }
}

final class AppendValueHandler implements AttributeHandlerInterface, ParameterAttributeHandlerInterface
{
    /** @var list<string> */
    public array $suffixes = [];

    /** @param Closure():void|null $load */
    public function __construct(private ?Closure $load = null) {}

    public function resolveParameter(
        object $attribute,
        ParameterTarget $target,
        ParameterResolutionContext $context,
        AttributePlan $plan,
        ParameterAttributeValue $value,
    ): ParameterAttributeValue {
        if (!$attribute instanceof AppendValue || !is_string($value->value)) {
            throw new LogicException('Expected a string transformer input.');
        }
        return ParameterAttributeValue::resolved($this->transform($attribute, $value->value));
    }

    public function handle(object $attribute, Reflector $target, ObjectCreationContext $context): void
    {
        if (!$target instanceof ReflectionProperty || !$attribute instanceof AppendValue) {
            throw new LogicException('Expected a property transformer.');
        }
        $value = $context->readProperty($target);
        if (!is_string($value)) {
            throw new LogicException('Expected a string property.');
        }
        $context->writeProperty($target, $this->transform($attribute, $value));
    }
    private function transform(AppendValue $attribute, string $value): string
    {
        $this->suffixes[] = $attribute->suffix;
        $this->load?->__invoke();
        $this->load = null;
        return $value . $attribute->suffix;
    }
}

#[Attribute(Attribute::TARGET_CLASS)]
final class TransformerBootstrapExtension {}

abstract class TransformedValueState
{
    public string $value;
}

it('applies transformers loaded by the current source without replaying completed handlers', function (string $kind, bool $preloaded, bool $bootstrap = false, bool $loadDuringTransformer = false): void {
    $suffix = bin2hex(random_bytes(5));
    $attribute = 'LateAppend_' . $suffix;
    $target = 'TransformedValue_' . $suffix;
    $attributes = sprintf('#[\Componenta\DI\Attribute\EntryId("value"), AppendValue(":known"), %s(":late")]', $attribute);
    $declaration = match ($kind) {
        'property' => $attributes . ' public string $value;',
        'constructor' => 'public function __construct(' . $attributes . ' string $value) { $this->value = $value; }',
        'callable' => 'public static function read(' . $attributes . ' string $value): string { return $value; }',
        default => throw new LogicException('Unknown target kind.'),
    };
    eval(sprintf('namespace %s; final class %s extends TransformedValueState { %s }', __NAMESPACE__, $target, $declaration));
    $class = __NAMESPACE__ . '\\' . $target;
    if (!class_exists($class)) {
        throw new LogicException('Expected the transformer fixture class.');
    }
    $load = static function () use ($attribute): void {
        eval(sprintf('namespace %s; #[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY)] final class %s extends AppendValue {}', __NAMESPACE__, $attribute));
    };
    if ($preloaded) {
        $load();
    }
    $sources = 0;
    $handler = new AppendValueHandler($loadDuringTransformer ? $load : null);
    $builder = (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(AppendValue::class, $handler, [ValueTransformer::class], after: [ValueProvider::class]))
        ->addFactory('value', static function () use ($preloaded, $load, $loadDuringTransformer, &$sources): string {
            ++$sources;
            if (!$preloaded && !$loadDuringTransformer) {
                $load();
            }
            return 'source';
        });

    $results = [];
    $resolve = static function (Container $container) use ($kind, $class): mixed {
        $result = $kind === 'callable' ? $container->call([$class, 'read']) : $container->make($class);
        return $result instanceof TransformedValueState ? $result->value : $result;
    };
    if ($bootstrap) {
        $builder->addAttributeDefinition(static function (Container $container) use ($resolve, &$results): AttributeDefinition {
            $results[] = $resolve($container);
            return new AttributeDefinition(TransformerBootstrapExtension::class);
        });
    }
    $container = $builder->build();
    if ($bootstrap) {
        expect($results)->toBe(['source:known:late'])
            ->and($handler->suffixes)->toBe([':known', ':late']);
    }
    for ($i = count($results); $i < 2; ++$i) {
        $results[] = $resolve($container);
        expect($handler->suffixes)->toBe($i === 0 ? [':known', ':late'] : [':known', ':late', ':known', ':late']);
    }
    expect($results)->toBe(['source:known:late', 'source:known:late'])->and($sources)->toBe(1);
})->with([
    'constructor late' => ['constructor', false],
    'constructor preloaded' => ['constructor', true],
    'callable late' => ['callable', false],
    'callable preloaded' => ['callable', true],
    'property late' => ['property', false],
    'property preloaded' => ['property', true],
    'bootstrap constructor' => ['constructor', false, true],
    'bootstrap callable' => ['callable', false, true],
    'loaded by constructor transformer' => ['constructor', false, false, true],
    'loaded by callable transformer' => ['callable', false, false, true],
]);

test('late parameter transformers materialize in the recomposed order', function (bool $duringConstruction): void {
    $middle = 'InsertedAppend_' . bin2hex(random_bytes(5));
    $alias = __NAMESPACE__ . '\\' . $middle;
    $read = eval(sprintf(
        <<<'PHP'
        namespace %s;
        return static fn(
            #[OrderedAppendValue(":start"%s), %s(":middle"), OrderedAppendValue(":finish")] string $value,
        ): string => $value;
        PHP,
        __NAMESPACE__,
        $duringConstruction ? ', ' . var_export($alias, true) : '',
        $middle,
    ));
    if (!$read instanceof Closure) {
        throw new LogicException('Expected the transformer fixture callable.');
    }

    $load = $duringConstruction ? null : static function () use ($alias): void {
        class_alias(OrderedAppendValue::class, $alias, false);
    };
    $container = (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(AppendValue::class, new AppendValueHandler($load), [ValueTransformer::class]))
        ->build();

    OrderedAppendValue::$materialized = [];
    expect($container->call($read, ['value' => 'input']))->toBe('input:start:middle:finish')
        ->and(OrderedAppendValue::$materialized)->toBe([':start', ':middle', ':finish']);
})->with(['attribute constructor' => true, 'transformer handler' => false]);

final class MappedTransformerEvents
{
    /** @var list<string> */
    public static array $calls = [];
}

it('rechecks mapped input provenance when the current transformer loads a source attribute', function (): void {
    $suffix = bin2hex(random_bytes(5));
    $attribute = 'LateMappedSource_' . $suffix;
    $target = 'LateMappedTarget_' . $suffix;
    $function = 'readLateMapped_' . $suffix;
    eval(sprintf(
        <<<'PHP'
        namespace %s;
        final class %s extends TransformedValueState {
            public function __construct(#[AppendValue(":known"), %s(":late")] string $value) {
                MappedTransformerEvents::$calls[] = 'constructor';
                $this->value = $value;
            }
        }
        function %s(#[\Componenta\DI\Attribute\MapRequestPayload] %s $dto): string {
            MappedTransformerEvents::$calls[] = 'body';
            return $dto->value;
        }
        PHP,
        __NAMESPACE__,
        $target,
        $attribute,
        $function,
        $target,
    ));
    $load = static function () use ($attribute): void {
        eval(sprintf('namespace %s; #[\Attribute(\Attribute::TARGET_PARAMETER)] final class %s extends AppendValue implements \Componenta\DI\Resolver\Parameter\ParameterSourceAttributeInterface {}', __NAMESPACE__, $attribute));
    };
    $container = (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(AppendValue::class, new AppendValueHandler($load), [ValueTransformer::class]))
        ->build();
    $params = [
        \Psr\Http\Message\ServerRequestInterface::class => new \Nyholm\Psr7\ServerRequest('POST', '/')
            ->withParsedBody(['value' => 'payload']),
    ];

    MappedTransformerEvents::$calls = [];
    try {
        $container->call(__NAMESPACE__ . '\\' . $function, $params);
        \PHPUnit\Framework\Assert::fail('Expected the declared DTO source to reject mapped input.');
    } catch (\Componenta\DI\Exception\RequestParameterSourceConflictException $failure) {
        expect($failure->dtoClass)->toBe(__NAMESPACE__ . '\\' . $target)
            ->and($failure->key)->toBe('value')
            ->and($failure->source)->toBe(__NAMESPACE__ . '\\' . $attribute)
            ->and($failure->parameter)->toBe('value')
            ->and($failure->getMessage())->toContain('value');
    }
    expect(MappedTransformerEvents::$calls)->toBe([]);
});
