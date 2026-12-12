<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Parameter\ParameterTargetContract;

use Attribute;
use Componenta\DI\Resolver\Target\ParameterTarget;
use ReflectionParameter;

#[Attribute(Attribute::TARGET_PARAMETER | Attribute::IS_REPEATABLE)]
class TargetLabel
{
    public function __construct(public readonly string $label) {}
}

#[Attribute(Attribute::TARGET_PARAMETER | Attribute::IS_REPEATABLE)]
final class SpecializedTargetLabel extends TargetLabel {}

#[Attribute(Attribute::TARGET_PARAMETER)]
final class OtherTargetLabel {}

final class TargetMetadataExample
{
    public function read(
        int $count,
        #[OtherTargetLabel, SpecializedTargetLabel('first'), SpecializedTargetLabel('second')]
        string $label = 'default',
    ): void {}
}

test('parameter extensions can find inherited attributes and receive the first matching instance', function (): void {
    $reflection = new ReflectionParameter([TargetMetadataExample::class, 'read'], 'label');
    $target = new ParameterTarget($reflection);

    expect($target->hasAttribute(SpecializedTargetLabel::class))->toBeTrue()
        ->and($target->hasAttribute(TargetLabel::class))->toBeTrue()
        ->and($target->attributeClasses)->toBe([OtherTargetLabel::class, SpecializedTargetLabel::class])
        ->and($target->firstAttribute(TargetLabel::class))->toBeInstanceOf(SpecializedTargetLabel::class)
        ->and($target->firstAttribute(TargetLabel::class)?->label)->toBe('first')
        ->and($target->firstAttribute(SpecializedTargetLabel::class)?->label)->toBe('first')
        ->and($target->name)->toBe('label')
        ->and($target->position)->toBe(1)
        ->and($target->hasDefault)->toBeTrue()
        ->and($target->allowsNull)->toBeFalse()
        ->and($target->declaringContext)->toBe(TargetMetadataExample::class . '::read()')
        ->and($target->reflection->getName())->toBe($reflection->getName())
        ->and($target->reflection->getDefaultValue())->toBe('default');
});

test('missing attributes remain absent even when a different attribute is present', function (): void {
    $target = new ParameterTarget(new ReflectionParameter(
        static fn(#[OtherTargetLabel] string $value): string => $value,
        0,
    ));

    expect($target->hasAttribute(TargetLabel::class))->toBeFalse()
        ->and($target->firstAttribute(TargetLabel::class))->toBeNull()
        ->and($target->declaringContext)->toBe('Closure')
        ->and($target->firstAttribute(OtherTargetLabel::class))->toBeInstanceOf(OtherTargetLabel::class);
});

interface WideTargetLeft {}
interface WideTargetRight {}

class WideTargetParent {}

final class WideTarget extends WideTargetParent
{
    public function read(
        self $self,
        ?parent $parent,
        WideTargetLeft|WideTargetRight $union,
        WideTargetLeft&WideTargetRight $intersection,
        int $scalar,
        mixed $anything,
    ): void {}
}

test('native wide parameter targets preserve scoped class and composite type metadata', function (): void {
    $method = new \ReflectionMethod(WideTarget::class, 'read');
    $targets = array_map(static fn(ReflectionParameter $parameter): ParameterTarget => new ParameterTarget($parameter), $method->getParameters());
    expect($targets[0]->typeNames)->toBe([WideTarget::class])
        ->and($targets[0]->className)->toBe(WideTarget::class)
        ->and($targets[1]->typeNames)->toBe([WideTargetParent::class])
        ->and($targets[1]->className)->toBe(WideTargetParent::class)
        ->and($targets[1]->allowsNull)->toBeTrue()
        ->and($targets[2]->typeNames)->toBe([WideTargetLeft::class, WideTargetRight::class])
        ->and($targets[2]->className)->toBeNull()
        ->and($targets[3]->typeNames)->toBe([WideTargetLeft::class, WideTargetRight::class])
        ->and($targets[3]->className)->toBeNull()
        ->and($targets[4]->typeNames)->toBe([])
        ->and($targets[4]->className)->toBeNull()
        ->and($targets[5]->className)->toBeNull();
    foreach ($targets as $target) {
        expect($target->declaringContext)->toBe(WideTarget::class . '::read()')
            ->and($target->reflection->getPosition())->toBe($target->position);
    }
});

test('prepared named class acceptance matches contextual native type inspection', function (): void {
    $method = new \ReflectionMethod(WideTarget::class, 'read');
    $both = new class () implements WideTargetLeft, WideTargetRight {};
    $left = new class () implements WideTargetLeft {};
    $right = new class () implements WideTargetRight {};
    $values = [
        'null' => null,
        'false' => false,
        'true' => true,
        'integer' => 1,
        'float' => 1.5,
        'string' => '',
        'array' => [],
        'unrelated' => new \stdClass(),
        'parent' => new WideTargetParent(),
        'self' => new WideTarget(),
        'both' => $both,
        'left' => $left,
        'right' => $right,
    ];
    $declarations = [
        ...$method->getParameters(),
        new ReflectionParameter(static fn(WideTargetLeft $value): object => $value, 0),
        new ReflectionParameter(static fn(?WideTargetLeft $value): ?object => $value, 0),
    ];
    $accepted = [
        ['self'], // self
        ['null', 'parent', 'self'], // ?parent
        ['both', 'left', 'right'], // union
        ['both'], // intersection
        ['integer'], // int
        array_keys($values), // mixed
        ['both', 'left'], // interface
        ['null', 'both', 'left'], // nullable interface
    ];

    foreach ($declarations as $index => $parameter) {
        $target = new ParameterTarget($parameter);
        $native = $target->reflection;
        foreach ($values as $label => $value) {
            $expected = in_array($label, $accepted[$index], true);
            expect($target->accepts($value))->toBe($expected)
                ->and(\Componenta\DI\Resolver\TypeHints::matches(
                    $native->getType(),
                    $value,
                    $native->getDeclaringClass(),
                ))->toBe($expected);
        }
    }
});

test('prepared class acceptance observes late aliases without loading or caching misses', function (): void {
    $name = 'LateTargetClass_' . bin2hex(random_bytes(5));
    $alias = __NAMESPACE__ . '\\' . $name;
    $callback = eval(sprintf('namespace %s; return static fn(?%s $value): mixed => $value;', __NAMESPACE__, $name));
    if (!$callback instanceof \Closure) {
        throw new \LogicException('Expected a late named type fixture.');
    }
    $target = new ParameterTarget(new ReflectionParameter($callback, 0));
    $value = new WideTarget();
    $loads = 0;
    $loader = static function (string $class) use ($alias, &$loads): void {
        if ($class === $alias) {
            ++$loads;
        }
    };
    spl_autoload_register($loader);
    try {
        expect($target->accepts($value))->toBeFalse()
            ->and($target->accepts(null))->toBeTrue()
            ->and($loads)->toBe(0);

        class_alias(WideTarget::class, $alias, false);
        expect($target->accepts($value))->toBeTrue()
            ->and($target->accepts(new WideTargetParent()))->toBeFalse()
            ->and($target->accepts(null))->toBeTrue()
            ->and($loads)->toBe(0);
    } finally {
        spl_autoload_unregister($loader);
    }
});

test('prepared builtin checks preserve strict native types and integer to float widening', function (\Closure $callback): void {
    $parameter = new ReflectionParameter($callback, 0);
    $target = new ParameterTarget($parameter);
    $resource = fopen('php://memory', 'r');
    if ($resource === false) {
        throw new \LogicException('Expected a resource fixture.');
    }

    try {
        foreach ([null, false, true, -1, 0, 1, PHP_INT_MAX, 0.0, -1.5, INF, NAN, '', '0', '1', [], [1], new \stdClass(), $resource] as $value) {
            $native = true;
            try {
                $callback($value);
            } catch (\TypeError) {
                $native = false;
            }
            expect($target->accepts($value))->toBe($native)
                ->and($target->accepts($value))->toBe(\Componenta\DI\Resolver\TypeHints::matches(
                    $parameter->getType(),
                    $value,
                    $parameter->getDeclaringClass(),
                ));
        }
    } finally {
        fclose($resource);
    }
})->with([
    'integer' => [static fn(int $value): mixed => $value],
    'nullable integer' => [static fn(?int $value): mixed => $value],
    'float' => [static fn(float $value): mixed => $value],
    'nullable float' => [static fn(?float $value): mixed => $value],
    'bool' => [static fn(bool $value): mixed => $value],
    'nullable bool' => [static fn(?bool $value): mixed => $value],
    'string' => [static fn(string $value): mixed => $value],
    'nullable string' => [static fn(?string $value): mixed => $value],
    'array' => [static fn(array $value): mixed => $value],
    'nullable array' => [static fn(?array $value): mixed => $value],
    'mixed' => [static fn(mixed $value): mixed => $value],
    'untyped' => [static fn($value): mixed => $value],
]);

test('scalar targets retain their original validation with a disabled or replaced gettype builtin', function (bool $replace): void {
    $script = <<<'PHP'
        if ($argv[2] === 'replace') {
            function gettype(mixed $value): string {
                throw new LogicException('The scalar fast path must not call a replacement builtin.');
            }
        }
        require $argv[1];
        $target = new \Componenta\DI\Resolver\Target\ParameterTarget(new ReflectionParameter(static fn(?float $value): ?float => $value, 0));
        echo json_encode([$target->accepts(1), $target->accepts(1.5), $target->accepts(null), $target->accepts('1'), $target->accepts(false)], JSON_THROW_ON_ERROR);
        PHP;
    $process = new \Symfony\Component\Process\Process([
        PHP_BINARY,
        '-n',
        '-d',
        'disable_functions=gettype',
        '-r',
        $script,
        dirname(__DIR__, 2) . '/vendor/autoload.php',
        $replace ? 'replace' : 'disabled',
    ]);
    $process->mustRun();
    expect($process->getErrorOutput())->toBe('')
        ->and(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe([true, true, true, false, false]);
})->with(['disabled' => false, 'replaced' => true]);

test('prepared scalar checks preserve the original predicate under a replaced native builtin', function (): void {
    $script = <<<'PHP'
        function is_int(mixed $value): bool {
            return $value === 'sentinel' || gettype($value) === 'integer';
        }
        require $argv[1];
        $parameter = new ReflectionParameter(static fn(int $value): int => $value, 0);
        $target = new \Componenta\DI\Resolver\Target\ParameterTarget($parameter);
        $results = [];
        foreach ([1, '1', 'sentinel', null] as $value) {
            $results[] = [
                $target->accepts($value),
                \Componenta\DI\Resolver\TypeHints::matches($parameter->getType(), $value, $parameter->getDeclaringClass()),
            ];
        }
        echo json_encode($results, JSON_THROW_ON_ERROR);
        PHP;
    $process = new \Symfony\Component\Process\Process([
        PHP_BINARY,
        '-n',
        '-d',
        'disable_functions=is_int',
        '-r',
        $script,
        dirname(__DIR__, 2) . '/vendor/autoload.php',
    ]);
    $process->mustRun();
    expect($process->getErrorOutput())->toBe('')
        ->and(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe([[true, true], [false, false], [true, true], [false, false]]);
});

test('mixed and untyped targets accept callable-shaped values without native callable discovery', function (\Closure $callback): void {
    $target = new ParameterTarget(new ReflectionParameter($callback, 0));
    $missing = __NAMESPACE__ . '\\MissingMixedTarget_' . bin2hex(random_bytes(5));
    $loads = 0;
    $loader = static function (string $class) use ($missing, &$loads): void {
        if ($class === $missing) {
            ++$loads;
        }
    };
    spl_autoload_register($loader);
    try {
        expect($target->accepts([$missing, 'method']))->toBeTrue()
            ->and($target->accepts($missing . '::method'))->toBeTrue()
            ->and($target->accepts(null))->toBeTrue()
            ->and($loads)->toBe(0);
    } finally {
        spl_autoload_unregister($loader);
    }
})->with([
    'mixed' => [static fn(mixed $value): mixed => $value],
    'untyped' => [static fn($value): mixed => $value],
]);
