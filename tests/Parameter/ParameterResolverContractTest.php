<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Parameter\ParameterResolverContract;

use Componenta\DI\Container;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\Resolver\Parameter\ParameterResolutionContext;
use Componenta\DI\Resolver\Parameter\ParameterResolverInterface;
use Componenta\DI\Resolver\Target\ParameterTarget;
use Componenta\DI\Tests\Support\ContainerBuilder;
use LogicException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

it('keeps parameter resolution as an explicit extension contract', function (): void {
    $interface = new ReflectionClass(ParameterResolverInterface::class);
    $type = (new ReflectionMethod(ParameterResolverInterface::class, 'resolveParameter'))
        ->getParameters()[1]
        ->getType();

    if (!$type instanceof ReflectionNamedType) {
        throw new LogicException('Expected resolveParameter context to have a named type.');
    }

    expect($interface->hasMethod('supports'))->toBeTrue()
        ->and($interface->hasMethod('resolveParameter'))->toBeTrue();
    expect($type->getName())->toBe(ParameterResolutionContext::class);
});

it('custom parameter resolvers participate in public callable resolution', function (): void {
    $resolver = new class () implements ParameterResolverInterface {
        public function supports(ParameterTarget $target): bool
        {
            return $target->name === 'value';
        }

        public function resolveParameter(
            ParameterTarget $target,
            ParameterResolutionContext $context,
        ): ?array {
            return $target->name === 'value'
                ? [$target->position, 'custom']
                : null;
        }
    };
    $container = (new ContainerBuilder())
        ->addParameterResolver($resolver, 2000)
        ->build();

    expect($container->call(static fn(string $value): string => $value))->toBe('custom');
});

it('keeps the outer arguments when a resolver catches a failure in a nested call to the same target', function (): void {
    $resolver = new class () implements ParameterResolverInterface {
        public Container $container;
        public ?ResolutionException $failure = null;
        private bool $attemptedNestedCall = false;
        /** @var list<string> */
        public array $dispatched = [];

        public function supports(ParameterTarget $target): bool
        {
            return $target->name === 'value';
        }

        public function resolveParameter(ParameterTarget $target, ParameterResolutionContext $context): array
        {
            if (($context->provided['prefix'] ?? null) === 'inner') {
                throw new LogicException('inner source failed');
            }
            if (!$this->attemptedNestedCall) {
                $this->attemptedNestedCall = true;
                try {
                    $this->container->call([$this, 'render'], ['prefix' => 'inner']);
                } catch (ResolutionException $failure) {
                    $this->failure = $failure;
                }
            }
            return [$target->position, $context->resolved[0] ?? null];
        }

        public function render(string $prefix, string $value): string
        {
            $this->dispatched[] = $prefix;
            return $value;
        }
    };
    $container = (new ContainerBuilder())->addParameterResolver($resolver, 2000)->build();
    $resolver->container = $container;

    expect($container->call([$resolver, 'render'], ['prefix' => 'outer']))->toBe('outer')
        ->and($resolver->failure?->parameterName)->toBe('value')
        ->and($resolver->failure?->getPrevious()?->getMessage())->toBe('inner source failed')
        ->and($container->call([$resolver, 'render'], ['prefix' => 'next']))->toBe('next')
        ->and($resolver->dispatched)->toBe(['outer', 'next']);
});

it('rejects custom resolver results for the wrong parameter position', function (): void {
    $resolver = new class () implements ParameterResolverInterface {
        public function supports(ParameterTarget $target): bool
        {
            return $target->name === 'value';
        }

        public function resolveParameter(
            ParameterTarget $target,
            ParameterResolutionContext $context,
        ): array {
            return [$target->position + 1, 'custom'];
        }
    };
    $container = (new ContainerBuilder())
        ->addParameterResolver($resolver, 2000)
        ->build();

    expect(fn() => $container->call(static fn(string $value): string => $value))
        ->toThrow(ResolutionException::class, 'expected [position 0, value]');
});

it('rejects custom resolver values that violate the declared parameter type', function (): void {
    $resolver = new class () implements ParameterResolverInterface {
        public function supports(ParameterTarget $target): bool
        {
            return $target->name === 'value';
        }

        public function resolveParameter(
            ParameterTarget $target,
            ParameterResolutionContext $context,
        ): array {
            return [$target->position, new \stdClass()];
        }
    };
    $container = (new ContainerBuilder())
        ->addParameterResolver($resolver, 2000)
        ->build();

    expect(fn() => $container->call(static fn(string $value): string => $value))
        ->toThrow(ResolutionException::class, 'does not satisfy the declared type');
});

it(
    'rejects malformed resolver tuples before invoking the callable and permits recovery',
    /** @param array<mixed> $malformed */
    function (array $malformed): void {
        $resolver = new class () implements ParameterResolverInterface {
            /** @var array<mixed> */
            public array $result = [0, 'initial'];

            public function supports(ParameterTarget $target): bool
            {
                return $target->name === 'value';
            }

            public function resolveParameter(ParameterTarget $target, ParameterResolutionContext $context): array
            {
                // @phpstan-ignore return.type (A broken extension deliberately returns malformed tuples.)
                return $this->result;
            }
        };
        $receiver = new class () {
            public int $calls = 0;

            public function accept(string $value): string
            {
                ++$this->calls;
                return $value;
            }
        };
        $container = (new ContainerBuilder())->addParameterResolver($resolver, 2000)->build();
        expect($container->call([$receiver, 'accept']))->toBe('initial');

        $resolver->result = $malformed;

        expect(fn() => $container->call([$receiver, 'accept']))
            ->toThrow(ResolutionException::class, 'expected [position 0, value]');
        expect($receiver->calls)->toBe(1);

        $resolver->result = [0, 'recovered'];
        expect($container->call([$receiver, 'accept']))->toBe('recovered')
            ->and($receiver->calls)->toBe(2);
    },
)->with([
    'empty result' => [[]],
    'missing position' => [[1 => 'unexpected']],
    'missing value' => [[0]],
    'reversed positions' => [[1 => 'unexpected', 0 => 0]],
    'sparse tuple' => [[0 => 0, 2 => 'unexpected']],
    'nonzero tuple keys' => [[1 => 0, 2 => 'unexpected']],
    'named tuple keys' => [['position' => 0, 'value' => 'unexpected']],
    'boolean position' => [[false, 'unexpected']],
    'float position' => [[0.0, 'unexpected']],
    'non-integer position' => [['0', 'unexpected']],
    'extra numeric entry' => [[0, 'unexpected', 'ignored']],
    'extra named entry' => [[0, 'unexpected', 'metadata' => 'ignored']],
]);
