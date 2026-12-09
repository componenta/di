# Componenta DI

[Русская версия](README.ru.md)

A [PSR-11](https://www.php-fig.org/psr/psr-11/) dependency injection container with constructor autowiring, explicit bindings, callable invocation, PHP attributes and native lazy objects.

## Installation

Requires PHP `^8.5.13`, Componenta Config `^4.0`, Reflection `^3.1` and Validation `^3.1 || ^4.0`. Composer installs the required dependencies. Use DI 6.0.1 or a later compatible release for the corrected request validation behavior.

```bash
composer require "componenta/di:^6.0"
```

## Quick start

Save as `greeting.php` next to your Composer project and run `php greeting.php`. The container resolves the service by type and supplies the explicit `name` argument.

```php
<?php
declare(strict_types=1);

use Componenta\Config\Config;
use Componenta\Config\DependencyDefinitions;
use Componenta\Config\Environment;
use Componenta\DI\ContainerFactory;

require __DIR__ . '/vendor/autoload.php';

final readonly class Greeting
{
    public function __construct(private string $prefix = 'Hello') {}

    public function message(string $name): string
    {
        return $this->prefix . ', ' . $name . '!';
    }
}

$config = new Config([], new Environment([]));
$container = (new ContainerFactory())->create($config, new DependencyDefinitions([]))->container;

echo $container->call(
    static fn(Greeting $greeting, string $name): string => $greeting->message($name),
    ['name' => 'Ada'],
), PHP_EOL;

echo $container->make(Greeting::class, ['prefix' => 'Welcome'])->message('Ada'), PHP_EOL;
```

Output:

```text
Hello, Ada!
Welcome, Ada!
```

`ContainerFactory::create()` accepts runtime `Config` and separate `DependencyDefinitions`, returning a `ContainerValue` with the container and the supplied configuration. For applications with configuration providers, see [Getting started](docs/guide/getting-started.md).

## Public API

| API | Purpose |
| --- | --- |
| `get()`, `has()` | Resolve a shared local entry or check whether it is known. A known entry may still fail to resolve. |
| `make()` | Construct an object with optional arguments, bypassing shared local values and delegators. A factory may deliberately return an existing object. |
| `call()`, `resolve()` | Invoke a callable with dependency injection or resolve it without invocation. |
| `makeLazy()`, `makeProxy()` | Create native lazy ghosts and virtual proxies. |
| `set()`, `alias()`, `delegator()` | Update local bindings and result decorators. |
| `addContainer()`, `notifyExternalEntriesChanged()` | Integrate external PSR-11 containers and report changes to their entries. |

Register services, factories, class definitions, invokables, aliases and delegators through dependency definitions. Explicit bindings take precedence over autowiring. Explicit factories and declarative class definitions do not automatically execute the target object's DI attributes.

Request mapping uses explicit PSR-7 parameter attributes and a supplied request; DTO validation requires a registered validation provider. The default lazy-object factory requires a class with at least one stored non-static instance property.

## Documentation

- [Dependency definitions](docs/guide/definitions.md) · [Container API](docs/guide/container.md)
- [Attributes](docs/guide/attributes.md) · [Attribute reference](docs/guide/attribute-reference.md) · [PSR-7 request mapping](docs/guide/request-mapping.md)
- [Lazy objects](docs/guide/lazy-objects.md) · [Extension points](docs/guide/extensions.md) · [Runtime behavior and exceptions](docs/guide/runtime.md)
- [Migrating definitions from DI 5](docs/migrations/di6-definitions.md) · [Migrating callbacks and unions](docs/migrations/di6-callbacks.md)

[Full documentation](docs/index.md) · [Public API reference](docs/api/index.md) · [MIT](LICENSE)
