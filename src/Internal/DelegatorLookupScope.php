<?php

declare(strict_types=1);

namespace Componenta\DI\Internal;

use Closure;
use Fiber;
use WeakMap;

/** Observes direct selection lookups and their external owners. @internal */
final class DelegatorLookupScope
{
    /** @var (Closure(string,bool,int=):void)|null */
    private ?Closure $main = null;
    /** @var WeakMap<object,Closure(string,bool,int=):void>|null */
    private ?WeakMap $fibers = null;

    /**
     * @param (Closure(string,bool,int=):void)|null $observer
     * @return (Closure(string,bool,int=):void)|null
     */
    public function replace(?Closure $observer): ?Closure
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            $previous = $this->main;
            $this->main = $observer;
            return $previous;
        }

        $previous = $this->fibers[$fiber] ?? null;
        if ($observer !== null) {
            $fibers = $this->fibers ??= new WeakMap();
            $fibers[$fiber] = $observer;
        } elseif ($previous !== null) {
            unset($this->fibers[$fiber]);
        }
        return $previous;
    }

    public function record(string $id): void
    {
        $this->current()?->__invoke($id, false);
    }

    /** @return (Closure(string,bool,int=):void)|null */
    public function beginLookup(string $id, bool $requireResolvable): ?Closure
    {
        $observer = $this->current();
        if ($observer !== null) {
            // The selected entry owns any lookups made while finding or building it.
            $this->replace(null);
            $observer($id, $requireResolvable);
        }
        return $observer;
    }

    /** @return (Closure(string,bool,int=):void)|null */
    private function current(): ?Closure
    {
        if ($this->main === null && $this->fibers === null) {
            return null;
        }
        $fiber = Fiber::getCurrent();
        return $fiber === null ? $this->main : ($this->fibers[$fiber] ?? null);
    }
}
