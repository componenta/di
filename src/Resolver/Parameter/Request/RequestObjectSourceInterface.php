<?php

declare(strict_types=1);

namespace Componenta\DI\Resolver\Parameter\Request;

use Componenta\DI\Resolver\Parameter\ParameterSourceAttributeInterface;

/** The base type also serves as the PSR-7 request attribute key. */
interface RequestObjectSourceInterface extends ParameterSourceAttributeInterface
{
    /** @return class-string */
    public function objectType(): string;
}
