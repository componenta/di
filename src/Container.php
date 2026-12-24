<?php

declare(strict_types=1);

namespace Componenta\DI;

use Closure;
use Componenta\DI\Definition\DefinitionInterface;
use Componenta\DI\Exception\CircularDependencyException;
use Componenta\DI\Exception\ExceptionInterface;
use Componenta\DI\Exception\InvalidConfigurationException;
use Componenta\DI\Exception\NotFoundException;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\Internal\AliasResolver;
use Componenta\DI\Internal\ContainerEntryOperations;
use Componenta\DI\Internal\ContainerProxyFactory;
use Componenta\DI\Internal\CycleGuard;
use Componenta\DI\Internal\DelegatorLookupScope;
use Componenta\DI\Internal\DelegatorRegistry;
use Componenta\DI\Internal\EntryCache;
use Componenta\DI\Internal\EntryLookupRevision;
use Componenta\DI\Internal\ExternalContainerRegistry;
use Componenta\DI\Internal\ExternalDependencyInspection;
use Componenta\DI\Internal\ExternalLookupProbes;
use Componenta\DI\Internal\MutationRetirement;
use Componenta\DI\Internal\ProtectedServiceIds;
use Componenta\DI\Internal\Resolver\Entry\AttachedEntryBindings;
use Componenta\DI\Internal\Resolver\Entry\CompositeAttachment;
use Componenta\DI\Internal\RuntimeCollaboratorOwnership;
use Componenta\DI\Resolver\Entry\CompositeResolver;
use Componenta\DI\Resolver\Entry\EntryParameters;
use Componenta\DI\Resolver\Entry\EntryResolverInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Throwable;

use function Componenta\DI\Internal\require_lazy_callback;
use function Componenta\DI\Internal\snapshot_callable_slots;

/**
 * PSR-11 container and fresh-resolution façade.
 *
 * @phpstan-import-type LookupIds from ExternalLookupProbes
 */
final class Container extends ContainerEntryOperations implements
    ContainerInterface,
    FactoryInterface,
    CallableExecutorInterface,
    ProxyFactoryInterface
{
    private readonly AliasResolver $aliases;
    private readonly CallableExecutorInterface $callableExecutor;
    private readonly EntryCache $cache;
    private readonly DelegatorRegistry $delegators;
    private ?DelegatorLookupScope $delegatorLookups = null;
    private ?ExternalContainerRegistry $externalContainers = null;
    private readonly CycleGuard $cycleGuard;
    private ?CycleGuard $lookupGuard = null;
    private ?ExternalLookupProbes $providerProbes = null;
    /** @var array<string,array<string,array{string,bool}>> Delegator ownership decisions that need the published registry. */
    private array $pendingOwners = [];
    /** @var (Closure(string):void)|null */
    private ?Closure $recordSharedLookup = null;
    private readonly CycleGuard $resolvedEntryGuard;
    private readonly ProxyFactoryInterface $proxyFactory;
    private readonly AttachedEntryBindings $resolver;
    private readonly object $runtimeAuthority;

    /**
     * @param array<string,string> $aliases
     * @param array<array-key,mixed> $services
     */
    public function __construct(
        EntryResolverInterface $resolver,
        CallableExecutorInterface $callableExecutor,
        array $aliases = [],
        array $services = [],
        ?ProxyFactoryInterface $proxyFactory = null,
    ) {
        $routes = new AliasResolver($aliases);
        $cache = new EntryCache();
        foreach ($services as $id => $service) {
            $id = (string) $id;
            self::assertMutableId($id, 'service');
            $canonical = $routes->resolve($id);
            if (ProtectedServiceIds::contains($id) || ProtectedServiceIds::contains($canonical)) {
                throw new InvalidConfigurationException(sprintf('Cannot register a service for protected DI id "%s".', $canonical));
            }
            if ($cache->hasBase($canonical)) {
                throw new InvalidConfigurationException(sprintf(
                    'Canonical DI id "%s" has multiple bindings. Service "%s" conflicts with an earlier service.',
                    $canonical,
                    $id,
                ));
            }
            $cache->putBase($canonical, $service);
        }
        $this->assemble($resolver, $routes, $callableExecutor, cache: $cache, proxyFactory: $proxyFactory);
    }

    /** @param array<array-key,mixed> $bootstrapServices */
    protected function assemble(
        EntryResolverInterface $resolver,
        AliasResolver $aliases,
        CallableExecutorInterface $callableExecutor,
        ?EntryCache $cache = null,
        ?DelegatorRegistry $delegators = null,
        ?ExternalContainerRegistry $externalContainers = null,
        ?CycleGuard $cycleGuard = null,
        ?ProxyFactoryInterface $proxyFactory = null,
        array $bootstrapServices = [],
    ): void {
        $this->aliases = $aliases;
        $this->callableExecutor = $callableExecutor;
        $validatedAliasRevision = $aliases->validateProtectedRoutes();

        $core = [
            ContainerInterface::class => $this,
            FactoryInterface::class => $this,
            CallableInvokerInterface::class => $this,
            CallableResolverInterface::class => $this,
            CallableExecutorInterface::class => $this,
            ProxyFactoryInterface::class => $this,
            LazyObjectFactoryInterface::class => $this,
            VirtualProxyFactoryInterface::class => $this,
            self::class => $this,
        ];
        $validated = [];

        foreach ($bootstrapServices as $id => $service) {
            if (!is_string($id) || ($expected = ProtectedServiceIds::bootstrapType($id)) === null) {
                throw new InvalidConfigurationException(sprintf('Unsupported bootstrap service id "%s".', (string) $id));
            }
            if (!$service instanceof $expected) {
                throw new InvalidConfigurationException(sprintf(
                    'Bootstrap service "%s" must implement %s; got %s.',
                    $id,
                    $expected,
                    get_debug_type($service),
                ));
            }
            $validated[$id] = $service;
        }

        $root = $resolver instanceof CompositeResolver ? $resolver : new CompositeResolver($resolver);

        $this->cache = $cache ?? new EntryCache();
        $this->delegators = $delegators ?? new DelegatorRegistry($this, selectionLookups: $this->selectionLookups(...));
        $this->externalContainers = $externalContainers;
        $this->cycleGuard = $cycleGuard ?? new CycleGuard();
        $this->resolvedEntryGuard = new CycleGuard();
        $proxies = $proxyFactory instanceof ContainerProxyFactory
            ? $proxyFactory
            : new ContainerProxyFactory($proxyFactory ?? new ProxyFactory());

        $ownership = new RuntimeCollaboratorOwnership(
            $aliases,
            $this->cache,
            $this->delegators,
            $this->cycleGuard,
            $externalContainers,
            $validatedAliasRevision,
        );
        // Attach the root and its collaborators after loading helpers, before publishing core values.
        $this->resolver = CompositeAttachment::toContainer($root, $ownership);
        $this->runtimeAuthority = $ownership->authority;
        $this->proxyFactory = $proxies->forContainer($this->cycleGuard, $this->runtimeAuthority);

        // Supplied core seeds can reenter from destructors. Publish the complete
        // core only after every collaborator is ready, then release old values.
        $replacedCore = [];
        foreach ($core + $validated as $id => $service) {
            if ($this->cache->tryGetBase($id, $previous)) {
                $replacedCore[] = $previous;
            }
            $this->cache->putBase($id, $service, $this->runtimeAuthority);
        }
        unset($previous, $replacedCore);
    }

    public function get(string $id): mixed
    {
        try {
            if ($this->externalContainers === null && $this->tryGetResolvedEntry($id, $entry, recordLookup: true)) {
                return $entry;
            }
        } catch (Throwable $e) {
            throw self::entryResolutionFailure($id, $e);
        }

        return $this->getEntry($id, requireResolvable: false);
    }

    protected function getEntry(string $id, bool $requireResolvable): mixed
    {
        try {
            $delegatorObservation = $this->delegatorLookups?->beginLookup($id, $requireResolvable);
            if (isset($this->pendingOwners[$id])) {
                $this->refreshOwners($id);
            }
            // A nested refresh can retire the old value before this lookup consumes it.
            $this->providerProbes?->trackLookup($id, requireResolvable: $requireResolvable);
            $entryId = null;
            if ($this->externalContainers !== null) {
                $routingRevision = $this->aliases->revision;
                $entryId = $this->aliases->resolve($id);
                if (!ProtectedServiceIds::contains($id) && !ProtectedServiceIds::contains($entryId)) {
                    $this->cycleGuard->assertInactive(CycleGuard::externalKey($id));
                    $probes = $this->providerProbes ?? $this->externalLookupProbes();
                    $registry = $this->externalContainers;
                    $external = $registry->findOwning(
                        $id,
                        $this->externalInspectionGuard($routingRevision),
                        $requireResolvable,
                        $probes,
                        observeOwner: $delegatorObservation !== null,
                    );
                    // External has() may retarget aliases before local resolution.
                    if ($this->aliases->revision !== $routingRevision) {
                        $entryId = $this->aliases->resolve($id);
                    }
                    if ($external !== null && !ProtectedServiceIds::contains($entryId)) {
                        $delegatorObservation?->__invoke($id, $requireResolvable, spl_object_id($external));
                        return $this->retrieveExternal($probes, $external, $id, $requireResolvable);
                    }
                    $checkedProviderRevision = $registry->revision;
                }
            }

            if ($this->tryGetResolvedEntry($id, $entry)) {
                return $entry;
            }

            $entryId ??= $this->aliases->resolve($id);
            $aliasRevision = $this->aliases->revision;
            if ($this->tryResolveLocal($id, $entryId, $entry)) {
                return $entry;
            }

            $checkedProviderRevision = isset($checkedProviderRevision) && !ProtectedServiceIds::contains($entryId)
                ? $checkedProviderRevision
                : 0;
            if (($aliasRevision !== $this->aliases->revision
                    || ($this->externalContainers->revision ?? 0) > $checkedProviderRevision)
                && $this->tryResolveAfterMiss($id, $entryId, $requireResolvable, $checkedProviderRevision, $entry)
            ) {
                return $entry;
            }
        } catch (Throwable $e) {
            throw self::entryResolutionFailure($id, $e);
        } finally {
            if (isset($delegatorObservation)) {
                $this->delegatorLookups?->replace($delegatorObservation);
            }
        }

        throw NotFoundException::forService($id);
    }

    private function retrieveExternal(
        ExternalLookupProbes $probes,
        ContainerInterface $external,
        string $id,
        bool $requireResolvable,
    ): mixed {
        $key = CycleGuard::externalKey($id);
        $this->cycleGuard->enter($key, $this->runtimeAuthority, $id);
        try {
            $entry = $probes->retrieve($external, $id, $requireResolvable);
            $this->cycleGuard->assertNotInitializing($entry, $id);
            return $entry;
        } finally {
            $this->cycleGuard->leave($key, $this->runtimeAuthority);
        }
    }

    private function tryResolveAfterMiss(
        string $id,
        string $entryId,
        bool $requireResolvable,
        int $checkedProviderRevision,
        mixed &$entry,
    ): bool {
        $routes = [];
        // Only a lookup that selected no value follows a newer publication.
        while (true) {
            $currentId = $this->aliases->resolve($id);
            $localChanged = $currentId !== $entryId;
            $registry = $this->externalContainers;
            if ($registry !== null
                && $registry->revision > $checkedProviderRevision
                && !ProtectedServiceIds::contains($id)
                && !ProtectedServiceIds::contains($currentId)
            ) {
                $examinedId = $currentId;
                $baseRevision = $this->cache->baseRevision($examinedId);
                $declared = class_exists($examinedId, false);
                $this->cycleGuard->assertInactive(CycleGuard::externalKey($id));
                $probes = $this->providerProbes ?? $this->externalLookupProbes();
                $external = $registry->findOwning(
                    $id,
                    fn(string $dependencyId): bool => !$this->isProtectedDependency($dependencyId),
                    $requireResolvable,
                    $probes,
                    afterRevision: $checkedProviderRevision,
                );
                $currentId = $this->aliases->resolve($id);
                if (!ProtectedServiceIds::contains($currentId)) {
                    if ($external !== null) {
                        $entry = $this->retrieveExternal($probes, $external, $id, $requireResolvable);
                        return true;
                    }
                    $checkedProviderRevision = $registry->revision;
                }
                $localChanged = $localChanged
                    || $currentId !== $examinedId
                    || $baseRevision !== $this->cache->baseRevision($currentId)
                    || (!$declared && class_exists($currentId, false));
            }

            if ($this->tryGetResolvedEntry($id, $entry)) {
                return true;
            }
            if (!$localChanged) {
                return false;
            }

            $entryId = $currentId;
            $this->rememberRetriedRoute($id, $entryId, $routes);
            if ($this->tryResolveLocal($id, $entryId, $entry)) {
                return true;
            }
        }
    }

    private function tryGetResolvedEntry(string $id, mixed &$entry, bool $recordLookup = false): bool
    {
        if (!$this->cache->tryGetResolved($id, $entry)) {
            return false;
        }
        // A caller can catch a busy-entry exception and select a fallback based on this read.
        if ($recordLookup) {
            ($this->recordSharedLookup)?->__invoke($id);
        }
        $this->cycleGuard->assertNotInitializing($entry, $id);
        return true;
    }

    private function tryResolveLocal(string $id, string $entryId, mixed &$entry): bool
    {
        $this->enterRequestedEntry($id, $entryId);
        try {
            // A failed delegation can leave the last reference to a replaced
            // source here. Release it after the guard, inside getEntry's catch boundary.
            if (!$this->tryResolveAndStore($id, $entryId, $resolved)) {
                return false;
            }
            $entry = $resolved;
            return true;
        } finally {
            $this->resolvedEntryGuard->leaveShared($id);
        }
    }

    private function enterRequestedEntry(string $id, string $entryId): void
    {
        try {
            $this->resolvedEntryGuard->enterShared($id);
        } catch (CircularDependencyException $error) {
            // The execution stack also includes fresh and deferred dependencies.
            $this->cycleGuard->assertInactive(CycleGuard::delegatorKey($id));
            $this->cycleGuard->assertInactive(CycleGuard::sourceKey($entryId));
            throw $error;
        }
    }

    private static function entryResolutionFailure(string $id, Throwable $error): ExceptionInterface
    {
        return $error instanceof ExceptionInterface && !$error instanceof NotFoundExceptionInterface
            ? $error
            : ResolutionException::forService($id, $error);
    }

    /** @param array<array-key, array{int, int, bool}> $routes */
    private function rememberRetriedRoute(string $id, string $entryId, array &$routes): void
    {
        // A return to an earlier route is useful when its binding or availability changed.
        $state = [
            $this->cache->baseRevision($entryId),
            $this->externalContainers->revision ?? 0,
            class_exists($entryId, false),
        ];
        if (($routes[$entryId] ?? null) === $state) {
            throw CircularDependencyException::forService([$id, ...array_map(strval(...), array_keys($routes)), $entryId]);
        }
        $routes[$entryId] = $state;
    }

    private function tryResolveAndStore(string $requestedId, string $entryId, mixed &$entry): bool
    {
        $requestedRevision = $this->cache->resolvedRevision($requestedId);
        $baseRevision = $this->cache->baseRevision($entryId);
        $lookupRevision = EntryLookupRevision::current();
        if (!$this->cache->tryGetBase($entryId, $entry)) {
            // Aliases share source creation, but each requested id owns its
            // delegator pipeline and may read another id once the source exists.
            $key = CycleGuard::sourceKey($entryId);
            $this->cycleGuard->enterShared($key, $this->runtimeAuthority, $entryId);
            try {
                $aliasRevision = $this->aliases->revision;
                $selected = $this->resolver->selectShared(
                    $entryId,
                    fn(): bool => $this->cache->tryGetBase($entryId, $published),
                );
                // Selection may publish a binding or retire the canonical ID by aliasing it.
                // Only a reachable canonical ID can adopt a new base revision.
                $selectedBaseRevision = $this->cache->baseRevision($entryId);
                if ($selectedBaseRevision !== $baseRevision && !$this->aliases->has($entryId)) {
                    $baseRevision = $selectedBaseRevision;
                }
                if ($this->aliases->revision === $aliasRevision || $this->aliases->resolve($requestedId) === $entryId) {
                    $requestedRevision = $this->cache->resolvedRevision($requestedId);
                }
                if (!$this->cache->tryGetBase($entryId, $entry)) {
                    if ($selected === null) {
                        return false;
                    }
                    $entry = $this->resolver->resolveSelectedShared($entryId, $selected, $requestedId);
                    $this->cycleGuard->assertNotInitializing($entry, $requestedId);
                    if ($this->cache->baseRevision($entryId) === $baseRevision && EntryLookupRevision::current() === $lookupRevision) {
                        $this->cache->putBase($entryId, $entry, $this->runtimeAuthority);
                        $baseRevision = $this->cache->baseRevision($entryId);
                    }
                }
            } finally {
                $this->cycleGuard->leaveShared($key, $this->runtimeAuthority);
            }
            // A factory replaced during its own call can release captures
            // that start initializing the returned object.
            unset($selected);
        }

        $this->cycleGuard->assertNotInitializing($entry, $requestedId);
        if ($this->delegators->hasPipeline($requestedId)) {
            $key = CycleGuard::delegatorKey($requestedId);
            $this->cycleGuard->enter($key, $this->runtimeAuthority, $requestedId);
            try {
                $entry = $this->delegators->apply(
                    $requestedId,
                    $entry,
                    $this,
                    $this->runtimeAuthority,
                    $this->cycleGuard,
                    $this->externalContainers === null ? null : $this->selectionLookups(),
                );
                // Assigning the result can run the replaced source's destructor.
                $this->cycleGuard->assertNotInitializing($entry, $requestedId);
            } finally {
                $this->cycleGuard->leave($key, $this->runtimeAuthority);
            }
        }
        // A factory or delegator may mutate bindings, including while suspended.
        // Its in-flight result must not repopulate an invalidated shared entry.
        // A nested lookup can also have selected a temporary route around an active provider.
        if ($this->cache->resolvedRevision($requestedId) === $requestedRevision
            && $this->cache->baseRevision($entryId) === $baseRevision
            && EntryLookupRevision::current() === $lookupRevision
        ) {
            $this->cache->putResolved($requestedId, $entryId, $entry, $this->runtimeAuthority);
        }

        return true;
    }

    /** @throws ExceptionInterface If availability could not be established. */
    public function has(string $id): bool
    {
        return $this->hasEntry($id, requireResolvable: false);
    }

    protected function hasEntry(string $id, bool $requireResolvable): bool
    {
        try {
            $delegatorObservation = $this->delegatorLookups?->beginLookup($id, $requireResolvable);
            $this->providerProbes?->trackLookup($id, 'availability', $requireResolvable);
            $entryId = $this->aliases->resolve($id);
            // Without external providers the canonical base already proves availability.
            // A protected route also takes precedence over external ownership checks.
            if (($this->externalContainers === null || ProtectedServiceIds::contains($entryId))
                && $this->cache->hasBase($entryId)
            ) {
                return true;
            }

            $localGuard = "\0has:" . $id;
            if ($this->externalContainers !== null
                && !ProtectedServiceIds::contains($id)
                && !ProtectedServiceIds::contains($entryId)
            ) {
                $routingRevision = $this->aliases->revision;
                $lookupGuard = $this->lookupGuard ??= new CycleGuard();
                if (!$lookupGuard->contains($localGuard)) {
                    $registry = $this->externalContainers;
                    $external = $registry->findOwning(
                        $id,
                        $this->externalInspectionGuard($routingRevision),
                        $requireResolvable,
                        $this->providerProbes ?? $this->externalLookupProbes(),
                        observeOwner: $delegatorObservation !== null,
                    );
                    // External has() may retarget aliases before local availability checks.
                    if ($this->aliases->revision !== $routingRevision) {
                        $entryId = $this->aliases->resolve($id);
                    }
                    if ($external !== null && !ProtectedServiceIds::contains($entryId)) {
                        $delegatorObservation?->__invoke($id, $requireResolvable, spl_object_id($external));
                        return true;
                    }
                    $checkedProviderRevision = $registry->revision;
                }
            }
            if ($this->cache->tryGetResolved($id, $resolved)
                || ($this->externalContainers !== null && $this->cache->hasBase($entryId))
            ) {
                return true;
            }

            // A registered definition wins before any fallback. Preserve recursive probe errors.
            if ($this->resolver->hasBinding($entryId)) {
                $this->lookupGuard?->assertInactive($localGuard);
                return true;
            }

            return $this->hasUncachedEntry(
                $id,
                $entryId,
                $localGuard,
                $requireResolvable,
                isset($checkedProviderRevision) && !ProtectedServiceIds::contains($entryId) ? $checkedProviderRevision : 0,
            );
        } catch (Throwable $e) {
            if ($requireResolvable) {
                return false;
            }
            throw self::entryResolutionFailure($id, $e);
        } finally {
            if (isset($delegatorObservation)) {
                $this->delegatorLookups?->replace($delegatorObservation);
            }
        }
    }

    private function hasUncachedEntry(
        string $id,
        string $entryId,
        string $localGuard,
        bool $requireResolvable,
        int $checkedProviderRevision,
    ): bool {
        $lookupGuard = $this->lookupGuard ??= new CycleGuard();
        $routes = [];
        while (true) {
            $lookupGuard->enter($localGuard, serviceId: $id);
            try {
                $revision = $this->aliases->revision;
                $hasSharedValue = fn(): bool => $this->cache->tryGetBase($entryId, $published);
                $available = $requireResolvable
                    ? $this->resolver->can($entryId, $hasSharedValue)
                    : $this->resolver->knows($entryId, $hasSharedValue);
            } finally {
                $lookupGuard->leave($localGuard);
            }
            $currentId = $revision === $this->aliases->revision ? $entryId : $this->aliases->resolve($id);
            $localChanged = $currentId !== $entryId;
            if ($localChanged) {
                if ($this->cache->tryGetResolved($id, $resolved) || $this->cache->tryGetBase($currentId, $base)) {
                    return true;
                }
            } elseif ($available || $hasSharedValue()) {
                return true;
            }

            $registry = $this->externalContainers;
            if ($registry !== null
                && $registry->revision > $checkedProviderRevision
                && !ProtectedServiceIds::contains($id)
                && !ProtectedServiceIds::contains($currentId)
            ) {
                // Check new providers before running another local fallback.
                $baseRevision = $this->cache->baseRevision($entryId);
                $declared = class_exists($entryId, false);
                $external = $registry->findOwning(
                    $id,
                    fn(string $dependencyId): bool => !$this->isProtectedDependency($dependencyId),
                    $requireResolvable,
                    $this->providerProbes ?? $this->externalLookupProbes(),
                    afterRevision: $checkedProviderRevision,
                );
                $currentId = $this->aliases->resolve($id);
                $protected = ProtectedServiceIds::contains($currentId);
                if (($external !== null && !$protected)
                    || $this->cache->tryGetResolved($id, $resolved)
                    || $this->cache->tryGetBase($currentId, $base)
                ) {
                    return true;
                }
                if ($currentId === $entryId
                    && $baseRevision === $this->cache->baseRevision($entryId)
                    && ($declared || !class_exists($entryId, false))
                ) {
                    return $available;
                }
                if (!$protected) {
                    $checkedProviderRevision = $registry->revision;
                }
            } elseif (!$localChanged) {
                return false;
            }

            $entryId = $currentId;
            $this->rememberRetriedRoute($id, $entryId, $routes);
        }
    }

    public function set(string $id, mixed $entry): void
    {
        self::assertMutableId($id, 'entry');
        $canonical = $this->aliases->resolve($id);
        if (ProtectedServiceIds::contains($id) || ProtectedServiceIds::contains($canonical)) {
            throw new InvalidConfigurationException(sprintf('Cannot replace protected DI id "%s".', $id));
        }

        $binding = null;
        if ($entry instanceof DefinitionInterface) {
            try {
                $binding = $this->resolver->prepare($canonical, $entry);
            } catch (ExceptionInterface $e) {
                throw $e;
            } catch (Throwable $e) {
                throw new InvalidConfigurationException(
                    sprintf('Failed to register a definition for DI id "%s".', $id),
                    previous: $e,
                );
            }
        }

        $retirement = new MutationRetirement($canonical);
        // A nested alias can retire this binding before its validation completes.
        if ($this->aliases->has($canonical)) {
            return;
        }

        // Registration and helper autoloading may retarget deferred dependencies.
        $affected = $this->deferredDependenciesResolvingTo($canonical);
        // Invalidate the requested pipeline only if it still reads the selected binding.
        $affectedId = $this->aliases->resolve($id) === $canonical ? $id : $canonical;
        $observing = $this->providerProbes?->observesReads() === true;
        // The previous binding may already be known without creating its value.
        $availabilityChanged = $observing
            && !$this->cache->hasBase($canonical)
            && !$this->resolver->hasBinding($canonical);
        $sameScalarBase = $observing && (is_scalar($entry) || $entry === null)
            && $this->cache->hasSameScalarBase($canonical, $entry);
        if ($binding !== null) {
            $this->resolver->publish($binding, $retirement);
            $this->cache->removeBase($canonical, $retirement, $this->runtimeAuthority);
        } else {
            $this->cache->replaceBase($canonical, $entry, $retirement, $this->runtimeAuthority);
        }
        $this->invalidate($affectedId, $canonical, $retirement);
        $invalidated = $this->invalidateDeferredDelegators($affected, $retirement);
        $recheck = $this->providerProbes?->invalidate(
            invalidated: $invalidated,
            canonicalBinding: $canonical,
            availabilityChanged: $availabilityChanged,
            baseValueChanged: !$sameScalarBase,
            definitionChanged: $binding !== null,
        );
        $this->deferOwnerChecks($recheck);
        $retirement->release();
    }

    /**
     * @param non-empty-string $entry
     * @param array<string|int, mixed> $params
     */
    public function make(string $entry, array $params = []): object
    {
        return $this->makeEntry($entry, $params);
    }

    /** @param array<string|int,mixed>|EntryParameters $params */
    protected function makeEntry(string $entry, array|EntryParameters $params): object
    {
        try {
            $this->providerProbes?->trackLookup($entry, 'definition');
            $resolved = $this->aliases->resolve($entry);
            $key = CycleGuard::sourceKey($resolved);
            $this->cycleGuard->enter($key, $this->runtimeAuthority, $resolved);

            try {
                $instance = $this->resolver->resolve($resolved, $params);

                if (!is_object($instance)) {
                    throw ResolutionException::forNonObject($resolved, get_debug_type($instance));
                }

                $this->cycleGuard->assertNotInitializing($instance, $entry);
                return $instance;
            } finally {
                $this->cycleGuard->leave($key, $this->runtimeAuthority);
            }
        } catch (ExceptionInterface $e) {
            throw $e;
        } catch (NotFoundExceptionInterface $e) {
            throw NotFoundException::forService($entry, $e);
        } catch (Throwable $e) {
            throw ResolutionException::forService($entry, $e);
        }
    }

    /** @param array<string|int, mixed> $params */
    public function call(mixed $callable, array $params = []): mixed
    {
        return $this->callableExecutor->call($callable, $params);
    }

    public function resolve(mixed $callable): callable
    {
        return $this->callableExecutor->resolve($callable);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param (callable(T): void)|array{1:non-empty-string,0:non-empty-string|object} $initializer
     * @return T
     */
    public function makeLazy(string $class, callable|array $initializer): object
    {
        if (is_array($initializer)) {
            $initializer = require_lazy_callback($initializer, 'Lazy initializer');
        }
        return $this->proxyFactory->makeLazy($class, $initializer);
    }

    /**
     * @template TProxy of object
     * @param class-string<TProxy> $class
     * @param (callable(TProxy): object)|array{1:non-empty-string,0:non-empty-string|object} $factory
     * @return TProxy
     */
    public function makeProxy(string $class, callable|array $factory): object
    {
        if (is_array($factory)) {
            $factory = require_lazy_callback($factory, 'Proxy factory');
        }
        return $this->proxyFactory->makeProxy($class, $factory);
    }

    public function addContainer(ContainerInterface $container): void
    {
        if ($container === $this) {
            throw new InvalidConfigurationException('The container cannot delegate lookups to itself.');
        }
        if ($this->externalContainers !== null && $this->externalContainers->contains($container)) {
            return;
        }

        $retirement = new MutationRetirement(null);
        // Helper autoloaders may publish nested registrations before inspection.
        $externalContainers = $this->externalContainers ?? new ExternalContainerRegistry();
        try {
            $affected = new ExternalDependencyInspection(
                $this->delegators,
                fn(): ?ExternalContainerRegistry => $this->externalContainers,
                fn(string $id): bool => !$this->isProtectedDependency($id),
                $this->providerProbes ?? $this->externalLookupProbes(),
            )->takenOverBy($container);
        } catch (ExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new InvalidConfigurationException(
                'Failed to inspect an external container while registering it.',
                previous: $e,
            );
        }

        if ($this->externalContainers !== null && $this->externalContainers->contains($container)) {
            return;
        }

        ($this->externalContainers ??= $externalContainers)->register($container, $this->runtimeAuthority);
        $immediate = $affected['lookups'];
        $this->deferOwnerChecks($affected['recheck']);
        foreach ($affected['recheck'] as $mode => $ids) {
            $immediate[$mode] = array_diff_key($immediate[$mode], $ids);
        }
        $invalidated = $this->invalidateDeferredDelegators($affected['delegators'], $retirement, $immediate);
        $this->providerProbes?->invalidate(
            appending: true,
            invalidated: $invalidated,
            ownerChanges: $affected['lookups'],
            pending: $affected['pending'],
        );
        $retirement->release();
    }

    /** @param LookupIds|null $decisions */
    private function deferOwnerChecks(?array $decisions): void
    {
        if ($decisions === null) {
            return;
        }
        $seen = [];
        while ($decisions !== ExternalLookupProbes::EMPTY_IDS) {
            $entries = [];
            foreach ($decisions as $mode => $ids) {
                foreach ($ids as $key => $_) {
                    $id = (string) $key;
                    if (isset($seen[$mode][$id])) {
                        continue;
                    }
                    $seen[$mode][$id] = true;
                    $changes = ExternalLookupProbes::EMPTY_IDS;
                    $changes[$mode][$id] = true;
                    foreach ($this->delegators->dependentEntries([$id], $changes) as $entry) {
                        $this->pendingOwners[$entry][$mode . ':' . $id] = [$id, $mode === 'resolvable'];
                        $entries[$entry] = true;
                    }
                }
            }
            if ($entries === []) {
                return;
            }
            // A different provider can consult an already cached chain via get().
            $decisions = $this->providerProbes?->ownersReadingValues($entries) ?? ExternalLookupProbes::EMPTY_IDS;
        }
    }

    private function refreshOwners(string $entry): void
    {
        $registry = $this->externalContainers;
        if ($registry === null) {
            return;
        }
        $probes = $this->providerProbes ?? $this->externalLookupProbes();
        $guard = "\0owner:" . $entry;
        $this->cycleGuard->enter($guard, $this->runtimeAuthority, $entry);
        try {
            while (($key = array_key_first($this->pendingOwners[$entry] ?? [])) !== null) {
                [$id, $requireResolvable] = $this->pendingOwners[$entry][$key];
                do {
                    $membership = $registry->revision;
                    $revision = EntryLookupRevision::current();
                    $owner = $registry->findOwning(
                        $id,
                        fn(string $dependency): bool => !$this->isProtectedDependency($dependency),
                        $requireResolvable,
                        $probes,
                        observeOwner: true,
                    );
                    // A concurrent append can supersede an ownership probe
                    // even when it leaves the selected provider unchanged.
                } while ($membership !== $registry->revision && isset($this->pendingOwners[$entry][$key]));
                // A provider can publish unrelated values during has(). Only
                // incomplete reads or changed owners invalidate this chain.
                if (!isset($this->pendingOwners[$entry][$key])) {
                    // A nested lookup or another Fiber already refreshed this chain.
                    continue;
                }
                unset($this->pendingOwners[$entry][$key]);
                if ($revision !== EntryLookupRevision::current() || $this->delegators->ownerChanged($id, $requireResolvable, $owner)) {
                    $changes = ExternalLookupProbes::EMPTY_IDS;
                    $changes[$requireResolvable ? 'resolvable' : 'psr'][$id] = true;
                    $retirement = new MutationRetirement(null);
                    $invalidated = $this->invalidateDeferredDelegators([$id], $retirement, $changes);
                    $probes->invalidate(invalidated: $invalidated, ownerChanges: $changes);
                    $retirement->release();
                }
            }
            if (($this->pendingOwners[$entry] ?? []) === []) {
                unset($this->pendingOwners[$entry]);
            }
        } finally {
            $this->cycleGuard->leave($guard, $this->runtimeAuthority);
        }
    }

    /**
     * Refreshes delegators that can read externally changed entries.
     * The provider publishes its changes before reporting the affected IDs.
     */
    public function notifyExternalEntriesChanged(ContainerInterface $provider, string ...$ids): void
    {
        $external = $this->externalContainers;
        if ($external === null || !$external->contains($provider)) {
            throw new InvalidConfigurationException('External entry changes require a registered provider.');
        }
        $affected = [];
        $externalIds = [];
        foreach ($ids as $id) {
            self::assertMutableId($id, 'external entry');
            if (!$this->isProtectedDependency($id)) {
                $externalIds[] = $id;
                if ($this->delegators->dependsOn($id)) {
                    $affected[] = $id;
                }
            }
        }
        if ($externalIds !== []) {
            $this->providerProbes?->notify($externalIds);
        }
        if ($affected === []) {
            return;
        }

        $retirement = new MutationRetirement(null);
        $invalidated = $this->invalidateDeferredDelegators($affected, $retirement);
        $this->providerProbes?->noteInvalidatedEntries($invalidated);
        $retirement->release();
    }

    public function alias(string $alias, string $target): void
    {
        if (ProtectedServiceIds::contains($alias)) {
            throw new InvalidConfigurationException(sprintf('Cannot replace protected DI alias "%s".', $alias));
        }

        $retirement = new MutationRetirement($alias);
        // Only this edge and the aliases leading to it can change destination.
        do {
            $revision = $this->aliases->revision;
            $previousTarget = $this->aliases->resolve($alias);
            $canonical = $this->aliases->validateTarget($alias, $target);
            $affected = $this->aliases->affectedIds($alias);
            if (ProtectedServiceIds::contains($canonical)
                && ($delegatorId = $this->delegators->firstDelegatedEntryAmong($affected)) !== null
            ) {
                throw new InvalidConfigurationException(sprintf(
                    'Cannot retarget delegator for id "%s" to protected DI id "%s".',
                    $delegatorId,
                    $canonical,
                ));
            }
            $changedDependencies = $canonical === $previousTarget ? [] : $this->delegators->dependenciesAmong($affected);
            $hidesCanonical = !$this->aliases->has($alias);
        } while (!$this->aliases->publishValidated($alias, $target, $revision, $this->runtimeAuthority, $affected));

        if ($hidesCanonical) {
            $this->resolver->retire($alias, $retirement);
            $this->cache->removeBase($alias, $retirement, $this->runtimeAuthority);
        }
        if ($canonical !== $previousTarget) {
            foreach ($affected as $changedId => $_) {
                $this->invalidateRequested((string) $changedId, $previousTarget, $retirement);
            }
        }
        $invalidated = $this->invalidateDeferredDelegators($changedDependencies, $retirement);
        $recheck = $this->providerProbes?->invalidate(
            invalidated: $invalidated,
            directChanges: $canonical === $previousTarget ? [] : $affected,
        );
        $this->deferOwnerChecks($recheck);
        $retirement->release();
    }

    /** @param callable|string|array{0: object|string, 1: string} $delegator */
    public function delegator(string $id, callable|string|array $delegator): void
    {
        self::assertMutableId($id, 'delegator');
        // Even the first mutation can autoload a helper before admission.
        if (is_array($delegator)) {
            $delegator = snapshot_callable_slots($delegator);
        }
        $canonical = $this->aliases->resolve($id);
        if (ProtectedServiceIds::contains($id) || ProtectedServiceIds::contains($canonical)) {
            throw new InvalidConfigurationException(sprintf('Cannot decorate protected DI id "%s".', $id));
        }

        $retirement = new MutationRetirement($id);
        try {
            $prepared = $this->delegators->prepare($id, $delegator);
            // Preparing a callable may autoload code that retargets this alias.
            $canonical = $this->aliases->resolve($id);
            if (ProtectedServiceIds::contains($canonical)) {
                throw new InvalidConfigurationException(sprintf('Cannot decorate protected DI id "%s".', $id));
            }
        } catch (ExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new InvalidConfigurationException(
                sprintf('Failed to register a delegator for DI id "%s".', $id),
                previous: $e,
            );
        }
        $this->delegators->register($id, $prepared, $retirement, $this->runtimeAuthority);
        $this->invalidateRequested($id, $canonical, $retirement);
        $invalidated = $this->invalidateDeferredDelegators([$id], $retirement);
        $this->providerProbes?->invalidate(invalidated: [$id, ...$invalidated]);
        $retirement->release();
    }

    private static function assertMutableId(string $id, string $kind): void
    {
        if ($id === '') {
            throw new InvalidConfigurationException(sprintf('Cannot register %s with an empty DI id.', $kind));
        }
    }

    private function invalidate(string $id, string $canonical, MutationRetirement $retirement): void
    {
        $this->cache->invalidate($id, $canonical, $retirement, $this->runtimeAuthority);
        $this->delegators->invalidate($id, $retirement, $this->runtimeAuthority);
        if ($canonical !== $id) {
            $this->delegators->invalidate($canonical, $retirement, $this->runtimeAuthority);
        }
    }

    private function invalidateRequested(string $id, string $canonical, MutationRetirement $retirement): void
    {
        unset($this->pendingOwners[$id]);
        $this->cache->invalidateRequested($id, $canonical, $retirement, $this->runtimeAuthority);
        $this->delegators->invalidate($id, $retirement, $this->runtimeAuthority);
    }

    private function externalLookupProbes(): ExternalLookupProbes
    {
        $probes = $this->providerProbes ??= new ExternalLookupProbes(
            $this->aliases,
            $this->delegators,
            fn(string $id, bool $resolvable): ?ContainerInterface => $this->externalContainers?->findOwning(
                $id,
                fn(string $dependency): bool => !$this->isProtectedDependency($dependency),
                $resolvable,
                $this->providerProbes ?? $this->externalLookupProbes(),
            ),
        );
        $this->recordSharedLookup ??= $probes->trackLookup(...);
        return $probes;
    }

    private function selectionLookups(): DelegatorLookupScope
    {
        if ($this->delegatorLookups === null) {
            $scope = $this->delegatorLookups = new DelegatorLookupScope();
            $this->recordSharedLookup = function (string $id) use ($scope): void {
                $this->providerProbes?->trackLookup($id);
                $scope->record($id);
            };
        }
        return $this->delegatorLookups;
    }

    /** @return list<string> */
    private function deferredDependenciesResolvingTo(string $canonical): array
    {
        $dependencyCount = $this->delegators->dependencyCount;
        if ($dependencyCount === 0) {
            return [];
        }

        $family = $this->aliases->affectedIds($canonical, $dependencyCount);
        if ($family !== null) {
            return $this->delegators->dependenciesAmong($family);
        }

        // A binding can serve many aliases while only a few delegators depend
        // on them. Bound the reverse walk by the size of the dependency index.
        $dependencies = [];
        foreach ($this->delegators->deferredDependencies() as $dependency) {
            if ($this->aliases->resolve($dependency) === $canonical) {
                $dependencies[] = $dependency;
            }
        }
        return $dependencies;
    }

    /**
     * The requested route was already checked. Only an alias change during
     * an external callback can make it protected before the next probe.
     *
     * @return Closure(string):bool
     */
    private function externalInspectionGuard(int $routingRevision): Closure
    {
        return fn(string $id): bool => $this->aliases->revision === $routingRevision
            || !$this->isProtectedDependency($id);
    }

    /**
     * Reentrant ownership callbacks can retarget aliases between queries.
     * @phpstan-impure
     */
    private function isProtectedDependency(string $id): bool
    {
        return ProtectedServiceIds::contains($id)
            || ProtectedServiceIds::contains($this->aliases->resolve($id));
    }

    /**
     * @param iterable<string> $dependencyIds
     * @param LookupIds|null $ownerChanges
     * @return list<string>
     */
    private function invalidateDeferredDelegators(
        iterable $dependencyIds,
        MutationRetirement $retirement,
        ?array $ownerChanges = null,
    ): array {
        $invalidated = $this->delegators->invalidateDependencies($dependencyIds, $retirement, $this->runtimeAuthority, $ownerChanges);
        foreach ($invalidated as $entryId) {
            try {
                $canonical = $this->aliases->resolve($entryId);
            } catch (Throwable) {
                $canonical = $entryId;
            }
            $this->invalidateRequested($entryId, $canonical, $retirement);
        }
        return $invalidated;
    }

    private function __clone() {}
}
