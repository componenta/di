<?php

declare(strict_types=1);

namespace Componenta\DI\Internal\Resolver\Parameter\Request;

use Closure;

/**
 * Transformed field names owned by one HTTP DTO mapping.
 *
 * @internal
 */
final readonly class MappedRequestContext
{
    /** @var array<string,mixed> Only the field displaced by the PSR-7 request needs its value. */
    private array $keys;
    private bool $awaitingDeclaration;

    /** @var (Closure():void)|null */
    public ?Closure $declaredSourceCheck;

    /**
     * @param array<string|int,mixed> $mappedData
     * @param class-string|null $declaredClass
     * @param bool|null $discoverOnUse Null starts a mapping. Filtered copies inherit the initial discovery state.
     */
    public function __construct(
        array $mappedData,
        public ?MappedRequestPublication $publication = null,
        private ?string $declaredClass = null,
        ?bool $discoverOnUse = null,
    ) {
        $keys = [];
        foreach ($mappedData as $key => $value) {
            if (is_string($key)) {
                $keys[$key] = $key === RequestParameter::KEY ? $value : true;
            }
        }
        $this->keys = $keys;
        $this->declaredSourceCheck = match (true) {
            $declaredClass === null || $keys === [] => null,
            $discoverOnUse !== null => MappedRequestParameterSourceGuard::deferredClassCheck($declaredClass, $this, $discoverOnUse),
            default => MappedRequestParameterSourceGuard::checkAndWatchClass($declaredClass, $this),
        };
        $this->awaitingDeclaration = $discoverOnUse ?? ($declaredClass !== null && !class_exists($declaredClass, false) && !interface_exists($declaredClass, false));
    }

    /** A late declaration needs the names, never the request, field values or publication. */
    public function namesOnly(): self
    {
        return new self(array_fill_keys(array_keys($this->keys), true));
    }

    public function contains(string $key): bool
    {
        return array_key_exists($key, $this->keys);
    }

    /**
     * @param array<string|int,mixed> $arguments
     * @return array<string|int,mixed>
     */
    public function mappedArguments(array $arguments): array
    {
        if ($this->contains(RequestParameter::KEY)) {
            $arguments[RequestParameter::KEY] = $this->keys[RequestParameter::KEY];
        } else {
            unset($arguments[RequestParameter::KEY]);
        }
        return $arguments;
    }

    public function tracksPublication(): bool
    {
        return $this->publication?->isOpen === true;
    }

    /** @param class-string $class */
    public function accepts(string $class): bool
    {
        return $this->declaredClass !== null && is_a($class, $this->declaredClass, true);
    }

    public function recordForwarding(object $entry): void
    {
        $this->publication?->recordForwarding($entry, $this);
    }

    /** A supplier returning a plain array can still use the forwarded field names. */
    public function forDeferredArguments(): self
    {
        return $this->withFields(array_fill_keys(array_keys($this->keys), true));
    }

    /** @param array<string|int,mixed> $values */
    public function suppliedFields(array $values): self
    {
        return $this->withFields(array_intersect_key($this->keys, $values));
    }

    /** @param list<Closure():void> $checks */
    public function recordPublication(object $entry, array $checks): void
    {
        // A pipeline can receive filtered parameters directly, without forwardTo().
        $this->publication?->recordConstruction($entry, $this->declaredSourceCheck);
        $this->publication?->record($entry, $checks);
    }

    public function without(string|int $key): self
    {
        return $this->withoutOverrides([$key => true]);
    }

    /** @param array<string|int,mixed> $overrides */
    public function withoutOverrides(array $overrides): self
    {
        if ($overrides === []) {
            return $this;
        }

        $keys = array_diff_key($this->keys, $overrides);
        if (count($keys) === count($this->keys)) {
            return $this;
        }
        return $this->withFields($keys);
    }

    /** @param array<string,mixed> $keys */
    private function withFields(array $keys): self
    {
        return new self($keys, $this->publication, $this->declaredClass, $this->awaitingDeclaration);
    }
}
