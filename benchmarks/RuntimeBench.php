<?php

declare(strict_types=1);

namespace {
    $autoload = getenv('COMPONENTA_DI_BENCH_AUTOLOAD');
    $source = getenv('COMPONENTA_DI_BENCH_SOURCE');

    if (!is_string($autoload) || !is_file($autoload)) {
        throw new RuntimeException('COMPONENTA_DI_BENCH_AUTOLOAD must point to vendor/autoload.php.');
    }

    if (!is_string($source) || !is_dir($source)) {
        throw new RuntimeException('COMPONENTA_DI_BENCH_SOURCE must point to the DI src directory.');
    }

    $loader = (require __DIR__ . '/autoload.php')($autoload, $source);
}

namespace Componenta\DI\Benchmarks\Runtime {
    use Componenta\Config\Config;
    use Componenta\Config\DependencyDefinitions;
    use Componenta\Config\Environment;
    use Componenta\DI\Attribute\Composition\AttributeDefinitionRegistry;
    use Componenta\DI\Attribute\Composition\AttributePlanBuilder;
    use Componenta\DI\Attribute\MapRequest;
    use Componenta\DI\Attribute\MapRequestPayload;
    use Componenta\DI\Attribute\SetUp;
    use Componenta\DI\Attribute\Transform;
    use Componenta\DI\Container;
    use Componenta\DI\ContainerFactory;
    use Componenta\DI\Exception\ResolutionException;
    use Componenta\DI\Internal\AttributePlanAccess;
    use Componenta\DI\Internal\Resolver\Parameter\ParameterTargetAccess;
    use Componenta\DI\ProxyFactory;
    use Componenta\DI\Resolver\Parameter\ArrayResolver;
    use Componenta\DI\Resolver\Parameter\ParameterResolutionContext;
    use Componenta\DI\Resolver\Target\ParameterTarget;
    use Nyholm\Psr7\ServerRequest;
    use Psr\Http\Message\ServerRequestInterface;

    final class Dependency {}

    final class NoArguments {}

    final readonly class ConstructorTarget
    {
        public function __construct(public Dependency $dependency) {}
    }

    final class MethodTarget
    {
        public function execute(Dependency $dependency): Dependency
        {
            return $dependency;
        }

        public function empty(): int
        {
            return 1;
        }
    }

    final class CallableArgumentTarget
    {
        public static function accept(callable $callback): int
        {
            return $callback();
        }

        private static function value(): int
        {
            return 1;
        }
    }

    final class WideTarget
    {
        public function execute(
            Dependency $a,
            Dependency $b,
            Dependency $c,
            Dependency $d,
            Dependency $e,
            Dependency $f,
            Dependency $g,
            Dependency $h,
            Dependency $i,
            Dependency $j,
            Dependency $k,
            Dependency $l,
            Dependency $m,
            Dependency $n,
            Dependency $o,
            Dependency $p,
        ): void {}
    }

    final class LazyTarget
    {
        public int $value;
    }

    interface Left {}
    interface Right {}
    final class LeftValue implements Left {}
    final class RightValue implements Right {}

    #[SetUp('configure')]
    final class MethodSetupTarget
    {
        public function configure(Dependency $dependency): void {}
    }

    #[SetUp(SETUP_CALLBACK)]
    final class CallbackSetupTarget {}

    final class TransformTargets
    {
        public static function none(int $value): int
        {
            return $value;
        }

        public static function zeroArguments(#[Transform(ZERO_CALLBACK)] int $value): int
        {
            return $value;
        }

        public static function one(#[Transform(VALUE_CALLBACK)] int $value): int
        {
            return $value;
        }

        public static function three(#[Transform(VALUE_CALLBACK), Transform(VALUE_CALLBACK), Transform(VALUE_CALLBACK)] int $value): int
        {
            return $value;
        }

        public static function suffix(#[Transform(SUFFIX_CALLBACK)] int $value): int
        {
            return $value;
        }

        public static function union(Left|Right|false $value = false): Left|Right|false
        {
            return $value;
        }
    }

    final readonly class MappedValue
    {
        public function __construct(public string $value) {}
    }

    final class RequestMappingTargets
    {
        public static function array(#[MapRequest] array $input): array
        {
            return $input;
        }

        public static function payload(#[MapRequestPayload] array $input): array
        {
            return $input;
        }

        public static function callback(#[MapRequest(afterMap: MAPPING_CALLBACK)] array $input): array
        {
            return $input;
        }

        public static function suffix(#[MapRequest(afterMap: MAPPING_SUFFIX)] array $input): array
        {
            return $input;
        }

        public static function dto(#[MapRequest] MappedValue $input): MappedValue
        {
            return $input;
        }

        public static function dtoCallback(#[MapRequest(afterMap: MAPPING_CALLBACK)] MappedValue $input): MappedValue
        {
            return $input;
        }
    }

    function createContainer(): Container
    {
        // The pinned v4 baseline uses ContainerBuilder instead of ContainerFactory.
        $container = class_exists(ContainerFactory::class)
            ? (new ContainerFactory())->create(
                new Config([], new Environment([])),
                new DependencyDefinitions([]),
            )->container
            : (new \Componenta\DI\ContainerBuilder())->build();

        if (!$container instanceof Container) {
            throw new \RuntimeException('ContainerFactory returned an unsupported container implementation.');
        }

        return $container;
    }

    /** @return array{nanoseconds: float, operations: float} */
    function benchmark(callable $operation, int $iterations, int $rounds = 7): array
    {
        for ($index = 0; $index < min(2_000, $iterations); ++$index) {
            $operation();
        }

        $samples = [];

        for ($round = 0; $round < $rounds; ++$round) {
            gc_collect_cycles();
            $started = hrtime(true);

            for ($index = 0; $index < $iterations; ++$index) {
                $operation();
            }

            $samples[] = (hrtime(true) - $started) / $iterations;
        }

        sort($samples, SORT_NUMERIC);
        $nanoseconds = $samples[intdiv(count($samples), 2)];

        return [
            'nanoseconds' => $nanoseconds,
            'operations' => 1_000_000_000 / $nanoseconds,
        ];
    }

    /** @param array<string,array{callable,int}> $cases */
    function reportCases(array $cases): void
    {
        $selection = getenv('DI_BENCH_CASES');
        $selected = is_string($selection) && $selection !== '' ? explode(',', $selection) : [];
        foreach ($cases as $name => [$operation, $caseIterations]) {
            if ($selected !== [] && !in_array($name, $selected, true)) {
                continue;
            }
            $result = benchmark($operation, $caseIterations);
            printf(
                "%-22s %10.1f ns %14.0f\n",
                $name,
                $result['nanoseconds'],
                $result['operations'],
            );
        }
    }

    $iterations = max(10_000, (int) ($_SERVER['DI_BENCH_ITERATIONS'] ?? 100_000));
    $buildIterations = max(100, (int) ($_SERVER['DI_BUILD_ITERATIONS'] ?? 2_000));
    $container = createContainer();
    $closure = static fn(Dependency $dependency): Dependency => $dependency;
    $method = [new MethodTarget(), 'execute'];
    $emptyClosure = static fn(): int => 1;
    $emptyMethod = [$method[0], 'empty'];
    $container->set('benchmark.callable', $method);

    $cases = [
        'build/default' => [
            static fn(): object => createContainer(),
            $buildIterations,
        ],
        'get/shared' => [
            static fn(): mixed => $container->get(Dependency::class),
            $iterations,
        ],
        'make/no-arguments' => [
            static fn(): object => $container->make(NoArguments::class),
            $iterations,
        ],
        'make/autowire' => [
            static fn(): object => $container->make(ConstructorTarget::class),
            $iterations,
        ],
        'call/reused-closure' => [
            static fn(): mixed => $container->call($closure),
            $iterations,
        ],
        'call/fresh-closure' => [
            static fn(): mixed => $container->call(
                static fn(Dependency $dependency): Dependency => $dependency,
            ),
            $iterations,
        ],
        'call/method-array' => [
            static fn(): mixed => $container->call($method),
            $iterations,
        ],
        'call/service-pair' => [
            static fn(): mixed => $container->call('benchmark.callable'),
            $iterations,
        ],
        'call/empty-closure' => [
            static fn(): mixed => $container->call($emptyClosure),
            $iterations,
        ],
        'call/empty-method' => [
            static fn(): mixed => $container->call($emptyMethod),
            $iterations,
        ],
    ];

    if (method_exists($container, 'resolve')) {
        $cases['resolve/service-pair'] = [
            static fn(): callable => $container->resolve('benchmark.callable'),
            $iterations,
        ];
    }

    if (class_exists(ParameterTarget::class)) {
        $parameters = new \ReflectionMethod(WideTarget::class, 'execute')->getParameters();
        $cases['parameter/wide-targets'] = [
            static fn(): array => array_map(static fn(\ReflectionParameter $parameter): ParameterTarget => new ParameterTarget($parameter), $parameters),
            $buildIterations,
        ];
        $namedTarget = new ParameterTarget(new \ReflectionParameter($method, 0));
        $scalarTarget = new ParameterTarget(new \ReflectionParameter([TransformTargets::class, 'none'], 0));
        $dependency = new Dependency();
        $cases['target/accept-class'] = [
            static fn(): bool => $namedTarget->accepts($dependency),
            $iterations,
        ];
        $cases['target/accept-scalar'] = [
            static fn(): bool => $scalarTarget->accepts(1),
            $iterations,
        ];
        $cases['target/reject-scalar'] = [
            static fn(): bool => $scalarTarget->accepts('1'),
            $iterations,
        ];
        $floatTarget = new ParameterTarget(new \ReflectionParameter(static fn(float $value): float => $value, 0));
        $nullableTarget = new ParameterTarget(new \ReflectionParameter(static fn(?string $value): ?string => $value, 0));
        $mixedTarget = new ParameterTarget(new \ReflectionParameter(static fn(mixed $value): mixed => $value, 0));
        $cases['target/accept-float'] = [
            static fn(): bool => $floatTarget->accepts(1),
            $iterations,
        ];
        $cases['target/accept-null'] = [
            static fn(): bool => $nullableTarget->accepts(null),
            $iterations,
        ];
        $cases['target/accept-mixed'] = [
            static fn(): bool => $mixedTarget->accepts(1),
            $iterations,
        ];
        if (class_exists(ParameterTargetAccess::class) && class_exists(AttributePlanAccess::class)) {
            $registry = new AttributeDefinitionRegistry();
            $registry->seal();
            $attributePlans = AttributePlanAccess::plans(new AttributePlanBuilder($registry));
            $declaration = ParameterTargetAccess::declaration($namedTarget);
            $cases['attribute/owned-plan'] = [
                static fn(): object => $declaration->attributePlan($attributePlans),
                $iterations,
            ];
        }
        if (function_exists('Componenta\\DI\\Internal\\validate_parameter_resolution_result')) {
            $resolver = new ArrayResolver();
            $context = new ParameterResolutionContext();
            $result = [0, $dependency];
            $cases['result/validate'] = [
                static fn(): array => \Componenta\DI\Internal\validate_parameter_resolution_result($result, $resolver, $namedTarget, $context),
                $iterations,
            ];
        }
        $cases['call/callable-argument'] = [
            static fn(): mixed => $container->call([CallableArgumentTarget::class, 'accept'], ['callback' => [CallableArgumentTarget::class, 'value']]),
            $iterations,
        ];
    }
    if (function_exists('Componenta\\DI\\Internal\\is_qualified_method_pair')) {
        $qualified = [$method[0], MethodTarget::class . '::execute'];
        $cases['callable/ordinary-pair'] = [
            static fn(): bool => \Componenta\DI\Internal\is_qualified_method_pair($method),
            $iterations,
        ];
        $cases['callable/qualified-pair'] = [
            static fn(): bool => \Componenta\DI\Internal\is_qualified_method_pair($qualified),
            $iterations,
        ];
    }
    if (class_exists(ProxyFactory::class)) {
        $proxyFactory = new ProxyFactory();
        $initializer = static function (LazyTarget $target): void {
            $target->value = 1;
        };
        $backing = static fn(LazyTarget $target): LazyTarget => new LazyTarget();
        $cases['proxy/lazy'] = [
            static fn(): object => $proxyFactory->makeLazy(LazyTarget::class, $initializer),
            $iterations,
        ];
        $cases['proxy/virtual'] = [
            static fn(): object => $proxyFactory->makeProxy(LazyTarget::class, $backing),
            $iterations,
        ];
    }

    printf("PHP %s, source %s\n", PHP_VERSION, $source);
    printf("%-22s %14s %14s\n", 'case', 'latency', 'operations/s');
    printf("%-22s %14s %14s\n", str_repeat('-', 22), str_repeat('-', 14), str_repeat('-', 14));
    // Finish comparable cases before creating feature-only container graphs.
    reportCases($cases);

    // Runtime constants keep this harness parseable on PHP 8.4. Native PHP 8.5
    // expression identity and lifetime are established by separate contract tests.
    if (class_exists(Transform::class)) {
        $cases = [];
        define(__NAMESPACE__ . '\\ZERO_CALLBACK', static fn(): int => 1);
        define(__NAMESPACE__ . '\\VALUE_CALLBACK', static fn(int $value): int => $value + 1);
        define(__NAMESPACE__ . '\\SUFFIX_CALLBACK', static fn(int $value, Dependency $dependency): int => $value + 1);
        define(__NAMESPACE__ . '\\SETUP_CALLBACK', static function (CallbackSetupTarget $entry, Dependency $dependency): void {});

        foreach (['none', 'zeroArguments', 'one', 'three', 'suffix'] as $shape) {
            $cases['transform/' . $shape] = [
                static fn(): mixed => $container->call([TransformTargets::class, $shape], ['value' => 1]),
                $iterations,
            ];
        }
        $cases['setup/method'] = [static fn(): object => $container->make(MethodSetupTarget::class), $iterations];
        $cases['setup/callback'] = [static fn(): object => $container->make(CallbackSetupTarget::class), $iterations];

        $oneCandidate = createContainer();
        $oneCandidate->set(Left::class, new LeftValue());
        $twoCandidates = createContainer();
        $twoCandidates->set(Left::class, new LeftValue());
        $twoCandidates->set(Right::class, new RightValue());
        $cases['union/zero'] = [
            static fn(): mixed => $container->call([TransformTargets::class, 'union']),
            $iterations,
        ];
        $cases['union/one'] = [
            static fn(): mixed => $oneCandidate->call([TransformTargets::class, 'union']),
            $iterations,
        ];
        $cases['union/two-rejected'] = [
            static function () use ($twoCandidates): void {
                try {
                    $twoCandidates->call([TransformTargets::class, 'union']);
                } catch (ResolutionException) {
                    return;
                }
                throw new \RuntimeException('The ambiguous union must be rejected.');
            },
            $iterations,
        ];
        reportCases($cases);
    }

    if (class_exists(MapRequest::class)) {
        $cases = [];
        $hasCallback = property_exists(MapRequest::class, 'afterMap');
        define(__NAMESPACE__ . '\\MAPPING_CALLBACK', static fn(array $data): array => $data);
        define(__NAMESPACE__ . '\\MAPPING_SUFFIX', static fn(array $data, Dependency $dependency): array => $data);

        // Request cases use the existing build-iteration setting. Each size is
        // measured with the callback disabled and, where supported, enabled.
        foreach ([1, 16, 256, 4096] as $size) {
            $data = ['value' => 'mapped'];
            for ($index = 1; $index < $size; ++$index) {
                $data['field-' . $index] = $index;
            }
            $request = (new ServerRequest('POST', '/'))->withParsedBody($data);
            $provided = [ServerRequestInterface::class => $request];
            $cases['request/array-' . $size] = [
                static fn(): mixed => $container->call([RequestMappingTargets::class, 'array'], $provided),
                $buildIterations,
            ];
            if ($hasCallback) {
                $cases['request/callback-' . $size] = [
                    static fn(): mixed => $container->call([RequestMappingTargets::class, 'callback'], $provided),
                    $buildIterations,
                ];
            }
        }

        $request = (new ServerRequest('POST', '/'))->withParsedBody(['value' => 'mapped']);
        $provided = [ServerRequestInterface::class => $request];
        foreach (['payload', 'dto', ...($hasCallback ? ['suffix', 'dtoCallback'] : [])] as $shape) {
            $cases['request/' . $shape] = [
                static fn(): mixed => $container->call([RequestMappingTargets::class, $shape], $provided),
                $buildIterations,
            ];
        }
        reportCases($cases);
    }
}
