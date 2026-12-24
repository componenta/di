<?php

declare(strict_types=1);

namespace Componenta\DI;

use Componenta\DI\Exception\ExceptionInterface;
use Componenta\DI\Exception\ResolutionException;
use ReflectionClass;
use stdClass;
use Throwable;

use function Componenta\DI\Internal\require_lazy_callback;

/** Default {@see ProxyFactoryInterface} implementation backed by PHP native lazy objects. */
final readonly class ProxyFactory implements ProxyFactoryInterface
{
    /**
     * @template T of object
     * @param class-string<T> $class
     * @param (callable(T): void)|array{1:non-empty-string,0:non-empty-string|object} $initializer
     * @return T
     */
    public function makeLazy(string $class, callable|array $initializer): object
    {
        // Keep validation outside the allocation exception boundary, as for
        // PHP's callable parameter. Own array slots before it can autoload.
        if (is_array($initializer)) {
            /** @var callable(T):void $initializer */
            $initializer = require_lazy_callback($initializer, 'Lazy initializer', retainReceiver: true);
        }

        try {
            /** @var ReflectionClass<T> $reflection */
            $reflection = new ReflectionClass($class);
            $this->assertSupportsLazyState($reflection, 'lazy ghost');
            return $reflection->newLazyGhost($initializer);
        } catch (ExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            throw ResolutionException::forService($class, $e);
        }
    }

    /**
     * @template TProxy of object
     * @param class-string<TProxy> $class
     * @param (callable(TProxy): object)|array{1:non-empty-string,0:non-empty-string|object} $factory
     * @return TProxy
     */
    public function makeProxy(string $class, callable|array $factory): object
    {
        if (is_array($factory)) {
            /** @var callable(TProxy):object $factory */
            $factory = require_lazy_callback($factory, 'Proxy factory', retainReceiver: true);
        }

        try {
            $reflection = new ReflectionClass($class);
            $this->assertSupportsLazyState($reflection, 'virtual proxy');
            // @phpstan-ignore argument.type (PHP accepts compatible parent backing objects.)
            return $reflection->newLazyProxy($factory);
        } catch (ExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            throw ResolutionException::forService($class, $e);
        }
    }

    /** @param ReflectionClass<object> $reflection */
    private function assertSupportsLazyState(ReflectionClass $reflection, string $strategy): void
    {
        // A native class declaration cannot change its layout. Cache only
        // the structural eligibility decision, never the reflector, callback
        // or lazy object. Keep native allocation in charge of its own errors.
        /** @var array<class-string, bool> $eligibility */
        static $eligibility = [];
        $className = $reflection->getName();
        if ($eligibility[$className] ??= self::hasSupportedLazyState($reflection)) {
            return;
        }

        throw new ResolutionException(
            sprintf(
                'Cannot create native %s for class "%s": no backed instance properties; use eager construction instead.',
                $strategy,
                $className,
            ),
            serviceId: $className,
        );
    }

    /** @param ReflectionClass<object> $reflection */
    private static function hasSupportedLazyState(ReflectionClass $reflection): bool
    {
        if ($reflection->isInterface() || $reflection->isTrait() || $reflection->isAbstract() || $reflection->isEnum()) {
            return true;
        }

        $hasBackedProperty = false;
        for ($current = $reflection; $current !== false; $current = $current->getParentClass()) {
            // Native allocation owns errors for unsupported internal ancestry.
            if ($current->isInternal() && $current->getName() !== stdClass::class) {
                return true;
            }
            if ($hasBackedProperty) {
                continue;
            }

            // A parent's private properties may be absent from the leaf reflection.
            foreach ($current->getProperties() as $property) {
                if (!$property->isStatic() && !$property->isVirtual()) {
                    $hasBackedProperty = true;
                    break;
                }
            }
        }

        return $hasBackedProperty;
    }
}
