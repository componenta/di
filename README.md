# Componenta DI

[Русская версия](README.ru.md)

A [PSR-11](https://www.php-fig.org/psr/psr-11/) dependency injection container with constructor autowiring, explicit bindings, callable invocation, PHP attributes, PSR-7 request mapping and native lazy objects.

## Installation

Requires PHP `^8.5.13`. Composer installs Componenta Caster `^1.0`, Config `^4.1`, Default Value `^1.0`, Reflection `^3.1`, Validation `^3.1 || ^4.0`, PSR Container 2 and PSR HTTP Message 2. DI 6.0.1 fixes request validation behavior. DI is incompatible with `componenta/clock` versions below 1.2.0 and `symfony/polyfill-php83` versions below 1.30.0.

```bash
composer require "componenta/di:^6.0.1"
```

## Quick start

Save as `greeting.php` next to your project's `composer.json` and run `php greeting.php`. The container autowires `Greeting` into `Greeter` without an explicit binding. The example retrieves a shared service, invokes a callable with DI and an explicit argument, then creates a separate object with a constructor override.

```php
<?php

declare(strict_types=1);

use Componenta\Config\Config;
use Componenta\Config\DependencyDefinitions;
use Componenta\Config\Environment;
use Componenta\DI\Container;
use Componenta\DI\ContainerFactory;

require __DIR__ . '/vendor/autoload.php';

final readonly class Greeting
{
    public function __construct(public string $prefix = 'Hello') {}
}

final readonly class Greeter
{
    public function __construct(private Greeting $greeting) {}

    public function message(string $name): string
    {
        return $this->greeting->prefix . ', ' . $name . '!';
    }
}

$config = new Config([], new Environment([]));
/** @var Container $container */
$container = (new ContainerFactory())->create($config, new DependencyDefinitions([]))->container;

echo $container->get(Greeter::class)->message('Ada'), PHP_EOL;

echo $container->call(
    static fn(Greeter $greeter, string $name): string => $greeter->message($name),
    ['name' => 'Grace'],
), PHP_EOL;

echo $container->make(Greeter::class, [
    'greeting' => new Greeting('Welcome'),
])->message('Ada'), PHP_EOL;
```

Output:

```text
Hello, Ada!
Hello, Grace!
Welcome, Ada!
```

`ContainerFactory::create()` accepts runtime `Config` and separate `DependencyDefinitions`, returning a `Componenta\Config\ContainerValue` containing the `Componenta\DI\Container` and the supplied configuration. For applications with configuration providers, see [Getting started](docs/guide/getting-started.md#create-a-container).

## API overview

`get()` and `has()` implement PSR-11. The other methods are extensions provided by `Componenta\DI\Container`.

| API | Purpose |
| --- | --- |
| `get()`, `has()` | Return a shared local result (cached by requested identifier) or delegate to an owning external container; check whether an entry is known. `has()` does not guarantee successful resolution. |
| `make()` | Resolve an object with optional arguments through the local creation path, bypassing shared results, external lookup for that entry and delegators. A non-object result fails; a factory may deliberately reuse an object. |
| `call()`, `resolve()` | Invoke a callable with dependency injection or resolve it without invocation. |
| `makeLazy()`, `makeProxy()` | Create lazy ghosts (initialized in place) and virtual proxies (backed by a separate instance). |
| `set()`, `alias()`, `delegator()` | Update local bindings and result decorators, invalidating affected shared entries. |
| `addContainer()`, `notifyExternalEntriesChanged()` | Register external PSR-11 containers and notify DI after an already registered provider changes entries. |

Register values, factories, class definitions, invokables (classes constructed without injected arguments), aliases and delegators through dependency definitions. Local explicit bindings take precedence over local autowiring. Registered external containers are consulted before local lookup for non-protected identifiers and manage their own sharing. Core protected identifiers cannot be replaced or shadowed. Explicit factories and declarative class definitions do not automatically execute the target object's DI attributes.

HTTP request mapping uses DI's parameter attributes and an explicitly supplied PSR-7 server request. For DTO validation, register a validation provider; without one, mapping does not automatically validate the DTO's data. The default lazy-object factory requires at least one stored non-static instance property; see the [lazy-object restrictions](docs/guide/lazy-objects.md) before selecting lazy initialization.

## Documentation

- [Dependency definitions](docs/guide/definitions.md) · [Container API](docs/guide/container.md)
- [Attributes](docs/guide/attributes.md) · [Attribute reference](docs/guide/attribute-reference.md) · [PSR-7 request mapping](docs/guide/request-mapping.md)
- [Lazy objects](docs/guide/lazy-objects.md) · [Extension points](docs/guide/extensions.md) · [Runtime behavior and exceptions](docs/guide/runtime.md)
- [Migrating definitions from DI 5](docs/migrations/di6-definitions.md) · [Migrating callbacks and unions](docs/migrations/di6-callbacks.md)

[Full documentation](docs/index.md) · [Public API reference](docs/api/index.md) · [Composer compatibility constraints](composer.json) · [MIT](LICENSE)
