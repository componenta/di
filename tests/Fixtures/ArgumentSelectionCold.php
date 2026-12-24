<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Fixtures\ArgumentSelectionCold;

use Componenta\DI\Attribute\Composition\AttributeDefinitionRegistry;
use Componenta\DI\Attribute\Composition\AttributePlanBuilder;
use Componenta\DI\CallableExecutor;
use Componenta\DI\CallableResolverInterface;
use Componenta\DI\Object\ObjectPipeline;
use Componenta\DI\ProxyFactory;
use Componenta\DI\Resolver\Attribute\AttributeProcessor;
use Componenta\DI\Resolver\Entry\InstanceCreator;
use Componenta\DI\Resolver\Entry\ReflectionResolver;
use Componenta\DI\Resolver\Parameter\ArrayResolver;
use Componenta\DI\Resolver\Parameter\ParametersResolver;
use Componenta\DI\Tests\Fixtures\ColdCallableInput;
use Componenta\DI\Tests\Fixtures\ColdConstructorInput;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Componenta\DI\Tests\Support\SubprocessAutoload;
use LogicException;
use ReflectionClass;
use ReflectionMethod;

require_once dirname(__DIR__) . '/Support/SubprocessAutoload.php';
SubprocessAutoload::load($argv[1] ?? throw new LogicException('Expected an autoloader.'));

final readonly class Product
{
    public function __construct(#[ColdConstructorInput] public string $label) {}

    public static function create(#[ColdCallableInput] string $label): self
    {
        return new self($label);
    }
}

$entry = __NAMESPACE__ . '\\Pending';
$operation = $argv[3] ?? throw new LogicException('Expected an argument resolution operation.');
if (in_array($operation, ['resolve', 'resolveTargets', 'executor', 'create', 'reflection', 'instance', 'initialize'], true)) {
    $plans = new AttributePlanBuilder(new AttributeDefinitionRegistry());
    $resolver = new ParametersResolver($plans);
    $resolver->add(new ArrayResolver());
    $resolver->seal();
    if ($operation === 'instance' || $operation === 'initialize') {
        $creator = new InstanceCreator($resolver);
        $class = new ReflectionClass(Product::class);
        $invoke = $operation === 'instance'
            ? static fn(array $arguments): object => $creator->create($class, $arguments)
            : static function (array $arguments) use ($class, $creator): object {
                $entry = $class->newInstanceWithoutConstructor();
                $creator->initialize($entry, $class, $arguments);
                return $entry;
            };
    } elseif ($operation === 'create' || $operation === 'reflection') {
        $pipeline = new ObjectPipeline(new AttributeProcessor($plans), $resolver, new ProxyFactory());
        if ($operation === 'reflection') {
            $fallback = new ReflectionResolver($pipeline);
            $invoke = static fn(array $arguments): object => $fallback->resolve($entry, $arguments);
        } else {
            $invoke = static fn(array $arguments): object => $pipeline->create(Product::class, $arguments);
        }
    } elseif ($operation === 'executor') {
        $executor = new CallableExecutor(new class () implements CallableResolverInterface {
            public function resolve(mixed $callable): callable
            {
                return match ($callable) {
                    'product' => Product::create(...),
                    default => throw new LogicException('Unknown callable.'),
                };
            }
        }, $resolver);
        $invoke = static fn(array $arguments): mixed => $executor->call('product', $arguments);
    } else {
        $parameters = new ReflectionMethod(Product::class, 'create')->getParameters();
        if ($operation === 'resolveTargets') {
            $targets = $resolver->targets($parameters);
            $invoke = static fn(array $arguments): array => $resolver->resolveTargets($targets, $arguments);
        } else {
            $invoke = static fn(array $arguments): array => $resolver->resolve($parameters, $arguments);
        }
    }
} else {
    $container = (new ContainerBuilder())->build();
    if ($operation === 'make') {
        $invoke = static fn(array $arguments): object => $container->make($entry, $arguments);
    } else {
        $selected = match ($operation) {
            'call' => $container->resolve([Product::class, 'create']),
            'closure' => Product::create(...),
            default => throw new LogicException('Unknown argument resolution operation.'),
        };
        $invoke = static fn(array $arguments): mixed => $container->call($selected, $arguments);
    }
}
$label = 'selected';
$arguments = ['label' => &$label];
$loader = static function (string $class) use (&$label, $entry): void {
    $label = 'rebound';
    if ($class === $entry) {
        class_alias(Product::class, $entry);
    } elseif ($class === ColdCallableInput::class) {
        require_once __DIR__ . '/ColdCallableInput.php';
    } elseif ($class === ColdConstructorInput::class) {
        require_once __DIR__ . '/ColdConstructorInput.php';
    }
};
spl_autoload_register($loader, prepend: true);
try {
    $first = $invoke($arguments);
} finally {
    spl_autoload_unregister($loader);
}
$changed = $label;
$label = 'next';
$second = $invoke($arguments);
if ($first instanceof Product && $second instanceof Product) {
    echo json_encode([$first->label, $changed, $second->label], JSON_THROW_ON_ERROR);
} elseif (is_array($first) && is_array($second)) {
    echo json_encode([$first, $changed, $second], JSON_THROW_ON_ERROR);
} else {
    throw new LogicException('Expected products or resolved argument lists.');
}
