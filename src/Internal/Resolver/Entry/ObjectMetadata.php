<?php

declare(strict_types=1);

namespace Componenta\DI\Internal\Resolver\Entry;

use Componenta\DI\Resolver\Target\ParameterTarget;
use ReflectionClass;
use ReflectionMethod;

use function Componenta\DI\Internal\is_entry_class_eligible;

/**
 * Fully discovered immutable runtime metadata for one object class.
 *
 * @internal
 */
final class ObjectMetadata
{
    public readonly bool $canCreate;

    /** @var ReflectionClass<object> */
    public ReflectionClass $attributeTarget {
        get => $this->attributeSource?->getName() === $this->class->getName()
            ? $this->attributeSource
            : $this->class;
    }

    /**
     * @param ReflectionClass<object> $class
     * @param list<ParameterTarget> $constructorTargets
     * @param ReflectionClass<object>|null $attributeSource
     */
    public function __construct(
        public readonly ReflectionClass $class,
        public readonly ?ReflectionMethod $constructor,
        public readonly array $constructorTargets,
        public readonly bool $hasAttributeHandlers,
        bool $hasBeforeConstructorPolicy,
        private readonly ?ReflectionClass $attributeSource,
        public readonly bool $nativeConstructorMetadata,
    ) {
        $this->canCreate = is_entry_class_eligible($class)
            && ($hasBeforeConstructorPolicy || $class->isInstantiable());
    }
}
