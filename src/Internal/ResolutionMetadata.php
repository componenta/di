<?php

declare(strict_types=1);

namespace Componenta\DI\Internal;

/**
 * Filters reserved resolution parameter names before arguments reach extensions.
 *
 * @internal
 */
final class ResolutionMetadata
{
    use ArraySnapshot {
        snapshot as public;
    }

    private const string PREFIX = "\0componenta.di.";

    /**
     * Removes all DI-owned metadata keys before parameters cross a public extension boundary.
     *
     * @param array<string|int, mixed> $parameters
     * @return array<string|int, mixed>
     */
    public static function publicParameters(array $parameters): array
    {
        foreach ($parameters as $key => $_value) {
            if (is_string($key) && str_starts_with($key, self::PREFIX)) {
                unset($parameters[$key]);
            }
        }

        return $parameters;
    }

    private function __construct() {}
}
