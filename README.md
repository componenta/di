# Componenta DI

[Русская версия](README.ru.md)

A [PSR-11](https://www.php-fig.org/psr/psr-11/) dependency injection container with constructor autowiring, explicit bindings, callable invocation, PHP attributes and native lazy objects.

## Installation

Requires PHP `^8.5.13`. Composer installs Componenta Caster `^1.0`, Config `^4.0`, Reflection `^3.1`, Validation `^3.1 || ^4.0`, PSR Container 2 and PSR HTTP Message 2. Install DI 6.0.1 or a later compatible release for the corrected request validation behavior.

```bash
composer require "componenta/di:^6.0.1"
```

## Quick start

Save as `greeting.php` next to your project's `composer.json` and run `php greeting.php`. The example resolves a shared service, invokes a callable with an injected dependency and an explicit argument, and creates a separate object with a constructor override.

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

echo $container->get(Greeting::class)->message('Ada'), PHP_EOL;

echo $container->call(
    static fn(Greeting $greeting, string $name): string => $greeting->message($name),
    ['name' => 'Grace'],
), PHP_EOL;

echo $container->make(Greeting::class, ['prefix' => 'Welcome'])->message('Ada'), PHP_EOL;
```

Output:

```text
Hello, Ada!
Hello, Grace!
Welcome, Ada!
```

`ContainerFactory::create()` accepts runtime `Config` and separate `DependencyDefinitions`, returning a `ContainerValue` with the container and the supplied configuration. For applications with configuration providers, see [Getting started](docs/guide/getting-started.md#create-a-container).

## API overview

| API | Purpose |
| --- | --- |
| `get()`, `has()` | Resolve a shared local result or delegate to its owning external container; check whether an entry is known, including through autowiring. `has()` does not guarantee successful resolution. |
| `make()` | Construct an object with optional arguments through local definitions or autowiring, bypassing shared values, external lookup for that entry and delegators. A factory may deliberately return an existing object. |
| `call()`, `resolve()` | Invoke a callable with dependency injection or resolve it without invocation. |
| `makeLazy()`, `makeProxy()` | Create native lazy ghosts and virtual proxies. |
| `set()`, `alias()`, `delegator()` | Update local bindings and result decorators, invalidating affected shared entries. |
| `addContainer()`, `notifyExternalEntriesChanged()` | Register external PSR-11 containers and notify DI after an already registered provider changes entries. |

Register services, factories, class definitions, invokables, aliases and delegators through dependency definitions. Explicit bindings take precedence over autowiring. Explicit factories and declarative class definitions do not automatically execute the target object's DI attributes.

HTTP request mapping uses DI's parameter attributes and an explicitly supplied PSR-7 server request. For DTO validation, register a validation provider; without one, mapping does not automatically validate the DTO's data. The default lazy-object factory requires a class with at least one stored non-static instance property.

## Documentation

- [Dependency definitions](docs/guide/definitions.md) · [Container API](docs/guide/container.md)
- [Attributes](docs/guide/attributes.md) · [Attribute reference](docs/guide/attribute-reference.md) · [PSR-7 request mapping](docs/guide/request-mapping.md)
- [Lazy objects](docs/guide/lazy-objects.md) · [Extension points](docs/guide/extensions.md) · [Runtime behavior and exceptions](docs/guide/runtime.md)
- [Migrating definitions from DI 5](docs/migrations/di6-definitions.md) · [Migrating callbacks and unions](docs/migrations/di6-callbacks.md)

[Full documentation](docs/index.md) · [Public API reference](docs/api/index.md) · [Composer compatibility constraints](composer.json) · [MIT](LICENSE)
