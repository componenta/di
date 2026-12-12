<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Attribute\TargetedAttributeDiscoveryContract;

use Componenta\Config\Config;
use Componenta\Config\DependencyDefinitions;
use Componenta\Config\Environment;
use Componenta\DI\Attribute\NoConstructor;
use Componenta\DI\Container;
use Componenta\DI\ContainerFactory;
use Componenta\DI\Exception\ResolutionException;
use LogicException;

final class IndependentFeature {}

/** @return array{class-string, string} */
function feature(bool $privateConstructor = false): array
{
    $suffix = bin2hex(random_bytes(5));
    $class = __NAMESPACE__ . '\\OptionalFeature_' . $suffix;
    eval(sprintf(
        'namespace %s; #[Pending_%s] final class OptionalFeature_%s { %s }',
        __NAMESPACE__,
        $suffix,
        $suffix,
        $privateConstructor ? 'private function __construct() {}' : '',
    ));
    if (!class_exists($class, false)) {
        throw new LogicException('Expected the optional attribute fixture.');
    }
    return [$class, __NAMESPACE__ . '\\Pending_' . $suffix];
}

function targetedContainer(): Container
{
    $container = (new ContainerFactory())->createWithTargetedAttributeDiscovery(
        new Config([], new Environment([])),
        new DependencyDefinitions([]),
    )->container;
    if (!$container instanceof Container) {
        throw new LogicException('Expected the DI container.');
    }
    return $container;
}

test('the targeted mode confines an optional loader failure to the target that uses it', function (): void {
    $container = targetedContainer();
    [$class, $attribute] = feature();
    $container->make($class);
    $loads = 0;
    $cause = new LogicException('The optional feature is temporarily unavailable.');
    $loader = static function (string $name) use ($attribute, &$loads, $cause): void {
        if ($name === $attribute) {
            ++$loads;
            throw $cause;
        }
    };
    spl_autoload_register($loader);

    try {
        expect($container->has(IndependentFeature::class))->toBeTrue()
            ->and($container->make(IndependentFeature::class))->toBeInstanceOf(IndependentFeature::class)
            ->and($independent = $container->get(IndependentFeature::class))->toBeInstanceOf(IndependentFeature::class)
            ->and($container->call(static fn(): string => 'healthy'))->toBe('healthy')
            ->and($loads)->toBe(0);

        try {
            $container->make($class);
            \PHPUnit\Framework\Assert::fail('Expected the optional feature loader failure.');
        } catch (ResolutionException $failure) {
            expect($failure->getPrevious())->toBe($cause)
                ->and($failure->serviceId)->toBe($class)
                ->and($failure->getMessage())->toContain($cause->getMessage())
                ->and($loads)->toBe(1);
        }
        expect($container->get(IndependentFeature::class))->toBe($independent)
            ->and($container->make(IndependentFeature::class))->toBeInstanceOf(IndependentFeature::class)
            ->and($container->call(static fn(): string => 'still healthy'))->toBe('still healthy')
            ->and($loads)->toBe(1);
    } finally {
        spl_autoload_unregister($loader);
    }

    expect($container->make($class))->toBeInstanceOf($class);
});

test('targeted discovery can retry pending declarations of the current class', function (): void {
    $container = targetedContainer();
    [$class, $attribute] = feature(privateConstructor: true);
    expect($container->has($class))->toBeFalse();
    $loads = 0;
    $loader = static function (string $name) use ($attribute, &$loads): void {
        if ($name === $attribute) {
            ++$loads;
            class_alias(NoConstructor::class, $name);
        }
    };
    spl_autoload_register($loader);
    try {
        expect($container->has($class))->toBeTrue()
            ->and($container->make($class))->toBeInstanceOf($class)
            ->and($loads)->toBe(1);
    } finally {
        spl_autoload_unregister($loader);
    }
});

test('a warmed named callable checks only class and interface availability for a pending attribute', function (): void {
    $container = targetedContainer();
    $suffix = bin2hex(random_bytes(5));
    $name = __NAMESPACE__ . '\\renderOptionalParameter_' . $suffix;
    $attribute = __NAMESPACE__ . '\\PendingParameter_' . $suffix;
    eval(sprintf(
        'namespace %s; function renderOptionalParameter_%s(#[PendingParameter_%s] string $value = "ready"): string { return $value; }',
        __NAMESPACE__,
        $suffix,
        $suffix,
    ));
    expect($container->call($name))->toBe('ready');
    $loads = 0;
    $loader = static function (string $class) use ($attribute, &$loads): void {
        if ($class === $attribute) {
            ++$loads;
        }
    };
    spl_autoload_register($loader);

    try {
        expect($container->call($name))->toBe('ready')
            ->and($loads)->toBe(2);
    } finally {
        spl_autoload_unregister($loader);
    }
});
