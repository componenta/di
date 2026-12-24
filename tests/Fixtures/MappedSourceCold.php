<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Fixtures\MappedSourceCold;

use Componenta\DI\Attribute\MapQueryString;
use Componenta\DI\Attribute\QueryParam;
use Componenta\DI\Attribute\Transform;
use Componenta\DI\Exception\RequestParameterSourceConflictException;
use Componenta\DI\PreparedCallable;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Componenta\DI\Tests\Support\SubprocessAutoload;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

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

final readonly class Item
{
    public int $id;

    public function __construct(#[IdSource] int $id)
    {
        $this->id = $id;
    }
}

final class Handler
{
    /** @var list<string|int> */
    public static array $events = [];
    public static bool $watch = false;

    public static function inspect(Item $item): Item
    {
        self::$events[] = 'transform';
        return $item;
    }

    public static function read(#[MapQueryString, Transform(self::inspect(...))] Item $item): int
    {
        self::$events[] = 'body';
        return $item->id;
    }

    public static function arm(Item $item): Item
    {
        self::$watch = true;
        return $item;
    }

    public static function show(#[MapQueryString, Transform(self::arm(...))] Item $item): void
    {
        self::$events[] = $item->id;
    }
}

$container = (new ContainerBuilder())->build();
$request = Input::request();
$qualified = ($argv[3] ?? '') === 'qualified';
$loader = static function (string $class) use ($qualified): void {
    if ($qualified ? Handler::$watch && $class !== __NAMESPACE__ . '\\IdSource' : $class === PreparedCallable::class) {
        Handler::$watch = false;
        #[\Attribute(\Attribute::TARGET_PARAMETER)]
        final readonly class IdSource extends QueryParam {}
    }
};
$diagnostics = 0;
if ($qualified) {
    set_error_handler(static function () use (&$diagnostics): bool {
        ++$diagnostics;
        return true;
    }, E_DEPRECATED);
}
$key = null;
spl_autoload_register($loader, prepend: true);
try {
    $method = $qualified ? Handler::class . '::show' : 'read';
    $container->call([Handler::class, $method], [ServerRequestInterface::class => $request]);
} catch (RequestParameterSourceConflictException $error) {
    $key = $error->key;
} finally {
    spl_autoload_unregister($loader);
    if ($qualified) {
        restore_error_handler();
    }
}
echo json_encode($qualified
    ? [class_exists(__NAMESPACE__ . '\\IdSource', false), $key, Handler::$events, $diagnostics]
    : [$key, Handler::$events], JSON_THROW_ON_ERROR);
