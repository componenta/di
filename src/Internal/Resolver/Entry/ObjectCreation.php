<?php

declare(strict_types=1);

namespace Componenta\DI\Internal\Resolver\Entry;

use Closure;
use Componenta\DI\CallableInvokerInterface;
use Componenta\DI\Exception\InvalidConfigurationException;
use Componenta\DI\Internal\AttributeCallbackInvoker;
use Componenta\DI\Internal\AttributeExecution;
use Componenta\DI\Internal\CompletedAttributeGuard;
use Componenta\DI\Internal\EntryLookupRevision;
use Componenta\DI\Internal\ObjectAttributeAccess;
use Componenta\DI\Internal\ResolutionDiagnostics;
use Componenta\DI\Internal\Resolver\Parameter\ParameterExecution;
use Componenta\DI\Internal\Resolver\Parameter\ParameterExecutionAccess;
use Componenta\DI\Internal\Resolver\Parameter\PreparedParameterPlan;
use Componenta\DI\Internal\Resolver\Parameter\Request\MappedRequestContext;
use Componenta\DI\Internal\Resolver\Parameter\Request\MappedRequestParameterSourceGuard;
use Componenta\DI\Internal\Resolver\Parameter\Request\MappedRequestResultCapture;
use Componenta\DI\Object\CreationStrategy;
use Componenta\DI\ProxyFactoryInterface;
use Componenta\DI\Resolver\Attribute\AttributeHandlerInterface;
use Componenta\DI\Resolver\Attribute\AttributePhase;
use Componenta\DI\Resolver\Attribute\AttributeProcessor;
use Componenta\DI\Resolver\Entry\EntryParameters;
use Componenta\DI\Resolver\Entry\ObjectCreationContext;
use Componenta\DI\Resolver\Entry\SetUp\SetUpValueUnwrapperInterface;
use Componenta\DI\Resolver\Parameter\ParametersResolver;
use ReflectionClass;
use ReflectionMethod;
use Throwable;
use WeakReference;

/** Runs the object creation lifecycle and keeps ownership of parameter sources. @internal */
final class ObjectCreation
{
    private readonly ObjectPlans $objectPlans;
    private readonly AttributeExecution $attributes;
    private readonly ParameterExecution $parameters;
    private readonly ObjectResolutionParameterStore $parametersStore;
    private readonly EntryParameters $emptyParameters;

    public function __construct(
        AttributeProcessor $attributes,
        ParametersResolver $parameters,
        private readonly ProxyFactoryInterface $proxies,
    ) {
        $this->attributes = ObjectAttributeAccess::executor($attributes);
        $this->parameters = ParameterExecutionAccess::for($parameters);
        if (!$this->parameters->usesAttributePlans($this->attributes->plans)) {
            throw new InvalidConfigurationException('Object and parameter processing must use the same attribute plans.');
        }
        $this->parametersStore = new ObjectResolutionParameterStore();
        // Standalone pipelines also need argument capture ready before the first create().
        $this->emptyParameters = ConstructionParameters::from([]);
        $this->objectPlans = new ObjectPlans($this->parameters, $this->attributes);
    }

    public function setupHandler(
        CallableInvokerInterface $invoker,
        AttributeCallbackInvoker $callbacks,
        SetUpValueUnwrapperInterface ...$unwrappers,
    ): AttributeHandlerInterface {
        return new SetUpRunner($invoker, $this->parametersStore, $callbacks, ...$unwrappers);
    }

    /**
     * @template T of object
     * @param class-string<T>|ReflectionClass<T> $class
     */
    public function prepare(string|ReflectionClass $class): void
    {
        $this->objectPlans->metadata($class);
    }

    /**
     * @template T of object
     * @param class-string<T>|ReflectionClass<T> $class
     */
    public function canCreate(string|ReflectionClass $class): bool
    {
        return $this->objectPlans->metadata($class)->canCreate;
    }

    /**
     * @template T of object
     * @param class-string<T>|ReflectionClass<T> $class
     * @param array<string|int,mixed>|EntryParameters $params
     * @param Closure(object):void|null $configure Runs after constructor and attribute initialization.
     * @param (Closure(): (array<string|int,mixed>|EntryParameters))|null $resolveParameters Materializes declared parameter sources on demand.
     */
    public function create(
        string|ReflectionClass $class,
        array|EntryParameters $params = [],
        ?Closure $configure = null,
        ?Closure $resolveParameters = null,
    ): object {
        $entry = $this->createWithArguments($class, $params, $configure, $resolveParameters, $complete);
        // The inner frame has released the deferred arguments it owned.
        $complete?->__invoke($entry);
        return $entry;
    }

    /**
     * @template T of object
     * @param class-string<T>|ReflectionClass<T> $class
     * @param array<string|int,mixed>|EntryParameters $params
     * @param Closure(object):void|null $configure
     * @param (Closure(): (array<string|int,mixed>|EntryParameters))|null $resolveParameters
     * @param-out (Closure(object,?int=):void)|null $complete
     */
    private function createWithArguments(
        string|ReflectionClass $class,
        array|EntryParameters $params,
        ?Closure $configure,
        ?Closure $resolveParameters,
        ?Closure &$complete,
    ): object {
        if ($resolveParameters !== null && $params !== []) {
            throw new InvalidConfigurationException('Supply one source of construction parameters.');
        }
        // Metadata discovery may run autoloaders. Capture supplied slots first.
        $input = $params === [] ? $this->emptyParameters : ConstructionParameters::from($params);
        $metadata = $this->objectPlans->metadata($class);
        $className = $metadata->class->getName();
        $provenance = ConstructionParameters::provenance($input);
        $provenance?->declaredSourceCheck?->__invoke();
        $fields = $resolveParameters === null ? null : MappedRequestResultCapture::currentMapping($className);
        $mapping = $fields?->publication;
        $fallback = null;
        if ($fields !== null && $resolveParameters !== null) {
            $resolveParameters = self::mappedSupplier($resolveParameters, $fields, $fallback);
        }
        if (!$metadata->hasAttributeHandlers) {
            $target = $metadata->attributeTarget;
            $completed = $this->attributes->skippedBeforePhase($target);
            $this->attributes->recordBootstrapUse($target, AttributePhase::BeforeInstantiation);
            $parameters = $resolveParameters === null ? $input : ConstructionParameters::from($resolveParameters());
            $provenance = ConstructionParameters::provenance($parameters);
            $entry = ConstructorInvocation::create(
                $this->parameters,
                $metadata->class,
                $metadata->constructor,
                $this->objectPlans->constructorPlan($metadata),
                ConstructionParameters::invocationArguments($parameters),
                $completed,
                $constructorProof,
                $provenance,
                ConstructionParameters::requestedId($parameters),
            );
            if ($constructorProof !== null) {
                $completed = $completed->with($constructorProof);
            }
            $completed->assertUnchanged();
            $target = $metadata->attributeTarget;
            if ($this->attributes->hasHandlers($target)) {
                $attempt = ObjectCreationAccess::begin(
                    $metadata->class,
                    ConstructionParameters::invocationArguments($parameters),
                    $this->parameterReadGuard($metadata, $provenance),
                );
                $creation = $attempt->context;
                $this->parametersStore->attach($creation, $parameters);
                $attempt->initialize($entry);
                $after = $this->afterInstantiation($metadata, $attempt, $constructorProof);
            } else {
                $this->attributes->recordBootstrapUse($target, AttributePhase::AfterInstantiation);
                $after = $this->attributes->skippedAfterPhase($target);
            }
            $completed = $completed->with($after);
            $completed->assertUnchanged();
            if ($configure !== null) {
                $this->configure($entry, $configure, $constructorProof, $creation ?? null);
            }
            $completed->assertUnchanged();
            $constructorProof?->assertParameterSourcesUnchanged();
            if (isset($creation)) {
                $this->parametersStore->assertSetupSourcesUnchanged($creation);
            }
            $setupChecks = isset($creation) ? $this->parametersStore->setupSourceChecks($creation) : [];
            $complete = null;
            if ($resolveParameters === null) {
                self::recordMappedPublication($entry, $completed, $metadata->constructor, $provenance, $setupChecks);
            } else {
                $complete = self::completionAfterRetirement($metadata, $completed, $provenance, $setupChecks);
            }
            return $entry;
        }

        MappedRequestParameterSourceGuard::assertClassNoConflicts($className, $provenance);
        // The requested interface may have no constructor. Capture the selected
        // class before a creation policy or a later argument loads a source.
        $pending = $provenance?->tracksPublication()
            ? MappedRequestParameterSourceGuard::watchMappedClass($className, $provenance)
            : null;

        $parameterSource = $resolveParameters === null
            ? $input
            : self::parameterSource($className, $resolveParameters);

        $attempt = ObjectCreationAccess::begin(
            $metadata->class,
            $parameterSource instanceof Closure
                ? static fn(): array => ConstructionParameters::invocationArguments($parameterSource())
                : ConstructionParameters::invocationArguments($parameterSource),
            $this->parameterReadGuard($metadata, $provenance, $resolveParameters !== null),
        );
        $creation = $attempt->context;
        $this->parametersStore->attach($creation, $parameterSource);

        $completed = $this->attributes->processTracked($metadata->attributeTarget, AttributePhase::BeforeInstantiation, $creation);

        $constructorPlan = $creation->constructorEnabled
            ? $this->objectPlans->constructorPlan($metadata)
            : $this->parameters->prepareTargets([]);

        $complete = null;
        $recordCompletion = $resolveParameters === null ? null : static function (Closure $completion) use (&$complete): void {
            $complete = $completion;
        };
        $entry = match ($creation->strategy) {
            CreationStrategy::Eager => $this->eager($metadata, $constructorPlan, $attempt, $completed, $configure, $recordCompletion),
            CreationStrategy::Lazy => $this->lazy($metadata, $constructorPlan, $attempt, $completed, $configure, $resolveParameters),
            CreationStrategy::Proxy => $this->proxy($metadata, $constructorPlan, $attempt, $completed, $configure, $resolveParameters),
        };
        $unread = $mapping !== null && $this->parametersStore->hasUnreadSupplier($creation);
        if ($creation->strategy === CreationStrategy::Eager) {
            if ($unread) {
                // NoConstructor and no handler requested any arguments.
                $mapping->recordConstruction($entry, null);
            }
        } else {
            if (!$unread && $resolveParameters !== null) {
                // A before-instantiation handler may already have read the supplier.
                $provenance = $this->parametersStore->resolvedProvenance($creation);
                if ($provenance !== null) {
                    $pending = MappedRequestParameterSourceGuard::checkAndWatchClass($className, $provenance, autoload: false);
                }
            }
            $provenance?->recordPublication($entry, $pending === null ? [] : [$pending]);
            // Even a supplier read by a creation handler runs again on retry.
            // Only the object forwarded by the factory keeps its original field names.
            $mapping?->deferArguments($entry, static function (MappedRequestContext $fields) use (&$fallback): void {
                $fallback = $fields;
            });
        }
        return $entry;
    }

    /**
     * @param Closure(object):void|null $configure
     * @param (Closure(Closure(object,?int=):void):void)|null $recordCompletion
     */
    private function eager(
        ObjectMetadata $metadata,
        PreparedParameterPlan $constructorPlan,
        ObjectCreationAttempt $attempt,
        CompletedAttributeGuard $completed,
        ?Closure $configure,
        ?Closure $recordCompletion = null,
        ?object $publishedAs = null,
    ): object {
        $creation = $attempt->context;
        $completed->assertUnchanged();
        $constructorProof = null;
        if ($creation->constructorEnabled) {
            $parameters = $this->parametersStore->get($creation);
            $entry = ConstructorInvocation::create(
                $this->parameters,
                $metadata->class,
                $metadata->constructor,
                $constructorPlan,
                ConstructionParameters::invocationArguments($parameters),
                $completed,
                $constructorProof,
                ConstructionParameters::provenance($parameters),
                // A proxy initializes on access. Its original lookup alias may now name another service.
                $publishedAs === null ? ConstructionParameters::requestedId($parameters) : null,
            );
        } else {
            $entry = $metadata->class->newInstanceWithoutConstructor();
        }

        if ($constructorProof !== null) {
            $completed = $completed->with($constructorProof);
        }
        $completed->assertUnchanged();
        $attempt->initialize($entry);
        $after = $this->afterInstantiation($metadata, $attempt, $constructorProof);
        $completed = $completed->with($after);
        $completed->assertUnchanged();
        if ($configure !== null) {
            $this->configure($entry, $configure, $constructorProof, $creation);
        }
        $completed->assertUnchanged();
        $constructorProof?->assertParameterSourcesUnchanged();
        $this->parametersStore->assertSetupSourcesUnchanged($creation);

        $provenance = $this->parametersStore->resolvedProvenance($creation);
        $setupChecks = $this->parametersStore->setupSourceChecks($creation);
        if ($recordCompletion === null) {
            self::recordMappedPublication($publishedAs ?? $entry, $completed, $metadata->constructor, $provenance, $setupChecks);
        } else {
            $recordCompletion(self::completionAfterRetirement($metadata, $completed, $provenance, $setupChecks));
        }
        return $entry;
    }

    /**
     * @param Closure(object):void|null $configure
     * @param (Closure(): (array<string|int,mixed>|EntryParameters))|null $resolveParameters
     */
    private function lazy(
        ObjectMetadata $metadata,
        PreparedParameterPlan $constructorPlan,
        ObjectCreationAttempt $creation,
        CompletedAttributeGuard $completed,
        ?Closure $configure,
        ?Closure $resolveParameters,
    ): object {
        return $this->proxies->makeLazy(
            $metadata->class->getName(),
            function (object $entry) use ($metadata, $constructorPlan, &$creation, $completed, $configure, $resolveParameters): void {
                $lookupRevision = EntryLookupRevision::current();
                $attempt = $this->freshAttempt($creation);
                $context = $attempt->context;
                $succeeded = false;
                try {
                    $completed->assertUnchanged();
                    $constructorProof = null;
                    if ($context->constructorEnabled) {
                        $parameters = $this->parametersStore->get($context);
                        ConstructorInvocation::initialize(
                            $this->parameters,
                            $entry,
                            $metadata->constructor,
                            $constructorPlan,
                            ConstructionParameters::invocationArguments($parameters),
                            $completed,
                            $constructorProof,
                            ConstructionParameters::provenance($parameters),
                        );
                    }

                    $attemptCompleted = $constructorProof === null ? $completed : $completed->with($constructorProof);
                    $attemptCompleted->assertUnchanged();
                    $attempt->initialize($entry);
                    $after = $this->afterInstantiation($metadata, $attempt, $constructorProof);
                    $attemptCompleted = $attemptCompleted->with($after);
                    $attemptCompleted->assertUnchanged();
                    if ($configure !== null) {
                        $this->configure($entry, $configure, $constructorProof, $context);
                    }
                    $attemptCompleted->assertUnchanged();
                    $constructorProof?->assertParameterSourcesUnchanged();
                    $this->parametersStore->assertSetupSourcesUnchanged($context);
                    $provenance = $this->parametersStore->resolvedProvenance($context);
                    $setupChecks = $this->parametersStore->setupSourceChecks($context);
                    if ($resolveParameters === null) {
                        EntryLookupRevision::assertCompleteSince($lookupRevision, $metadata->class->getName());
                        self::recordMappedPublication($entry, $attemptCompleted, $metadata->constructor, $provenance, $setupChecks);
                    } else {
                        $complete = self::completionAfterRetirement($metadata, $attemptCompleted, $provenance, $setupChecks);
                        unset($parameters, $context, $attempt);
                        // Retire the shared memoized supplier before PHP commits the lazy object.
                        $creation = $this->freshAttempt($creation, $resolveParameters);
                        $complete($entry, $lookupRevision);
                    }
                    $succeeded = true;
                } finally {
                    if (!$succeeded) {
                        // Destroying a suspended Fiber unwinds finally without entering catch.
                        $creation = $this->freshAttempt($creation, $resolveParameters);
                    }
                }
            },
        );
    }

    /**
     * @param Closure(object):void|null $configure
     * @param (Closure(): (array<string|int,mixed>|EntryParameters))|null $resolveParameters
     */
    private function proxy(
        ObjectMetadata $metadata,
        PreparedParameterPlan $constructorPlan,
        ObjectCreationAttempt $creation,
        CompletedAttributeGuard $completed,
        ?Closure $configure,
        ?Closure $resolveParameters,
    ): object {
        return $this->proxies->makeProxy(
            $metadata->class->getName(),
            function (object $proxy) use ($metadata, $constructorPlan, &$creation, $completed, $configure, $resolveParameters): object {
                $lookupRevision = EntryLookupRevision::current();
                $succeeded = false;
                try {
                    $complete = null;
                    $recordCompletion = $resolveParameters === null ? null : static function (Closure $completion) use (&$complete): void {
                        $complete = $completion;
                    };
                    $attempt = $this->freshAttempt($creation);
                    $entry = $this->eager(
                        $metadata,
                        $constructorPlan,
                        $attempt,
                        $completed,
                        $configure,
                        $recordCompletion,
                        publishedAs: $proxy,
                    );
                    unset($attempt);
                    if ($complete === null) {
                        EntryLookupRevision::assertCompleteSince($lookupRevision, $metadata->class->getName());
                    } else {
                        $creation = $this->freshAttempt($creation, $resolveParameters);
                        $complete($proxy, $lookupRevision);
                    }
                    $succeeded = true;
                    return $entry;
                } finally {
                    if (!$succeeded) {
                        // Release the product here so a throwing destructor preserves the original failure.
                        try {
                            $creation = $this->freshAttempt($creation, $resolveParameters);
                            unset($attempt, $entry);
                        } catch (Throwable $failure) {
                            throw ResolutionDiagnostics::serviceFailure($metadata->class->getName(), $failure, null);
                        }
                    }
                }
            },
        );
    }

    /** @param Closure(object):void $configure */
    private function configure(
        object $entry,
        Closure $configure,
        ?CompletedAttributeGuard $constructorProof,
        ?ObjectCreationContext $context,
    ): void {
        // The constructor or the last handler may have loaded a conflicting source.
        $constructorProof?->assertParameterSourcesUnchanged();
        if ($context !== null) {
            $this->parametersStore->assertSetupSourcesUnchanged($context);
        }
        $configure($entry);
    }

    private function afterInstantiation(
        ObjectMetadata $metadata,
        ObjectCreationAttempt $attempt,
        ?CompletedAttributeGuard $constructorProof,
    ): CompletedAttributeGuard {
        $context = $attempt->context;
        $provenance = $this->parametersStore->resolvedProvenance($context);
        if (!$context->constructorEnabled) {
            $this->parametersStore->watchSkippedConstructor($context, $metadata);
        }
        $track = $constructorProof !== null && ($constructorProof->hasMappedSources() || $provenance !== null);
        if ($track) {
            $this->parametersStore->setConstructorProof($context, $constructorProof);
        }
        try {
            return $this->attributes->processTracked($metadata->attributeTarget, AttributePhase::AfterInstantiation, $attempt, $this->parametersStore);
        } finally {
            if ($track) {
                $this->parametersStore->setConstructorProof($context, null);
            }
        }
    }

    /**
     * @param list<Closure():void> $setupChecks
     * @return Closure(object,?int=):void
     */
    private static function completionAfterRetirement(
        ObjectMetadata $metadata,
        CompletedAttributeGuard $completed,
        ?MappedRequestContext $provenance,
        array $setupChecks,
    ): Closure {
        $class = $metadata->class->getName();
        $constructor = $metadata->constructor;
        $completion = $completed->withRetirementSourceChecks($constructor, $provenance, $setupChecks);

        return static function (object $entry, ?int $lookupRevision = null) use ($class, $constructor, $completion, $provenance, $setupChecks): void {
            $completion->assertLoadedAfterArgumentRetirement();
            if ($lookupRevision !== null) {
                EntryLookupRevision::assertCompleteSince($lookupRevision, $class);
            }
            self::recordMappedPublication($entry, $completion, $constructor, $provenance, $setupChecks);
        };
    }

    /** @param list<Closure():void> $setupChecks */
    private static function recordMappedPublication(
        object $entry,
        CompletedAttributeGuard $completed,
        ?ReflectionMethod $constructor,
        ?MappedRequestContext $provenance,
        array $setupChecks,
    ): void {
        if ($provenance?->tracksPublication() === true) {
            $provenance->recordPublication($entry, $completed->sourceChecksForRelease($constructor, $provenance, $setupChecks));
        }
    }

    /**
     * Only a plain array needs the field names forwarded to the resulting lazy
     * object. EntryParameters supplies its own, possibly narrower, origin.
     * @param Closure(): (array<string|int,mixed>|EntryParameters) $resolveParameters
     * @return Closure():EntryParameters
     */
    private static function mappedSupplier(Closure $resolveParameters, MappedRequestContext $fields, ?MappedRequestContext &$fallback): Closure
    {
        $active = WeakReference::create($fields);
        return static function () use ($resolveParameters, $active, &$fallback): EntryParameters {
            $values = $resolveParameters();
            return $values instanceof EntryParameters
                ? $values
                : ConstructionParameters::capture($values, ($fallback ?? $active->get())?->suppliedFields($values));
        };
    }

    /** @param (Closure(): (array<string|int,mixed>|EntryParameters))|null $resolveParameters */
    private function freshAttempt(
        ObjectCreationAttempt $creation,
        ?Closure $resolveParameters = null,
    ): ObjectCreationAttempt {
        if ($resolveParameters !== null) {
            $source = self::parameterSource($creation->context->class->getName(), $resolveParameters);
            $attempt = $creation->retry(
                static fn(): array => ConstructionParameters::invocationArguments($source()),
            );
            $this->parametersStore->attach($attempt->context, $source);
            return $attempt;
        }

        $attempt = $creation->retry();
        $this->parametersStore->copy($creation->context, $attempt->context);
        return $attempt;
    }

    /** @return (Closure(ObjectCreationContext):void)|null */
    private function parameterReadGuard(ObjectMetadata $metadata, ?MappedRequestContext $provenance, bool $deferred = false): ?Closure
    {
        if ($provenance === null && !$deferred) {
            return null;
        }
        $targets = MappedRequestParameterSourceGuard::potentialSourceTargets($metadata->constructorTargets);
        // A deferred supplier may carry a declared type with sources absent on the implementation.
        if (!$deferred && $targets === [] && $provenance?->declaredSourceCheck === null) {
            return null;
        }
        $owner = $metadata->class->getName();
        $store = $this->parametersStore;

        return static function (ObjectCreationContext $context) use ($store, $targets, $owner): void {
            $provenance = ConstructionParameters::provenance($store->get($context));
            $provenance?->declaredSourceCheck?->__invoke();
            MappedRequestParameterSourceGuard::assertTargetsProvenanceNoConflicts(
                $targets,
                $provenance,
                $owner,
                autoload: false,
            );
        };
    }

    /**
     * @param class-string $class
     * @param Closure(): (array<string|int,mixed>|EntryParameters) $resolveParameters
     * @return Closure():EntryParameters
     */
    private static function parameterSource(string $class, Closure $resolveParameters): Closure
    {
        return static function () use ($resolveParameters, $class): EntryParameters {
            /** @var EntryParameters|null $resolved */
            static $resolved = null;
            /** @var bool $resolving */
            static $resolving = false;
            if ($resolved !== null) {
                return $resolved;
            }
            if ($resolving) {
                throw new \LogicException('The parameters for this object attempt are already being resolved.');
            }

            $resolving = true;
            try {
                $parameters = ConstructionParameters::from($resolveParameters());
                $provenance = ConstructionParameters::provenance($parameters);
                MappedRequestParameterSourceGuard::assertClassNoConflicts($class, $provenance);
                $provenance?->declaredSourceCheck?->__invoke();
                return $resolved = $parameters;
            } finally {
                $resolving = false;
            }
        };
    }
}
