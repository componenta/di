<?php

declare(strict_types=1);

namespace Componenta\DI\Attribute;

use Attribute;
use Componenta\DI\Resolver\Parameter\ParameterSourceAttributeInterface;
use Componenta\Stdlib\DefaultValue;

/** Provides an environment value, converted for scalar/array target types. */
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final readonly class Env implements ParameterSourceAttributeInterface
{
    public function __construct(
        public ?string $name = null,
        public mixed $default = DefaultValue::None,
    ) {}

    public function nameFor(string $targetName): string
    {
        return $this->name ?? strtoupper(preg_replace('/([a-z])([A-Z])/', '$1_$2', $targetName) ?? $targetName);
    }
}
