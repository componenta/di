<?php

declare(strict_types=1);

namespace Componenta\DI\Internal;

use Componenta\DI\Exception\CircularDependencyException;
use Componenta\DI\Exception\ConcurrentResolutionException;
use Fiber;
use WeakMap;
use WeakReference;

/**
 * Tracks the in-flight resolution stack so the container can detect and
 * report circular dependencies.
 *
 * Every resolution path must pair {@see self::enter()} with
 * {@see self::leave()} in a finally block.
 *
 * @internal
 */
final class CycleGuard
{
    /** @var array<array-key, string> Main stack maps guard keys to public service IDs. */
    private array $resolving = [];

    /** @var WeakMap<object, array<array-key, string>> Fiber stacks use the same key-to-ID mapping. */
    private readonly WeakMap $fiberStacks;

    /** @var array<string, object> Shared-entry owner token by id. */
    private array $sharedOwners = [];

    /** Main execution-context owner token. */
    private readonly object $mainOwner;

    public bool $isActive {
        get => $this->resolving !== [] || count($this->fiberStacks) !== 0;
    }

    public function __construct()
    {
        $this->fiberStacks = new WeakMap();
        $this->mainOwner = new \stdClass();
    }

    // User IDs are opaque and can themselves include any of these prefixes.
    public static function sourceKey(string $id): string
    {
        return 'source:' . $id;
    }

    public static function delegatorKey(string $id): string
    {
        return 'delegator:' . $id;
    }

    public static function deferredKey(object $entry): string
    {
        return 'deferred:' . spl_object_id($entry);
    }

    public static function externalKey(string $id): string
    {
        return 'external:' . $id;
    }

    public function contains(string $id): bool
    {
        $execution = Fiber::getCurrent();
        return $execution === null
            ? isset($this->resolving[$id])
            : isset($this->fiberStacks[$execution][$id]);
    }

    /** A cached ghost or proxy can be in flight under any number of service IDs. */
    public function assertNotInitializing(mixed $entry, string $id): void
    {
        if ($this->sharedOwners === [] || !is_object($entry)) {
            return;
        }
        $key = self::deferredKey($entry);
        if (isset($this->sharedOwners[$key])) {
            $this->assertInactive($key);
            throw ConcurrentResolutionException::forService($id);
        }
    }

    /** Checks for a cycle without adding another step to the resolution stack. */
    public function assertInactive(string $id): void
    {
        $execution = Fiber::getCurrent();
        $stack = $execution === null ? $this->resolving : ($this->fiberStacks[$execution] ?? []);
        if (isset($stack[$id])) {
            throw CircularDependencyException::forService([...array_values($stack), $stack[$id]]);
        }
    }

    /**
     * Marks `$id` as in-flight. A namespaced lookup key can represent a different public service ID.
     *
     * @throws CircularDependencyException If `$id` is already on the stack.
     */
    public function enter(string $id, ?object $authority = null, ?string $serviceId = null): void
    {
        RuntimeCollaboratorOwnership::assertWritable($this, $authority);
        $execution = Fiber::getCurrent();

        if ($execution === null) {
            if (isset($this->resolving[$id])) {
                throw CircularDependencyException::forService([...array_values($this->resolving), $this->resolving[$id]]);
            }

            $this->resolving[$id] = $serviceId ?? $id;
            return;
        }

        $stack = $this->fiberStacks[$execution] ?? [];

        if (isset($stack[$id])) {
            throw CircularDependencyException::forService([...array_values($stack), $stack[$id]]);
        }

        $stack[$id] = $serviceId ?? $id;
        $this->fiberStacks[$execution] = $stack;
    }

    public function leave(string $id, ?object $authority = null): void
    {
        RuntimeCollaboratorOwnership::assertWritable($this, $authority);
        $this->leaveContext($id, Fiber::getCurrent());
    }

    public function enterShared(string $id, ?object $authority = null, ?string $serviceId = null): void
    {
        RuntimeCollaboratorOwnership::assertWritable($this, $authority);
        $execution = Fiber::getCurrent();
        if ($execution === null) {
            if (isset($this->resolving[$id])) {
                throw CircularDependencyException::forService([...array_values($this->resolving), $this->resolving[$id]]);
            }
        } else {
            $stack = $this->fiberStacks[$execution] ?? [];
            if (isset($stack[$id])) {
                throw CircularDependencyException::forService([...array_values($stack), $stack[$id]]);
            }
        }

        $owner = $this->sharedOwners[$id] ?? null;
        if ($owner instanceof WeakReference && $owner->get() === null) {
            unset($this->sharedOwners[$id]);
            $owner = null;
        }

        if ($owner !== null && !$this->ownedBy($owner, $execution)) {
            throw ConcurrentResolutionException::forService($serviceId ?? $id);
        }

        if ($execution === null) {
            $this->resolving[$id] = $serviceId ?? $id;
        } else {
            $stack[$id] = $serviceId ?? $id;
            $this->fiberStacks[$execution] = $stack;
        }
        $this->sharedOwners[$id] = $execution === null
            ? $this->mainOwner
            : WeakReference::create($execution);
    }

    public function leaveShared(string $id, ?object $authority = null): void
    {
        RuntimeCollaboratorOwnership::assertWritable($this, $authority);
        $execution = Fiber::getCurrent();
        $owner = $this->sharedOwners[$id] ?? null;

        if ($owner !== null && $this->ownedBy($owner, $execution)) {
            unset($this->sharedOwners[$id]);
        }

        $this->leaveContext($id, $execution);
    }

    private function ownedBy(object $owner, ?object $execution): bool
    {
        if ($execution === null) {
            return $owner === $this->mainOwner;
        }

        return $owner instanceof WeakReference
            && $owner->get() === $execution;
    }

    /** @param Fiber<mixed, mixed, mixed, mixed>|null $execution */
    private function leaveContext(string $id, ?Fiber $execution): void
    {
        if ($execution === null) {
            unset($this->resolving[$id]);
            return;
        }

        $stack = $this->fiberStacks[$execution] ?? [];
        unset($stack[$id]);

        if ($stack === []) {
            unset($this->fiberStacks[$execution]);
            return;
        }

        $this->fiberStacks[$execution] = $stack;
    }

    private function __clone() {}
}
