<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Callable\CallableInvocationSnapshotContract;

use Componenta\DI\Attribute\EntryId;
use Componenta\DI\CallableResolver;
use Componenta\DI\Exception\InvalidCallableException;
use Componenta\DI\Tests\Support\ContainerBuilder;

use function Componenta\DI\Tests\Support\runContainerFixture;

final class Target
{
    public function __construct(public string $label) {}

    public function first(#[EntryId('argument-loader')] object $dependency): string
    {
        return $this->label . ':first';
    }

    public function alternate(#[EntryId('argument-loader')] object $dependency): string
    {
        return $this->label . ':alternate';
    }
}

test('callable invocation retains its selected owner and method while resolving dependencies', function (
    bool $service,
    bool $warm,
): void {
    $original = new Target('original');
    $owner = $original;
    $method = 'first';
    $callable = [&$owner, &$method];
    $container = (new ContainerBuilder())
        ->addService('selected-callable', $callable)
        ->addFactory('argument-loader', static function () use (&$owner, &$method, $original): object {
            $original->label = 'updated business state';
            $owner = new Target('replacement');
            $method = 'alternate';
            return new \stdClass();
        })
        ->build();
    $input = $service ? 'selected-callable' : $callable;
    if ($warm) {
        expect($container->call($input, ['dependency' => new \stdClass()]))->toBe('original:first');
    }

    expect($container->call($input))->toBe('updated business state:first')
        ->and($owner->label)->toBe('replacement')
        ->and($method)->toBe('alternate')
        ->and($container->call($input))->toBe('replacement:alternate');
})->with(['explicit array' => false, 'service callable' => true])
    ->with(['cold plan' => false, 'warm plan' => true]);

final class StaticTarget
{
    public static function first(): string
    {
        return 'first';
    }

    public static function alternate(): string
    {
        return 'alternate';
    }
}

test('the first callable selection snapshots the supplied method before any autoload', function (string $operation): void {
    expect(runContainerFixture('CallableCold.php', $operation, 'container'))->toBe(['original', 'replacement']);
})->with(['call', 'resolve']);

test('the first qualified call preserves the method and reports its native deprecation once', function (): void {
    expect(runContainerFixture('CallableCold.php', 'qualified', 'container'))
        ->toBe([['original', [E_DEPRECATED]], 'replacement']);
});

test('explicit callable routing is captured before callable validation can autoload application code', function (): void {
    $requested = __NAMESPACE__ . '\\AutoloadedTarget_' . bin2hex(random_bytes(5));
    $owner = $requested;
    $method = 'first';
    $container = (new ContainerBuilder())->build();
    $autoload = static function (string $class) use ($requested, &$owner, &$method): void {
        if ($class === $requested) {
            $owner = StaticTarget::class;
            $method = 'alternate';
            class_alias(StaticTarget::class, $class);
        }
    };
    spl_autoload_register($autoload);

    try {
        expect($container->call([&$owner, &$method]))->toBe('first')
            ->and($owner)->toBe(StaticTarget::class)
            ->and($method)->toBe('alternate');
    } finally {
        spl_autoload_unregister($autoload);
    }
});

final class ReplacementStaticTarget
{
    public static function first(): string
    {
        return 'replacement:first';
    }

    public static function alternate(): string
    {
        return 'replacement:alternate';
    }
}

test('callable resolution captures array routing before validation mutates referenced slots', function (
    string $mutation,
    ?string $nextResult,
    string $entryPoint,
): void {
    $requested = __NAMESPACE__ . '\\ServiceTarget_' . bin2hex(random_bytes(5));
    $owner = $requested;
    $method = 'first';
    $specification = [&$owner, &$method];
    $container = (new ContainerBuilder())->addService('autoloaded-callable', $specification)->build();
    $resolver = new CallableResolver($container);
    $invoke = static fn(): mixed => match ($entryPoint) {
        'service call' => $container->call('autoloaded-callable'),
        'service resolve' => ($container->resolve('autoloaded-callable'))(),
        'explicit resolve' => ($container->resolve($specification))(),
        'standalone resolve' => ($resolver->resolve($specification))(),
        default => throw new \LogicException('Unknown callable entry point.'),
    };
    $loads = 0;
    $autoload = static function (string $class) use ($requested, $mutation, &$owner, &$method, &$loads): void {
        if ($class !== $requested) {
            return;
        }
        ++$loads;
        class_alias(StaticTarget::class, $class);
        if ($mutation === 'owner' || $mutation === 'both') {
            $owner = ReplacementStaticTarget::class;
        } elseif ($mutation === 'invalid owner') {
            $owner = '';
        }
        if ($mutation === 'method' || $mutation === 'both') {
            $method = 'alternate';
        }
    };
    spl_autoload_register($autoload);

    try {
        expect($invoke())->toBe('first')
            ->and($loads)->toBe(1);

        if ($nextResult === null) {
            expect($invoke)->toThrow(InvalidCallableException::class);
        } else {
            expect($invoke())->toBe($nextResult);
        }
        expect($loads)->toBe(1);
    } finally {
        spl_autoload_unregister($autoload);
    }
})->with([
    'receiver changed' => ['owner', 'replacement:first'],
    'method changed' => ['method', 'alternate'],
    'both changed' => ['both', 'replacement:alternate'],
    'receiver invalidated' => ['invalid owner', null],
])->with(['service call', 'service resolve', 'explicit resolve', 'standalone resolve']);


test('custom callable resolvers receive a detached input and cannot retarget an already selected route', function (bool $reversed, bool $warm): void {
    $original = new Target('original');
    $owner = $original;
    $method = 'first';
    $input = $reversed ? [1 => &$method, 0 => &$owner] : [&$owner, &$method];
    [$container, $runtime] = (new ContainerBuilder())
        ->addFactory('argument-loader', static function () use (&$owner, &$method, $original): object {
            $original->label = 'updated';
            $owner = new Target('replacement');
            $method = 'alternate';
            return new \stdClass();
        })
        ->assemble();
    $resolver = new class ($container, $input) extends CallableResolver {
        /** @var array<array-key,mixed> */
        public array $received = [];
        public int $calls = 0;

        /** @param array<array-key,mixed> $output */
        public function __construct(\Psr\Container\ContainerInterface $container, private array $output)
        {
            parent::__construct($container);
        }

        public function resolve(mixed $callable): callable
        {
            ++$this->calls;
            if (!is_array($callable)) {
                throw new \LogicException('Expected the original array specification.');
            }
            $this->received = $callable;
            $output = $this->output;
            if (!is_callable($output)) {
                throw new \LogicException('Expected a native output route.');
            }
            return $output;
        }
    };
    $executor = new \Componenta\DI\CallableExecutor($resolver, $runtime->parameters);
    if ($warm) {
        expect($executor->call($input, ['dependency' => new \stdClass()]))->toBe('original:first');
    }

    expect($executor->call($input))->toBe('updated:first')
        ->and($resolver->received)->toBe($reversed ? [1 => 'first', 0 => $original] : [$original, 'first'])
        ->and($owner->label)->toBe('replacement')
        ->and($method)->toBe('alternate')
        ->and($executor->call($input))->toBe('replacement:alternate')
        ->and($resolver->calls)->toBe($warm ? 3 : 2);
})->with([false, true])->with([false, true]);

final readonly class ReleasedRouteOwner
{
    /** @param \Closure():void $onRelease */
    public function __construct(private \Closure $onRelease) {}

    public function __destruct()
    {
        ($this->onRelease)();
    }
}

test('callable services release replaced reference owners before the native lookup returns', function (bool $invoke): void {
    $events = [];
    $requested = __NAMESPACE__ . '\\ReleasedOwner_' . bin2hex(random_bytes(5));
    $owner = $requested;
    $method = 'first';
    $backing = new class ([&$owner, &$method], [&$owner, &$method]) implements \Psr\Container\ContainerInterface {
        /**
         * @param array<array-key,mixed> $entry
         * @param array<array-key,mixed> $peer
         */
        public function __construct(public array $entry, public array $peer) {}

        /** @var list<string> */
        public array $lookups = [];

        public function has(string $id): bool
        {
            return $id === 'selected';
        }

        public function get(string $id): mixed
        {
            $this->lookups[] = $id;
            if ($id !== 'selected') {
                throw new \LogicException('Unexpected callable service lookup: ' . $id);
            }
            return $this->entry;
        }
    };
    unset($owner, $method);
    $resolver = new CallableResolver($backing);
    [, $runtime] = (new ContainerBuilder())->assemble();
    $executor = new \Componenta\DI\CallableExecutor($resolver, $runtime->parameters);
    $loader = static function (string $class) use ($requested, $backing, &$events): void {
        if ($class !== $requested) {
            return;
        }
        $events[] = 'autoload';
        $backing->entry[0] = new ReleasedRouteOwner(static function () use (&$events): void {
            $events[] = 'destructor';
        });
        $backing->entry = [];
        $backing->peer = [];
        $events[] = 'autoload end';
        class_alias(StaticTarget::class, $class);
    };
    spl_autoload_register($loader);

    try {
        $result = $invoke ? $executor->call('selected') : ($resolver->resolve('selected'))();
        expect($result)->toBe('first')
            ->and($events)->toBe(['autoload', 'destructor', 'autoload end'])
            ->and(array_values(array_unique($backing->lookups)))->toBe(['selected']);
    } finally {
        spl_autoload_unregister($loader);
    }
})->with(['resolve' => false, 'invoke' => true]);

test('resolving a callable service preserves pair order and detaches both slots from later service changes', function (bool $reversed): void {
    $owner = StaticTarget::class;
    $method = 'first';
    $specification = $reversed ? [1 => &$method, 0 => &$owner] : [&$owner, &$method];
    $container = (new ContainerBuilder())->addService('detached-callable', $specification)->build();

    $resolved = $container->resolve('detached-callable');
    expect($resolved)->toBe($reversed ? [1 => 'first', 0 => StaticTarget::class] : [StaticTarget::class, 'first']);
    $owner = ReplacementStaticTarget::class;
    $method = 'alternate';

    expect($resolved())->toBe('first')
        ->and(($container->resolve('detached-callable'))())->toBe('replacement:alternate')
        ->and($container->call('detached-callable'))->toBe('replacement:alternate');
})->with(['ordered' => false, 'reversed' => true]);
