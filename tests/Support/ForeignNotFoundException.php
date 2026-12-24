<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Support;

use Psr\Container\NotFoundExceptionInterface;
use RuntimeException;

final class ForeignNotFoundException extends RuntimeException implements NotFoundExceptionInterface {}
