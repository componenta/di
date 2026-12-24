<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Fixtures\CallableCold;

use Componenta\DI\Container;
use Componenta\DI\ProxyFactory;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Componenta\DI\Tests\Support\SubprocessAutoload;
use LogicException;

if (!isset($argv[1], $argv[3], $argv[4])) {
    throw new LogicException('Expected an autoloader, operation and entry point.');
}
require_once dirname(__DIR__) . '/Support/SubprocessAutoload.php';
SubprocessAutoload::load($argv[1]);

final class Product
{
    public string $value;
}

final class Callbacks
{
    public static function selected(): string
    {
        return 'original';
    }

    public static function replacement(): string
    {
        return 'replacement';
    }

    public static function initialize(Product $product): void
    {
        $product->value = 'initialized';
    }

    public static function create(Product $proxy): Product
    {
        $product = new Product();
        $product->value = 'created';
        return $product;
    }

    public static function unexpected(Product $product): never
    {
        throw new LogicException('The first autoload changed the selected method.');
    }
}

$factory = $argv[4] === 'container'
    ? (new ContainerBuilder())->addService('base', 'initial')->build()
    : new ProxyFactory();
$owner = __NAMESPACE__ . '\\Pending';
$operation = $argv[3];
[$method, $replacement] = match ($operation) {
    'proxy' => ['create', 'unexpected'],
    'ghost' => ['initialize', 'unexpected'],
    'qualified' => [Callbacks::class . '::selected', 'replacement'],
    default => ['selected', 'replacement'],
};
$route = [1 => &$method, 0 => $owner];
$loader = static function (string $class) use (&$method, $owner, $replacement): void {
    $method = $replacement;
    if ($class === $owner) {
        class_alias(Callbacks::class, $owner);
    }
};
spl_autoload_register($loader, true, true);
try {
    if ($operation === 'proxy') {
        $value = $factory->makeProxy(Product::class, $route)->value;
    } elseif ($operation === 'ghost') {
        $value = $factory->makeLazy(Product::class, $route)->value;
    } elseif (!$factory instanceof Container) {
        throw new LogicException('This operation requires a container.');
    } elseif ($operation === 'delegator') {
        $factory->delegator('base', [$owner, &$method]);
        $value = $factory->get('base');
    } elseif ($operation === 'qualified') {
        $diagnostics = [];
        set_error_handler(static function (int $level) use (&$diagnostics): bool {
            $diagnostics[] = $level;
            return true;
        });
        try {
            $value = [$factory->call($route), $diagnostics];
        } finally {
            restore_error_handler();
        }
    } else {
        $value = match ($operation) {
            'call' => $factory->call($route),
            'resolve' => $factory->resolve($route)(),
            default => throw new LogicException('Unknown operation.'),
        };
    }
} finally {
    spl_autoload_unregister($loader);
}
echo json_encode([$value, $method], JSON_THROW_ON_ERROR);
