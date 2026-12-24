# Runtime behavior and exceptions

## Sharing and cache boundaries

`get()` caches a local entry's resolved result, including its delegator chain, under the requested ID. Local cache entries can contain objects, scalars, `null` or `false`. External PSR-11 containers control their own sharing; the local cache and local delegators do not modify their results.

`make()` always follows a local creation path and requires an object result. It does not apply delegators or consume a shared `get()` result. Explicit application factories can still return the same object on multiple calls.

If a factory is already registered, `set($id, $object)` changes the shared value returned by `get()`. The factory and its captured values remain available to `make()`. Registering a new definition replaces the factory and invalidates the shared value.

Reflection metadata, parameter plans and alias paths are cached in container memory. Binding mutations invalidate affected entries rather than rebuilding the entire container. The same construction and validation pipeline is used in development and production.

During `addContainer()`, DI first checks which deferred delegator dependencies and pending external reads the new provider may take over. When the decision depends on an entry that the provider will itself supply, DI confirms ownership after registration.

While selecting a delegator, a provider may decide whether it owns `owner` by calling `has('feature')` or `get('feature')` on this container. If a new provider supplies `feature` or a local `set('feature', true)` changes the observed result, DI confirms ownership on the next lookup of the affected entry. This includes registration during the first selection. A change of owner invalidates the dependent chains. An unchanged owner preserves the shared result.

A local `set()` requires no separate notification. DI tracks what the provider read. For example, replacing `false` with `true` changes the value of `get('feature')` while `has('feature')` returns `true` in both cases. A provider that changes its own data still reports the affected IDs through `notifyExternalEntriesChanged()`.

If a pending external `get()` already read `owner`, DI compares the owners as that call returns in the execution that performed the read. A provisional answer alone does not interrupt initialization. If the external `get()` fails, DI preserves its original exception.

An external provider's `has()` can consult local entries to decide whether it owns an ID. If `set()` changes a value it read while that decision is pending, the container does not share the result. Changing an unrelated local entry preserves the shared result. When the provider uses `make()`, replacing the definition affects that creation path. Setting only the shared value leaves the factory in place.

If a provider replaces a value during `get()` and reports the change through `notifyExternalEntriesChanged()`, a lazy initializer using that pending read fails with `ResolutionException`. This includes explicit `makeLazy()` and `makeProxy()` callbacks. Access the same object again to retry with the new value. If discarding a rejected proxy result also raises a foreign exception, follow `getPrevious()` to the cleanup failure and the original lookup failure. The container does not undo external effects of callbacks.

When registration resumes, it also checks dependencies read inside ongoing calls to an external provider's `get()` in other executions. If the new provider takes over such a dependency, the enclosing factory can return its earlier result without sharing it. A lazy object or proxy rejects that initialization with `ResolutionException` and can retry on the next access. Unrelated reads and previously shared results remain available. If a nested registration takes over a dependency used by a positive `has()` answer, DI rechecks that answer. An unchanged owner keeps its cached instance.

A custom callable executor supplied to `new Container(...)` can read the same container when selecting a delegator. The container tracks direct `get()` and `has()` calls made during that selection. Changes to those bindings invalidate the selected callable and its cached entry. An in-flight resolution can finish with the callable it already selected. A cache hit for an object still being initialized counts as a read even if the executor catches the exception from `get()`. Replacing that dependency triggers a new selection.

The selection retains the lookup rules it used. For example, a new Componenta provider can know about a class whose attributes prevent construction. A selection based on public `has()` can now see the class. A selection through `CallableResolver` can still use its previous callable if the new provider cannot resolve the class.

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

An active factory or delegator can keep a replaced object alive after registration returns. If its destructor fails later during `get()`, the lookup reports the error. For example, a missing dependency in that destructor becomes a `ResolutionException` for the requested ID. Follow `getPrevious()` to inspect the destructor failure and any earlier failure chained by PHP. The replacement remains in effect.

If releasing the old value or factory starts [initializing a lazy result](lazy-objects.md), the container checks that result again before returning it. A later lookup uses the current binding.

See [Definition migration](../migrations/di6-definitions.md) for error-handling changes.
