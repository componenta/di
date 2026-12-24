<?php

declare(strict_types=1);

namespace Componenta\DI\Resolver\Entry;

use Closure;
use Componenta\DI\Exception\ExceptionInterface;
use Componenta\DI\Exception\InvalidConfigurationException;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\Internal\ReflectionSnapshot;
use Componenta\DI\Internal\ResolutionMetadata;
use Componenta\DI\Internal\Resolver\Entry\ObjectCreationAttempt;
use Componenta\DI\Internal\Resolver\Entry\ObjectCreationScope;
use Componenta\DI\Object\CreationStrategy;
use Componenta\DI\Resolver\Attribute\AttributePhase;
use Componenta\DI\Resolver\TypeHints;
use Componenta\Reflection\ReflectorSnapshot;
use Fiber;
use LogicException;
use PropertyHookType;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Throwable;
use WeakReference;

use function Componenta\DI\Internal\snapshot_argument_slots;

/** Mutable state owned by exactly one object-creation attempt. */
final class ObjectCreationContext extends ObjectCreationScope
{
    /** @var (Closure(self,object):void)|null */
    private static ?Closure $initializeAttempt = null;

    /** @var (Closure(self,(Closure():array<string|int,mixed>)|null):ObjectCreationAttempt)|null */
    private static ?Closure $retryAttempt = null;
    /** @var (Closure(self $context,string $name,mixed &$value):bool)|null */
    private static ?Closure $readAttemptParameter = null;

    private bool $constructorPolicyLocked = false;
    private bool $propertyWritesLocked = false;
    private bool $processingPhase = false;
    /** @var WeakReference<object>|null */
    private readonly ?WeakReference $constructorOwner;
    /** @var WeakReference<object>|null */
    private ?WeakReference $propertyOwner = null;
    /** @var ReflectionClass<covariant object> */
    private readonly ReflectionClass $declaration;

    /** @var ReflectionClass<covariant object> */
    public ReflectionClass $class {
        get => ReflectionSnapshot::class($this->declaration);
    }

    public private(set) bool $constructorEnabled = true;
    private ?CreationStrategy $selectedStrategy = null;
    public CreationStrategy $strategy {
        get => $this->selectedStrategy ?? CreationStrategy::Eager;
    }
    public private(set) ?object $entry = null;

    /** @var array<string|int,mixed> */
    public array $parameters {
        get => ResolutionMetadata::snapshot($this->readParameterValues());
    }

    /** @var array<string|int,mixed>|Closure():array<string|int,mixed> */
    private array|Closure $parameterValues;
    /** @var (Closure(self):void)|null */
    private ?Closure $beforeParameterRead = null;
    /** @var (Closure(self):void)|null */
    private ?Closure $checkHandlerSources = null;

    /** @var array<string,true> */
    private array $claimedProperties = [];

    /** @var array<string,array{value?:mixed,cast?:true}> */
    private array $pendingPropertyWrites = [];

    /**
     * @template T of object
     * @param ReflectionClass<T> $class
     * @param array<string|int,mixed>|Closure():array<string|int,mixed> $parameters Caller-visible parameters only.
     */
    private function __construct(
        ReflectionClass $class,
        array|Closure $parameters = [],
    ) {
        $this->declaration = ReflectionSnapshot::forConstruction($class);
        $this->parameterValues = $parameters instanceof Closure
            ? $parameters
            : snapshot_argument_slots($parameters);
        $this->constructorOwner = self::executionOwner();
    }

    /**
     * @template T of object
     * @param ReflectionClass<T> $class
     * @param array<string|int,mixed>|Closure():array<string|int,mixed> $parameters
     * @param (Closure(self):void)|null $beforeParameterRead
     */
    protected static function startAttempt(
        ReflectionClass $class,
        array|Closure $parameters,
        ?Closure $beforeParameterRead,
    ): ObjectCreationAttempt {
        $context = new self($class, $parameters);
        $context->beforeParameterRead = $beforeParameterRead;
        return self::owned($context);
    }

    private static function owned(self $context): ObjectCreationAttempt
    {
        return new ObjectCreationAttempt(
            $context,
            self::$initializeAttempt ??= static function (self $context, object $entry): void {
                $context->initialize($entry);
            },
            self::$retryAttempt ??= static fn(self $context, ?Closure $parameters): ObjectCreationAttempt
                => self::owned($context->freshAttempt($parameters)),
            self::$readAttemptParameter ??= static fn(self $context, string $name, mixed &$value): bool
                => $context->findLiteralParameter($name, $value),
        );
    }

    /** @return array<string|int,mixed> */
    private function readParameterValues(): array
    {
        $this->assertParametersReadable(resolvedOnly: false);
        $parameters = $this->parameterValues;
        if ($parameters instanceof Closure) {
            $parameters = snapshot_argument_slots($parameters());
            $this->parameterValues = $parameters;
        }

        return $parameters;
    }

    protected function findParameter(string $name, mixed &$value): bool
    {
        if (!$this->findLiteralParameter($name, $argument)) {
            return false;
        }

        $value = is_array($argument) ? ResolutionMetadata::snapshot($argument) : $argument;
        return true;
    }

    private function findLiteralParameter(string $name, mixed &$value): bool
    {
        $parameters = $this->readParameterValues();
        if (!array_key_exists($name, $parameters)) {
            return false;
        }

        $value = $parameters[$name];
        return true;
    }

    protected function assertParametersReadable(bool $resolvedOnly): void
    {
        // A nested DTO can acquire a source even if this property uses no
        // arguments of its own. Never force an unread supplier for this check.
        if ($resolvedOnly) {
            $this->checkHandlerSources?->__invoke($this);
        }
        if ($this->parameterValues instanceof Closure) {
            // A provider can supply a property without ever using the argument supplier.
            if ($resolvedOnly) {
                return;
            }
            if ($this->entry === null) {
                $this->assertConstructorPolicyOpen();
            } else {
                $this->assertPropertyWritesOpen();
            }
        }
        $this->beforeParameterRead?->__invoke($this);
    }

    /**
     * @template T
     * @param Closure():T $dispatch
     * @param (Closure(self):void)|null $checkSources
     * @return T
     */
    protected function runPhase(AttributePhase $phase, Closure $dispatch, ?Closure $checkSources): mixed
    {
        if ($phase === AttributePhase::Both) {
            throw new LogicException('Object creation requires a single phase.');
        }
        if ($this->processingPhase) {
            throw new LogicException('An object creation phase is already running.');
        }
        $before = $phase === AttributePhase::BeforeInstantiation;
        if ($before) {
            $this->assertConstructorPolicyOpen();
        } else {
            if ($this->entry === null) {
                throw new LogicException('The object property phase requires an initialized entry.');
            }
            $this->assertPropertyWritesOpen();
        }

        $this->processingPhase = true;
        $this->checkHandlerSources = $checkSources;
        try {
            return $dispatch();
        } finally {
            $this->checkHandlerSources = null;
            $this->processingPhase = false;
            if ($before) {
                $this->constructorPolicyLocked = true;
            } else {
                $this->propertyWritesLocked = true;
            }
        }
    }

    public function disableConstructor(): void
    {
        $this->assertConstructorPolicyOpen();
        $this->constructorEnabled = false;
    }

    public function selectStrategy(CreationStrategy $strategy): void
    {
        $this->assertConstructorPolicyOpen();
        if ($this->selectedStrategy !== null && $this->selectedStrategy !== $strategy) {
            throw $this->conflictingStrategy($strategy);
        }
        $this->selectedStrategy = $strategy;
    }

    private function assertConstructorPolicyOpen(): void
    {
        if ($this->constructorPolicyLocked) {
            throw new LogicException('Object creation policy is fixed after the before-instantiation phase.');
        }
        self::assertExecutionOwner($this->constructorOwner);
    }

    protected function assertPropertyWritesOpen(): void
    {
        if ($this->propertyWritesLocked) {
            throw new LogicException('The object property phase has completed.');
        }
        self::assertExecutionOwner($this->entry === null ? $this->constructorOwner : $this->propertyOwner);
    }

    /** @return WeakReference<object>|null */
    private static function executionOwner(): ?WeakReference
    {
        $fiber = Fiber::getCurrent();
        return $fiber === null ? null : WeakReference::create($fiber);
    }

    /** @param WeakReference<object>|null $owner */
    private static function assertExecutionOwner(?WeakReference $owner): void
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null ? $owner !== null : $owner?->get() !== $fiber) {
            throw new LogicException('This phase belongs to another execution.');
        }
    }

    /** @param (Closure():array<string|int,mixed>)|null $parameters */
    private function freshAttempt(?Closure $parameters): self
    {
        $attempt = clone $this;
        if ($parameters !== null) {
            $attempt->parameterValues = $parameters;
        }
        $attempt->entry = null;
        $attempt->propertyOwner = null;
        $attempt->propertyWritesLocked = false;
        $attempt->claimedProperties = [];
        $attempt->pendingPropertyWrites = [];
        return $attempt;
    }

    private function initialize(object $entry): void
    {
        if ($this->entry !== null) {
            throw new LogicException(sprintf(
                'Object creation context for "%s" is already initialized.',
                $this->declaration->getName(),
            ));
        }

        $className = $this->declaration->getName();
        if (!$entry instanceof $className) {
            throw new LogicException(sprintf(
                'Expected an instance of "%s", got "%s".',
                $className,
                $entry::class,
            ));
        }

        $this->entry = $entry;
        $this->propertyOwner = self::executionOwner();
        $this->constructorPolicyLocked = true;
    }

    public function claimProperty(ReflectionProperty $property, bool $allowPromoted = false): bool
    {
        $this->assertPropertyWritesOpen();
        if ($this->entry === null) {
            throw new LogicException(sprintf(
                'Cannot claim property "%s" before "%s" is initialized.',
                $property->getName(),
                $this->declaration->getName(),
            ));
        }

        $key = $this->propertyKey($property, $effective);
        if ($effective->isStatic()) {
            throw ResolutionException::forProperty(
                $property,
                reason: 'static properties are not supported by DI property handlers',
            );
        }

        if ($effective->isVirtual() && !$effective->hasHook(PropertyHookType::Set)) {
            throw ResolutionException::forProperty(
                $property,
                reason: 'virtual properties without a set hook are not writable by DI property handlers',
            );
        }

        if ((!$allowPromoted && $this->constructorEnabled && $this->isPromotedProperty($effective))
            || ($effective->isReadOnly() && $effective->isInitialized($this->entry))
        ) {
            return false;
        }

        if (isset($this->claimedProperties[$key])) {
            return false;
        }

        $this->claimedProperties[$key] = true;
        return true;
    }

    private function isPromotedProperty(ReflectionProperty $property): bool
    {
        if ($property->isPromoted()) {
            return true;
        }

        // A child can redeclare the slot without redeclaring the constructor that fills it.
        $owner = $this->declaration->getConstructor()?->getDeclaringClass();
        if ($owner === null || $owner->getName() === $this->declaration->getName() || $property->isPrivate()) {
            return false;
        }
        [, $name] = self::nativeProperty($property);
        if (!$owner->hasProperty($name)) {
            return false;
        }
        $promoted = $owner->getProperty($name);
        return $promoted->isPromoted() && !$promoted->isPrivate()
            && $promoted->getDeclaringClass()->getName() === $owner->getName();
    }

    public function propertyClaimed(ReflectionProperty $property): bool
    {
        return isset($this->claimedProperties[$this->propertyKey($property)]);
    }

    /**
     * Keeps intermediate values outside the typed property until its handlers succeed.
     *
     * @param Closure():void $resolve
     * @throws LogicException If the same property is already being resolved.
     */
    protected function resolveProperty(ReflectionProperty $property, Closure $resolve, ?ReflectionProperty $declaration): void
    {
        $this->assertPropertyWritesOpen();
        $key = $this->propertyKey($declaration ?? $property);
        if (isset($this->pendingPropertyWrites[$key])) {
            throw new LogicException(sprintf(
                'Property "%s::$%s" is already being resolved.',
                $property->getDeclaringClass()->getName(),
                $property->getName(),
            ));
        }

        $this->pendingPropertyWrites[$key] = [];

        try {
            $resolve();
            $pending = $this->pendingPropertyWrites[$key];
        } finally {
            unset($this->pendingPropertyWrites[$key]);
        }

        if (array_key_exists('value', $pending)) {
            $writer = $declaration === null || ReflectionSnapshot::sameDeclaration($property, $declaration)
                ? $property
                : $declaration;
            $this->assignProperty($writer, $pending['value'], isset($pending['cast']));
        }
    }

    public function readProperty(ReflectionProperty $property): mixed
    {
        $entry = $this->entry ?? throw new LogicException(sprintf(
            'Cannot read property "%s" before "%s" is initialized.',
            $property->getName(),
            $this->declaration->getName(),
        ));

        $key = $this->propertyKey($property, $effective);
        $pending = $this->pendingPropertyWrites[$key] ?? [];
        if (array_key_exists('value', $pending)) {
            $this->assertPropertyWritesOpen();
            return $pending['value'];
        }

        if ($effective->isVirtual() && !$effective->hasHook(PropertyHookType::Get)) {
            throw ResolutionException::forProperty(
                $property,
                reason: 'write-only virtual properties cannot be read by DI property handlers',
            );
        }

        // A getter can compute a value before its backing slot is initialized.
        return $effective->isInitialized($entry) || $effective->hasHook(PropertyHookType::Get)
            ? $property->getValue($entry)
            : null;
    }

    public function writeProperty(ReflectionProperty $property, mixed $value): void
    {
        $this->assignProperty($property, $value, fromCast: false);
    }

    protected function assignProperty(ReflectionProperty $property, mixed $value, bool $fromCast): void
    {
        $this->assertPropertyWritesOpen();
        $key = $this->propertyKey($property, $effective);
        if (!isset($this->claimedProperties[$key])) {
            throw new LogicException(sprintf(
                'Property "%s::$%s" must be claimed before it is written.',
                $property->getDeclaringClass()->getName(),
                $property->getName(),
            ));
        }

        $entry = $this->entry ?? throw new LogicException(sprintf(
            'Cannot write property "%s" before "%s" is initialized.',
            $property->getName(),
            $this->declaration->getName(),
        ));

        if (isset($this->pendingPropertyWrites[$key])) {
            $this->pendingPropertyWrites[$key]['value'] = $value;
            if ($fromCast) {
                $this->pendingPropertyWrites[$key]['cast'] = true;
            }
            return;
        }

        try {
            // Validate only the final value. Reflection can silently coerce "false" to true.
            if ($fromCast) {
                if ($effective::class !== ReflectionProperty::class) {
                    $effective = ReflectorSnapshot::propertyDeclaration($effective) ?? $effective;
                }
                $type = $effective->getSettableType();
                if (!TypeHints::matches($type, $value, $effective->getDeclaringClass())) {
                    throw ResolutionException::forProperty(
                        $property,
                        reason: sprintf('final value after #[Cast] has type %s, expected %s', get_debug_type($value), $type),
                    );
                }
            }
            $writer = $property;
            if ($property::class !== ReflectionProperty::class
                && $property->isPrivateSet()
                && new ReflectionMethod($property, 'setValue')->getDeclaringClass()->getName() === ReflectionProperty::class
            ) {
                // Select the native slot without reading overridden metadata
                // methods or field hooks on the custom reflector.
                [$owner, $name] = self::nativeProperty($property);
                $writer = $owner->getProperty($name);
            }
            // A class handler can write directly, bypassing a pending transformation.
            $this->assertParametersReadable(resolvedOnly: true);
            $writer->setValue($entry, $value);
        } catch (ExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            throw ResolutionException::forProperty($property, previous: $e);
        }
    }

    private function __clone() {}

    private function conflictingStrategy(CreationStrategy $strategy): InvalidConfigurationException
    {
        return new InvalidConfigurationException(sprintf(
            'Creation strategies "%s" and "%s" cannot be combined for "%s".',
            $this->strategy->name,
            $strategy->name,
            $this->declaration->getName(),
        ));
    }

    /** @param-out ReflectionProperty $effective */
    private function propertyKey(ReflectionProperty $property, ?ReflectionProperty &$effective = null): string
    {
        // Native setValue() can write a same-named public property on an unrelated object.
        [$declaringClass, $name] = self::nativeProperty($property);
        $owner = $declaringClass->getName();
        $class = $this->entry === null ? $this->declaration->getName() : $this->entry::class;
        if (!is_a($class, $owner, true)) {
            throw new LogicException(sprintf('Property "%s::$%s" does not belong to this creation context.', $owner, $name));
        }
        $effective = $property;
        // A redeclared non-private instance property shares its slot with the parent.
        if ($owner !== $class) {
            $native = $property::class === ReflectionProperty::class ? $property : $declaringClass->getProperty($name);
            if (!$native->isPrivate() && !$native->isStatic() && $native->isDefault()) {
                $effective = new ReflectionProperty($class, $name);
                $owner = $effective->getDeclaringClass()->getName();
            }
        }
        return $owner . "\0" . $name;
    }

    /** @return array{ReflectionClass<object>,string} */
    private static function nativeProperty(ReflectionProperty $property): array
    {
        if ($property::class === ReflectionProperty::class) {
            return [$property->getDeclaringClass(), $property->getName()];
        }

        /** @var ReflectionClass<object> $declaringClass */
        $declaringClass = new ReflectionMethod(ReflectionProperty::class, 'getDeclaringClass')->invoke($property);
        /** @var string $name */
        $name = new ReflectionMethod(ReflectionProperty::class, 'getName')->invoke($property);
        return [$declaringClass, $name];
    }
}
