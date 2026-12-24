# Definition API

Explicit definitions can be passed to `Container::set()` or configured through a provider's `getFactories()` section. Classes in this section use `Componenta\DI\Definition`.

## Definition factories and descriptors

| Type | Public API | Purpose |
| --- | --- | --- |
| `Definition` | `static factory(callable\|array $factory): FactoryDefinition`<br>`static reference(string $entryId): ReferenceDefinition`<br>`static invokable(string $className): InvokableDefinition` | Convenient descriptor constructors. |
| `DefinitionInterface` | No methods | Marker interface accepted by registered definition strategies. |
| `FactoryDefinition` | `__construct(callable\|array $value)` and readable `$value` | Callable factory descriptor, created on demand. |
| `InvokableDefinition` | `__construct(string $value)`; readable `$value` | Class created with a zero-argument constructor call. |
| `ReferenceDefinition` | `__construct(string $value)`; readable `$value` | Reference to another container ID **inside configured arguments**. Not a standalone definition handled by built-in strategies. |

The factory runtime supplies `(ContainerValue $context, array $params)` as two positional arguments. User-defined callables may declare a compatible prefix; internal PHP callables must accept both arguments. Required parameters beyond those two are not injected. The factory owns construction of its product. Invokables use no explicit constructor arguments and do not run DI attributes on their target.

Both factory descriptor entry points copy the receiver and method of a callable array before PHP validates it. The descriptor keeps the selected route and the identity of an object receiver. An invalid callable array raises `TypeError`.

When registering a factory as a method pair, use key `0` for the receiver and key `1` for the method. Either insertion order works, including when the receiver is a service ID. Extra keys are invalid.

The same keys apply to `delegator()`, entries in a configured delegator list, and factories for parameter resolvers and attribute definitions. For example, `[1 => 'decorate', 0 => 'owner.service']` selects `decorate` on `owner.service`. Put the pair inside the delegator list as a single entry.

Registration checks the signatures of closures, callable objects and available method pairs. If `set()` rejects the signature, the previous definition and shared result remain available. Strings and deferred service methods are checked when the product is requested.

If the callable check returns false, `InvalidConfigurationException` names the product and the configured factory route. If PHP throws an error during this check at resolution time, `ResolutionException` retains it as the previous exception. When signature validation rejects a parameter type, the message includes its position, name and declared type.

After a failed invocation, the next request can retry the same factory or use its replacement. Replacing the factory service affects future calls to `make()` and leaves an already shared product in place. To replace that product too, register a new definition for the product ID. See [runtime behavior](../guide/runtime.md).

## ClassDefinition

`ClassDefinition` provides explicit constructor arguments, ordered configured method calls and optional type-based fallback:

```php
public function __construct(
    string $value,
    array $constructorParams = [],
    array $methodCalls = [],
    bool $autowire = false,
);
public static function create(string $className): self;
public function constructor(array $params): self;
public function call(string $method, array $params = []): self;
public function autowire(bool $enabled = true): self;
```

Readable public state: `$value`, `$constructorParams`, `$methodCalls`, `$autowire`. Mutator-style methods return **new** objects. `call()` preserves repeated calls and replaces the removed `method()` name.

```php
use Componenta\DI\Definition\{ClassDefinition, Definition};

$definition = ClassDefinition::create(Client::class)
    ->constructor(['endpoint' => 'https://api.example.test'])
    ->call('setLogger', [Definition::reference(LoggerInterface::class)])
    ->autowire();

$container->set(Client::class, $definition);
```

For fixed parameters of the constructor and reflected public methods, the lookup order is:

1. Runtime argument by parameter name (constructor only).
2. Runtime argument by parameter position (constructor only).
3. Configured argument by parameter name.
4. Configured argument by parameter position.
5. Type-based resolution, if `autowire()` is enabled.
6. PHP's ordinary default or required-argument behavior.

Explicit `null` is a supplied argument. Unmatched configured keys fail for a non-variadic signature; unmatched runtime keys are not forwarded to a non-variadic constructor. Type-name keys do not provide type-based overrides. Configured nested arrays resolve reference descriptors recursively, while runtime values remain literal. An override avoids resolving the replaced configured value. Cyclic configured arrays are rejected.

For a variadic constructor or public method, DI combines the remaining arguments by key. A runtime value overrides the configured value at the same key. DI resolves configured references in argument order, first by ascending integer key, then by named key in insertion order. If a reference fails, DI stops before looking up later arguments.

Positional arguments after an omitted parameter require its PHP default. A missing required argument fails. Named arguments can leave earlier optional parameters omitted. Variadic elements are not individually autowired. An array passed under the variadic parameter's name remains a single named argument.

`ClassDefinition` calls an accessible constructor and configured methods directly; it **never executes DI attribute handlers** on the class, properties, constructor parameters, or configured methods. If construction fails, the unsuccessful result is not shared.

## Other public contracts

`Componenta\DI\FactoryInterface` declares `make(string $entry, array $params = []): object` and is implemented by `Container`. The definition strategy contracts `DefinitionResolverInterface` and `EntryResolverInterface` are documented in [Extension contracts](../guide/extensions.md).

See [Definition guide](../guide/definitions.md) and [Migration](../migrations/di6-definitions.md).
