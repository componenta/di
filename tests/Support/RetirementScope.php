<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Support;

use Closure;

/** Runs retirement observations only during the operation being asserted. */
final class RetirementScope
{
    private bool $active = false;

    /**
     * @param Closure():void $callback
     * @return Closure():void
     */
    public function callback(Closure $callback): Closure
    {
        return function () use ($callback): void {
            if ($this->active) {
                $callback();
            }
        };
    }

    /**
     * @template T
     * @param Closure():T $operation
     * @return T
     */
    public function during(Closure $operation): mixed
    {
        $wasActive = $this->active;
        $this->active = true;
        try {
            return $operation();
        } finally {
            // A failed operation may retain the fixture until PHP shuts down.
            $this->active = $wasActive;
        }
    }
}
