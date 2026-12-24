<?php

declare(strict_types=1);

namespace Componenta\DI\Resolver\Attribute\Handler;

use Closure;
use Componenta\DI\Attribute\Composition\AttributePlan;
use Componenta\DI\Attribute\Composition\AttributePlanBuilder;
use Componenta\DI\Attribute\Make;
use Componenta\DI\Attribute\Proxy;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\FactoryInterface;
use Componenta\DI\Internal\EntryLookupRevision;
use Componenta\DI\Internal\MakeHandlerScope;
use Componenta\DI\Internal\ResolutionDiagnostics;
use Componenta\DI\Internal\Resolver\Parameter\ParameterContextAccess;
use Componenta\DI\Object\CreationStrategy;
use Componenta\DI\ProxyFactoryInterface;
use Componenta\DI\Resolver\Attribute\AttributeHandlerInterface;
use Componenta\DI\Resolver\Attribute\ParameterAttributeHandlerInterface;
use Componenta\DI\Resolver\Entry\ObjectCreationContext;
use Componenta\DI\Resolver\Parameter\ParameterAttributeValue;
use Componenta\DI\Resolver\Parameter\ParameterResolutionContext;
use Componenta\DI\Resolver\Target\ParameterTarget;
use Componenta\DI\Resolver\TypeHints;
use LogicException;
use Psr\Container\ContainerExceptionInterface;
use ReflectionClass;
use ReflectionProperty;
use Reflector;
use Throwable;

/** Handles #[Make] and #[Proxy] on classes, parameters and properties. */
final class MakeHandler extends MakeHandlerScope implements AttributeHandlerInterface, ParameterAttributeHandlerInterface
{
    public function __construct(
        private readonly FactoryInterface $factory,
        private readonly ProxyFactoryInterface $proxyFactory,
        private readonly AttributePlanBuilder $plans,
    ) {}

    public function resolveParameter(
        object $attribute,
        ParameterTarget $target,
        ParameterResolutionContext $context,
        AttributePlan $plan,
        ParameterAttributeValue $value,
    ): ParameterAttributeValue {
        return $this->resolveComposed($attribute, $target, $context, $plan, $value, null);
    }

    /** @param (Closure(class-string):(?object))|null $findCompanion */
    protected function resolveComposed(
        object $attribute,
        ParameterTarget $target,
        ParameterResolutionContext $context,
        AttributePlan $plan,
        ParameterAttributeValue $value,
        ?Closure $findCompanion,
    ): ParameterAttributeValue {
        if (!$attribute instanceof Make && !$attribute instanceof Proxy) {
            throw new LogicException('MakeHandler received an unsupported parameter attribute.');
        }
        if ($value->resolved) {
            return $value;
        }

        $make = $attribute instanceof Make
            ? $attribute
            : self::firstAttribute($plan, Make::class, $findCompanion);
        $proxy = $attribute instanceof Proxy
            ? $attribute
            : self::firstAttribute($plan, Proxy::class, $findCompanion);
        $config = self::configuration(
            $target->name,
            $target->className,
            $make,
            $proxy,
        );

        try {
            return ParameterAttributeValue::resolved($this->create($config));
        } catch (ContainerExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            throw ParameterContextAccess::failure(
                $context,
                $target->reflection,
                previous: $e,
            );
        }
    }

    public function handle(object $attribute, Reflector $target, ObjectCreationContext $context): void
    {
        $this->handleComposed($attribute, $target, $context, null);
    }

    /** @param (Closure(class-string):(?object))|null $findCompanion */
    protected function handleComposed(
        object $attribute,
        Reflector $target,
        ObjectCreationContext $context,
        ?Closure $findCompanion,
    ): void {
        if ($attribute instanceof Proxy && $target instanceof ReflectionClass) {
            if ($context->entry !== null) {
                return;
            }
            if ($attribute->class !== null) {
                throw new LogicException(
                    'Class-level #[Proxy] must not specify a proxy class; the marked class is used.',
                );
            }
            $context->selectStrategy(CreationStrategy::Proxy);
            return;
        }

        if ((!$attribute instanceof Make && !$attribute instanceof Proxy)
            || !$target instanceof ReflectionProperty
        ) {
            throw new LogicException('MakeHandler received an unsupported attribute target.');
        }

        // Proxy is a dual-phase definition. Property injection belongs to the
        // after-instantiation half only.
        if ($context->entry === null) {
            return;
        }

        if (!$context->claimProperty($target)) {
            return;
        }

        $companionClass = $attribute instanceof Make ? Proxy::class : Make::class;
        $companion = $findCompanion === null
            ? self::firstAttribute($this->plans->build($target), $companionClass, null)
            : $findCompanion($companionClass);
        $make = $attribute instanceof Make ? $attribute : $companion;
        $proxy = $attribute instanceof Proxy ? $attribute : $companion;

        $config = self::configuration(
            $target->getName(),
            TypeHints::classOf($target->getType(), $target->getDeclaringClass()),
            $make instanceof Make ? $make : null,
            $proxy instanceof Proxy ? $proxy : null,
        );

        try {
            $context->writeProperty($target, $this->create($config));
        } catch (ContainerExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            throw ResolutionException::forProperty($target, previous: $e);
        }
    }

    /**
     * @param class-string|null $typeName
     * @return array{entry:non-empty-string,params:array<string|int,mixed>,proxyClass:class-string<object>|null}
     */
    private static function configuration(
        string $name,
        ?string $typeName,
        ?Make $make,
        ?Proxy $proxy,
    ): array {
        $entry = $make->entry ?? $typeName ?? $name;
        if ($entry === '') {
            throw new LogicException('Make entry must be a non-empty string.');
        }

        return [
            'entry' => $entry,
            'params' => $make->params ?? [],
            'proxyClass' => $proxy === null
                ? null
                : self::resolveProxyClass($entry, $typeName, $proxy),
        ];
    }

    /**
     * @param non-empty-string $entry
     * @param class-string|null $typeName
     * @return class-string<object>
     */
    private static function resolveProxyClass(string $entry, ?string $typeName, Proxy $proxy): string
    {
        $class = $proxy->class;
        if ($class === null && $typeName !== null && class_exists($typeName)) {
            $class = $typeName;
        }
        if ($class === null && class_exists($entry)) {
            $class = $entry;
        }
        if ($class === null) {
            throw new LogicException(sprintf(
                'Virtual proxy entry "%s" is not a concrete class; specify #[Proxy(ConcreteClass::class)].',
                $entry,
            ));
        }

        /** @var ReflectionClass<object> $reflection */
        $reflection = new ReflectionClass($class);
        if ($reflection->isInterface() || $reflection->isTrait() || $reflection->isAbstract() || $reflection->isEnum()) {
            throw new LogicException(sprintf('Virtual proxy class "%s" must be concrete.', $class));
        }
        if ($typeName !== null
            && (class_exists($typeName) || interface_exists($typeName) || class_exists($typeName, false))
            && !is_a($class, $typeName, true)
        ) {
            throw new LogicException(sprintf(
                'Virtual proxy class "%s" is incompatible with declared type "%s".',
                $class,
                $typeName,
            ));
        }

        /** @var class-string<object> $resolved */
        $resolved = $reflection->getName();
        return $resolved;
    }

    /**
     * @template T of object
     * @param class-string<T> $attributeClass
     * @param (Closure(class-string):(?object))|null $findCompanion
     * @return T|null
     */
    private static function firstAttribute(AttributePlan $plan, string $attributeClass, ?Closure $findCompanion): ?object
    {
        $attribute = $findCompanion === null
            ? ($plan->attributes($attributeClass)[0] ?? null)?->newInstance()
            : $findCompanion($attributeClass);
        return $attribute instanceof $attributeClass ? $attribute : null;
    }

    /** @param array{entry:non-empty-string,params:array<string|int,mixed>,proxyClass:class-string<object>|null} $config */
    private function create(array $config): object
    {
        if ($config['proxyClass'] === null) {
            return $this->factory->make($config['entry'], $config['params']);
        }

        return $this->proxyFactory->makeProxy(
            $config['proxyClass'],
            function (object $_proxy) use ($config): object {
                $lookupRevision = EntryLookupRevision::current();
                $backing = $this->factory->make($config['entry'], $config['params']);
                $proxyClass = $config['proxyClass'];
                try {
                    if (!$backing instanceof $proxyClass) {
                        $cause = new LogicException(sprintf(
                            'Virtual proxy backing entry "%s" must be an instance of "%s"; got "%s".',
                            $config['entry'],
                            $proxyClass,
                            $backing::class,
                        ));

                        throw ResolutionException::forService($config['entry'], $cause);
                    }
                    EntryLookupRevision::assertCompleteSince($lookupRevision, $config['entry']);
                } catch (ResolutionException $failure) {
                    ResolutionDiagnostics::rejectProxyResult($config['entry'], $backing, $failure);
                }
                return $backing;
            },
        );
    }
}
