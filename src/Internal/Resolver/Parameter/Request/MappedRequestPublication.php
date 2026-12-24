<?php

declare(strict_types=1);

namespace Componenta\DI\Internal\Resolver\Parameter\Request;

use Closure;
use ReflectionClass;
use WeakMap;
use WeakReference;

/** Keeps source checks for results while the mapper still owns their inputs. @internal */
final class MappedRequestPublication
{
    /** @var WeakMap<object,Closure(MappedRequestContext):void>|null */
    private ?WeakMap $deferred = null;
    /** @var WeakMap<object,list<Closure():void>>|null */
    private ?WeakMap $checks = null;
    /** @var WeakMap<object,true>|null */
    private ?WeakMap $forwarded = null;
    public private(set) bool $isOpen = true;

    /** @param Closure(MappedRequestContext):void $bind */
    public function deferArguments(object $entry, Closure $bind): void
    {
        $deferred = $this->deferred ??= new WeakMap();
        $deferred[$entry] = $bind;
    }

    /** @param (Closure():void)|null $check */
    public function recordConstruction(object $entry, ?Closure $check): void
    {
        if (!$this->isOpen) {
            return;
        }
        unset($this->deferred[$entry]);
        $forwarded = $this->forwarded ??= new WeakMap();
        $forwarded[$entry] = true;
        if ($check !== null) {
            $this->record($entry, [$check]);
        }
    }

    public function recordForwarding(object $entry, MappedRequestContext $context): void
    {
        // The innermost factory saw the fields actually forwarded to this
        // object. An outer factory must not restore a removed source check.
        if (!$this->isOpen) {
            return;
        }
        if (isset($this->deferred[$entry])) {
            ($this->deferred[$entry])($context->forDeferredArguments());
            $this->recordConstruction($entry, null);
        } elseif (!isset($this->forwarded[$entry])) {
            $this->recordConstruction($entry, $context->declaredSourceCheck);
        }
    }

    /** @param list<Closure():void> $checks */
    public function record(object $entry, array $checks): void
    {
        if ($this->isOpen && $checks !== []) {
            $pending = $this->checks ??= new WeakMap();
            $pending[$entry] = [...($pending[$entry] ?? []), ...$checks];
        }
    }

    /**
     * @param object|array<array-key,mixed>|null $result A selected object or variadic collection.
     * @return list<Closure():void>
     */
    public function selectedChecks(object|array|null $result): array
    {
        if (is_array($result)) {
            $checks = [];
            $seen = [];
            foreach ($result as $entry) {
                if (is_object($entry) && isset($this->checks[$entry]) && !isset($seen[spl_object_id($entry)])) {
                    array_push($checks, ...$this->checks[$entry]);
                    $seen[spl_object_id($entry)] = true;
                }
            }
            return $checks;
        }
        return $result === null ? [] : ($this->checks[$result] ?? []);
    }

    public function includeResults(self $other): void
    {
        foreach ($other->checks ?? [] as $entry => $checks) {
            $this->record($entry, $checks);
        }
    }

    /** @return list<Closure():void> */
    public function finish(?object $result): array
    {
        $checks = $this->selectedChecks($result);
        $this->deferred = null;
        $this->checks = null;
        $this->forwarded = null;
        if ($result !== null && new ReflectionClass($result)->isUninitializedLazyObject($result)) {
            // Initialization can still publish nested DTO and SetUp checks.
            // Keep observing only the selected object without keeping it alive.
            $selected = WeakReference::create($result);
            $checks[] = function () use ($selected): void {
                foreach ($this->selectedChecks($selected->get()) as $check) {
                    $check();
                }
            };
        } else {
            $this->isOpen = false;
        }
        foreach ($checks as $check) {
            $check();
        }
        return $checks;
    }
}
