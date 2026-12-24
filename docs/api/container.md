# Container and configuration API

Public types use the `Componenta\DI` namespace unless qualified otherwise. Use [Getting started](../guide/getting-started.md) for a complete application example.

## ContainerFactory

```php
public function create(Config $config, DependencyDefinitions $dependencies): ContainerValue;
public function createWithTargetedAttributeDiscovery(Config $config, DependencyDefinitions $dependencies): ContainerValue;
```

Both methods accept `Componenta\Config\Config` and `Componenta\Config\DependencyDefinitions`, and return `Componenta\Config\ContainerValue`. Its public readonly `container` property is declared as `Psr\Container\ContainerInterface` and contains a `Componenta\DI\Container` when constructed by this factory; `config` holds the supplied `Config`. The second factory method restricts autoload checks to attributes declared on the current target; it is an alternative to the normal discovery policy.

`ContainerValue::get(string $id): mixed` forwards the lookup to the container. Use `service(string $id, ?string $type = null): object` to check the result against `$type` or, by default, `$id`. A mismatch raises `Componenta\Config\Exception\InvalidContainerValueException`. `findService()` returns `null` for an absent entry and applies the same type check to a registered one. See [Config container helpers](https://github.com/componenta/config/blob/6fbdf331bb095c781bf94c9d052bbe91872efcfb/README.md#container-helpers).

## Container

`Container` implements `Psr\Container\ContainerInterface`, `FactoryInterface`, `CallableExecutorInterface`, and `ProxyFactoryInterface`.

| Public method | Behavior |
| --- | --- |
| `get(string $id): mixed` | Retrieve the shared local result, or delegate to an owning external container. |
| `has(string $id): bool` | Determine whether an identifier is known; it does not guarantee successful construction. |
| `make(string $entry, array $params = []): object` | Create an object through the local definition/fallback path; bypass sharing, external lookup and delegators for this entry. Nested dependencies can still use normal container lookups. |
| `call(mixed $callable, array $params = []): mixed` | Resolve callable parameters and invoke the target. |
| `resolve(mixed $callable): callable` | Resolve a callable specification without invoking it. |
| `makeLazy(string $class, callable\|array $initializer): object` | Construct a deferred native lazy ghost through the selected proxy factory. |
| `makeProxy(string $class, callable\|array $factory): object` | Construct a deferred virtual proxy through the selected proxy factory. |
| `set(string $id, mixed $entry): void` | Replace a local value or register a definition, invalidating affected caches. |
| `alias(string $alias, string $target): void` | Add or retarget an alias, with cycle/protected-ID checks. |
| `delegator(string $id, callable\|string\|array $delegator): void` | Append a delegator to a local entry's result pipeline. |
| `addContainer(ContainerInterface $container): void` | Add an external PSR-11 provider. |
| `notifyExternalEntriesChanged(ContainerInterface $provider, string ...$ids): void` | Notify DI that an already registered provider changed specified identifiers. |

For an explicit method pair, the built-in `call()` and `resolve()` implementations and runtime `delegator()` registration select the receiver and method before autoloading can change referenced array elements. The receiver object retains its identity and mutable state.

`makeLazy()` and `makeProxy()` select the receiver and method at allocation time. This applies to the container, the factory passed to `LazyServiceFactoryInterface::lazy()` and a standalone `ProxyFactory`. On PHP 8.5 and 8.6 a valid array with a qualified parent method emits one `E_DEPRECATED` at allocation. Accessing the object does not repeat the notice. Prefer a closure for a parent method.

The pair must be a valid PHP callable. If PHP reports that the pair is not callable, the container throws `TypeError` before allocation. Exceptions and errors during validation propagate unchanged. The factory interfaces still require a callable.

The constructor accepts the following collaborators and initial bindings.

```php
public function __construct(
    EntryResolverInterface $resolver,
    CallableExecutorInterface $callableExecutor,
    array $aliases = [],
    array $services = [],
    ?ProxyFactoryInterface $proxyFactory = null,
);
```

`EntryResolverInterface` in the constructor belongs to `Componenta\DI\Resolver\Entry`. Direct use requires explicitly assembled collaborators. `ContainerFactory` is the normal application entry point and registers the built-in services and collaborators.

Both construction paths accept a service under its ID or an alias. If two keys in `$services` resolve to the same ID, construction throws `InvalidConfigurationException`, even when the first value is `null`. Register the value once and put the other names in the alias map.

Ordinary `get()` lookup consults external providers in registration order before local entries, except for protected identifiers and aliases resolving to them. External results are not processed by local delegators. See [lookup and object creation](../guide/container.md#lookup-and-object-creation) for the distinction between lookup and creation.

`set()`, `alias()`, `delegator()` and `addContainer()` cannot replace protected core services. Mutations invalidate affected cached values. `MutationRetirementException` denotes an already committed mutation whose replaced values failed to release. See [Runtime behavior](../guide/runtime.md).

## Configuration helpers

| Type | Public API | Purpose |
| --- | --- | --- |
| `Componenta\DI\ConfigKey` | Inherits constants from `Componenta\Config\ConfigKey` | Key names for the configuration/dependency schema. |
| `Componenta\DI\Configuration\DependencyConfiguration` | `static normalize(array $dependencies, array $defaultAliases = []): array` | Normalize the dependency schema without constructing services. |
| `DependencyConfiguration` | `static assertShape(array &$dependencies): void` | Validate and replace the supplied array with canonical values on success. |
| `FactoryInterface` | `make(string $entry, array $params = []): object` | Narrow contract for creating a service object, optionally with arguments. |

`normalize()` alone does not verify whether a factory can execute. `Config`, `DependencyDefinitions`, `Environment`, and `ConfigProvider` are public types provided by the separate `componenta/config` package.

### Configuration keys

`ConfigKey` inherits the shared string constants from Componenta Config:

| Constant | Value |
| --- | --- |
| `DEPENDENCIES` | `dependencies` |
| `FACTORIES` | `factories` |
| `INVOKABLES` | `invokables` |
| `ALIASES` | `aliases` |
| `DELEGATORS` | `delegators` |
| `SERVICES` | `services` |
| `PARAMETER_RESOLVERS` | `parameter_resolvers` |
| `PARAMETER_RESOLVERS_REPLACE` | `parameter_resolvers_replace` |
| `ATTRIBUTE_DEFINITIONS` | `attribute_definitions` |
| `ATTRIBUTE_DEFINITIONS_REPLACE` | `attribute_definitions_replace` |
| `ATTRIBUTE_CAPABILITIES` | `attribute_capabilities` |

The inherited static `ConfigKey::dependencyKeys(): array` returns the dependency-section keys, excluding the root key `DEPENDENCIES`. The attribute constant `Componenta\DI\Attribute\Config::KEY` is `'config'`, a protected alias for `Componenta\Config\Config`.

## Lower-level object creation

`Componenta\DI\Object\ObjectPipeline` exposes:

```php
public function __construct(
    AttributeProcessor $attributes,
    ParametersResolver $parameters,
    ProxyFactoryInterface $proxies,
);
public function prepare(string|ReflectionClass $class): void;
public function canCreate(string|ReflectionClass $class): bool;
public function create(
    string|ReflectionClass $class,
    array|EntryParameters $params = [],
    ?Closure $configure = null,
    ?Closure $resolveParameters = null,
): object;
```

It builds objects through constructor resolution and attribute handling. `prepare()` prepares metadata; `canCreate()` tests eligibility; `create()` accepts immediate arguments or a deferred supplier, with an optional post-initialization configuration callback.

`Componenta\DI\Object\CreationStrategy` has cases `Eager`, `Lazy`, `Proxy`. The selection is performed through the object-creation context by registered handlers.

## See also

[Callable API](callables.md) · [Definitions](definitions.md) · [Lazy factories](lazy.md) · [Extension contracts](../guide/extensions.md).
