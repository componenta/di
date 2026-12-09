# Dependency definitions

The container accepts ready-to-use values, factories, class definitions and invokable classes. When no explicit binding exists, it can construct a concrete class using reflection.

## Services

`ConfigProvider::getServices()` supplies existing values. Objects keep their identity; closures, resources, `null` and `false` are also valid.

```php
protected function getServices(): array
{
    return [
        ClockInterface::class => new SystemClock(),
        'feature.enabled' => false,
    ];
}
```

A local `get()` result is shared under the requested identifier. Use `has()` to check whether an entry is known, not whether its construction is guaranteed to succeed.

## Factories

The factory is invoked with two positional arguments: `(ContainerValue $context, array $params)`. A user-defined callable may declare only the compatible prefix it needs (including zero arguments). The context provides the container and configuration; `$params` contains arguments supplied to `make()`. Required additional parameters are not autowired. Internal PHP callables must accept both supplied arguments.

```php
use Componenta\Config\ContainerValue;

protected function getFactories(): array
{
    return [
        Client::class => static fn(
            ContainerValue $context,
            array $params,
        ): Client => new Client(
            $context->config->string('api.endpoint'),
            $params['timeout'] ?? 10,
        ),
    ];
}
```

A factory is responsible for creating its result. The container does not subsequently apply DI attributes to it. In `getFactories()`, you can also specify a service identifier whose value is a callable, a deferred pair `['factory.service', 'create']`, or an object implementing `LazyServiceFactoryInterface`. See the [factory contracts](../api/definitions.md) and [factory-owned laziness](../api/lazy.md). `Definition::factory()` specifically accepts a valid PHP callable; use the configuration section for unresolved service specifications.

## Declarative class definitions

`ClassDefinition` calls the public constructor with configured arguments, then executes methods in declaration order. It supports nested service references and optional type-based fallback.

```php
use Componenta\DI\Definition\ClassDefinition;
use Componenta\DI\Definition\Definition;

$definition = ClassDefinition::create(Client::class)
    ->constructor(['endpoint' => 'https://api.example.test'])
    ->call('setLogger', [Definition::reference(LoggerInterface::class)])
    ->autowire();
```

`constructor()`, `call()` and `autowire()` return new definitions, leaving the original unchanged. Repeated `call()` instructions are preserved.

For each fixed constructor parameter, runtime arguments supplied by name take precedence over runtime positional arguments, then configured named and positional arguments. Explicit `null` counts as a supplied value. When enabled, `autowire()` tries to resolve a missing argument by type before leaving it to PHP's default or required-argument handling. Configured method calls use their own arguments, not `make()`'s constructor overrides. `autowire()` does not enable parameter attributes or custom parameter resolvers. `ClassDefinition` does not execute DI attributes on the class, constructor parameters, properties or methods. See the [ClassDefinition reference](../api/definitions.md#classdefinition) for fixed and variadic argument rules.

`Definition::reference()` performs a container lookup when its configured argument is resolved; nested configured arrays are processed recursively. Runtime overrides remain literal. Unknown configured arguments in fixed constructor/method signatures are rejected. Cyclic configured arrays are rejected with `InvalidConfigurationException`.

Explicit definitions may also be registered at runtime:

```php
use Componenta\DI\Definition\Definition;

$container->set('answer', 42);
$container->set(Service::class, Definition::factory(static fn(): Service => new Service()));
$container->set(Utility::class, Definition::invokable(Utility::class));
```

`Definition::factory()` creates a factory descriptor; `Definition::invokable()` creates a descriptor for zero-argument construction. Registration is performed by `set()` or a configuration provider.

## Invokable classes and aliases

```php
protected function getInvokables(): array
{
    return [
        Logger::class,
        LoggerInterface::class => Logger::class,
    ];
}

protected function getAliases(): array
{
    return [CacheInterface::class => RedisCache::class];
}
```

An invokable class is created using a constructor with no supplied arguments (PHP defaults still apply). It does not use attribute injection. A keyed invokable adds an alias for its concrete class; `getAliases()` creates aliases independently. Failed construction is not cached as a successful service.

## Delegators

Delegators transform a resolved local entry. They receive the current value and can optionally accept the container. Their order follows configuration-provider and registration order.

```php
protected function getDelegators(): array
{
    return [
        Client::class => [
            static fn(Client $client): Client => $client->withMetrics(),
            ['tracing.decorator', 'decorate'],
        ],
    ];
}
```

A deferred `[service ID, method]` callable must be nested inside the delegator list. This differs from a list containing two independent string callables. Delegators affect shared local `get()` results; `make()` does not apply them.

See [Container API](container.md) for lookup and mutation semantics.
