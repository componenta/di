<?php

declare(strict_types=1);

namespace Componenta\DI;

use Componenta\Config\ContainerValue;

/** Factory entry that owns creation of its lazy wrapper. */
interface LazyServiceFactoryInterface
{
    /** @param array<string|int, mixed> $context */
    public function lazy(
        ContainerValue $container,
        ProxyFactoryInterface $proxyFactory,
        array $context = [],
    ): object;
}
