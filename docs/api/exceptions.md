# Exceptions and diagnostics

Exception classes belong to `Componenta\DI\Exception`. `ExceptionInterface` extends both `Throwable` and PSR-11 `ContainerExceptionInterface`. Where DI wraps a foreign failure, the original is available via `getPrevious()`. For an explicit `call()`, native PHP argument-binding errors and throwables from the target propagate unchanged once native invocation begins. See [Callable invocation](callables.md) for the preparation boundary.

| Type | Meaning and public details |
| --- | --- |
| `ExceptionInterface` | Common marker contract. |
| `NotFoundException` | An entry lookup failed to find an ID; `$id`, `forService(string $id, ?Throwable $previous = null)`. Implements PSR-11 `NotFoundExceptionInterface`. See lookup boundaries below. |
| `ResolutionException` | Service/parameter/property creation failed; `forService()`, `forMissingService()`, `forNonObject()`, `forParameter()`, `forProperty()` factory methods. |
| `CircularDependencyException` | Cyclic service or alias chain; readable `$chain`, `forService(array $chain)`, `forAlias(array $chain)`. |
| `ConcurrentResolutionException` | Another active execution is constructing an incompatible shared entry; `forService(string $id)`. |
| `InvalidConfigurationException` | Invalid definition or configuration; `forSelfReferencingAlias()`, `forInvalidDefinition()`, `forUnsupportedDefinition()`. |
| `AttributeCompositionException` | Incompatible attribute composition, subclass of `InvalidConfigurationException`. |
| `DelegatorException` | Delegator failure; readable `$entryId`, `forEntry(string $id, Throwable $previous)`. |
| `InvalidCallableException` | Invalid callable; `$callableType`, `$callableDescription`; `forValue()`, `forMethod()`, `forNonInvokable()`, `forMissingService()`. |
| `MutationRetirementException` | Mutation already committed but releasing replaced values failed; nullable `$id` and ordered, nonempty list of throwables `$causes`. `getPrevious()` returns the first cause. Subclass of `InvalidConfigurationException`. |
| `RequestDataConflictException` | Different values for one request key from separate sources; `$key`, `$existingSource`, `$incomingSource`. |
| `RequestParameterSourceConflictException` | HTTP-mapped input conflicts with an explicitly sourced DTO parameter; `$dtoClass`, `$key`, `$source`, `$parameter`. |
| `ParameterDiagnostic` | Readonly snapshot of `$name`, `$position`, `$type`, `$context`. |
| `PropertyDiagnostic` | Readonly snapshot of `$name`, `$class`, `$type`. |

## Lookup and creation failures

`Container::get($id)` distinguishes an unavailable requested entry (`NotFoundException`) from a failure while resolving a selected entry. A not-found exception from a nested lookup, factory, delegator or claiming external provider is wrapped as `ResolutionException` for the requested ID, retaining the cause in `getPrevious()`. Other DI exceptions can propagate directly. `has()` can report an entry as known even when resolution fails.

`Container::make($entry)` is an object-creation API rather than a PSR-11 lookup. It can propagate an existing DI `NotFoundException` from a missing dependency without replacing its ID. Do not interpret every `NotFoundException` from `make()` as proof that the requested class or definition is absent. Inspect the exception and its cause.

### Attribute sources

When a required `#[Env]` key is absent, `ResolutionException` names the variable and identifies the parameter or the declaring property. A parameter failure includes the types of supplied and already resolved arguments. If a value is present but conversion fails, `getPrevious()` retains the conversion error. An attribute default applies only to an absent key.

The standard container protects its `Config` and `Environment` snapshot. Build a container with the corrected snapshot. If you registered an `EnvHandler` with a separate PSR-11 source, the next resolution reads that source again.

A missing `#[EntryId]` dependency follows the lookup and creation rules above. For example, if `get('client')` needs a missing `storage.primary`, the exception identifies `client` and its cause identifies `storage.primary`. Register the dependency with `set('storage.primary', $storage)` and retry. A failed eager creation leaves no shared client. For objects already returned by a deferred lookup, see [retrying initialization](../guide/lazy-objects.md).

## ResolutionException fields

The public constructor accepts `$message`, optional `ParameterDiagnostic $parameter`, `PropertyDiagnostic $property`, and a `$previous` throwable. It also exposes detached scalar metadata: `parameterName`, `parameterPosition`, `parameterType`, `parameterContext`, `propertyName`, `propertyClass`, `propertyType`, `serviceId`, `providedParameterTypes`, `resolvedParameterTypes`, and `actualType`. These values do not retain the live request or target object.

```php
use Componenta\DI\Exception\{MutationRetirementException, ResolutionException};

try {
    $container->make(Service::class);
} catch (ResolutionException $error) {
    // Inspect $error->serviceId, $error->parameter, or getPrevious().
}

try {
    $container->set('service', new Service());
} catch (MutationRetirementException $error) {
    // The change is already committed; inspect $error->id and $error->causes.
}
```

Handle `MutationRetirementException` before a general `InvalidConfigurationException` catch. Failed validation before publication does not replace the old binding; independently committed nested changes are not rolled back.

## Exact exception signatures


```php
// ResolutionException
public function __construct(
    string $message,
    ?ParameterDiagnostic $parameter = null,
    ?PropertyDiagnostic $property = null,
    ?string $parameterName = null,
    ?int $parameterPosition = null,
    ?string $parameterType = null,
    ?string $parameterContext = null,
    ?string $propertyName = null,
    ?string $propertyClass = null,
    ?string $propertyType = null,
    ?string $serviceId = null,
    array $providedParameterTypes = [],
    array $resolvedParameterTypes = [],
    ?string $actualType = null,
    ?Throwable $previous = null,
);
public static function forParameter(
    ReflectionParameter $parameter,
    ?string $reason = null,
    array $providedParameters = [],
    array $resolvedParameters = [],
    ?Throwable $previous = null,
): self;
public static function forProperty(
    ReflectionProperty $property,
    ?string $reason = null,
    ?Throwable $previous = null,
): self;
public static function forService(string $id, Throwable $previous): self;
public static function forMissingService(string $id): self;
public static function forNonObject(string $id, string $actualType): self;
```


| Type | Constructor |
| --- | --- |
| `NotFoundException` | `__construct(string $id, string $message = '', ?Throwable $previous = null)` |
| `CircularDependencyException` | `__construct(array $chain, string $message = '', ?Throwable $previous = null)` |
| `DelegatorException` | `__construct(string $message, ?string $entryId = null, ?Throwable $previous = null)` |
| `InvalidCallableException` | `__construct(mixed $callable, string $message = '', ?Throwable $previous = null)` |
| `MutationRetirementException` | `__construct(?string $id, array $causes)` |
| `RequestDataConflictException` | `__construct(string\|int $key, string $existingSource, string $incomingSource, ?Throwable $previous = null)` |
| `RequestParameterSourceConflictException` | `__construct(string $dtoClass, string $key, string $source, ?string $parameter = null)` |
| `ParameterDiagnostic` | `__construct(string $name, int $position, ?string $type, string $context)` |
| `PropertyDiagnostic` | `__construct(string $name, string $class, ?string $type)` |

Exception classes without their own constructor inherit PHP's standard constructor. Additional configuration and callable exception factories:

```php
// InvalidConfigurationException
public static function forSelfReferencingAlias(string $alias): self;
public static function forInvalidDefinition(DefinitionInterface $definition): self;
public static function forUnsupportedDefinition(
    DefinitionInterface $definition,
    string $resolverClass,
): self;

// InvalidCallableException
public static function forValue(mixed $callable, ?Throwable $previous = null): self;
public static function forMethod(string $class, string $method): self;
public static function forNonInvokable(string $class): self;
public static function forMissingService(string $id, ?Throwable $previous = null): self;
```

See [Runtime behavior](../guide/runtime.md) and [Request mapping](../guide/request-mapping.md).
