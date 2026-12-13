<?php

declare(strict_types=1);

namespace Componenta\DI\Resolver\Parameter\Request;

/** An optional additional type requirement, independent of the request key. */
interface ConstrainedRequestObjectSourceInterface extends RequestObjectSourceInterface
{
    /** @return class-string|null */
    public function requiredType(): ?string;
}
