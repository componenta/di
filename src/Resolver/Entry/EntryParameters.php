<?php

declare(strict_types=1);

namespace Componenta\DI\Resolver\Entry;

use Componenta\DI\Container;
use Componenta\DI\FactoryInterface;
use Componenta\DI\Internal\AvailableEntryLookup;
use Componenta\DI\Internal\ResolutionMetadata;
use Componenta\DI\Internal\Resolver\Entry\ConstructionParameterScope;
use Componenta\DI\Internal\Resolver\Parameter\Request\MappedRequestResultCapture;

/** Parameters for one construction that can be forwarded without losing their origin. */
final class EntryParameters extends ConstructionParameterScope
{
    /** @var array<string|int,mixed> */
    public array $values {
        get => ResolutionMetadata::snapshot($this->arguments);
    }

    /** Keeps the origin of the remaining arguments. */
    public function without(string|int $key): self
    {
        if (!array_key_exists($key, $this->arguments)) {
            return $this;
        }

        $values = $this->arguments;
        $factoryValues = $this->factoryValues;
        unset($values[$key], $factoryValues[$key]);
        return new self($values, $factoryValues, $this->provenance?->without($key));
    }

    /** @param non-empty-string $entry */
    public function forwardTo(FactoryInterface $factory, string $entry): object
    {
        if ($this->provenance?->tracksPublication() === true) {
            return MappedRequestResultCapture::map($this->provenance, fn(): object => $this->make($factory, $entry));
        }
        return $this->make($factory, $entry);
    }

    /** @param non-empty-string $entry */
    private function make(FactoryInterface $factory, string $entry): object
    {
        if ($factory instanceof Container) {
            $result = AvailableEntryLookup::make($factory, $entry, $this);
        } elseif ($factory instanceof EntryParametersFactoryInterface) {
            $result = $factory->makeEntry($entry, $this);
        } else {
            $this->provenance?->declaredSourceCheck?->__invoke();
            $result = $factory->make($entry, $this->factoryValues);
        }
        $this->provenance?->recordForwarding($result);
        return $result;
    }
}
