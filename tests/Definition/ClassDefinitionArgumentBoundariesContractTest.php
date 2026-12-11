<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Definition\ClassDefinitionArgumentBoundariesContract;

use Componenta\DI\Definition\ClassDefinition;
use Componenta\DI\Definition\ReferenceDefinition;
use Componenta\DI\Exception\InvalidConfigurationException;
use Componenta\DI\Tests\Support\ContainerBuilder;
use PHPUnit\Framework\Assert;

final class ArgumentDiagnosticProduct
{
    public function __construct(public string $known = 'default') {}

    public function configure(string $known = 'default'): void
    {
        $this->known = $known;
    }
}

final class ArgumentDiagnosticEmpty {}

final readonly class NativeVariadicDefinitionProduct
{
    /** @var array<array-key,mixed> */
    public array $items;

    public function __construct(public string $prefix = 'default', mixed ...$items)
    {
        $this->items = $items;
    }
}

final class NativeOmissionDefinitionProduct
{
    /** @var list<array{int,list<mixed>,string,array<array-key,mixed>}> */
    public array $observed;

    public function __construct(string $prefix = 'default', mixed ...$items)
    {
        $this->observed = [[func_num_args(), func_get_args(), $prefix, $items]];
    }

    public function configure(string $prefix = 'default', mixed ...$items): void
    {
        $this->observed[] = [func_num_args(), func_get_args(), $prefix, $items];
    }
}

test('unknown definition arguments identify the complete constructor or method and argument keys', function (string $class, bool $configure, string $target): void {
    /** @var class-string $class */
    $params = ['unknown' => 'first', 7 => 'second'];
    $definition = $configure
        ? ClassDefinition::create($class)->call('configure', $params)
        : new ClassDefinition($class, $params);
    $container = (new ContainerBuilder())->addDefinition('product', $definition)->build();

    try {
        $container->make('product');
        \PHPUnit\Framework\Assert::fail('The unknown definition arguments must fail.');
    } catch (InvalidConfigurationException $exception) {
        expect($exception->getMessage())->toBe('Unknown ClassDefinition arguments for ' . $target . ': unknown, 7.')
            ->and($exception->getPrevious())->toBeNull();
    }
})->with([
    [ArgumentDiagnosticProduct::class, false, ArgumentDiagnosticProduct::class . '::__construct()'],
    [ArgumentDiagnosticProduct::class, true, ArgumentDiagnosticProduct::class . '::configure()'],
    [ArgumentDiagnosticEmpty::class, false, 'a class without a constructor'],
]);

test('definition variadics resolve configured references but keep runtime values literal', function (bool $positional): void {
    $service = new \stdClass();
    $runtimeValue = new ReferenceDefinition('not-a-resolvable-service');
    $configured = ['prefix' => 'prefix', 'configured' => new ReferenceDefinition('value')];
    $runtime = ['runtime' => $runtimeValue];
    if ($positional) {
        $configured[1] = new ReferenceDefinition('value');
        $runtime[1] = $runtimeValue;
    }
    $container = (new ContainerBuilder())
        ->addService('value', $service)
        ->addDefinition('product', new ClassDefinition(NativeVariadicDefinitionProduct::class, $configured))
        ->build();
    $entry = $container->make('product', $runtime);
    if (!$entry instanceof NativeVariadicDefinitionProduct) {
        throw new \LogicException('Expected the variadic definition product.');
    }

    expect($entry->prefix)->toBe('prefix')
        ->and($entry->items)->toBe($positional
            ? [0 => $runtimeValue, 'configured' => $service, 'runtime' => $runtimeValue]
            : ['configured' => $service, 'runtime' => $runtimeValue]);
})->with([false, true]);

test('positional definition variadics fill omitted defaults and retain named trailing arguments', function (): void {
    $container = (new ContainerBuilder())
        ->addDefinition('product', new ClassDefinition(NativeVariadicDefinitionProduct::class, [1 => 'first']))
        ->build();
    $entry = $container->make('product', [2 => 'second', 'tail' => 'third']);
    if (!$entry instanceof NativeVariadicDefinitionProduct) {
        throw new \LogicException('Expected the variadic definition product.');
    }

    expect($entry->prefix)->toBe('default')
        ->and($entry->items)->toBe(['first', 'second', 'tail' => 'third']);
});

test('definition variadics retain numeric positions across configured and runtime arguments', function (): void {
    $definition = ClassDefinition::create(NativeOmissionDefinitionProduct::class)
        ->constructor([4 => 'fourth', 3 => 'overridden', 'tag' => 'constructor'])
        ->call('configure', [3 => 'third', 1 => 'first', 'tag' => 'method']);
    $container = (new ContainerBuilder())->addDefinition('product', $definition)->build();

    $entry = $container->make('product', [1 => 'first', 3 => 'third']);
    Assert::assertInstanceOf(NativeOmissionDefinitionProduct::class, $entry);

    expect($entry->observed)->toBe([
        [4, ['default', 'first', 'third', 'fourth'], 'default', ['first', 'third', 'fourth', 'tag' => 'constructor']],
        [3, ['default', 'first', 'third'], 'default', ['first', 'third', 'tag' => 'method']],
    ]);
});

test('named definition variadics preserve native omission of fixed constructor and method arguments', function (bool $runtime): void {
    $container = (new ContainerBuilder())
        ->addDefinition('product', ClassDefinition::create(NativeOmissionDefinitionProduct::class)
            ->constructor(['tag' => 'constructor'])
            ->call('configure', ['tag' => 'method']))
        ->build();
    $entry = $container->make('product', $runtime ? ['tag' => 'runtime'] : []);
    if (!$entry instanceof NativeOmissionDefinitionProduct) {
        throw new \LogicException('Expected the native omission definition product.');
    }

    expect($entry->observed)->toBe([
        [0, [], 'default', ['tag' => $runtime ? 'runtime' : 'constructor']],
        [0, [], 'default', ['tag' => 'method']],
    ]);
})->with([false, true]);
