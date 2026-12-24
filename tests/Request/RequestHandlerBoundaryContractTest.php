<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Request\RequestHandlerBoundaryContract;

use Attribute;
use Closure;
use Componenta\DI\Attribute\Composition\AttributeDefinition;
use Componenta\DI\Attribute\Composition\AttributePlan;
use Componenta\DI\Attribute\Composition\Capability\ValueProvider;
use Componenta\DI\Attribute\CurrentRequest;
use Componenta\DI\Attribute\EntryId;
use Componenta\DI\Attribute\MapQueryString;
use Componenta\DI\Attribute\QueryParam;
use Componenta\DI\Container;
use Componenta\DI\Definition\ClassDefinition;
use Componenta\DI\Exception\RequestParameterSourceConflictException;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\Resolver\Attribute\Handler\RequestAttributeHandler;
use Componenta\DI\Resolver\Attribute\Handler\RequestObjectHandler;
use Componenta\DI\Resolver\Attribute\ParameterAttributeHandlerInterface;
use Componenta\DI\Resolver\Parameter\AttributeMatchingParameterResolver;
use Componenta\DI\Resolver\Parameter\ParameterAttributeValue;
use Componenta\DI\Resolver\Parameter\ParameterResolutionContext;
use Componenta\DI\Resolver\Parameter\Request\CastableInterface;
use Componenta\DI\Resolver\Parameter\Request\ExtractorInterface;
use Componenta\DI\Resolver\Target\ParameterTarget;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Componenta\DI\Tests\Support\TestCasterProvider;
use LogicException;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use WeakReference;

use function Componenta\DI\Tests\Support\assembledContainer;
use function Componenta\DI\Tests\Support\runContainerFixture;

#[Attribute(Attribute::TARGET_PARAMETER)]
final class UnsupportedSource {}

final readonly class RequestItem
{
    public function __construct(public int $id) {}
}

#[Attribute(Attribute::TARGET_PARAMETER)]
final class CastHeader implements ExtractorInterface, CastableInterface
{
    private bool $selected = false;

    public function __construct(private readonly string $name = 'trim') {}

    public ?string $cast {
        get {
            if ($this->selected) {
                return 'int';
            }
            $this->selected = true;
            return $this->name;
        }
    }

    public function extract(ServerRequestInterface $request): string
    {
        return $request->getHeaderLine('X-Code');
    }
}

function castHeaderContainer(): Container
{
    $handler = new RequestAttributeHandler((new ContainerBuilder())->build(), new TestCasterProvider());

    return (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(CastHeader::class, $handler, [ValueProvider::class]))
        ->build();
}

test('a request extractor applies the selected caster without reading a different name from the hook', function (): void {
    $container = castHeaderContainer();
    $read = static fn(#[CastHeader] string|int $code): string|int => $code;

    foreach (['0017', '0023'] as $code) {
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getHeaderLine')->willReturn(' ' . $code . ' ');

        expect($container->call($read, [ServerRequestInterface::class => $request]))->toBe($code);
    }
});

test('a missing caster reports the selected name and never forwards an unconverted request', function (): void {
    $container = castHeaderContainer();
    $request = $this->createStub(ServerRequestInterface::class);
    $request->method('getHeaderLine')->willReturn(' 0017 ');
    $called = false;
    $reject = static function (#[CastHeader('missing')] string|int $code) use (&$called): void {
        $called = true;
    };

    expect(fn() => $container->call($reject, [ServerRequestInterface::class => $request]))
        ->toThrow(ResolutionException::class, 'caster "missing" is not registered')
        ->and($called)->toBeFalse();
});

test('a misregistered request source fails before dispatch and does not affect the next request', function (bool $object): void {
    $handler = $object
        ? new RequestObjectHandler()
        : new RequestAttributeHandler((new ContainerBuilder())->build(), new TestCasterProvider());
    $container = (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(UnsupportedSource::class, $handler, [ValueProvider::class]))
        ->build();
    $bad = static fn(#[UnsupportedSource] mixed $input) => Assert::fail('Unexpected dispatch.');
    $first = $this->createStub(ServerRequestInterface::class);
    try {
        $container->call($bad, [ServerRequestInterface::class => $first]);
        Assert::fail('Expected rejection of the incompatible attribute.');
    } catch (ResolutionException $failure) {
        expect($failure->parameterName)->toBe('input');
        if ($object) {
            expect($failure->getPrevious())->toBeInstanceOf(LogicException::class);
        } else {
            expect($failure->getMessage())->toContain(UnsupportedSource::class, ExtractorInterface::class);
        }
    }

    $next = $this->createStub(ServerRequestInterface::class);
    $read = static fn(#[CurrentRequest] ServerRequestInterface $request): ServerRequestInterface => $request;
    expect($container->call($read, [ServerRequestInterface::class => $next]))->toBe($next);
})->with(['request extractor' => false, 'request object' => true]);

test('one container releases each request and only dispatches the current valid DTO after a failure', function (): void {
    $container = (new ContainerBuilder())->build();
    $handled = [];
    $read = static function (
        #[CurrentRequest] ServerRequestInterface $request,
        #[MapQueryString] RequestItem $item,
    ) use (&$handled): void {
        $handled[] = [$request->getHeaderLine('X-Code'), $item->id];
    };

    foreach ([11, 'invalid', 23, 'invalid', 37] as $index => $id) {
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getHeaderLine')->willReturn('request-' . $index);
        $request->method('getQueryParams')->willReturn(['id' => $id]);
        $ref = WeakReference::create($request);
        if ($id === 'invalid') {
            try {
                $container->call($read, [ServerRequestInterface::class => $request]);
                Assert::fail('An invalid DTO reached the handler.');
            } catch (ResolutionException $error) {
                expect($error->parameterName)->toBe('id')
                    ->and($error->parameterType)->toBe('int');
                unset($error);
            }
        } else {
            $container->call($read, [ServerRequestInterface::class => $request]);
        }
        unset($request);
        gc_collect_cycles();
        expect($ref->get())->toBeNull();
    }

    expect($handled)->toBe([['request-0', 11], ['request-2', 23], ['request-4', 37]]);
});

interface MappedItem
{
    public int $id { get; }
}

final class ConfiguredItem implements MappedItem
{
    public static int $created = 0;

    public function __construct(#[EntryId('configured')] public int $id)
    {
        ++self::$created;
    }
}

test('a class definition behind an interface rejects a mapped source before construction', function (bool $alias): void {
    ConfiguredItem::$created = 0;
    $di = (new ContainerBuilder())->addService('configured', 99)->build();
    if ($alias) {
        $di->alias(MappedItem::class, ConfiguredItem::class);
    }
    $di->set(MappedItem::class, ClassDefinition::create(ConfiguredItem::class));
    $request = $this->createStub(ServerRequestInterface::class);
    $request->method('getQueryParams')->willReturn(['id' => 17]);
    $read = static fn(#[MapQueryString] MappedItem $item): int => $item->id;

    expect(fn() => $di->call($read, [ServerRequestInterface::class => $request]))
        ->toThrow(RequestParameterSourceConflictException::class, 'id')
        ->and(ConfiguredItem::$created)->toBe(0);

    $ordinary = $di->make(MappedItem::class, ['id' => 23]);
    Assert::assertInstanceOf(ConfiguredItem::class, $ordinary);
    expect($ordinary->id)->toBe(23);
})->with(['interface' => false, 'alias' => true]);

function initializeItem(MappedItem $item): MappedItem
{
    if ($item->id <= 0) {
        throw new LogicException('Expected a positive mapped id.');
    }
    return $item;
}

test('an interface loaded with its implementation rejects a mapped field before construction', function (): void {
    expect(runContainerFixture('MappedSetUp.php', 'late-type'))->toBe([[true, 'id'], []]);
});

test('a missing interface loaded by the next autoload is checked on the first request', function (): void {
    expect(runContainerFixture('MappedSetUp.php', 'next-load'))->toBe([[true, 'id'], []]);
});

test('a mapped contract is rechecked after resolving implementation dependencies', function (string $route, array $events): void {
    expect(runContainerFixture('MappedSetUp.php', $route))->toBe([[true, 'id'], $events]);
})->with([
    ['constructor', []],
    ['definition-method', ['constructor']],
    ['deferred-method', ['constructor']],
    ['skipped-method', []],
]);

test('a source discovered by an object attribute stops its handler before it sees the DTO', function (string $target): void {
    expect(runContainerFixture('MappedSetUp.php', $target))->toBe([[true, 'id'], ['attribute']]);
})->with(['class', 'property']);

test('a later argument rechecks the mapped interface constructor before invoking the handler', function (): void {
    expect(runContainerFixture('MappedSetUp.php', 'interface'))->toBe([[true, 'id'], []]);
});

test('a later argument rechecks a nested DTO supplied through SetUp', function (string $route): void {
    expect(runContainerFixture('MappedSetUp.php', $route))->toBe([[true, 'id'], ['attach']]);
})->with(['method', 'callback']);

test('SetUp rechecks the constructor and earlier steps after resolving its dependencies', function (string $route): void {
    $events = $route === 'sequential' ? ['attach'] : [];
    expect(runContainerFixture('MappedSetUp.php', $route))->toBe([[true, 'id'], $events]);
})->with(['before-method', 'before-callback', 'sequential']);

test('ordinary make rechecks nested mapped inputs before each SetUp', function (string $route, array $events): void {
    expect(runContainerFixture('MappedSetUp.php', $route))->toBe([[true, 'id'], $events]);
})->with([
    ['make-before-method', []],
    ['make-before-callback', []],
    ['make-method-callback', ['attach']],
    ['make-callback-method', ['attach']],
]);

test('preparing the first transform cannot expose a mapped argument after its source becomes available', function (): void {
    expect(runContainerFixture('MappedSourceCold.php', 'transform'))->toBe(['id', []]);
});

test('a qualified method receives a mapped DTO only while its input is valid', function (): void {
    expect(runContainerFixture('MappedSourceCold.php', 'qualified'))->toBeIn([
        [false, null, [17], 1],
        [true, 'id', [], 1],
    ]);
});

function replaceItem(MappedItem $item): MappedItem
{
    return new $item(41);
}

function declareMappedItem(string $suffix, string $strategy = 'direct', string $binding = 'constructor'): string
{
    // Each case needs a previously unseen source name, even in a shared process.
    $initialization = match ($strategy) {
        'Lazy' => '#[\Componenta\DI\Attribute\Lazy]',
        'Proxy' => '#[\Componenta\DI\Attribute\Proxy]',
        default => '',
    };
    $nested = $binding === 'nested';
    $fromSetup = $binding === 'setup';
    eval(sprintf(
        <<<'PHP'
        namespace %s;
        %3$s
        %4$s
        final readonly class Item_%2$s implements MappedItem {
            public int $id;
            public function %5$s(#[IdSource_%2$s] int $id) { $this->id = $id; }
        }
        PHP,
        __NAMESPACE__,
        $suffix,
        $nested ? '' : $initialization,
        $fromSetup ? '#[\Componenta\DI\Attribute\SetUp("assign")]' : '',
        $fromSetup ? 'assign' : '__construct',
    ));
    if ($nested) {
        eval(sprintf(
            <<<'PHP'
            namespace %s;
            %3$s
            final class Wrapper_%2$s implements MappedItem {
                public int $id { get => $this->item->id; }
                public function __construct(#[\Componenta\DI\Attribute\MapQueryString] public Item_%2$s $item) {}
            }
            PHP,
            __NAMESPACE__,
            $suffix,
            $initialization,
        ));
    }
    return __NAMESPACE__ . '\\IdSource_' . $suffix;
}

test('a later argument checks the selected implementation before passing an interface to the caller', function (string $strategy, bool $targeted): void {
    [$di] = assembledContainer(targetedDiscovery: $targeted);
    $suffix = bin2hex(random_bytes(6));
    $source = declareMappedItem($suffix, $strategy);
    $type = __NAMESPACE__ . '\\Item_' . $suffix;
    if (!is_a($type, MappedItem::class, true)) {
        throw new LogicException('Expected an implementation of MappedItem.');
    }
    if ($strategy === 'definition') {
        $di->set(MappedItem::class, ClassDefinition::create($type));
    } else {
        $di->alias(MappedItem::class, $type);
    }
    $called = false;
    $read = static function (#[MapQueryString] MappedItem $item, #[\Componenta\DI\Attribute\Header('X-Code')] string $code) use (&$called): void {
        $called = true;
    };
    $request = $this->createStub(ServerRequestInterface::class);
    $request->method('getQueryParams')->willReturn(['id' => 17]);
    $request->method('hasHeader')->willReturn(true);
    $request->method('getHeaderLine')->willReturnCallback(static function () use ($source): string {
        class_alias(QueryParam::class, $source);
        return 'ready';
    });

    try {
        $di->call($read, [ServerRequestInterface::class => $request]);
        Assert::fail('A conflicting DTO reached the handler.');
    } catch (RequestParameterSourceConflictException $error) {
        expect($error->dtoClass)->toBe($type)
            ->and($error->parameter)->toBe('id')
            ->and($error->source)->toBe($source);
    }
    expect($called)->toBeFalse();
})->with(['definition', 'Lazy', 'Proxy'])->with([false, true]);

test('a later argument rechecks explicit sources only for the selected mapped DTO', function (
    bool $targeted,
    string $strategy,
    string $binding = 'constructor',
): void {
    [$container] = assembledContainer(targetedDiscovery: $targeted);
    $suffix = bin2hex(random_bytes(6));
    $source = declareMappedItem($suffix, $strategy, $binding);
    if ($strategy === 'definition') {
        $type = __NAMESPACE__ . '\\Item_' . $suffix;
        if (!class_exists($type, false)) {
            throw new LogicException('Expected a mapped item class.');
        }
        $container->set($type, ClassDefinition::create($type));
    }
    $handled = new \ArrayObject();
    $read = eval(sprintf(
        <<<'PHP'
        namespace %s;
        return static function (
            #[\Componenta\DI\Attribute\MapQueryString] %s %s $item,
            #[\Componenta\DI\Attribute\Header('X-Code')] string $code,
        ) use ($handled): void {
            $handled[] = [$item->id, $code];
        };
        PHP,
        __NAMESPACE__,
        match ($strategy) {
            'Lazy', 'Proxy' => '#[\Componenta\DI\Attribute\Transform(initializeItem(...))]',
            'replacement' => '#[\Componenta\DI\Attribute\Transform(replaceItem(...))]',
            default => '',
        },
        ($binding === 'nested' ? 'Wrapper_' : 'Item_') . $suffix,
    ));
    if (!$read instanceof Closure) {
        throw new LogicException('Expected a mapped DTO handler.');
    }

    $first = $this->createStub(ServerRequestInterface::class);
    $first->method('getQueryParams')->willReturn(['id' => 11]);
    $first->method('hasHeader')->willReturn(true);
    $first->method('getHeaderLine')->willReturn('first');
    $container->call($read, [ServerRequestInterface::class => $first]);

    $next = $this->createStub(ServerRequestInterface::class);
    $next->method('getQueryParams')->willReturn(['id' => 23]);
    $next->method('hasHeader')->willReturn(true);
    $next->method('getHeaderLine')->willReturnCallback(static function () use ($source): string {
        class_alias(QueryParam::class, $source);
        return 'second';
    });
    if ($strategy === 'replacement') {
        $container->call($read, [ServerRequestInterface::class => $next]);
        expect($handled->getArrayCopy())->toBe([[41, 'first'], [41, 'second']]);
        return;
    }
    try {
        $container->call($read, [ServerRequestInterface::class => $next]);
        Assert::fail('A conflicting DTO reached the handler.');
    } catch (RequestParameterSourceConflictException $error) {
        expect($error->dtoClass)->toBe(__NAMESPACE__ . '\\Item_' . $suffix)
            ->and($error->key)->toBe('id')
            ->and($error->parameter)->toBe('id')
            ->and($error->source)->toBe($source);
    }
    expect($handled->getArrayCopy())->toBe([[11, 'first']]);
})->with(['default discovery' => false, 'targeted discovery' => true])
    ->with([
        'direct', 'Lazy', 'Proxy', 'definition', 'replacement',
        'nested' => ['direct', 'nested'],
        'setup' => ['direct', 'setup'],
        'Lazy setup' => ['Lazy', 'setup'],
        'Proxy setup' => ['Proxy', 'setup'],
        'Lazy nested' => ['Lazy', 'nested'],
        'Proxy nested' => ['Proxy', 'nested'],
    ]);

test('checking a mapped result neither initializes it nor retains it after dispatch', function (string $strategy): void {
    $suffix = bin2hex(random_bytes(6));
    declareMappedItem($suffix, $strategy, 'setup');
    $read = eval(sprintf(
        'namespace %s; return static fn(#[\Componenta\DI\Attribute\MapQueryString] Item_%s $item): MappedItem => $item;',
        __NAMESPACE__,
        $suffix,
    ));
    if (!$read instanceof Closure) {
        throw new LogicException('Expected a mapped DTO handler.');
    }

    $container = (new ContainerBuilder())->build();
    $request = $this->createStub(ServerRequestInterface::class);
    $request->method('getQueryParams')->willReturn(['id' => 17]);
    $result = $container->call($read, [ServerRequestInterface::class => $request]);
    if (!$result instanceof MappedItem) {
        Assert::fail('Expected the deferred DTO.');
    }
    expect(new \ReflectionClass($result)->isUninitializedLazyObject($result))->toBeTrue();

    $dto = WeakReference::create($result);
    $input = WeakReference::create($request);
    unset($request, $result);
    gc_collect_cycles();
    expect($dto->get())->toBeNull()->and($input->get())->toBeNull();
})->with(['Lazy', 'Proxy']);

final class ItemObserver
{
    public int $calls = 0;
}

test('construction cannot publish an object that revealed an explicit source on its mapped argument', function (): void {
    $suffix = bin2hex(random_bytes(6));
    $source = declareMappedItem($suffix);
    $class = eval(sprintf(
        <<<'PHP'
        namespace %s;
        #[\Componenta\DI\Attribute\SetUp('observe')]
        final readonly class Envelope_%2$s {
            public function __construct(
                #[\Componenta\DI\Attribute\MapQueryString] public Item_%2$s $item,
                private ItemObserver $observer,
            ) {
                class_alias(\Componenta\DI\Attribute\QueryParam::class, IdSource_%2$s::class);
            }
            public function observe(): void { ++$this->observer->calls; }
        }
        return Envelope_%2$s::class;
        PHP,
        __NAMESPACE__,
        $suffix,
    ));
    if (!is_string($class) || !class_exists($class, false)) {
        throw new LogicException('Expected an envelope class.');
    }
    $container = (new ContainerBuilder())->build();
    $request = $this->createStub(ServerRequestInterface::class);
    $request->method('getQueryParams')->willReturn(['id' => 17]);

    $observer = new ItemObserver();
    expect(fn() => $container->make($class, [ServerRequestInterface::class => $request, 'observer' => $observer]))
        ->toThrow(RequestParameterSourceConflictException::class, $source)
        ->and($observer->calls)->toBe(0);
});

#[Attribute(Attribute::TARGET_PARAMETER)]
final class ObserveEarlier
{
    public function __construct(?string $source = null)
    {
        if ($source !== null) {
            class_alias(QueryParam::class, $source);
        }
    }
}

abstract class MappedInput extends TestCase
{
    public static function assertConflict(Container $container, string $suffix, string $parameters): void
    {
        $read = eval(sprintf(
            'namespace %s; return static fn(%s): int => $item->id;',
            __NAMESPACE__,
            sprintf($parameters, $suffix),
        ));
        if (!$read instanceof Closure) {
            throw new LogicException('Expected a mapped DTO handler.');
        }
        $request = self::createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['id' => 17]);

        expect(fn() => $container->call($read, [ServerRequestInterface::class => $request]))
            ->toThrow(RequestParameterSourceConflictException::class, 'id');
    }
}

test('a later attribute cannot consume a previous DTO invalidated by its own constructor', function (): void {
    $suffix = bin2hex(random_bytes(6));
    declareMappedItem($suffix);
    $observer = new class () implements ParameterAttributeHandlerInterface {
        /** @var list<mixed> */
        public array $seen = [];

        public function resolveParameter(
            object $attribute,
            ParameterTarget $target,
            ParameterResolutionContext $context,
            AttributePlan $plan,
            ParameterAttributeValue $value,
        ): ParameterAttributeValue {
            $this->seen[] = $context->resolved[0];
            return ParameterAttributeValue::resolved(true);
        }
    };
    $container = (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(ObserveEarlier::class, $observer, [ValueProvider::class]))
        ->build();

    MappedInput::assertConflict($container, $suffix, <<<'PHP'
        #[\Componenta\DI\Attribute\MapQueryString] Item_%1$s $item,
        #[ObserveEarlier(IdSource_%1$s::class)] bool $observed,
        PHP);
    expect($observer->seen)->toBe([]);
});

test('a later resolver cannot consume a mapped result invalidated by an intermediate dependency', function (): void {
    $suffix = bin2hex(random_bytes(6));
    $source = declareMappedItem($suffix);
    $observed = [];
    $resolver = new AttributeMatchingParameterResolver(
        ObserveEarlier::class,
        static function (ParameterTarget $target, ParameterResolutionContext $context) use (&$observed): array {
            $observed[] = $context->resolved[0];
            return [$target->position, true];
        },
    );
    $container = (new ContainerBuilder())
        ->addFactory(ItemObserver::class, static function () use ($source): ItemObserver {
            class_alias(QueryParam::class, $source);
            return new ItemObserver();
        })
        ->addParameterResolver($resolver, 2000)
        ->build();

    MappedInput::assertConflict($container, $suffix, <<<'PHP'
        #[\Componenta\DI\Attribute\MapQueryString] Item_%s $item,
        ItemObserver $dependency,
        #[ObserveEarlier] bool $observed,
        PHP);
    expect($observed)->toBe([]);
});

function inspectItem(object $item, ItemObserver $observer): object
{
    ++$observer->calls;
    return $item;
}

test('a transformer must not consume a mapped DTO invalidated by its own dependency', function (): void {
    $suffix = bin2hex(random_bytes(6));
    $source = declareMappedItem($suffix);
    $observer = new ItemObserver();
    $container = (new ContainerBuilder())
        ->addFactory(ItemObserver::class, static function () use ($observer, $source): ItemObserver {
            class_alias(QueryParam::class, $source);
            return $observer;
        })
        ->build();

    MappedInput::assertConflict($container, $suffix, <<<'PHP'
        #[\Componenta\DI\Attribute\MapQueryString, \Componenta\DI\Attribute\Transform(inspectItem(...))]
        Item_%s $item,
        PHP);
    expect($observer->calls)->toBe(0);
});
