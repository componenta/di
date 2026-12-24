<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Fixtures\MappedSetUp;

use Attribute;
use Closure;
use Componenta\DI\Attribute\Composition\AttributeDefinition;
use Componenta\DI\Attribute\Lazy;
use Componenta\DI\Attribute\MapQueryString;
use Componenta\DI\Attribute\NoConstructor;
use Componenta\DI\Attribute\QueryParam;
use Componenta\DI\Attribute\SetUp;
use Componenta\DI\Definition\ClassDefinition;
use Componenta\DI\Exception\RequestParameterSourceConflictException;
use Componenta\DI\Resolver\Attribute\AttributeHandlerInterface;
use Componenta\DI\Resolver\Entry\ObjectCreationContext;
use Componenta\DI\Resolver\Parameter\ParameterSourceAttributeInterface;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Componenta\DI\Tests\Support\SubprocessAutoload;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Reflector;

require_once dirname(__DIR__) . '/Support/SubprocessAutoload.php';
SubprocessAutoload::load($argv[1] ?? throw new LogicException('Expected an autoloader.'));

abstract class Input extends TestCase
{
    public static function request(): ServerRequestInterface
    {
        $request = self::createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['id' => 17]);
        return $request;
    }
}

final class Item
{
    public function __construct(#[Discovered] public int $id) {}
}

interface ItemContract
{
    public function __construct(#[Discovered] int $id);
}

final class PlainItem implements ItemContract
{
    public function __construct(public int $id) {}
}

final class Later {}

abstract class Wrapper
{
    /** @var list<string> */
    public static array $events = [];
    public Item $item;

    public function attach(#[MapQueryString] Item $item): void
    {
        self::$events[] = 'attach';
        $this->item = $item;
    }

    public function inspect(Later $later): void
    {
        self::$events[] = 'inspect';
    }
}

function attach(Wrapper $dto, #[MapQueryString] Item $item): void
{
    $dto->attach($item);
}

#[SetUp('attach')]
final class Method extends Wrapper {}

#[SetUp(attach(...))]
final class Callback extends Wrapper {}

abstract class Constructed extends Wrapper
{
    public function __construct(#[MapQueryString] Item $item)
    {
        $this->item = $item;
    }
}

function inspect(Wrapper $dto, Later $later): void
{
    Wrapper::$events[] = 'inspect';
}

#[SetUp('inspect')]
final class BeforeMethod extends Constructed {}

#[SetUp(inspect(...))]
final class BeforeCallback extends Constructed {}

#[SetUp('attach')]
#[SetUp(inspect(...))]
final class Sequential extends Wrapper {}

#[SetUp(attach(...))]
#[SetUp('inspect')]
final class CallbackThenMethod extends Wrapper {}

interface ConstructorContract
{
    public function __construct(#[Discovered] int $id, Later $later);
}

final class ConstructorItem implements ConstructorContract
{
    public function __construct(int $id, Later $later)
    {
        Wrapper::$events[] = 'constructor';
    }
}

#[Lazy, SetUp('inspect')]
final class DeferredItem extends Wrapper implements ItemContract
{
    public function __construct(public int $id)
    {
        self::$events[] = 'constructor';
    }
}

#[NoConstructor, SetUp('inspect')]
final class SkippedItem extends Wrapper implements ItemContract
{
    public function __construct(int $id)
    {
        self::$events[] = 'constructor';
    }
}

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_PROPERTY)]
final class Observe
{
    /** @var Closure():void */
    public static Closure $load;

    public function __construct()
    {
        (self::$load)();
        Wrapper::$events[] = 'attribute';
    }
}

Observe::$load = static function (): void {
    #[Attribute(Attribute::TARGET_PARAMETER)]
    final class Field implements ParameterSourceAttributeInterface {}
};

#[Observe]
final class ObservedClass
{
    public function __construct(#[Field] public int $id) {}
}

final class ObservedProperty
{
    #[Observe]
    public string $tag;

    public function __construct(#[Field] public int $id) {}
}

$builder = (new ContainerBuilder())->addFactory(Later::class, static function (): Later {
    #[\Attribute(\Attribute::TARGET_PARAMETER)]
    final readonly class Discovered extends QueryParam {}
    return new Later();
});
$container = $builder->addAttributeDefinition(new AttributeDefinition(Observe::class, new class () implements AttributeHandlerInterface {
    public function handle(object $attribute, Reflector $target, ObjectCreationContext $context): void
    {
        $entry = $context->entry;
        if (!$entry instanceof ObservedClass && !$entry instanceof ObservedProperty) {
            throw new LogicException('Expected an initialized DTO.');
        }
        Wrapper::$events[] = 'observed:' . $entry->id;
    }
}))->build();
$route = $argv[3] ?? '';
$container->alias(ConstructorContract::class, ConstructorItem::class);
if ($route === 'definition-method') {
    $container->set(ItemContract::class, ClassDefinition::create(DeferredItem::class)->autowire()->call('inspect'));
} else {
    $container->alias(ItemContract::class, match ($route) {
        'deferred-method' => DeferredItem::class,
        'skipped-method' => SkippedItem::class,
        default => PlainItem::class,
    });
}
if ($route === 'late-type' || $route === 'next-load') {
    spl_autoload_register(static function (string $class) use ($route): void {
        static $requested = false;
        if ($class === LateContract::class) {
            $requested = true;
            return;
        }
        if (class_exists(LateItem::class, false) || ($class !== LateItem::class && !($requested && $route === 'next-load'))) {
            return;
        }
        interface LateContract
        {
            public function __construct(#[QueryParam] int $id);
        }

        final class LateItem implements LateContract
        {
            public function __construct(public int $id)
            {
                Wrapper::$events[] = 'constructor';
            }
        }
    }, prepend: true);
    $container->alias(LateContract::class, LateItem::class);
}
$read = match ($route) {
    'class' => static fn(#[MapQueryString] ObservedClass $item): int => $item->id,
    'property' => static fn(#[MapQueryString] ObservedProperty $item): int => $item->id,
    'constructor' => static function (#[MapQueryString] ConstructorContract $item): void {
        Wrapper::$events[] = 'read';
    },
    'definition-method', 'deferred-method', 'skipped-method' => static fn(#[MapQueryString] ItemContract $item): ItemContract => $item,
    'late-type', 'next-load' => static function (#[MapQueryString] LateContract $item): void {
        Wrapper::$events[] = 'read';
    },
    'make-before-method' => BeforeMethod::class,
    'make-before-callback' => BeforeCallback::class,
    'make-method-callback' => Sequential::class,
    'make-callback-method' => CallbackThenMethod::class,
    'interface' => static function (#[MapQueryString] ItemContract $item, Later $later): void {
        Wrapper::$events[] = 'read';
    },
    'method' => static fn(#[MapQueryString] Method $dto, Later $later): int => $dto->item->id,
    'callback' => static fn(#[MapQueryString] Callback $dto, Later $later): int => $dto->item->id,
    'before-method' => static fn(#[MapQueryString] BeforeMethod $dto): int => $dto->item->id,
    'before-callback' => static fn(#[MapQueryString] BeforeCallback $dto): int => $dto->item->id,
    'sequential' => static fn(#[MapQueryString] Sequential $dto): int => $dto->item->id,
    default => throw new LogicException('Expected a SetUp route.'),
};

try {
    $params = [ServerRequestInterface::class => Input::request()];
    $result = is_string($read) ? $container->make($read, $params)::class : $container->call($read, $params);
    if ($result instanceof DeferredItem) {
        $result = $result->id;
    }
} catch (RequestParameterSourceConflictException $error) {
    $expected = match ($route) {
        'class' => ObservedClass::class,
        'property' => ObservedProperty::class,
        'constructor' => ConstructorContract::class,
        'interface', 'definition-method', 'deferred-method', 'skipped-method' => ItemContract::class,
        'late-type', 'next-load' => LateContract::class,
        default => Item::class,
    };
    $result = [$error->dtoClass === $expected, $error->key];
}
echo json_encode([$result, Wrapper::$events], JSON_THROW_ON_ERROR);
