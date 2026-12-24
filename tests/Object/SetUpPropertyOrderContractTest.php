<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Object\SetUpPropertyOrderContract;

use Attribute;
use Componenta\Config\Config;
use Componenta\Config\DependencyDefinitions;
use Componenta\Config\Environment;
use Componenta\DI\Attribute\Composition\AttributeDefinition;
use Componenta\DI\Attribute\Composition\Capability\LifecycleHook;
use Componenta\DI\Attribute\Config as ConfigAttribute;
use Componenta\DI\Attribute\EntryId;
use Componenta\DI\Attribute\Inject;
use Componenta\DI\Attribute\Lazy;
use Componenta\DI\Attribute\NoConstructor;
use Componenta\DI\Attribute\Proxy;
use Componenta\DI\Attribute\SetUp;
use Componenta\DI\Container;
use Componenta\DI\ContainerFactory;
use Componenta\DI\Definition\ClassDefinition;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\Resolver\Attribute\AttributeHandlerInterface;
use Componenta\DI\Resolver\Attribute\AttributePhase;
use Componenta\DI\Resolver\Entry\ObjectCreationContext;
use Componenta\DI\Tests\Support\ContainerBuilder;
use PHPUnit\Framework\Assert;
use Reflector;
use RuntimeException;

use function Componenta\DI\Tests\Support\fixtureInstance;

final readonly class SetUpPropertyDependency
{
    public function __construct(public string $label = 'dependency') {}
}

final class SetUpPropertyEvents
{
    /** @var list<string> */
    public array $steps = [];
}

abstract class SetUpPropertyState
{
    #[Inject]
    public SetUpPropertyDependency $dependency;

    #[ConfigAttribute('setup.label')]
    public string $label;

    public string $observed = 'raw';

    public function initialize(SetUpPropertyEvents $events): void
    {
        $this->observed = $this->dependency->label . ':' . $this->label;
        $events->steps[] = 'initialize';
    }

    public function finish(SetUpPropertyEvents $events): void
    {
        $this->observed .= ':finished';
        $events->steps[] = 'finish';
    }
}

#[SetUp('initialize'), SetUp('finish')]
final class EagerSetUpPropertyTarget extends SetUpPropertyState {}

#[Lazy, SetUp('initialize'), SetUp('finish')]
final class LazySetUpPropertyTarget extends SetUpPropertyState {}

#[Proxy, SetUp('initialize'), SetUp('finish')]
final class ProxySetUpPropertyTarget extends SetUpPropertyState {}

#[NoConstructor, SetUp('initialize'), SetUp('finish')]
final class SkippedSetUpPropertyTarget extends SetUpPropertyState {}

#[SetUp('initialize')]
final class FailedSetUpPropertyTarget
{
    #[ConfigAttribute('missing.value')]
    public string $value;

    public function initialize(SetUpPropertyEvents $events): void
    {
        $events->steps[] = 'initialized';
    }
}

test('property injection and setup run only for attribute-driven creation', function (
    string $class,
    bool $deferred,
    bool $useDefinition,
): void {
    if (!is_a($class, SetUpPropertyState::class, true)) {
        throw new \LogicException('Expected a setup property fixture class.');
    }
    $events = new SetUpPropertyEvents();
    $container = (new ContainerFactory())->create(
        new Config(['setup.label' => 'configured'], new Environment([])),
        new DependencyDefinitions([
            'services' => [SetUpPropertyEvents::class => $events],
            'factories' => $useDefinition ? [$class => ClassDefinition::create($class)] : [],
        ]),
    )->container;
    if (!$container instanceof Container) {
        throw new \LogicException('Expected the Componenta container.');
    }

    $target = $container->make($class);
    Assert::assertInstanceOf($class, $target);

    expect($events->steps)->toBe($useDefinition || $deferred ? [] : ['initialize', 'finish'])
        ->and($target->observed)->toBe($useDefinition ? 'raw' : 'dependency:configured:finished')
        ->and(isset($target->dependency))->toBe(!$useDefinition)
        ->and(isset($target->label))->toBe(!$useDefinition)
        ->and($events->steps)->toBe($useDefinition ? [] : ['initialize', 'finish']);
})->with([
    'eager' => [EagerSetUpPropertyTarget::class, false],
    'lazy' => [LazySetUpPropertyTarget::class, true],
    'proxy' => [ProxySetUpPropertyTarget::class, true],
    'disabled constructor' => [SkippedSetUpPropertyTarget::class, false],
])->with([
    'reflection' => [false],
    'ClassDefinition' => [true],
]);

test('failed property injection prevents setup side effects', function (): void {
    $events = new SetUpPropertyEvents();
    $container = (new ContainerFactory())->create(
        new Config([], new Environment([])),
        new DependencyDefinitions(['services' => [SetUpPropertyEvents::class => $events]]),
    )->container;
    if (!$container instanceof Container) {
        throw new \LogicException('Expected the Componenta container.');
    }

    expect(fn() => $container->make(FailedSetUpPropertyTarget::class))
        ->toThrow(ResolutionException::class, 'Cannot resolve property "' . FailedSetUpPropertyTarget::class . '::$value"')
        ->and($events->steps)->toBe([]);
});

final class RetryEvents
{
    public const array FAILURE_POINTS = ['property write' => false, 'setup method' => true];

    /** @var list<string> */
    public array $steps = [];
    public ?RuntimeException $writeFailure = null;
    public ?RuntimeException $setupFailure = null;
    public ?RuntimeException $cleanupFailure = null;

    public function fail(bool $setup, RuntimeException $failure): void
    {
        if ($setup) {
            $this->setupFailure = $failure;
        } else {
            $this->writeFailure = $failure;
        }
    }

    public function clearFailures(): void
    {
        $this->writeFailure = null;
        $this->setupFailure = null;
    }
}

function retryContainer(RetryEvents $events): Container
{
    return (new ContainerBuilder())
        ->addService(RetryEvents::class, $events)
        ->addService('version', 'one')
        ->addService('label', 'old')
        ->addService('value', 'first')
        ->addService('option', 'before')
        ->build();
}

abstract class RetriedProduct
{
    public function __construct(
        protected readonly RetryEvents $events,
        #[EntryId('version')] public readonly string $version,
    ) {
        $events->steps[] = 'construct:' . $version;
    }

    #[EntryId('label')]
    public string $label;

    #[EntryId('value')]
    public string $value {
        set {
            $this->events->steps[] = 'write:' . $value;
            $this->value = $value;
            if ($this->events->writeFailure !== null) {
                throw $this->events->writeFailure;
            }
        }
    }

    public function prepare(#[EntryId('option')] string $option): void
    {
        $this->events->steps[] = 'prepare:' . $option;
    }

    public function configure(): void
    {
        $this->events->steps[] = 'configure:' . $this->label;
        if ($this->events->setupFailure !== null) {
            throw $this->events->setupFailure;
        }
    }

    public function finish(): void
    {
        $this->events->steps[] = 'finish:' . $this->label;
    }
}

#[Lazy, SetUp('prepare'), SetUp('configure'), SetUp('finish')]
final class LazyRetriedProduct extends RetriedProduct {}

#[Proxy, SetUp('prepare'), SetUp('configure'), SetUp('finish')]
final class ProxyRetriedProduct extends RetriedProduct
{
    public function __destruct()
    {
        if ($this->events->cleanupFailure !== null) {
            $this->events->steps[] = 'discard';
            throw $this->events->cleanupFailure;
        }
    }
}

test('a failure after construction restarts the same deferred service with current bindings', function (string $class, bool $setup): void {
    $events = new RetryEvents();
    $failure = new RuntimeException('Dependency unavailable');
    $events->fail($setup, $failure);
    $container = retryContainer($events);
    $entry = $container->get($class);
    Assert::assertInstanceOf(RetriedProduct::class, $entry);
    expect($events->steps)->toBe([]);

    try {
        Assert::fail('Unexpected value ' . $entry->value);
    } catch (ResolutionException $error) {
        expect($error->getPrevious())->toBe($failure);
        if ($setup) {
            expect($error->serviceId)->toBe($class);
        } else {
            expect($error->propertyClass)->toBe(RetriedProduct::class)
                ->and($error->propertyName)->toBe('value');
        }
    }
    $failedSteps = $setup
        ? ['construct:one', 'write:first', 'prepare:before', 'configure:old']
        : ['construct:one', 'write:first'];
    expect($events->steps)->toBe($failedSteps);

    $events->clearFailures();
    $container->set('version', 'two');
    $container->set('label', 'new');
    $container->set('value', 'second');
    $container->set('option', 'after');
    expect($container->get($class))->toBe($entry)
        ->and($events->steps)->toBe($failedSteps)
        ->and($entry->value)->toBe('second')
        ->and($entry->version)->toBe('two')
        ->and($entry->label)->toBe('new')
        ->and($container->get($class))->toBe($entry)
        ->and($events->steps)->toBe([...$failedSteps, 'construct:two', 'write:second', 'prepare:after', 'configure:new', 'finish:new']);
})->with([LazyRetriedProduct::class, ProxyRetriedProduct::class])
    ->with(RetryEvents::FAILURE_POINTS);

test('a destructor failure while discarding a failed proxy product keeps both causes and allows retry', function (bool $setup): void {
    $events = new RetryEvents();
    $failure = new RuntimeException('Initialization failed');
    $events->fail($setup, $failure);
    $container = retryContainer($events);
    $entry = $container->get(ProxyRetriedProduct::class);
    Assert::assertInstanceOf(ProxyRetriedProduct::class, $entry);

    // Trace arguments could otherwise keep the discarded product alive beyond the read.
    $setting = ini_set('zend.exception_ignore_args', '1');
    if ($setting === false) {
        throw new \LogicException('The test must isolate the lifetime of the product from exception traces.');
    }
    $events->cleanupFailure = new RuntimeException('Cleanup failed');
    try {
        Assert::fail('Unexpected value ' . $entry->value);
    } catch (ResolutionException $error) {
        expect($error->serviceId)->toBe(ProxyRetriedProduct::class)
            ->and($error->getPrevious())->toBe($events->cleanupFailure);
        $initialization = $events->cleanupFailure->getPrevious();
        Assert::assertInstanceOf(ResolutionException::class, $initialization);
        expect($initialization->getPrevious())->toBe($failure);
    } finally {
        $events->cleanupFailure = null;
        ini_set('zend.exception_ignore_args', $setting);
    }

    expect(array_last($events->steps))->toBe('discard');
    $events->clearFailures();
    $events->steps = [];
    expect($container->get(ProxyRetriedProduct::class))->toBe($entry)
        ->and($entry->value)->toBe('first')
        ->and($events->steps)->toBe(['construct:one', 'write:first', 'prepare:before', 'configure:old', 'finish:old']);
})->with(RetryEvents::FAILURE_POINTS);

#[Attribute(Attribute::TARGET_CLASS)]
final class SetUpCapabilityPredecessor {}

#[SetUp('initialize'), SetUpCapabilityPredecessor]
final class SetUpCapabilityTarget
{
    /** @var list<string> */
    public array $events = [];

    public function initialize(): void
    {
        $this->events[] = 'setup';
    }
}

test('a lifecycle capability selector orders an extension before the built-in setup hook', function (): void {
    $handler = new class () implements AttributeHandlerInterface {
        public function handle(object $attribute, Reflector $target, ObjectCreationContext $context): void
        {
            if (!$context->entry instanceof SetUpCapabilityTarget) {
                throw new \LogicException('Expected the setup capability target.');
            }
            $context->entry->events[] = 'predecessor';
        }
    };
    $container = (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(
            SetUpCapabilityPredecessor::class,
            $handler,
            before: [LifecycleHook::class],
            phase: AttributePhase::AfterInstantiation,
        ))
        ->build();

    expect(fixtureInstance($container->make(SetUpCapabilityTarget::class), SetUpCapabilityTarget::class)->events)->toBe(['predecessor', 'setup'])
        ->and(fixtureInstance($container->make(SetUpCapabilityTarget::class), SetUpCapabilityTarget::class)->events)->toBe(['predecessor', 'setup']);
});
