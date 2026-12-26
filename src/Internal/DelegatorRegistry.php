<?php

declare(strict_types=1);

namespace Componenta\DI\Internal;

use Closure;
use Componenta\DI\CallableResolver;
use Componenta\DI\CallableResolverInterface;
use Componenta\DI\Exception\DelegatorException;
use Componenta\DI\Exception\ExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Throwable;

/**
 * Keeps track of delegator callables attached to container entries and applies
 * them in registration order.
 *
 * @phpstan-import-type LookupIds from ExternalLookupProbes
 * @phpstan-type PreparedDelegator array{
 *     delegator: callable|string|array{object|string,string},
 *     dependencies: list<string>
 * }
 *
 * @internal
 */
final class DelegatorRegistry
{
    private const int RESOLVABLE = 1;
    private const int PSR = 2;

    /** @var array<string, list<PreparedDelegator>> */
    private array $raw = [];
    /** @var array<string, list<callable>> */
    private array $callables = [];
    /** @var array<string,array<int,array<string,int>>> External provider IDs by selected chain, mode and dependency. */
    private array $owners = [];
    /** @var array<string, int> */
    private array $revisions = [];
    /** @var array<array-key, array<string, int>> Lookup modes by dependency and delegated entry. */
    private array $dependents = [];
    /** @var array<array-key, int> */
    private array $dependencyOrders = [];
    private int $dependencyOrder = 0;
    /** @var array<string, array<string, true>> */
    private array $registeredDependencies = [];
    /** @var array<string, array<string, true>> */
    private array $indexedDependencies = [];
    /** @var array<string, true> */
    private array $refinableDependencies = [];

    public bool $hasRegistrations {
        get => $this->raw !== [];
    }

    public function hasPipeline(string $id): bool
    {
        return isset($this->raw[$id]);
    }

    /** @param (Closure():DelegatorLookupScope)|null $selectionLookups */
    public function __construct(
        private readonly CallableResolverInterface $callableResolver,
        private readonly ?ContainerInterface $lookup = null,
        private readonly ?Closure $selectionLookups = null,
    ) {}

    /** @return PreparedDelegator */
    public function prepare(string $id, mixed $delegator): array
    {
        $delegator = DependencyNormalizer::normalizeDelegatorSpecification($delegator, $id);
        return ['delegator' => $delegator, 'dependencies' => $this->dependencyIds($delegator)];
    }

    /** @param PreparedDelegator $prepared */
    public function register(string $id, array $prepared, MutationRetirement $retirement, ?object $authority = null): void
    {
        RuntimeCollaboratorOwnership::assertWritable($this, $authority);
        $this->invalidateChain($id, $retirement);
        $delegator = $prepared['delegator'];
        $this->raw[$id][] = $prepared;
        $dependencies = $prepared['dependencies'];
        // An opaque string always keeps its exact ID. Only a provisional
        // method owner can disappear from the dependency index at resolution.
        if (count($dependencies) > 1 || (is_array($delegator) && $dependencies !== [])) {
            $this->refinableDependencies[$id] = true;
        }

        foreach ($dependencies as $dependencyId) {
            $this->registeredDependencies[$id][$dependencyId] = true;
            $this->indexedDependencies[$id][$dependencyId] = true;
            $this->linkDependency($dependencyId, $id);
        }
    }

    public function invalidate(string $id, MutationRetirement $retirement, ?object $authority = null): void
    {
        RuntimeCollaboratorOwnership::assertWritable($this, $authority);
        $this->invalidateChain($id, $retirement);
    }

    private function invalidateChain(string $id, MutationRetirement $retirement): void
    {
        if (isset($this->callables[$id])) {
            $retirement->retain($this->callables[$id]);
            // A cold selection must be invalidated across callback reentry,
            // including when its next owner differs from the warmed route.
            if (isset($this->refinableDependencies[$id])
                || ($this->selectionLookups !== null && isset($this->indexedDependencies[$id]))
            ) {
                $this->indexDependencies($id, $this->registeredDependencies[$id] ?? []);
            }
        }
        unset($this->callables[$id], $this->owners[$id]);
        $this->revisions[$id] = ($this->revisions[$id] ?? 0) + 1;
    }

    /** @param array<array-key, int> $candidates */
    public function firstDelegatedEntryAmong(array $candidates): ?string
    {
        $matches = [];
        foreach ($candidates as $id => $_) {
            if (isset($this->raw[$id])) {
                $matches[$id] = true;
            }
        }
        // Keep registration order in diagnostics when several entries conflict.
        $entry = array_key_first(count($matches) > 1 ? array_intersect_key($this->raw, $matches) : $matches);
        return $entry === null ? null : (string) $entry;
    }

    /** @return list<string> */
    public function deferredDependencies(): array
    {
        return array_map('strval', array_keys($this->dependents));
    }

    public function dependsOn(string $id, ?bool $requireResolvable = null): bool
    {
        if ($requireResolvable === null || !isset($this->dependents[$id])) {
            return isset($this->dependents[$id]);
        }
        $mode = $requireResolvable ? self::RESOLVABLE : self::PSR;
        return array_any($this->dependents[$id], static fn(int $modes): bool => ($modes & $mode) !== 0);
    }

    /** Null means there is no cached selection for this lookup. */
    public function ownerChanged(string $id, bool $requireResolvable, ?ContainerInterface $provider): ?bool
    {
        $mode = $requireResolvable ? self::RESOLVABLE : self::PSR;
        $owner = $provider === null ? 0 : spl_object_id($provider);
        $changed = null;
        foreach ($this->dependents[$id] ?? [] as $entry => $modes) {
            if (($modes & $mode) !== 0 && isset($this->callables[$entry])) {
                if (($this->owners[$entry][$mode][$id] ?? 0) !== $owner) {
                    return true;
                }
                $changed = false;
            }
        }
        return $changed;
    }

    /** @var non-negative-int */
    public int $dependencyCount {
        get => count($this->dependents);
    }

    /**
     * @param array<array-key, int> $candidates
     * @return list<string>
     */
    public function dependenciesAmong(array $candidates): array
    {
        $matches = [];
        foreach ($candidates as $id => $_) {
            if (isset($this->dependents[$id])) {
                $matches[$id] = $this->dependencyOrders[$id];
            }
        }
        if (count($matches) > 1) {
            asort($matches, SORT_NUMERIC);
        }
        return array_map('strval', array_keys($matches));
    }

    /**
     * Invalidates every delegator chain transitively depending on any supplied
     * dependency id. The traversal is cycle-safe because an entry may itself be
     * used as a deferred callable dependency by another entry (or by a cycle).
     *
     * @param iterable<string> $dependencyIds
     * @param LookupIds|null $ownerChanges
     * @return list<string>
     */
    public function invalidateDependencies(
        iterable $dependencyIds,
        MutationRetirement $retirement,
        ?object $authority = null,
        ?array $ownerChanges = null,
    ): array {
        RuntimeCollaboratorOwnership::assertWritable($this, $authority);
        $entries = $this->dependentEntries($dependencyIds, $ownerChanges);
        foreach ($entries as $entry) {
            $this->invalidateChain($entry, $retirement);
        }
        return $entries;
    }

    /**
     * @param iterable<string> $dependencyIds
     * @param LookupIds|null $ownerChanges
     * @return list<string>
     */
    public function dependentEntries(iterable $dependencyIds, ?array $ownerChanges): array
    {
        $entries = [];
        foreach ($dependencyIds as $dependencyId) {
            $changed = $ownerChanges === null ? self::RESOLVABLE | self::PSR
                : (isset($ownerChanges['resolvable'][$dependencyId]) ? self::RESOLVABLE : 0)
                    | (isset($ownerChanges['psr'][$dependencyId]) ? self::PSR : 0);
            foreach ($this->dependents[$dependencyId] ?? [] as $entry => $modes) {
                if (($modes & $changed) !== 0) {
                    $entries[$entry] = true;
                }
            }
        }

        // Once a local result changes, every selection using it can be affected.
        $queue = array_map('strval', array_keys($entries));
        for ($offset = 0; isset($queue[$offset]); ++$offset) {
            $dependencyId = $queue[$offset];
            foreach ($this->dependents[$dependencyId] ?? [] as $entry => $_) {
                if (!isset($entries[$entry])) {
                    $entries[$entry] = true;
                    $queue[] = (string) $entry;
                }
            }
        }

        return $queue;
    }

    /** @throws DelegatorException */
    public function apply(
        string $id,
        mixed $entry,
        ContainerInterface $container,
        ?object $authority = null,
        ?CycleGuard $guard = null,
        ?DelegatorLookupScope $externalLookups = null,
    ): mixed {
        if (!isset($this->raw[$id])) {
            return $entry;
        }
        RuntimeCollaboratorOwnership::assertWritable($this, $authority);

        $callables = $this->callables[$id] ?? null;
        if ($callables === null) {
            $revision = $this->revisions[$id] ?? 0;
            $lookupVersion = EntryLookupRevision::current();
            $refine = isset($this->refinableDependencies[$id]);
            $lookup = $this->lookup !== null && $refine
                ? new CallableDependencyLookup($this->lookup)
                : null;
            $standaloneDependencies = $this->lookup === null && $refine ? [] : null;
            $resolver = $lookup === null ? $this->callableResolver : new CallableResolver($lookup);
            $selection = $externalLookups ?? ($this->selectionLookups)?->__invoke();
            $owners = [];
            $observed = [];
            $previous = $selection?->replace(function (string $dependency, bool $requireResolvable, int $owner = 0) use ($id, &$observed, &$owners): void {
                $mode = $requireResolvable ? self::RESOLVABLE : self::PSR;
                if ($owner !== 0) {
                    $owners[$mode][$dependency] = $owner;
                    return;
                }
                if ($this->lookup !== null) {
                    return;
                }
                $observed[$dependency] = ($observed[$dependency] ?? 0) | $mode;
                // Publish the edge before the read. Mutations during selection
                // must invalidate both the callable and its pending result.
                $this->indexedDependencies[$id][$dependency] = true;
                $this->linkDependency($dependency, $id, $observed[$dependency]);
            });
            $publish = false;
            try {
                $callables = $this->resolveChain($id, $resolver, $standaloneDependencies);
                $publish = ($this->revisions[$id] ?? 0) === $revision && EntryLookupRevision::current() === $lookupVersion;
            } finally {
                $selection?->replace($previous);
                if (!$publish && $observed !== []) {
                    $this->indexDependencies($id, $this->registeredDependencies[$id] ?? []);
                }
            }
            if ($publish) {
                if ($lookup !== null) {
                    $dependencies = $lookup->dependencies;
                    // Exact string bindings can override the currently selected callable.
                    foreach ($this->raw[$id] as $registration) {
                        $specification = $registration['delegator'];
                        if (is_string($specification)) {
                            $dependencies[$specification] = true;
                        }
                    }
                    $this->indexDependencies($id, $dependencies);
                    if (count($callables) === 1 && $callables[0] === $this->raw[$id][0]['delegator']) {
                        // A native callable with its original route stays available.
                        $this->registeredDependencies[$id] = $dependencies;
                        unset($this->refinableDependencies[$id]);
                    }
                } elseif ($standaloneDependencies !== null || $observed !== []) {
                    $dependencies = $standaloneDependencies ?? $this->registeredDependencies[$id] ?? [];
                    $this->indexDependencies($id, $dependencies + array_fill_keys(array_keys($observed), true), $observed);
                }
                if ($owners !== []) {
                    $this->owners[$id] = $owners;
                }
                $this->callables[$id] = $callables;
            }
        }
        foreach ($callables as $callable) {
            try {
                // A qualified array needs native capture for direct invocation.
                // Keep the original cached route: a static closure does not own
                // the object receiver or preserve its retirement lifetime.
                $invoke = is_array($callable) && str_contains($callable[1], '::')
                    ? Closure::fromCallable($callable)
                    : $callable;
                // Selection or callable capture may have started an initializer.
                $guard?->assertNotInitializing($entry, $id);
                $entry = $invoke($entry, $container);
            } catch (Throwable $e) {
                throw self::delegationFailure($id, $e);
            }
        }
        return $entry;
    }

    private static function delegationFailure(string $id, Throwable $error): Throwable
    {
        // The enclosing lookup owns missing-dependency diagnostics.
        return $error instanceof ExceptionInterface || $error instanceof NotFoundExceptionInterface
            ? $error
            : DelegatorException::forEntry($id, $error);
    }

    /**
     * @param array<string, true> $dependencies
     * @param array<string, int> $observed
     */
    private function indexDependencies(string $id, array $dependencies, array $observed = []): void
    {
        foreach (array_diff_key($this->indexedDependencies[$id] ?? [], $dependencies) as $dependency => $_) {
            unset($this->dependents[$dependency][$id]);
            if ($this->dependents[$dependency] === []) {
                unset($this->dependents[$dependency], $this->dependencyOrders[$dependency]);
            }
        }
        foreach ($dependencies as $dependency => $_) {
            $this->linkDependency($dependency, $id, $observed[$dependency] ?? self::RESOLVABLE);
        }
        $this->indexedDependencies[$id] = $dependencies;
    }

    private function linkDependency(string|int $dependency, string $entry, int $modes = self::RESOLVABLE): void
    {
        $this->dependencyOrders[$dependency] ??= $this->dependencyOrder++;
        $this->dependents[$dependency][$entry] = $modes;
    }

    /**
     * @param array<string,true>|null $standaloneDependencies
     * @return list<callable>
     */
    private function resolveChain(
        string $id,
        CallableResolverInterface $resolver,
        ?array &$standaloneDependencies,
    ): array {
        $callables = [];
        foreach ($this->raw[$id] as ['delegator' => $delegator, 'dependencies' => $dependencies]) {
            try {
                if ($delegator instanceof Closure || (!is_string($delegator) && self::isNativeCallable($delegator))) {
                    $callables[] = $delegator;
                    continue;
                }
                $resolved = $resolver->resolve($delegator);
                $callables[] = is_array($resolved) ? snapshot_callable_slots($resolved) : $resolved;
                // The supplied executor can use the owner while resolving
                // even when it returns a native callable.
                if ($standaloneDependencies !== null) {
                    foreach ($dependencies as $dependencyId) {
                        $standaloneDependencies[$dependencyId] = true;
                    }
                }
            } catch (Throwable $e) {
                throw self::delegationFailure($id, $e);
            }
        }
        return $callables;
    }

    /** @return list<string> */
    private function dependencyIds(mixed $delegator): array
    {
        if (is_string($delegator)) {
            if ($delegator === '') {
                return [];
            }

            $ids = [$delegator => true];
            if (str_contains($delegator, '::')) {
                $nativeOwner = substr($delegator, 0, (int) strrpos($delegator, '::'));
                // Engine aliases can contain delimiters. A loaded native callable
                // bypasses container owner lookup, including the first prefix.
                $nativeRoute = (class_exists($nativeOwner, false) || interface_exists($nativeOwner, false))
                    && self::isNativeCallable($delegator);

                [$owner, $method] = explode('::', $delegator, 2);
                if ($owner !== '' && $method !== '') {
                    // The interface probe can autoload a class after the first probe failed.
                    // Qualified method shorthand resolves through the service receiver.
                    $isNativeStatic = $nativeRoute || ((class_exists($owner) || interface_exists($owner) || class_exists($owner, false))
                        && !str_contains($method, '::')
                        && self::isNativeCallable([$owner, $method]));
                    if (!$isNativeStatic || $this->lookup === null) {
                        // An unresolved class can later require a service lookup.
                        // A supplied standalone executor can also use that service
                        // when a native static route is already available.
                        $ids[$owner] = true;
                    }
                }
            }
            return array_map('strval', array_keys($ids));
        }

        if (is_service_method_pair($delegator) && !self::isNativeCallable($delegator)) {
            return [$delegator[0]];
        }

        return [];
    }

    /** @phpstan-assert-if-true callable $specification */
    private static function isNativeCallable(mixed $specification): bool
    {
        return is_public_callable($specification, deferAbstractDispatch: true);
    }
}
