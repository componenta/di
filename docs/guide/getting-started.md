# Getting started

## Requirements and installation

Install DI 6.0.1 or a later compatible 6.x release. It requires PHP `^8.5.13` and Componenta Config 4. The installation command below keeps Composer on the supported major version and excludes DI 6.0.0, which has a known request validation defect.

```bash
composer require "componenta/di:^6.0.1"
```

Composer installs the runtime dependencies automatically. See the [README](../../README.md#installation) for the version constraints and conflicts, and [composer.json](../../composer.json) for the complete package requirements. The PHP 8.5.13 minimum includes the engine fix for scope and visibility of native first-class callable expressions in trait attributes.

## Create a container

`Componenta\Config\ConfigFactory` invokes configuration providers and returns a composition containing runtime `Config` and separate `DependencyDefinitions`. Pass both to `Componenta\DI\ContainerFactory::create()`. The returned `ContainerValue` contains the same `Config` and the constructed `Container`. Its own `get()` supports an optional expected class or interface and throws `InvalidContainerValueException` from Componenta Config if the resolved value does not match. Use its `container` property for DI-specific methods such as `make()` and `call()`; see the [container factory reference](../api/container.md#containerfactory).

This example extends the [README quick start](../../README.md#quick-start) with an explicit factory and application configuration. Save it as `configured-greeting.php` next to the application's `composer.json` and run `php configured-greeting.php`.

```php
<?php

declare(strict_types=1);

use Componenta\Config\ConfigFactory;
use Componenta\Config\ConfigProvider;
use Componenta\Config\ContainerValue;
use Componenta\Config\Environment;
use Componenta\DI\Container;
use Componenta\DI\ContainerFactory;

require __DIR__ . '/vendor/autoload.php';

final readonly class Greeting
{
    public function __construct(public string $message) {}
}

final class AppConfigProvider extends ConfigProvider
{
    protected function getConfig(): array
    {
        return ['greeting.prefix' => 'Hello'];
    }

    protected function getFactories(): array
    {
        return [
            Greeting::class => static fn(
                ContainerValue $context,
                array $params,
            ): Greeting => new Greeting(
                ($params['prefix'] ?? $context->config->string('greeting.prefix')) . '!',
            ),
        ];
    }
}

$environment = new Environment([]);
$composition = (new ConfigFactory())->create(
    $environment,
    new AppConfigProvider(),
);
$context = (new ContainerFactory())->create(
    $composition->config,
    $composition->dependencies,
);
/** @var Container $container */
$container = $context->container;

$shared = $context->get(Greeting::class, Greeting::class);
$fresh = $container->make(Greeting::class, ['prefix' => 'Welcome']);

echo $shared->message, PHP_EOL;
echo $fresh->message, PHP_EOL;
```

Expected output:

```text
Hello!
Welcome!
```

The factory receives `ContainerValue $context` and the runtime argument array. `get()` shares the local result; `make()` resolves a separate object using the supplied arguments and does not replace the shared result. A factory may deliberately return an existing object.

The example supplies an empty `Environment` on purpose. In an application, use `Environment::fromGlobals()` for a snapshot of the runtime environment, or `(new \Componenta\Config\Loader\EnvLoader(__DIR__))->load()` for dotenv files in the script directory and runtime environment values. Config 4 reads `.env` followed by `.env.local`; existing process values take precedence by default. Loading these files does not mutate PHP globals.

## Provider composition

`ConfigFactory` invokes providers in the given order; each returns a configuration array or an iterable of array contributions. It separates the reserved `dependencies` section from runtime configuration. The dependency-section merge rules are:

- factory, alias, service and parameter-resolver registries: later values replace earlier values for the same key;
- invokable classes: numeric entries are appended, keyed entries are replaced by key;
- delegator pipelines, attribute definitions and attribute capability policies: appended in provider order;
- resolver/attribute-definition replacement flags: the last explicitly supplied Boolean value wins; a provider returning `null` from a replacement-flag method leaves the previous setting unchanged.

`ContainerFactory::create()` validates and normalizes the resulting `DependencyDefinitions` during assembly. It does not invoke the configuration providers again.

Override the following protected methods of `Componenta\Config\ConfigProvider` as needed. `getConfig()` must not include the reserved `dependencies` root; use the other hooks for dependency sections.

```text
getConfig(): array
getFactories(): array
getServices(): array
getInvokables(): array
getAliases(): array
getDelegators(): array
getParameterResolvers(): array
shouldReplaceParameterResolvers(): ?bool
getAttributeDefinitions(): array
shouldReplaceAttributeDefinitions(): ?bool
getAttributeCapabilities(): array
```

For definition types and their behavior, see [Dependency definitions](definitions.md).
