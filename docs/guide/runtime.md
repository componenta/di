# Runtime behavior and exceptions

## Sharing and cache boundaries

`get()` caches a local entry's resolved result, including its delegator chain, under the requested ID. Local cache entries can contain objects, scalars, `null` or `false`. External PSR-11 containers control their own sharing; the local cache and local delegators do not modify their results.

`make()` always follows a local creation path and requires an object result. It does not apply delegators or consume a shared `get()` result. Explicit application factories can still return the same object on multiple calls.

Reflection metadata, parameter plans and alias paths are cached in container memory. Binding mutations invalidate affected entries rather than rebuilding the entire container. The same construction and validation pipeline is used in development and production.

During `addContainer()`, the container may check the new provider's availability for deferred delegator dependencies and dependencies observed by an in-progress external read. These ownership checks happen before the new provider is published.

A custom callable executor supplied to `new Container(...)` can read the same container when selecting a delegator. The container tracks direct `get()` and `has()` calls made during that selection. Changes to those bindings invalidate the selected callable and its cached entry. An in-flight resolution can finish with the callable it already selected.

## Exceptions

Componenta-owned exceptions implement `Componenta\DI\Exception\ExceptionInterface`, which extends the PSR-11 container exception contract. Common types:

| Exception | Meaning |
| --- | --- |
| `NotFoundException` | An entry ID is unavailable; see the different `get()` and `make()` boundaries below. |
| `ResolutionException` | Construction or dependency resolution failed. |
| `CircularDependencyException` | A circular resolution was detected. |
| `ConcurrentResolutionException` | Resolution conflicts with another active execution. |
| `InvalidConfigurationException` | Invalid registration or configuration. |
| `AttributeCompositionException` | Incompatible attribute composition. |
| `DelegatorException` | Delegator resolution or invocation failed. |
| `MutationRetirementException` | A mutation committed, but releasing replaced values failed. |

For `get()`, a missing requested entry raises `NotFoundException`, while a not-found exception raised during resolution of an existing entry becomes `ResolutionException` for that requested ID. `make()` can instead preserve the original DI `NotFoundException` of a missing dependency. Foreign failures may be wrapped with the cause available through `getPrevious()`. Explicit native callable invocation preserves PHP binding and target-body failures. See [Exceptions and diagnostics](../api/exceptions.md#lookup-and-creation-failures).

A failed registration that was rejected before publication leaves its previous binding intact. If releasing replaced values fails *after* a mutation commits, `MutationRetirementException` exposes the affected `id` (which can be `null` for a mutation without a single entry ID) and the ordered `causes` array; do not blindly retry the registration. Independently completed nested mutations are not rolled back.

See [Definition migration](../migrations/di6-definitions.md) for error-handling changes.
