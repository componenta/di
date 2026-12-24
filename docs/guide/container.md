# Container API

`Container` implements `Psr\Container\ContainerInterface`, `FactoryInterface`, `CallableExecutorInterface` and `ProxyFactoryInterface`.

## Lookup and object creation

```php
$shared = $container->get(Service::class);
$known = $container->has(Service::class);
$created = $container->make(Service::class, ['id' => 42]);
```

- `get(string $id): mixed` returns the shared result of a local entry, including its delegators; a registered external container controls its own values and sharing.
- `has(string $id): bool` tests whether an entry is known. It can return `true` even if resolution would fail.
- `make(string $entry, array $params = []): object` creates through a local definition or fallback resolver, bypassing shared results, external lookup and delegators for the requested entry. Dependencies resolved during creation can still use ordinary container lookups, including external providers. The result must be an object; factories may deliberately return an existing instance.

Without a local explicit binding, a concrete class can be created using reflection and constructor injection. Local explicit bindings take precedence over local autowiring. For ordinary `get()` lookups, registered external containers are consulted in registration order before serving a local entry; protected IDs and aliases to them remain local. The first external provider that claims the requested ID owns that lookup, and its result is not passed through local delegators. A failure from that provider is not a request to try the local binding.

## Invoking callables

```php
$result = $container->call([$controller, 'show'], ['id' => 42]);
$callable = $container->resolve([Controller::class, 'show']);
```

`call(mixed $callable, array $params = []): mixed` resolves callable dependencies and invokes the target. `resolve(mixed $callable): callable` resolves a callable specification without invoking it. String `Class::method` specifications and callable arrays can use instance `__call()`; magic methods use native argument binding rather than reflected parameter injection. An exact string service ID takes precedence over callable syntax.

For arguments already resolved by a different pipeline, `PreparedCallable` can pass a final argument list to `call()` without another DI-resolution pass. It forwards values rather than by-reference parameters. Native reference arguments require direct use of `CallableInvoker`.

## Variadic parameters

Reflection constructors, `call()` and `SetUp` support variadics:

```php
$join = static fn(string ...$parts): string => implode('-', $parts);

$container->call($join, ['one', 'two']);             // 'one-two'
$container->call($join, ['parts' => ['one', 'two']]); // 'one-two'
$container->call($join);                            // ''
```

The collection supplied under the variadic parameter name overrides positional tail values, even when empty. Otherwise, integer keys from the variadic position onward form the tail. Every element is checked against the declared element type. Unrelated named keys are not appended. String keys inside an explicitly supplied collection are preserved as named variadic arguments; positional elements must precede named ones and must not bind an earlier parameter. An unresolved variadic uses an empty collection. The elements are not implicitly autowired. By-reference parameter injection is unsupported.

Optional arguments of built-in PHP functions may be omitted rather than replaced with an explicit `null` when native defaults apply.

## Runtime configuration

```php
$container->set('feature.enabled', false);
$container->alias(CacheInterface::class, RedisCache::class);
$container->delegator(Service::class, static fn($service) => $service);
$container->addContainer($externalPsrContainer);
```

`set()`, `alias()` and `delegator()` update local bindings and invalidate affected shared entries without rebuilding the container. `addContainer()` registers another PSR-11 provider. Protected core IDs cannot be replaced or shadowed.

When a provider uses a local entry to decide whether it supplies a delegator, changing that entry with `set()` makes DI [confirm ownership](runtime.md#sharing-and-cache-boundaries) on the next affected lookup. If the owner stays the same, DI keeps the shared object.

After an already-registered external provider changes its entries, it can report affected identifiers with `notifyExternalEntriesChanged($provider, ...$ids)`. This updates external lookup state and affected dependent delegators; the provider publishes its own changes first.

An in-progress resolution may return an earlier value if a binding changes while it is executing. Later lookups observe the new binding; an older resolution cannot restore invalidated cache entries.

See [Runtime behavior and exceptions](runtime.md) for error and lifetime contracts.
