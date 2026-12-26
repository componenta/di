<?php

declare(strict_types=1);

namespace Componenta\DI\Exception;

use InvalidArgumentException;
use Throwable;

use function Componenta\DI\Internal\snapshot_argument_slots;

/** Reports native retirement failures after the registration mutation committed. */
final class MutationRetirementException extends InvalidConfigurationException
{
    /** @var non-empty-list<Throwable> */
    public readonly array $causes;

    /** @param non-empty-list<Throwable> $causes Synchronously delivered causes, in release order. */
    public function __construct(
        public readonly ?string $id,
        array $causes,
    ) {
        $causes = snapshot_argument_slots($causes);
        if ($causes === [] || !array_is_list($causes)) {
            throw new InvalidArgumentException('Mutation retirement requires a non-empty ordered list of causes.');
        }
        foreach ($causes as $cause) {
            if (!$cause instanceof Throwable) {
                throw new InvalidArgumentException('Mutation retirement causes must implement Throwable.');
            }
        }
        $this->causes = $causes;
        parent::__construct(
            $id === null
                ? 'The DI mutation committed, but releasing retired values failed.'
                : sprintf('The DI mutation for id "%s" committed, but releasing retired values failed.', $id),
            previous: $causes[0],
        );
    }
}
