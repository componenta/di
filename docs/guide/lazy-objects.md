# Lazy objects and virtual proxies

The container supports two native PHP strategies for deferred initialization:

- `#[Lazy]` initializes the same object in place when its state is needed.
- `#[Proxy]` defers creation of a separate real instance until the proxy needs its state. The proxy and the real instance have distinct identities.

Both attributes can be applied to reflection-created classes. `#[Proxy]` also supports parameters and properties. The corresponding methods for explicit creation are `makeLazy()` and `makeProxy()`; see the [factory API](../api/lazy.md).

## When initialization occurs

```php
use Componenta\DI\Attribute\Lazy;

#[Lazy]
final class Catalog
{
    public function __construct(private array $items = []) {}

    public function name(): string
    {
        return 'catalog';
    }

    public function count(): int
    {
        return count($this->items);
    }
}

$catalog = $container->get(Catalog::class);
$catalog->name();  // Does not initialize the object.
$catalog->count(); // Reading $items triggers initialization.
```

Calling a method does not, by itself, initialize a lazy object. PHP triggers initialization when the object's state is observed or changed, for example when reading a property. For reflection-created services, the container then runs constructor injection, property injection and `#[SetUp]`. The attribute `#[NoConstructor]` suppresses only the constructor.

## Replacing dependencies before first access

For class-level `#[Lazy]` and `#[Proxy]`, the container looks up injected dependencies when it initializes the object. If a dependency is replaced after `get()` returns but before the first property read, the constructor receives the replacement. The current alias target and external provider take precedence according to the [usual lookup rules](container.md). A later replacement leaves an already injected value in place.

An explicit argument supplied to `make()` stays available under its original name for the constructor and a matching `#[SetUp]` parameter. A property with `#[EntryId]` and a separately autowired setup parameter still use their current bindings.

If a deferred constructor throws a foreign exception, the resulting `ResolutionException` identifies the concrete class being initialized, including when a parent declared the constructor. An alias used to obtain this object may already refer to a different service. The original cause is available through `getPrevious()`. DI exceptions already raised by dependencies keep their own diagnostics.

## Re-entry and retry

While a ghost or proxy created through the container is initializing, the same container rejects a lookup that would return that instance. This includes aliases and objects returned by factories, external providers and delegators. A lookup from the initializer's own execution raises `CircularDependencyException`. A lookup from another execution while the initializer is suspended raises `ConcurrentResolutionException`. The deferred step in a cycle uses the object's class name.

`has()` can still report the entry as available. An independent instance of the same class may initialize normally. After a failed native initialization, fix the dependency and access the same object again to retry. References already held by application code bypass container lookups.

If property injection or a `#[SetUp]` method fails after construction, the next access starts initialization from the beginning. The constructor runs again with the current bindings, then property injection and setup run in order. Setup methods following the failure do not run on that attempt. Earlier writes to external services survive, so make those operations safe to repeat.

For `#[Proxy]`, the container discards the failed backing instance. If its destructor throws a foreign exception during this cleanup, a `ResolutionException` identifies the concrete class. Follow `getPrevious()` to the destructor failure and the original initialization error chained by PHP. Other references, including exception trace arguments, can postpone destruction until after the initializer returns.

## Why a stored instance property is required

The default `ProxyFactory` requires at least one declared non-static property with storage, including inherited private properties. PHP's lazy-object mechanism tracks deferred initialization through instance properties. If a class has no such properties (including classes with only static or virtual properties), `ReflectionClass::newLazyGhost()` and `newLazyProxy()` return a non-lazy instance. This does **not** mean that the constructor, initializer or real-instance factory has run.

To prevent a silently uninitialized result, `ProxyFactory` rejects these otherwise eligible classes with `ResolutionException` before allocation. It neither invokes the callback immediately nor silently switches to eager creation. This also excludes a plain `stdClass`, which has no declared stored properties. A custom implementation of `ProxyFactoryInterface` may support other mechanisms.

Do not add a dummy property solely to satisfy this requirement. If deferred initialization is not needed, remove the lazy attribute and let the container create the class normally. An explicit factory or `ClassDefinition` is another option when you want to control construction yourself; neither automatically executes the target's DI attributes.

## Virtual proxy restrictions

The factory passed to `makeProxy()` must return a compatible non-lazy object distinct from the proxy. PHP permits the same class or, subject to its [native inheritance restrictions](https://www.php.net/manual/en/reflectionclass.newlazyproxy.php), a compatible parent instance. For `#[Proxy]` at an injection point, DI additionally requires the real object to be an instance of the selected proxy class.

An injection-point proxy obtains its real object through `make()`, with the entry and arguments supplied by `#[Make]` when present. Do not wrap an already-lazy result in another native proxy. Class-level attributes do not automatically wrap the result of an application factory; a factory can instead implement [LazyServiceFactoryInterface](../api/lazy.md#factory-owned-laziness).

See [PHP's lazy-object lifecycle and initialization triggers](https://www.php.net/manual/en/language.oop5.lazy-objects.php) and the [attribute reference](attribute-reference.md).
