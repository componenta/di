<?php

declare(strict_types=1);

namespace Componenta\DI\Internal;

use Closure;
use Componenta\DI\Container;
use Fiber;
use Psr\Container\ContainerInterface;
use WeakMap;

/**
 * Owns the active external probes for each lookup execution and entry ID.
 *
 * A scope starts with just its ID. Nested reads and matching notifications
 * extend it only while the operation is in flight.
 *
 * @phpstan-type ReadRevisions array{value:array<string,int>,availability:array<string,int>,definition:array<string,int>}
 * @phpstan-type LookupReads array{psr:ReadRevisions,resolvable:ReadRevisions}
 * @phpstan-type LookupIds array{psr:array<array-key,true>,resolvable:array<array-key,true>}
 * @phpstan-type PendingOwners array<string,array{string,bool,?ContainerInterface}>
 * @phpstan-type ObservedLookup array{id:?string,registryRevision:?int,reads:LookupReads,superseded:bool,retrieval:bool,pending?:PendingOwners}
 * @phpstan-type LookupObservation string|ObservedLookup|null
 * @internal
 */
final class ExternalLookupProbes
{
    private const array EMPTY_REVISIONS = ['value' => [], 'availability' => [], 'definition' => []];
    public const array EMPTY_READS = ['psr' => self::EMPTY_REVISIONS, 'resolvable' => self::EMPTY_REVISIONS];
    public const array EMPTY_IDS = ['psr' => [], 'resolvable' => []];

    /** @var array<string,ExternalProbeState> */
    private array $main = [];
    /** @var WeakMap<object,array<string,ExternalProbeState>> */
    private readonly WeakMap $fibers;
    /** @var list<LookupObservation> */
    private array $mainObservations = [];
    /** @var WeakMap<object,list<LookupObservation>> */
    private readonly WeakMap $fiberObservations;
    /** @var array<int,ExternalDependencyInspection> */
    private array $ownershipObservers = [];
    /** @var LookupReads Mutation revisions for IDs read by live registrations. */
    private array $registrationReads = self::EMPTY_READS;
    /** @var array<'psr'|'resolvable',array<string,LookupReads>> Reads made by has() while selecting a delegator dependency. */
    private array $ownerReads = [];
    public private(set) int $revision = 0;
    public private(set) int $confirmationRevision = 0;
    public private(set) int $membershipRevision = 0;

    /** @param Closure(string,bool):?ContainerInterface $resolveOwner */
    public function __construct(
        private readonly AliasResolver $aliases,
        private readonly DelegatorRegistry $delegators,
        private readonly Closure $resolveOwner,
    ) {
        $this->fibers = new WeakMap();
        $this->fiberObservations = new WeakMap();
    }

    public function start(string $id): ExternalProbeState
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            $state = $this->main[$id] ??= new ExternalProbeState();
            $this->mainObservations[] = $id;
            return $state;
        }

        $state = $this->fiberState($id, $fiber);
        $this->pushFiberObservation($fiber, $id);
        return $state;
    }

    public function finish(string $id, ExternalProbeState $state, bool $skipped, ?bool $ownerMode): void
    {
        $fiber = Fiber::getCurrent();
        $observation = $fiber === null ? array_pop($this->mainObservations) : $this->popFiberObservation($fiber);
        if ($state->finish()) {
            $this->release($id, $fiber);
        }
        // A new provider can own any ID consulted by has(). Local changes
        // invalidate only the reads they affect, just as they do during get().
        if ($skipped || (is_array($observation) && ($observation['superseded']
            || ($observation['registryRevision'] !== null && $observation['registryRevision'] < $this->membershipRevision)))
        ) {
            // The selected route can finish. A skipped or superseded ownership
            // answer cannot supply a result to a shared cache.
            EntryLookupRevision::markIncomplete();
        } elseif ($ownerMode !== null) {
            // The provider can change during its subsequent get(), before
            // the chain is cached. Remember only IDs, never the values read.
            $this->rememberOwnerReads($id, $ownerMode, is_array($observation) ? $observation['reads'] : self::EMPTY_READS);
        }
    }

    /** @param LookupReads $reads */
    public function rememberOwnerReads(string $id, bool $requireResolvable, array $reads): void
    {
        $mode = $requireResolvable ? 'resolvable' : 'psr';
        if ($reads !== self::EMPTY_READS) {
            $this->ownerReads[$mode][$id] = $reads;
        } elseif (isset($this->ownerReads[$mode][$id])) {
            unset($this->ownerReads[$mode][$id]);
            if ($this->ownerReads[$mode] === []) {
                unset($this->ownerReads[$mode]);
            }
        }
    }

    public function hasOwnerReads(string $id, bool $requireResolvable): bool
    {
        return isset($this->ownerReads[$requireResolvable ? 'resolvable' : 'psr'][$id]);
    }

    public function retrieve(ContainerInterface $container, string $id, bool $requireResolvable): mixed
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            $this->mainObservations[] = self::observation($id, retrieval: true);
        } else {
            $this->pushFiberObservation($fiber, self::observation($id, retrieval: true));
        }
        try {
            $value = $requireResolvable ? AvailableEntryLookup::get($container, $id) : $container->get($id);
            // Confirm in the reading execution, while a change during the
            // final has() can still supersede this read. Never mask a failed get().
            if ($fiber === null) {
                $this->confirmRetrieval($this->mainObservations);
            } else {
                $this->confirmRetrieval($this->fiberObservations[$fiber]);
            }
            return $value;
        } finally {
            $observation = $fiber === null ? array_pop($this->mainObservations) : $this->popFiberObservation($fiber);
            if (is_array($observation) && $observation['superseded']) {
                EntryLookupRevision::markIncomplete();
            }
        }
    }

    /** @param list<LookupObservation> $observations */
    private function confirmRetrieval(array &$observations): void
    {
        $index = array_key_last($observations);
        if ($index === null || !is_array($observations[$index])) {
            return;
        }
        $observation = &$observations[$index];
        while (isset($observation['pending'])) {
            if ($observation['superseded']) {
                return;
            }
            $pending = $observation['pending'];
            unset($observation['pending']);
            foreach ($pending as [$dependency, $resolvable, $previous]) {
                if (($this->resolveOwner)($dependency, $resolvable) !== $previous) {
                    $observation['superseded'] = true;
                    return;
                }
            }
        }
    }

    public function inspect(ContainerInterface $container, string $id, bool $requireResolvable): bool
    {
        $fiber = Fiber::getCurrent();
        $state = $fiber === null ? ($this->main[$id] ??= new ExternalProbeState()) : $this->fiberState($id, $fiber);
        $confirmationRevision = $this->confirmationRevision;
        try {
            return $state->inspect(
                spl_object_id($container),
                $requireResolvable || !$container instanceof Container,
                function () use ($container, $id, $requireResolvable, $confirmationRevision): array {
                    $ownership = $this->observeLookup(static fn(): bool => $requireResolvable
                        ? AvailableEntryLookup::has($container, $id)
                        : $container->has($id));
                    return [
                        'owns' => $ownership['result'],
                        'revision' => $confirmationRevision,
                        'registryRevision' => $ownership['registryRevision'],
                    ];
                },
            );
        } finally {
            if ($state->isIdle) {
                $this->release($id, $fiber);
            }
        }
    }

    /**
     * Records the revision of the first registry read in this operation.
     *
     * @template T
     * @param Closure():T $operation
     * @return array{result:T,registryRevision:?int,reads:LookupReads}
     */
    public function observeLookup(Closure $operation): array
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            $this->mainObservations[] = null;
        } else {
            $this->pushFiberObservation($fiber, null);
        }
        try {
            $result = $operation();
        } finally {
            $observation = $fiber === null ? array_pop($this->mainObservations) : $this->popFiberObservation($fiber);
        }
        return [
            'result' => $result,
            'registryRevision' => $observation['registryRevision'] ?? null,
            'reads' => $observation['reads'] ?? self::EMPTY_READS,
        ];
    }

    /**
     * @template T
     * @param Closure():T $operation
     * @return T
     */
    public function duringRegistration(Closure $operation, ExternalDependencyInspection $inspection): mixed
    {
        $observerId = spl_object_id($inspection);
        $this->ownershipObservers[$observerId] = $inspection;
        try {
            return $operation();
        } finally {
            unset($this->ownershipObservers[$observerId]);
            if ($this->ownershipObservers === []) {
                $this->registrationReads = self::EMPTY_READS;
            }
        }
    }

    /** @param LookupReads $reads */
    public function readsStillCurrent(array $reads): bool
    {
        foreach ($reads as $mode => $byKind) {
            foreach ($byKind as $kind => $revisions) {
                foreach ($revisions as $id => $revision) {
                    if (($this->registrationReads[$mode][$kind][$id] ?? 0) > $revision) {
                        return false;
                    }
                }
            }
        }
        return true;
    }

    public function observesReads(): bool
    {
        return $this->ownerReads !== []
            || $this->registrationReads !== self::EMPTY_READS
            || $this->mainObservations !== []
            || count($this->fiberObservations) !== 0;
    }

    /** @param 'value'|'availability'|'definition' $kind */
    public function trackLookup(string $id, string $kind = 'value', bool $requireResolvable = false): void
    {
        if ($this->mainObservations === [] && count($this->fiberObservations) === 0) {
            return;
        }
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            $this->recordLookup($this->mainObservations, $id, $kind, $requireResolvable);
        } elseif (isset($this->fiberObservations[$fiber])) {
            $this->recordLookup($this->fiberObservations[$fiber], $id, $kind, $requireResolvable);
        }
    }

    /**
     * @param list<LookupObservation> $observations
     * @param 'value'|'availability'|'definition' $kind
     */
    private function recordLookup(array &$observations, string $id, string $kind, bool $requireResolvable): void
    {
        // A nested read also supplies evidence to the enclosing observers.
        $mode = $requireResolvable ? 'resolvable' : 'psr';
        foreach ($observations as &$observation) {
            if (!is_array($observation)) {
                $observation = self::observation($observation);
            }
            // make() selects a local definition regardless of external owners.
            if ($kind !== 'definition') {
                $observation['registryRevision'] ??= $this->revision;
            }
            $observation['reads'][$mode][$kind][$id] ??= $this->revision;
            if ($observation['id'] === null && $this->ownershipObservers !== []) {
                $this->registrationReads[$mode][$kind][$id] ??= 0;
            }
        }
    }

    /** @return ObservedLookup */
    private static function observation(?string $id, bool $retrieval = false, bool $superseded = false): array
    {
        return [
            'id' => $id,
            'registryRevision' => null,
            'reads' => self::EMPTY_READS,
            'superseded' => $superseded,
            'retrieval' => $retrieval,
        ];
    }

    /**
     * @param Fiber<mixed,mixed,mixed,mixed> $fiber
     * @param LookupObservation $observation
     */
    private function pushFiberObservation(Fiber $fiber, string|array|null $observation): void
    {
        $this->fiberObservations[$fiber] ??= [];
        $this->fiberObservations[$fiber][] = $observation;
    }

    /**
     * @param Fiber<mixed,mixed,mixed,mixed> $fiber
     * @return LookupObservation
     */
    private function popFiberObservation(Fiber $fiber): string|array|null
    {
        $observation = array_pop($this->fiberObservations[$fiber]);
        if ($this->fiberObservations[$fiber] === []) {
            unset($this->fiberObservations[$fiber]);
        }
        return $observation;
    }

    /** @param Fiber<mixed,mixed,mixed,mixed> $fiber */
    private function fiberState(string $id, Fiber $fiber): ExternalProbeState
    {
        $states = $this->fibers[$fiber] ?? [];
        $state = $states[$id] ??= new ExternalProbeState();
        $this->fibers[$fiber] = $states;
        return $state;
    }

    /** @param Fiber<mixed,mixed,mixed,mixed>|null $fiber */
    private function release(string $id, ?Fiber $fiber): void
    {
        if ($fiber === null) {
            unset($this->main[$id]);
            return;
        }

        $states = $this->fibers[$fiber];
        unset($states[$id]);
        if ($states === []) {
            unset($this->fibers[$fiber]);
            return;
        }
        $this->fibers[$fiber] = $states;
    }

    /**
     * @param list<string> $invalidated
     * @param array<array-key,int|true> $directChanges
     * @param LookupIds $ownerChanges
     * @param PendingOwners $pending
     * @return LookupIds Delegator owners affected by a local binding change.
     */
    public function invalidate(
        bool $appending = false,
        array $invalidated = [],
        array $directChanges = [],
        ?string $canonicalBinding = null,
        bool $availabilityChanged = true,
        bool $baseValueChanged = true,
        array $ownerChanges = self::EMPTY_IDS,
        bool $definitionChanged = false,
        array $pending = [],
    ): array {
        ++$this->revision;
        if ($appending) {
            $this->membershipRevision = $this->revision;
        } else {
            $this->confirmationRevision = $this->revision;
        }
        if ($this->observesReads()) {
            return $this->recordChangedReads(
                $invalidated,
                directChanges: $directChanges,
                canonicalBinding: $canonicalBinding,
                availabilityChanged: $availabilityChanged,
                baseValueChanged: $baseValueChanged,
                ownerChanges: $ownerChanges,
                definitionChanged: $definitionChanged,
                pending: $pending,
            );
        }
        return self::EMPTY_IDS;
    }

    /** @param list<string> $invalidated */
    public function noteInvalidatedEntries(array $invalidated): void
    {
        if ($this->observesReads()) {
            $this->recordChangedReads($invalidated);
        }
    }

    /**
     * @param list<string> $invalidated
     * @param array<array-key,int|true> $directChanges
     * @param LookupIds $ownerChanges
     * @param PendingOwners $pending
     * @return LookupIds
     */
    private function recordChangedReads(
        array $invalidated,
        array $directChanges = [],
        ?string $canonicalBinding = null,
        bool $availabilityChanged = true,
        bool $baseValueChanged = true,
        array $ownerChanges = self::EMPTY_IDS,
        bool $definitionChanged = false,
        array $pending = [],
    ): array {
        $results = array_fill_keys($invalidated, true);
        $changed = fn(string $id, string $kind, string $mode): bool => isset($directChanges[$id])
            || ($kind !== 'definition' && isset($ownerChanges[$mode][$id]))
            || ($kind === 'value' && isset($results[$id]))
            || ($canonicalBinding !== null
                && match ($kind) {
                    'definition' => $definitionChanged,
                    'availability' => $availabilityChanged,
                    default => $baseValueChanged || $this->delegators->hasPipeline($id),
                }
                && $this->aliases->resolve($id) === $canonicalBinding);
        foreach ($this->registrationReads as $mode => $byKind) {
            foreach ($byKind as $kind => $reads) {
                foreach ($reads as $id => $_) {
                    if ($changed((string) $id, $kind, $mode)) {
                        $this->registrationReads[$mode][$kind][$id] = $this->revision;
                    }
                }
            }
        }
        self::invalidateLookupReads($this->mainObservations, $changed, $pending);
        foreach ($this->fiberObservations as $fiber => $_) {
            self::invalidateLookupReads($this->fiberObservations[$fiber], $changed, $pending);
        }

        return $canonicalBinding !== null || $directChanges !== [] ? $this->affectedOwners($changed) : self::EMPTY_IDS;
    }

    /**
     * @param array<array-key,true> $entries
     * @return LookupIds
     */
    public function ownersReadingValues(array $entries): array
    {
        return $this->affectedOwners(static fn(string $id, string $kind): bool => $kind === 'value' && isset($entries[$id]));
    }

    /**
     * @param Closure(string,string,'psr'|'resolvable'):bool $changed
     * @return LookupIds
     */
    private function affectedOwners(Closure $changed): array
    {
        $recheck = self::EMPTY_IDS;
        foreach ($this->ownerReads as $mode => $decisions) {
            foreach ($decisions as $dependency => $reads) {
                if (!$this->delegators->dependsOn((string) $dependency, $mode === 'resolvable')) {
                    $this->rememberOwnerReads((string) $dependency, $mode === 'resolvable', self::EMPTY_READS);
                } elseif (self::readWasChanged($reads, $changed)) {
                    $recheck[$mode][$dependency] = true;
                }
            }
        }
        return $recheck;
    }

    /**
     * @param list<LookupObservation> $observations
     * @param Closure(string,string,'psr'|'resolvable'):bool $changed
     * @param PendingOwners $pending
     */
    private static function invalidateLookupReads(array &$observations, Closure $changed, array $pending): void
    {
        foreach ($observations as &$observation) {
            if (!is_array($observation) || $observation['id'] === null || $observation['superseded']) {
                continue;
            }
            if (self::readWasChanged($observation['reads'], $changed)) {
                $observation['superseded'] = true;
            } elseif ($observation['retrieval']) {
                foreach ($pending as $key => $decision) {
                    [$id, $resolvable] = $decision;
                    $reads = $observation['reads'][$resolvable ? 'resolvable' : 'psr'];
                    if (isset($reads['value'][$id]) || isset($reads['availability'][$id])) {
                        $observation['pending'][$key] ??= $decision;
                    }
                }
            }
        }
    }

    /**
     * @param LookupReads $reads
     * @param Closure(string,string,'psr'|'resolvable'):bool $changed
     */
    private static function readWasChanged(array $reads, Closure $changed): bool
    {
        foreach ($reads as $mode => $byKind) {
            foreach ($byKind as $kind => $revisions) {
                foreach ($revisions as $id => $_) {
                    if ($changed((string) $id, $kind, $mode)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /** @return LookupIds */
    public function currentRetrievalDependencies(): array
    {
        $ids = self::EMPTY_IDS;
        $fiber = Fiber::getCurrent();
        self::recordPendingReadIds($fiber === null ? $this->mainObservations : ($this->fiberObservations[$fiber] ?? []), $ids);
        return $ids;
    }

    /**
     * @param LookupIds $ids Reads made in this execution before inspection started.
     * @return LookupIds
     */
    public function pendingRetrievalDependencies(array $ids, ExternalDependencyInspection $inspection): array
    {
        if ($ids !== self::EMPTY_IDS) {
            // A callback can retire a read without making its own lookups part of the registration.
            $live = $this->currentRetrievalDependencies();
            foreach ($ids as $mode => $initial) {
                $ids[$mode] = array_intersect_key($initial, $live[$mode]);
            }
        }
        $current = Fiber::getCurrent();
        if ($current !== null) {
            self::recordPendingReadIds($this->mainObservations, $ids);
        }
        foreach ($this->fiberObservations as $fiber => $observations) {
            if ($fiber !== $current) {
                self::recordPendingReadIds($observations, $ids);
            }
        }
        foreach ($this->otherClaims($inspection) as $reads) {
            self::recordReadIds($reads, $ids);
        }
        return $ids;
    }

    /** @return iterable<LookupReads> */
    private function otherClaims(ExternalDependencyInspection $inspection): iterable
    {
        foreach ($this->ownershipObservers as $other) {
            if ($other !== $inspection) {
                yield from $other->claimReads;
            }
        }
    }

    /** @param LookupIds $initial Reads made in this execution before inspection started. */
    public function hasPendingRetrievalDependency(string $id, bool $requireResolvable, array $initial, ExternalDependencyInspection $inspection): bool
    {
        $mode = $requireResolvable ? 'resolvable' : 'psr';
        $current = Fiber::getCurrent();
        $includeCurrent = isset($initial[$mode][$id]);
        if (($current !== null || $includeCurrent) && self::hasPendingRead(self::pendingReads($this->mainObservations), $mode, $id)) {
            return true;
        }
        foreach ($this->fiberObservations as $fiber => $observations) {
            if (($fiber !== $current || $includeCurrent) && self::hasPendingRead(self::pendingReads($observations), $mode, $id)) {
                return true;
            }
        }
        return self::hasPendingRead($this->otherClaims($inspection), $mode, $id);
    }

    /**
     * @param iterable<LookupReads> $pending
     * @param 'psr'|'resolvable' $mode
     */
    private static function hasPendingRead(iterable $pending, string $mode, string $id): bool
    {
        foreach ($pending as $reads) {
            if (isset($reads[$mode]['value'][$id]) || isset($reads[$mode]['availability'][$id])) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<LookupObservation> $observations
     * @return iterable<LookupReads>
     */
    private static function pendingReads(array $observations): iterable
    {
        foreach ($observations as $observation) {
            if (is_array($observation) && $observation['retrieval'] && !$observation['superseded']) {
                yield $observation['reads'];
            }
        }
    }

    /**
     * @param list<LookupObservation> $observations
     * @param LookupIds $ids
     */
    private static function recordPendingReadIds(array $observations, array &$ids): void
    {
        foreach (self::pendingReads($observations) as $reads) {
            self::recordReadIds($reads, $ids);
        }
    }

    /**
     * @param LookupReads $reads
     * @param LookupIds $ids
     */
    private static function recordReadIds(array $reads, array &$ids): void
    {
        foreach ($reads as $mode => $byKind) {
            foreach ([$byKind['value'], $byKind['availability']] as $revisions) {
                foreach ($revisions as $id => $_) {
                    $ids[$mode][$id] = true;
                }
            }
        }
    }

    /** @param non-empty-list<string> $ids */
    public function notify(array $ids): void
    {
        $this->confirmationRevision = ++$this->revision;
        foreach ($this->ownershipObservers as $inspection) {
            $inspection->noteOwnershipChanges($ids);
        }
        if (!$this->observesReads()) {
            return;
        }
        $notifiedIds = array_fill_keys($ids, true);
        $this->recordChangedReads([], ownerChanges: ['psr' => $notifiedIds, 'resolvable' => $notifiedIds]);
        $this->notifyLookups($this->mainObservations, $notifiedIds);
        foreach ($this->fiberObservations as $fiber => $_) {
            $this->notifyLookups($this->fiberObservations[$fiber], $notifiedIds);
        }
    }

    /**
     * @param list<LookupObservation> $observations
     * @param array<string, true> $ids
     */
    private function notifyLookups(array &$observations, array $ids): void
    {
        foreach ($observations as &$observation) {
            if (is_array($observation)) {
                $id = $observation['id'];
                if ($id !== null && isset($ids[$id])) {
                    $observation['superseded'] = true;
                }
            } elseif ($observation !== null && isset($ids[$observation])) {
                $observation = self::observation($observation, superseded: true);
            }
        }
    }
}
