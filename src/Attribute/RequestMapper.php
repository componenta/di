<?php

declare(strict_types=1);

namespace Componenta\DI\Attribute;

use Componenta\Caster\CasterProviderAwareInterface;
use Componenta\Caster\CasterProviderInterface;
use Componenta\Caster\NullCasterProvider;
use Componenta\DI\Exception\RequestDataConflictException;
use Componenta\DI\Resolver\Parameter\Request\MapperInterface;
use Componenta\DI\Resolver\Parameter\Request\RequestDataConflictPolicy;
use Error;

use function Componenta\DI\Internal\snapshot_argument_slots;
use function Componenta\DI\Internal\transform_request_mapper_data;

/** Base declarative transformation contract for all Map* request attributes. */
abstract class RequestMapper implements MapperInterface, CasterProviderAwareInterface
{
    public CasterProviderInterface $provider {
        get => $this->provider ??= new NullCasterProvider();
        set(CasterProviderInterface $value) {
            $this->provider = $value;
        }
    }

    /** @var array<string,string> */
    protected array $cast = [];
    /** @var array<string,mixed> */
    protected array $defaults = [];
    /** @var array<string,array<string,mixed>> */
    protected array $sortMap = [];
    /** @var list<string> */
    protected array $exclude = [];
    protected RequestDataConflictPolicy $conflictPolicy = RequestDataConflictPolicy::Reject;
    /** @var array<string|int,string> */
    public protected(set) array $map = [];

    /** @param array<string|int,string> $map */
    public function __construct(
        array $map = [],
        ?RequestDataConflictPolicy $conflictPolicy = null,
    ) {
        $this->map = snapshot_argument_slots(array_replace($this->map, $map));
        if ($conflictPolicy !== null) {
            $this->conflictPolicy = $conflictPolicy;
        }
    }

    /**
     * @param array<string,array<string|int,mixed>> $sources
     * @return array<string|int,mixed>
     */
    protected function mergeRequestData(array $sources): array
    {
        $data = [];
        if (count($sources) === 1) {
            // Rebuild the array to detach input slots and derive the append key from the copied fields.
            foreach (array_first($sources) as $key => $value) {
                $data[$key] = $value;
            }
            return $data;
        }

        $owners = [];
        foreach ($sources as $source => $values) {
            foreach ($values as $key => $value) {
                if (!array_key_exists($key, $data)) {
                    $data[$key] = $value;
                    $owners[$key] = $source;
                    continue;
                }
                if ($this->conflictPolicy === RequestDataConflictPolicy::FirstWins) {
                    continue;
                }
                $previous = null;
                try {
                    if ($data[$key] === $value) {
                        continue;
                    }
                } catch (Error $error) { // @phpstan-ignore catch.neverThrown (PHP throws when strict comparison encounters distinct recursive arrays.)
                    $previous = $error;
                }
                throw new RequestDataConflictException(
                    key: $key,
                    existingSource: $owners[$key],
                    incomingSource: $source,
                    previous: $previous,
                );
            }
        }
        return $data;
    }

    /**
     * @param array<string|int,mixed> $data
     * @return array<string|int,mixed>
     */
    public function transform(array $data): array
    {
        return transform_request_mapper_data(
            $data,
            $this->map,
            $this->defaults,
            $this->cast,
            $this->sortMap,
            $this->exclude,
            $this->provider,
        );
    }
}
