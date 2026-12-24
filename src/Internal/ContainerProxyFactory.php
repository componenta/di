<?php

declare(strict_types=1);

namespace Componenta\DI\Internal;

use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\ProxyFactory;
use Componenta\DI\ProxyFactoryInterface;

/** Shares the container's resolution stack without retaining the container in user callbacks. @internal */
final class ContainerProxyFactory implements ProxyFactoryInterface
{
    private ?CycleGuard $guard = null;
    private ?object $authority = null;

    public function __construct(private readonly ProxyFactoryInterface $factory = new ProxyFactory()) {}

    public function forContainer(CycleGuard $guard, object $authority): self
    {
        // A lazy service factory can pass its adapter to another container.
        // Never retarget callbacks already created for the first owner.
        $adapter = $this->guard === null ? $this : new self($this->factory);
        $adapter->guard = $guard;
        $adapter->authority = $authority;
        return $adapter;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param (callable(T):void)|array{1:non-empty-string,0:non-empty-string|object} $initializer
     * @return T
     */
    public function makeLazy(string $class, callable|array $initializer): object
    {
        if (is_array($initializer)) {
            $initializer = require_lazy_callback($initializer, 'Lazy initializer');
        }
        return $this->guardedLazy($class, $initializer);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param (callable(T):object)|array{1:non-empty-string,0:non-empty-string|object} $factory
     * @return T
     */
    public function makeProxy(string $class, callable|array $factory): object
    {
        if (is_array($factory)) {
            $factory = require_lazy_callback($factory, 'Proxy factory');
        }
        return $this->guardedProxy($class, $factory);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param callable(T):void $initializer
     * @return T
     */
    private function guardedLazy(string $class, callable $initializer): object
    {
        return $this->factory->makeLazy($class, fn($entry) => $this->initialize($entry, $initializer));
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param callable(T):object $factory
     * @return T
     */
    private function guardedProxy(string $class, callable $factory): object
    {
        return $this->factory->makeProxy($class, fn($entry) => $this->initialize($entry, $factory));
    }

    /**
     * @template T of object
     * @template R
     * @param T $entry
     * @param callable(T):R $initialize
     * @return R
     */
    private function initialize(object $entry, callable $initialize): mixed
    {
        $guard = $this->guard;
        if ($guard === null) {
            return $initialize($entry);
        }

        $key = CycleGuard::deferredKey($entry);
        $guard->enterShared($key, $this->authority, $entry::class);
        try {
            $revision = EntryLookupRevision::current();
            $result = $initialize($entry);
            try {
                EntryLookupRevision::assertCompleteSince($revision, $entry::class);
            } catch (ResolutionException $failure) {
                ResolutionDiagnostics::rejectProxyResult($entry::class, $result, $failure);
            }
            return $result;
        } finally {
            $guard->leaveShared($key, $this->authority);
        }
    }
}
