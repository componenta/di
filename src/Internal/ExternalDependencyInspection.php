<?php

declare(strict_types=1);

namespace Componenta\DI\Internal;

use Closure;
use Componenta\DI\Container;
use Psr\Container\ContainerInterface;

/**
 * Finds deferred dependencies and active reads whose owner would change when a provider is added.
 *
 * @phpstan-import-type LookupReads from ExternalLookupProbes
 * @phpstan-import-type LookupIds from ExternalLookupProbes
 * @phpstan-import-type PendingOwners from ExternalLookupProbes
 * @phpstan-type AffectedDependencies array{delegators:list<string>,lookups:LookupIds,recheck:LookupIds,pending:PendingOwners}
 * @phpstan-type ProbeAnswer array{result:bool,registryRevision:?int,reads:LookupReads}
 * @phpstan-type ProbeMemo array<array-key,array<int,array{requireResolvable:bool,membership:int,ownership:int,answer:ProbeAnswer}>>
 * @internal
 */
final class ExternalDependencyInspection
{
    private const array NONE_AFFECTED = [
        'delegators' => [],
        'lookups' => ExternalLookupProbes::EMPTY_IDS,
        'recheck' => ExternalLookupProbes::EMPTY_IDS,
        'pending' => [],
    ];

    private int $ownershipRevision = 0;
    /** @var array<string,int> Ownership revisions for IDs examined by this registration. */
    private array $observedOwnershipRevisions = [];
    /** @var array<string,LookupReads> Reads supporting positive claims until registration completes. */
    public private(set) array $claimReads = [];

    /**
     * @param Closure():?ExternalContainerRegistry $registry Reads the current registry after reentrant callbacks.
     * @param Closure(string):bool $mayInspect Checks current protection before consulting providers.
     */
    public function __construct(
        private readonly DelegatorRegistry $delegators,
        private readonly Closure $registry,
        private readonly Closure $mayInspect,
        private readonly ExternalLookupProbes $lookupProbes,
    ) {}

    /** @return AffectedDependencies */
    public function takenOverBy(ContainerInterface $container): array
    {
        // Reads performed by the ownership callbacks below do not extend this registration.
        $currentReads = $this->lookupProbes->currentRetrievalDependencies();
        return $this->lookupProbes->duringRegistration(
            fn(): array => $this->inspectDependencies($container, $currentReads),
            $this,
        );
    }

    /** @param non-empty-list<string> $ids */
    public function noteOwnershipChanges(array $ids): void
    {
        foreach ($ids as $id) {
            if (isset($this->observedOwnershipRevisions[$id])) {
                $this->observedOwnershipRevisions[$id] = ++$this->ownershipRevision;
            }
        }
    }

    /**
     * @param LookupIds $currentReads
     * @return AffectedDependencies
     */
    private function inspectDependencies(ContainerInterface $container, array $currentReads): array
    {
        $activeReads = $this->lookupProbes->pendingRetrievalDependencies($currentReads, $this);
        $mayInspect = $this->mayInspect(...);
        $candidates = [];
        $owners = [];
        $inspected = [];
        $membershipEvidence = [];
        $reads = [];
        $pending = [];
        do {
            $ownershipRevision = $this->ownershipRevision;
            $targets = $this->targets($activeReads);
            $initialProbes = [];
            foreach ($targets as $key => [$id, $requireResolvable]) {
                // A previous callback can retire the read that put this ID in the snapshot.
                if (!$this->needsInspection($id, $requireResolvable, $currentReads)) {
                    continue;
                }
                $bothModes = isset($targets['r:' . $id], $targets['p:' . $id]);
                $membershipRevision = $this->lookupProbes->membershipRevision;
                $dependencyRevision = $this->observedOwnershipRevisions[$id] ??= 0;
                if (($inspected[$key] ?? null) === $dependencyRevision && !isset($pending[$key])
                    && ($membershipEvidence[$key] ?? $membershipRevision) >= $membershipRevision
                    && $this->lookupProbes->readsStillCurrent($reads[$key] ?? ExternalLookupProbes::EMPTY_READS)
                ) {
                    continue;
                }
                unset($candidates[$key], $membershipEvidence[$key], $reads[$key], $this->claimReads[$key], $owners[$key]);
                $inspected[$key] = $dependencyRevision;
                if (!$this->mayInspect($id)) {
                    $pending[$key] = $id;
                    continue;
                }
                unset($pending[$key]);
                do {
                    $registry = $this->currentRegistry();
                    $revision = $registry->revision ?? 0;
                    $ownership = $this->inspectExisting($registry, $id, $mayInspect, $requireResolvable, $bothModes, $initialProbes);
                    if ($this->currentRegistry()?->contains($container) === true) {
                        return self::NONE_AFFECTED;
                    }
                } while ($revision !== ($this->currentRegistry()->revision ?? 0)
                    && $this->mayInspect($id));
                if (!$this->mayInspect($id)) {
                    $pending[$key] = $id;
                    continue;
                }
                if (!$this->needsInspection($id, $requireResolvable, $currentReads)) {
                    unset($inspected[$key]);
                    continue;
                }
                $reads[$key] = $ownership['reads'];
                $owners[$key] = $ownership['result'];
                if ($ownership['result'] !== null) {
                    // A later append can change the owner that blocked candidate inspection.
                    $membershipEvidence[$key] = $this->lookupProbes->membershipRevision;
                } else {
                    $answer = $this->inspectProvider(
                        $container,
                        $id,
                        $requireResolvable,
                        $bothModes,
                        $initialProbes,
                        static fn(): bool => $requireResolvable ? AvailableEntryLookup::has($container, $id) : $container->has($id),
                    );
                    if ($this->mayInspect($id)) {
                        $reads[$key] = self::mergeReads($reads[$key], $answer['reads']);
                    } elseif (!$answer['result']) {
                        // A miss while protected cannot settle the public ownership after reopening.
                        $pending[$key] = $id;
                    }
                    $answerRevision = $answer['registryRevision'];
                    if (!$answer['result'] || ($answerRevision !== null && $answerRevision < $this->lookupProbes->membershipRevision)) {
                        // A change during this probe can invalidate either answer.
                        $membershipEvidence[$key] = $answerRevision;
                    } elseif ($answerRevision !== null) {
                        // Later registrations only need to reopen a claim if they take over a read.
                        $this->claimReads[$key] = $answer['reads'];
                    }
                    if ($answer['result']) {
                        $candidates[$key] = [$id, $requireResolvable];
                    }
                }
                if ($this->currentRegistry()?->contains($container) === true) {
                    return self::NONE_AFFECTED;
                }
            }

            // Prove ownership against the completed registry. Existing-owner
            // callbacks can publish further containers.
            $dependencies = self::NONE_AFFECTED;
            $protectedCandidates = [];
            $inactiveCandidates = [];
            $finalProbes = [];
            $revision = $this->currentRegistry()->revision ?? 0;
            foreach ($candidates as $key => [$id, $requireResolvable]) {
                $mode = $requireResolvable ? 'resolvable' : 'psr';
                if (!$this->needsInspection($id, $requireResolvable, $currentReads)) {
                    $inactiveCandidates[$key] = true;
                    continue;
                }
                if (!$this->mayInspect($id)) {
                    $protectedCandidates[$key] = $id;
                    continue;
                }
                $bothModes = isset($targets['r:' . $id], $targets['p:' . $id]);
                $ownership = $this->inspectExisting($this->currentRegistry(), $id, $mayInspect, $requireResolvable, $bothModes, $finalProbes);
                $owners[$key] = $ownership['result'];
                $reads[$key] = self::mergeReads($reads[$key], $ownership['reads']);
                if ($this->currentRegistry()?->contains($container) === true) {
                    return self::NONE_AFFECTED;
                }
                if (!$this->mayInspect($id)) {
                    $protectedCandidates[$key] = $id;
                    continue;
                }
                if ($ownership['result'] === null) {
                    $dependencies['lookups'][$mode][$id] = true;
                }
            }
            foreach ($targets as $key => [$id, $requireResolvable]) {
                if (!isset($reads[$key]) || !$this->mayInspect($id)) {
                    continue;
                }
                $mode = $requireResolvable ? 'resolvable' : 'psr';
                $takeover = isset($dependencies['lookups'][$mode][$id]);
                $changed = $this->delegators->ownerChanged($id, $requireResolvable, $owners[$key] ?? null);
                // A provider can supply a value used in its own or an earlier
                // provider's decision. Only the published registry can settle it.
                $active = isset($activeReads[$mode][$id]);
                if (($active || $changed !== null || $this->lookupProbes->hasOwnerReads($id, $requireResolvable))
                    && $this->mayChangeRead($container, $id, $reads[$key], $active)
                ) {
                    $dependencies['recheck'][$mode][$id] = true;
                    if ($active) {
                        // Neither a provisional claim nor a miss settles a live get().
                        unset($dependencies['lookups'][$mode][$id]);
                        $dependencies['pending'][$key] = [$id, $requireResolvable, $owners[$key] ?? null];
                    }
                } elseif ($takeover || $changed === true) {
                    $dependencies['lookups'][$mode][$id] = true;
                    $dependencies['delegators'][$id] = $id;
                }
                if ($this->currentRegistry()?->contains($container) === true) {
                    return self::NONE_AFFECTED;
                }
            }
            // Either phase can add dependencies or invalidate evidence from an earlier check.
            // A suspended registration can also overlap a new read in another execution.
            $activeReads = $this->lookupProbes->pendingRetrievalDependencies($currentReads, $this);
            $nextTargets = $this->targets($activeReads);
            // Only reopen a skipped alias if a selection or pending read still needs it.
            $retryProtected = false;
            foreach ($pending + $protectedCandidates as $key => $id) {
                if (isset($nextTargets[$key]) && $this->mayInspect($id)) {
                    $retryProtected = true;
                    break;
                }
            }
            $registryRevision = $this->currentRegistry()->revision ?? 0;
            $membershipRevision = $this->lookupProbes->membershipRevision;
        } while ($retryProtected
            || $revision !== $registryRevision
            || $ownershipRevision !== $this->ownershipRevision
            || array_any(
                $nextTargets,
                fn(array $_, string $key): bool => !isset($inspected[$key])
                    || isset($inactiveCandidates[$key])
                    || ($membershipEvidence[$key] ?? $membershipRevision) < $membershipRevision
                    || !$this->lookupProbes->readsStillCurrent($reads[$key] ?? ExternalLookupProbes::EMPTY_READS),
            ));

        // A later proof may also protect a dependency already selected above.
        $dependencies['delegators'] = array_values(array_filter($dependencies['delegators'], $mayInspect));
        foreach ($dependencies['lookups'] as $mode => $ids) {
            $dependencies['lookups'][$mode] = array_filter($ids, static fn(int|string $id): bool => $mayInspect((string) $id), ARRAY_FILTER_USE_KEY);
        }
        // A newly registered provider can decline a cached dependency based
        // on a local binding. A later set() must still revisit that decision.
        foreach ($nextTargets as $key => [$id, $requireResolvable]) {
            if (isset($reads[$key]) && $reads[$key] !== ExternalLookupProbes::EMPTY_READS
                && $this->delegators->dependsOn($id, $requireResolvable) && $this->mayInspect($id)
            ) {
                $this->lookupProbes->rememberOwnerReads($id, $requireResolvable, $reads[$key]);
            }
        }
        return $dependencies;
    }

    /** @param LookupReads $reads */
    private function mayChangeRead(ContainerInterface $candidate, string $dependency, array $reads, bool $active): bool
    {
        foreach ($reads as $mode => $byKind) {
            foreach ($byKind['value'] + $byKind['availability'] as $key => $_) {
                $id = (string) $key;
                if ($id === $dependency || !$this->mayInspect($id)) {
                    continue;
                }
                // A live get() only inspects the IDs it consumed. Do not extend
                // its registration checklist with reads made by has() itself.
                if ($active) {
                    return true;
                }
                // Other chains are inspected independently. Their local results
                // can change even when the candidate does not own the result ID.
                if ($this->delegators->hasPipeline($id) || $this->delegators->dependsOn($id)) {
                    return true;
                }
                $requireResolvable = $mode === 'resolvable';
                $probes = [];
                $earlier = $this->inspectExisting($this->currentRegistry(), $id, $this->mayInspect(...), $requireResolvable, false, $probes);
                if ($earlier['result'] !== null || !$this->mayInspect($id)) {
                    continue;
                }
                // A miss can itself depend on another ID the candidate will
                // publish. Confirm against the complete registry without
                // recursively expanding a potentially cyclic read graph.
                $answer = $this->lookupProbes->observeLookup(
                    fn(): bool => $this->lookupProbes->inspect($candidate, $id, $requireResolvable),
                );
                if ($answer['result'] || $answer['registryRevision'] !== null) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @param LookupIds $currentReads */
    private function needsInspection(string $id, bool $requireResolvable, array $currentReads): bool
    {
        return $this->delegators->dependsOn($id, $requireResolvable)
            || $this->lookupProbes->hasPendingRetrievalDependency($id, $requireResolvable, $currentReads, $this);
    }

    /**
     * @param LookupIds $activeReads
     * @return array<string,array{string,bool}>
     */
    private function targets(array $activeReads): array
    {
        $targets = [];
        foreach ($this->delegators->deferredDependencies() as $id) {
            if ($this->delegators->dependsOn($id, true)) {
                $targets['r:' . $id] = [$id, true];
            }
            if ($this->delegators->dependsOn($id, false)) {
                $targets['p:' . $id] = [$id, false];
            }
        }
        foreach ($activeReads['resolvable'] as $id => $_) {
            $targets['r:' . $id] = [(string) $id, true];
        }
        foreach ($activeReads['psr'] as $id => $_) {
            $targets['p:' . $id] = [(string) $id, false];
        }
        return $targets;
    }

    /**
     * @param Closure(string):bool $mayInspect
     * @param ProbeMemo $probes
     * @return array{result:?ContainerInterface,reads:LookupReads}
     */
    private function inspectExisting(
        ?ExternalContainerRegistry $registry,
        string $id,
        Closure $mayInspect,
        bool $requireResolvable,
        bool $bothModes,
        array &$probes,
    ): array {
        if ($registry === null) {
            return ['result' => null, 'reads' => ExternalLookupProbes::EMPTY_READS];
        }

        $providerReads = ExternalLookupProbes::EMPTY_READS;
        $probe = function (ContainerInterface $provider) use ($id, $requireResolvable, $bothModes, &$probes, &$providerReads): bool {
            if (!$bothModes || $provider instanceof Container) {
                return $this->lookupProbes->inspect($provider, $id, $requireResolvable);
            }
            $answer = $this->inspectProvider(
                $provider,
                $id,
                $requireResolvable,
                true,
                $probes,
                fn(): bool => $this->lookupProbes->inspect($provider, $id, $requireResolvable),
            );
            $providerReads = self::mergeReads($providerReads, $answer['reads']);
            return $answer['result'];
        };
        $ownership = $this->lookupProbes->observeLookup(fn(): ?ContainerInterface => $registry->findOwning(
            $id,
            $mayInspect,
            $requireResolvable,
            lookupProbes: $this->lookupProbes,
            registrationProbe: $probe,
        ));
        return ['result' => $ownership['result'], 'reads' => self::mergeReads($providerReads, $ownership['reads'])];
    }

    /**
     * An ordinary PSR-11 provider uses one has() implementation for both modes.
     *
     * @param ProbeMemo $probes
     * @param Closure():bool $check
     * @return ProbeAnswer
     */
    private function inspectProvider(
        ContainerInterface $provider,
        string $id,
        bool $requireResolvable,
        bool $bothModes,
        array &$probes,
        Closure $check,
    ): array {
        if (!$bothModes || $provider instanceof Container) {
            return $this->lookupProbes->observeLookup($check);
        }

        $providerId = spl_object_id($provider);
        $membership = $this->lookupProbes->membershipRevision;
        $ownership = $this->observedOwnershipRevisions[$id] ?? 0;
        $previous = $probes[$id][$providerId] ?? null;
        if ($previous !== null && $previous['requireResolvable'] !== $requireResolvable
            && $previous['membership'] === $membership && $previous['ownership'] === $ownership
            && $this->lookupProbes->readsStillCurrent($previous['answer']['reads'])
        ) {
            return $previous['answer'];
        }

        $answer = $this->lookupProbes->observeLookup($check);
        $probes[$id][$providerId] = [
            'requireResolvable' => $requireResolvable,
            'membership' => $membership,
            'ownership' => $ownership,
            'answer' => $answer,
        ];
        return $answer;
    }

    /**
     * @param LookupReads $earlier
     * @param LookupReads $later
     * @return LookupReads
     */
    private static function mergeReads(array $earlier, array $later): array
    {
        foreach ($earlier as $mode => $byKind) {
            foreach ($byKind as $kind => $revisions) {
                $earlier[$mode][$kind] = $revisions + $later[$mode][$kind];
            }
        }
        return $earlier;
    }

    /** @phpstan-impure */
    private function currentRegistry(): ?ExternalContainerRegistry
    {
        return ($this->registry)();
    }

    /** @phpstan-impure */
    private function mayInspect(string $id): bool
    {
        return ($this->mayInspect)($id);
    }
}
