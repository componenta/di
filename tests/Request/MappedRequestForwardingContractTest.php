<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Request\MappedRequestForwardingContract;

use Attribute;
use Closure;
use Componenta\Caster\CasterProviderInterface;
use Componenta\Caster\NullCasterProvider;
use Componenta\DI\Attribute\Composition\AttributeDefinition;
use Componenta\DI\Attribute\Composition\AttributeDefinitionRegistry;
use Componenta\DI\Attribute\Composition\AttributePlan;
use Componenta\DI\Attribute\Composition\AttributePlanBuilder;
use Componenta\DI\Attribute\EntryId;
use Componenta\DI\Attribute\MapRequest;
use Componenta\DI\Container;
use Componenta\DI\Definition\ClassDefinition;
use Componenta\DI\Definition\FactoryDefinition;
use Componenta\DI\Exception\RequestParameterSourceConflictException;
use Componenta\DI\FactoryInterface;
use Componenta\DI\Object\CreationStrategy;
use Componenta\DI\Object\ObjectPipeline;
use Componenta\DI\ProxyFactory;
use Componenta\DI\Resolver\Attribute\AttributeHandlerInterface;
use Componenta\DI\Resolver\Attribute\AttributePhase;
use Componenta\DI\Resolver\Attribute\AttributeProcessor;
use Componenta\DI\Resolver\Attribute\Handler\RequestAttributeHandler;
use Componenta\DI\Resolver\Entry\CompositeResolver;
use Componenta\DI\Resolver\Entry\EntryParameters;
use Componenta\DI\Resolver\Entry\EntryParametersFactoryInterface;
use Componenta\DI\Resolver\Entry\EntryResolverInterface;
use Componenta\DI\Resolver\Entry\FactoryResolver;
use Componenta\DI\Resolver\Entry\ObjectCreationContext;
use Componenta\DI\Resolver\Entry\ReflectionResolver;
use Componenta\DI\Resolver\Parameter\ArrayResolver;
use Componenta\DI\Resolver\Parameter\AttributeMatchingParameterResolver;
use Componenta\DI\Resolver\Parameter\ParameterAttributeValue;
use Componenta\DI\Resolver\Parameter\ParameterResolutionContext;
use Componenta\DI\Resolver\Parameter\ParameterResolverInterface;
use Componenta\DI\Resolver\Parameter\ParameterSourceAttributeInterface;
use Componenta\DI\Resolver\Parameter\ParametersResolver;
use Componenta\DI\Resolver\Target\ParameterTarget;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Componenta\DI\Tests\Support\TestCasterProvider;
use Fiber;
use LogicException;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionClass;
use ReflectionParameter;
use Reflector;
use WeakReference;

#[Attribute(Attribute::TARGET_PARAMETER)]
final class Source implements ParameterSourceAttributeInterface {}

final readonly class LiteralDto
{
    public function __construct(public string $value) {}
}

abstract class DeferredDto
{
    public static int $constructions = 0;

    public function __construct(public string $value)
    {
        ++self::$constructions;
    }
}

final readonly class SourceLoader implements ParameterResolverInterface
{
    public function __construct(private string $alias) {}

    public function supports(ParameterTarget $target): bool
    {
        return $target->name === 'discovery';
    }

    /** @return array{int, string} */
    public function resolveParameter(ParameterTarget $target, ParameterResolutionContext $context): array
    {
        class_alias(Source::class, $this->alias);
        return [$target->position, 'active'];
    }
}

final class ForwardingResolver implements EntryResolverInterface
{
    /** @var array<string|int, mixed> */
    public array $arguments = [];
    public ?EntryParameters $input = null;

    /** @param (Closure(string, array<string|int,mixed>): void)|null $beforeResolve */
    public function __construct(
        private readonly EntryResolverInterface $inner,
        private readonly ?Closure $beforeResolve = null,
    ) {}

    public function can(string $id): bool
    {
        return $this->inner->can($id);
    }

    public function resolve(string $id, EntryParameters $params): mixed
    {
        $this->arguments = $params->values;
        $this->input = $params;
        $this->beforeResolve?->__invoke($id, $params->values);
        return $this->inner->resolve($id, $params);
    }
}

final readonly class ForwardingFactory implements EntryParametersFactoryInterface
{
    public function __construct(private FactoryInterface $inner, private ?string $omit = null) {}

    /** @param array<string|int, mixed> $params */
    public function make(string $entry, array $params = []): object
    {
        if ($this->omit !== null) {
            unset($params[$this->omit]);
        }
        return $this->inner->make($entry, $params);
    }

    public function makeEntry(string $entry, EntryParameters $parameters): object
    {
        if ($this->omit !== null) {
            $parameters = $parameters->without($this->omit);
        }
        return $parameters->forwardTo($this->inner, $entry);
    }
}

final readonly class PipelineFactory implements EntryParametersFactoryInterface
{
    /**
     * @param class-string $implementation
     * @param (Closure(object):void)|null $configure
     */
    public function __construct(
        private ObjectPipeline $objects,
        private string $implementation,
        private bool $deferred,
        private ?Closure $configure = null,
    ) {}

    public function makeEntry(string $entry, EntryParameters $parameters): object
    {
        return $this->deferred
            ? $this->objects->create($this->implementation, configure: $this->configure, resolveParameters: static fn(): EntryParameters => $parameters)
            : $this->objects->create($this->implementation, $parameters, $this->configure);
    }

    public function make(string $entry, array $params = []): object
    {
        throw new LogicException('Expected mapped entry parameters.');
    }
}

function mapRequest(FactoryInterface $factory, ReflectionParameter $parameter, ServerRequestInterface $request): mixed
{
    return new RequestAttributeHandler($factory, new NullCasterProvider())->resolveParameter(
        new MapRequest(),
        new ParameterTarget($parameter),
        new ParameterResolutionContext([ServerRequestInterface::class => $request]),
        new AttributePlan($parameter, []),
        ParameterAttributeValue::unresolved(),
    )->value;
}

test('a forwarding entry resolver preserves checks for a late mapped parameter source', function (bool $forwardRequest): void {
    $suffix = bin2hex(random_bytes(5));
    $source = 'LateSource_' . $suffix;
    $class = 'ForwardedDto_' . $suffix;
    $plans = new AttributePlanBuilder(new AttributeDefinitionRegistry());
    $parameters = new ParametersResolver($plans);
    $parameters->add(new SourceLoader(__NAMESPACE__ . '\\' . $source), 100);
    $parameters->add(new AttributeMatchingParameterResolver(
        Source::class,
        static fn(ParameterTarget $target): array => [$target->position, 'resolved source'],
    ), 50);
    $parameters->add(new ArrayResolver());
    $parameters->seal();

    $pipeline = new ObjectPipeline(new AttributeProcessor($plans), $parameters, new ProxyFactory());
    $entryResolver = new ForwardingResolver(new CompositeResolver(new ReflectionResolver($pipeline)));
    $container = new Container($entryResolver, (new ContainerBuilder())->build());
    $factory = new ForwardingFactory($container, $forwardRequest ? null : ServerRequestInterface::class);
    $request = (new ServerRequest('POST', '/'))->withParsedBody(['value' => 'mapped value']);
    $target = eval(sprintf(
        'namespace %s; final readonly class %s { public function __construct(public string $discovery, #[%s] public string $value) {} } return static fn(%s $dto): object => $dto;',
        __NAMESPACE__,
        $class,
        $source,
        $class,
    ));
    if (!$target instanceof Closure) {
        throw new LogicException('Expected the mapped DTO target.');
    }
    $parameter = new ReflectionParameter($target, 0);
    $forwardedParameters = ['value' => 'mapped value'];
    if ($forwardRequest) {
        $forwardedParameters[ServerRequestInterface::class] = $request;
    }

    expect(fn() => mapRequest($factory, $parameter, $request))
        ->toThrow(RequestParameterSourceConflictException::class, 'value')
        ->and($entryResolver->arguments)->toBe($forwardedParameters);
})->with(['request forwarded' => true, 'request omitted by factory' => false]);

test('a request mapper passes only public arguments to an entry resolver', function (): void {
    $existing = (new ContainerBuilder())->assemble();
    $entryResolver = new ForwardingResolver(new ReflectionResolver($existing[1]->objects));
    $factory = new ForwardingFactory(new Container($entryResolver, $existing[0]));
    $request = (new ServerRequest('POST', '/'))->withParsedBody(['value' => 'body']);
    $parameter = new ReflectionParameter(static fn(LiteralDto $dto): object => $dto, 0);

    expect(mapRequest($factory, $parameter, $request))->toEqual(new LiteralDto('body'))
        ->and($entryResolver->arguments)->toBe(['value' => 'body', ServerRequestInterface::class => $request]);

    $input = $entryResolver->input ?? throw new LogicException('Expected entry parameters.');
    $methods = get_class_methods($input);
    sort($methods);
    $publicProperties = new \ReflectionObject($input)->getProperties(\ReflectionProperty::IS_PUBLIC);
    expect($methods)->toBe(['forwardTo', 'without'])
        ->and(array_map(static fn(\ReflectionProperty $property): string => $property->getName(), $publicProperties))->toBe(['values']);
});

test('an opaque factory receives application arguments for a mapped DTO without a DI transport argument', function (): void {
    $factory = new class () implements FactoryInterface {
        public function make(string $entry, array $params = []): object
        {
            unset($params[ServerRequestInterface::class]);
            return new $entry(...$params);
        }
    };
    $request = new ServerRequest('POST', '/')->withParsedBody(['value' => 'body']);
    $parameter = new ReflectionParameter(static fn(LiteralDto $dto): LiteralDto => $dto, 0);

    expect(mapRequest($factory, $parameter, $request))->toEqual(new LiteralDto('body'));
});

test('dropping a different mapped field keeps the declared source check on first use', function (string $strategy): void {
    $suffix = bin2hex(random_bytes(5));
    $target = eval(sprintf(
        'namespace %1$s;
        interface Input%2$s { public function __construct(#[Source%2$s] string $value); }
        #[\Componenta\DI\Attribute\%3$s] final class Model%2$s extends DeferredDto implements Input%2$s {}
        return static fn(Input%2$s $dto): object => $dto;',
        __NAMESPACE__,
        $suffix,
        $strategy,
    ));
    if (!$target instanceof Closure) {
        throw new LogicException('Expected a mapped DTO target.');
    }
    $container = new ContainerBuilder()->addAlias(__NAMESPACE__ . '\\Input' . $suffix, __NAMESPACE__ . '\\Model' . $suffix)->build();
    $request = new ServerRequest('POST', '/')->withParsedBody(['value' => 'body', 'trace' => 'unused']);
    DeferredDto::$constructions = 0;
    $dto = mapRequest(new ForwardingFactory($container, 'trace'), new ReflectionParameter($target, 0), $request);
    if (!$dto instanceof DeferredDto) {
        throw new LogicException('Expected a deferred DTO.');
    }
    class_alias(Source::class, __NAMESPACE__ . '\\Source' . $suffix);
    expect(static fn(): string => $dto->value)->toThrow(RequestParameterSourceConflictException::class, 'value')
        ->and(DeferredDto::$constructions)->toBe(0);
})->with(['Lazy', 'Proxy']);

test('publication does not restore a mapped field removed by a forwarding factory', function (): void {
    $suffix = bin2hex(random_bytes(5));
    $target = eval(sprintf(
        'namespace %1$s;
        interface Input%2$s { public function __construct(#[Source%2$s] string $value = "default"); }
        final class Model%2$s extends DeferredDto implements Input%2$s {
            public function __construct(string $value = "default") {
                parent::__construct($value);
                class_alias(Source::class, Source%2$s::class);
            }
        }
        return static fn(Input%2$s $dto): object => $dto;',
        __NAMESPACE__,
        $suffix,
    ));
    if (!$target instanceof Closure) {
        throw new LogicException('Expected a mapped DTO target.');
    }
    $container = new ContainerBuilder()->addAlias(__NAMESPACE__ . '\\Input' . $suffix, __NAMESPACE__ . '\\Model' . $suffix)->build();
    $request = new ServerRequest('POST', '/')->withParsedBody(['value' => 'body', 'trace' => 'unused']);
    $dto = mapRequest(new ForwardingFactory($container, 'value'), new ReflectionParameter($target, 0), $request);
    expect($dto instanceof DeferredDto ? $dto->value : null)->toBe('default');
});

final readonly class MappingFactory implements EntryParametersFactoryInterface
{
    /** @param Closure(EntryParameters):object $make */
    public function __construct(private Closure $make) {}

    public function makeEntry(string $entry, EntryParameters $parameters): object
    {
        return ($this->make)($parameters);
    }

    public function make(string $entry, array $params = []): object
    {
        throw new LogicException('Expected mapped entry parameters.');
    }
}

/** @return array{ReflectionParameter, class-string<DeferredDto>, string} */
function declaredInput(string $strategy): array
{
    $suffix = bin2hex(random_bytes(5));
    $target = eval(sprintf(
        'namespace %1$s;
        interface Input%2$s { public function __construct(#[Source%2$s] string $value = "default"); }
        %3$s final class Model%2$s extends DeferredDto implements Input%2$s {
            public function __construct(string $value = "default") { parent::__construct($value); }
        }
        return static fn(Input%2$s $dto): object => $dto;',
        __NAMESPACE__,
        $suffix,
        $strategy === 'Eager' ? '' : '#[\Componenta\DI\Attribute\\' . $strategy . ']',
    ));
    $class = __NAMESPACE__ . '\\Model' . $suffix;
    if (!$target instanceof Closure || !is_a($class, DeferredDto::class, true)) {
        throw new LogicException('Expected a mapped DTO target.');
    }
    DeferredDto::$constructions = 0;
    return [new ReflectionParameter($target, 0), $class, __NAMESPACE__ . '\\Source' . $suffix];
}

test('direct construction checks only the selected mapped arguments', function (string $strategy, string $route, string $selection): void {
    [$target, $class, $source] = declaredInput($strategy);
    [, $runtime] = new ContainerBuilder()->assemble();
    $request = new ServerRequest('POST', '/')->withParsedBody(['value' => 'body', 'trace' => 'unused']);
    $reads = 0;
    $factory = new MappingFactory(static function (EntryParameters $parameters) use ($runtime, $class, $source, $route, $selection, &$reads): object {
        if ($selection === 'chained') {
            class_alias(Source::class, $source);
            $input = $parameters->without('trace')->without('value');
        } else {
            $input = $parameters->without($selection === 'keep' ? 'trace' : 'value');
            class_alias(Source::class, $source);
        }
        return match ($route) {
            'reflection' => new ReflectionResolver($runtime->objects)->resolve($class, $input),
            'direct' => $runtime->objects->create($class, $input),
            'supplier' => $runtime->objects->create($class, resolveParameters: static function () use ($input, &$reads): EntryParameters {
                ++$reads;
                return $input;
            }),
            default => throw new LogicException('Unexpected construction route.'),
        };
    });
    $map = static fn(): mixed => mapRequest($factory, $target, $request);
    if ($selection === 'keep' && ($strategy === 'Eager' || $route !== 'supplier')) {
        expect($map)->toThrow(RequestParameterSourceConflictException::class, 'value')
            ->and(DeferredDto::$constructions)->toBe(0);
        return;
    }

    $dto = $map();
    if (!$dto instanceof DeferredDto) {
        throw new LogicException('Expected a mapped DTO.');
    }
    if ($strategy !== 'Eager') {
        expect(new ReflectionClass($dto)->isUninitializedLazyObject($dto))->toBeTrue()
            ->and($reads)->toBe(0);
    }
    if ($selection === 'keep') {
        foreach ([1, 2] as $attempt) {
            expect(static fn(): string => $dto->value)->toThrow(RequestParameterSourceConflictException::class, 'value')
                ->and($reads)->toBe($attempt)
                ->and(DeferredDto::$constructions)->toBe(0);
        }
        return;
    }
    expect($dto->value)->toBe('default')
        ->and(DeferredDto::$constructions)->toBe(1)
        ->and($reads)->toBe($route === 'supplier' ? 1 : 0);
})->with(['Eager', 'Lazy', 'Proxy'])->with(['direct', 'reflection', 'supplier'])->with(['remove', 'keep', 'chained']);

test('a direct composite resolver keeps the fields passed to the selected definition', function (bool $factoryDefinition): void {
    [$target, $class, $source] = declaredInput('Eager');
    $resolver = new CompositeResolver(new FactoryResolver(new ContainerBuilder()->build(), new ProxyFactory()));
    $definition = $factoryDefinition
        ? new FactoryDefinition(static fn(): object => new $class('factory'))
        : ClassDefinition::create($class);
    $resolver->setDefinition($class, $definition);
    $factory = new MappingFactory(static function (EntryParameters $parameters) use ($resolver, $class, $source): object {
        $dto = $resolver->resolve($class, $parameters->without('value'));
        class_alias(Source::class, $source);
        if (!$dto instanceof DeferredDto) {
            throw new LogicException('Expected a mapped DTO.');
        }
        return $dto;
    });

    $dto = mapRequest($factory, $target, new ServerRequest('POST', '/')->withParsedBody(['value' => 'body']));
    expect($dto instanceof DeferredDto ? $dto->value : null)->toBe($factoryDefinition ? 'factory' : 'default')
        ->and(DeferredDto::$constructions)->toBe(1);
})->with(['class definition' => false, 'factory definition' => true]);

test('a late source on a retained field stops consumers of plain arguments', function (string $route): void {
    [$target, $class, $source] = declaredInput(in_array($route, ['Lazy', 'Proxy'], true) ? $route : 'Eager');
    [$inner, $runtime] = new ContainerBuilder()->assemble();
    $factory = new MappingFactory(static function (EntryParameters $parameters) use ($inner, $runtime, $class, $source, $route): object {
        class_alias(Source::class, $source);
        $input = $parameters->without('trace');
        if ($route === 'factory') {
            $inner->set($class, new FactoryDefinition(static fn(): object => new $class('from factory')));
            return $input->forwardTo($inner, $class);
        }
        if ($route === 'opaque') {
            $factory = new class () implements FactoryInterface {
                public function make(string $entry, array $params = []): object
                {
                    return new $entry($params['value']);
                }
            };
            return $input->forwardTo($factory, $class);
        }
        return $runtime->objects->create($class, resolveParameters: static fn(): array => $input->values);
    });
    $request = new ServerRequest('POST', '/')->withParsedBody(['value' => 'body', 'trace' => 'unused']);
    expect(static function () use ($factory, $request, $target): string {
        $dto = mapRequest($factory, $target, $request);
        if (!$dto instanceof DeferredDto) {
            throw new LogicException('Expected a deferred DTO.');
        }
        return $dto->value;
    })->toThrow(RequestParameterSourceConflictException::class, 'value')
        ->and(DeferredDto::$constructions)->toBe(0);
})->with(['opaque', 'factory', 'Lazy', 'Proxy']);

test('a factory reading a deferred array before returning the DTO observes only the retained fields', function (string $strategy, bool $remove): void {
    [$target, $class, $source] = declaredInput($strategy);
    [, $runtime] = new ContainerBuilder()->assemble();
    $factory = new MappingFactory(static function (EntryParameters $input) use ($runtime, $class, $source, $remove): object {
        $fields = $input->without($remove ? 'value' : 'trace');
        $dto = $runtime->objects->create($class, resolveParameters: static fn(): array => $fields->values);
        if (!$dto instanceof DeferredDto) {
            throw new LogicException('Expected a deferred DTO.');
        }
        class_alias(Source::class, $source);
        expect($dto->value)->toBe('default');
        return $dto;
    });
    $request = new ServerRequest('POST', '/')->withParsedBody(['value' => 'body', 'trace' => 'unused']);
    $map = static fn(): mixed => mapRequest($factory, $target, $request);
    if (!$remove) {
        expect($map)->toThrow(RequestParameterSourceConflictException::class, 'value')
            ->and(DeferredDto::$constructions)->toBe(0);
        return;
    }

    $dto = $map();
    expect($dto instanceof DeferredDto ? $dto->value : null)->toBe('default')
        ->and(DeferredDto::$constructions)->toBe(1);
})->with(['Lazy', 'Proxy'])->with(['retained' => false, 'removed' => true]);

test('retrying a deferred array read by a creation handler keeps the declared source check', function (CreationStrategy $strategy): void {
    [$target, $class, $source] = declaredInput($strategy->name);
    $registry = new AttributeDefinitionRegistry(true);
    $handler = new class ($strategy) implements AttributeHandlerInterface {
        public function __construct(private CreationStrategy $strategy) {}

        public function handle(object $attribute, Reflector $target, ObjectCreationContext $context): void
        {
            $context->selectStrategy($this->strategy);
            expect($context->parameters['value'])->toBe('body');
        }
    };
    $attribute = $strategy === CreationStrategy::Lazy ? \Componenta\DI\Attribute\Lazy::class : \Componenta\DI\Attribute\Proxy::class;
    $registry->register(new AttributeDefinition($attribute, $handler, phase: AttributePhase::BeforeInstantiation));
    $registry->seal();
    $plans = new AttributePlanBuilder($registry);
    $parameters = new ParametersResolver($plans);
    $parameters->add(new ArrayResolver());
    $parameters->seal();
    $objects = new ObjectPipeline(new AttributeProcessor($plans), $parameters, new ProxyFactory());
    $factory = new MappingFactory(static fn(EntryParameters $input): object => $objects->create($class, resolveParameters: static fn(): array => $input->values));
    $dto = mapRequest($factory, $target, new ServerRequest('POST', '/')->withParsedBody(['value' => 'body']));
    if (!$dto instanceof DeferredDto) {
        throw new LogicException('Expected a deferred DTO.');
    }
    class_alias(Source::class, $source);
    $read = static fn(): string => $dto->value;
    expect($read)->toThrow(RequestParameterSourceConflictException::class, 'value');
    expect($read)->toThrow(RequestParameterSourceConflictException::class, 'value')
        ->and(DeferredDto::$constructions)->toBe(0);
})->with([CreationStrategy::Lazy, CreationStrategy::Proxy]);

test('retiring deferred arguments rechecks the mapped interface before committing the object', function (string $strategy): void {
    [$target, $class, $source] = declaredInput($strategy);
    [, $runtime] = new ContainerBuilder()->assemble();
    $factory = new MappingFactory(static function (EntryParameters $input) use ($runtime, $class, $source): object {
        return $runtime->objects->create($class, resolveParameters: static fn(): array => $input->values + [
            'temporary' => new class ($source) {
                public function __construct(private string $alias) {}

                public function __destruct()
                {
                    class_alias(Source::class, $this->alias);
                }
            },
        ]);
    });

    $dto = mapRequest($factory, $target, new ServerRequest('POST', '/')->withParsedBody(['value' => 'body']));
    if (!$dto instanceof DeferredDto) {
        throw new LogicException('Expected a deferred DTO.');
    }
    expect(static fn(): string => $dto->value)->toThrow(RequestParameterSourceConflictException::class, 'value')
        ->and(DeferredDto::$constructions)->toBe(1)
        ->and(new ReflectionClass($class)->isUninitializedLazyObject($dto))->toBeTrue();
})->with(['Lazy', 'Proxy']);

test('resolving a service factory rechecks the mapped source before passing its arguments', function (bool $reveal): void {
    [$target, $class, $source] = declaredInput('Eager');
    $invoked = false;
    $container = new ContainerBuilder()
        ->addFactory('maker', static function () use ($class, $source, $reveal, &$invoked): Closure {
            if ($reveal) {
                class_alias(Source::class, $source);
            }
            return static function () use ($class, &$invoked): object {
                $invoked = true;
                return new $class('product');
            };
        })
        ->addFactory((string) $target->getType(), 'maker')
        ->build();

    $request = new ServerRequest('POST', '/')->withParsedBody(['value' => 'body']);
    $map = static fn(): mixed => mapRequest($container, $target, $request);
    if ($reveal) {
        expect($map)->toThrow(RequestParameterSourceConflictException::class, 'value')
            ->and($invoked)->toBeFalse()
            ->and(DeferredDto::$constructions)->toBe(0);
        return;
    }
    $dto = $map();
    expect($dto instanceof DeferredDto ? $dto->value : null)->toBe('product')
        ->and($invoked)->toBeTrue();
})->with(['late source' => true, 'no source' => false]);

test('a deferred retry can remove the disputed field without reviving a discarded result', function (string $strategy): void {
    [$target, $class, $source] = declaredInput($strategy);
    [, $runtime] = new ContainerBuilder()->assemble();
    $request = new ServerRequest('POST', '/')->withParsedBody(['value' => 'body']);
    $attempt = 0;
    $discarded = null;
    $factory = new MappingFactory(static function (EntryParameters $parameters) use ($runtime, $class, $source, &$discarded, &$attempt): object {
        $discarded = $runtime->objects->create($class, $parameters);
        $selected = $runtime->objects->create($class, resolveParameters: static function () use ($parameters, &$attempt): EntryParameters {
            return ++$attempt === 1 ? $parameters : $parameters->without('value');
        });
        class_alias(Source::class, $source);
        return $selected;
    });

    $dto = mapRequest($factory, $target, $request);
    if (!$dto instanceof DeferredDto || !$discarded instanceof DeferredDto) {
        throw new LogicException('Expected two distinct candidates.');
    }
    expect($attempt)->toBe(0)
        ->and(static fn(): string => $dto->value)->toThrow(RequestParameterSourceConflictException::class, 'value')
        ->and(DeferredDto::$constructions)->toBe(0)
        ->and($dto->value)->toBe('default')
        ->and($attempt)->toBe(2)
        ->and(DeferredDto::$constructions)->toBe(1)
        ->and(new ReflectionClass($class)->isUninitializedLazyObject($discarded))->toBeTrue();
})->with(['Lazy', 'Proxy']);

test('an unused supplier does not supply fields to a skipped constructor', function (): void {
    [$target, $class, $source] = declaredInput('NoConstructor');
    [, $runtime] = new ContainerBuilder()->assemble();
    $factory = new MappingFactory(static function (EntryParameters $parameters) use ($runtime, $class, $source): object {
        class_alias(Source::class, $source);
        return $runtime->objects->create($class, resolveParameters: static function (): never {
            throw new LogicException('A skipped constructor cannot request arguments.');
        });
    });
    $request = new ServerRequest('POST', '/')->withParsedBody(['value' => 'body']);
    expect(mapRequest($factory, $target, $request))->toBeInstanceOf($class)
        ->and(DeferredDto::$constructions)->toBe(0);
});

test('filtering a late declared type discovers its available source once', function (bool $first): void {
    $suffix = bin2hex(random_bytes(5));
    $target = eval(sprintf('namespace %s; return static fn(Input%s $dto): object => $dto;', __NAMESPACE__, $suffix));
    if (!$target instanceof Closure) {
        throw new LogicException('Expected a mapped DTO target.');
    }
    [, $runtime] = new ContainerBuilder()->assemble();
    $factory = new MappingFactory(static function (EntryParameters $parameters) use ($runtime, $suffix, $first): object {
        $input = $first ? $parameters->without('trace') : $parameters;
        eval(sprintf(
            'namespace %1$s;
            interface Input%2$s { public function __construct(#[Source%2$s] string $value); }
            final class Model%2$s extends DeferredDto implements Input%2$s {}',
            __NAMESPACE__,
            $suffix,
        ));
        $class = __NAMESPACE__ . '\\Model' . $suffix;
        if (!class_exists($class, false)) {
            throw new LogicException('Expected a DTO implementation.');
        }
        return $runtime->objects->create($class, $first ? $input : $input->without('trace'));
    });
    $loads = 0;
    $loader = static function (string $class) use ($suffix, &$loads): void {
        if ($class === __NAMESPACE__ . '\\Source' . $suffix) {
            ++$loads;
            class_alias(Source::class, $class);
        }
    };
    $request = new ServerRequest('POST', '/')->withParsedBody(['value' => 'body', 'trace' => 'unused']);
    DeferredDto::$constructions = 0;
    spl_autoload_register($loader);
    try {
        expect(static fn(): mixed => mapRequest($factory, new ReflectionParameter($target, 0), $request))
            ->toThrow(RequestParameterSourceConflictException::class, 'value')
            ->and($loads)->toBe(1)
            ->and(DeferredDto::$constructions)->toBe(0);
    } finally {
        spl_autoload_unregister($loader);
    }
})->with(['filter before declaration' => true, 'filter after declaration' => false]);

test('a skipped constructor still checks the interface when a property requests deferred arguments', function (string $strategy): void {
    $suffix = bin2hex(random_bytes(5));
    $target = eval(sprintf(
        'namespace %1$s;
        interface Contract%2$s { public function __construct(#[Source%2$s] string $value); }
        #[\Componenta\DI\Attribute\%3$s, \Componenta\DI\Attribute\NoConstructor]
        final class Skipped%2$s extends DeferredDto implements Contract%2$s {
            #[\Componenta\DI\Attribute\Cast("trim")] public string $value;
        }
        return static fn(Contract%2$s $dto): object => $dto;',
        __NAMESPACE__,
        $suffix,
        $strategy,
    ));
    $class = __NAMESPACE__ . '\\Skipped' . $suffix;
    if (!$target instanceof Closure || !class_exists($class, false)) {
        throw new LogicException('Expected the skipped DTO.');
    }
    [, $runtime] = new ContainerBuilder()->addService(CasterProviderInterface::class, new TestCasterProvider())->assemble();
    $request = new ServerRequest('POST', '/')->withParsedBody(['value' => ' body ']);
    $dto = mapRequest(new PipelineFactory($runtime->objects, $class, true), new ReflectionParameter($target, 0), $request);
    if (!$dto instanceof DeferredDto) {
        throw new LogicException('Expected a deferred DTO.');
    }
    class_alias(Source::class, __NAMESPACE__ . '\\Source' . $suffix);
    expect(static fn(): string => $dto->value)->toThrow(RequestParameterSourceConflictException::class, 'value');
})->with(['Lazy', 'Proxy']);

test('setup retains the source check when it first reads deferred arguments', function (string $strategy): void {
    $suffix = bin2hex(random_bytes(5));
    $target = eval(sprintf(
        'namespace %1$s;
        interface Contract%2$s { public function __construct(#[Source%2$s] string $value); }
        final class Later%2$s {
            public function __construct() { class_alias(Source::class, Source%2$s::class); }
        }
        #[\Componenta\DI\Attribute\%3$s, \Componenta\DI\Attribute\NoConstructor, \Componenta\DI\Attribute\SetUp("apply")]
        final class Skipped%2$s extends DeferredDto implements Contract%2$s {
            public function apply(string $value, Later%2$s $later): void { parent::__construct($value); }
        }
        return static fn(Contract%2$s $dto): object => $dto;',
        __NAMESPACE__,
        $suffix,
        $strategy,
    ));
    $class = __NAMESPACE__ . '\\Skipped' . $suffix;
    if (!$target instanceof Closure || !class_exists($class, false)) {
        throw new LogicException('Expected the skipped DTO.');
    }
    [, $runtime] = new ContainerBuilder()->assemble();
    $request = new ServerRequest('POST', '/')->withParsedBody(['value' => 'body']);
    $dto = mapRequest(new PipelineFactory($runtime->objects, $class, true), new ReflectionParameter($target, 0), $request);
    if (!$dto instanceof DeferredDto) {
        throw new LogicException('Expected a deferred DTO.');
    }
    DeferredDto::$constructions = 0;
    expect(static fn(): string => $dto->value)->toThrow(RequestParameterSourceConflictException::class, 'value')
        ->and(DeferredDto::$constructions)->toBe(0);
})->with(['Lazy', 'Proxy']);

test('configure cannot observe a mapped object whose constructor reveals a conflicting source', function (string $strategy, bool $supplier): void {
    $suffix = bin2hex(random_bytes(5));
    $target = eval(sprintf(
        'namespace %1$s;
        interface Contract%2$s { public function __construct(#[Source%2$s] string $value); }
        %3$s final class Configured%2$s extends DeferredDto implements Contract%2$s {
            public function __construct(string $value) {
                parent::__construct($value);
                class_alias(Source::class, Source%2$s::class);
            }
        }
        return static fn(Contract%2$s $dto): object => $dto;',
        __NAMESPACE__,
        $suffix,
        $strategy === 'Eager' ? '' : '#[\Componenta\DI\Attribute\\' . $strategy . ']',
    ));
    $class = __NAMESPACE__ . '\\Configured' . $suffix;
    if (!$target instanceof Closure || !class_exists($class, false)) {
        throw new LogicException('Expected the configurable DTO.');
    }
    [, $runtime] = new ContainerBuilder()->assemble();
    $configured = false;
    $factory = new PipelineFactory($runtime->objects, $class, $supplier, static function () use (&$configured): void {
        $configured = true;
    });
    $request = new ServerRequest('POST', '/')->withParsedBody(['value' => 'body']);
    DeferredDto::$constructions = 0;
    expect(static function () use ($factory, $target, $request): string {
        $dto = mapRequest($factory, new ReflectionParameter($target, 0), $request);
        if (!$dto instanceof DeferredDto) {
            throw new LogicException('Expected a mapped DTO.');
        }
        return $dto->value;
    })->toThrow(RequestParameterSourceConflictException::class, 'value');
    expect(DeferredDto::$constructions)->toBe(1)
        ->and($configured)->toBeFalse();
})->with(['Eager', 'Lazy', 'Proxy'])->with(['direct' => false, 'supplier' => true]);

test('a lazy DTO retains mapped parameters through a deferred or delegated entry resolver', function (string $route, string $strategy): void {
    $suffix = bin2hex(random_bytes(5));
    $class = 'DeferredDto_' . $suffix;
    $attribute = 'DeferredSource_' . $suffix;
    $target = eval(sprintf(
        'namespace %s; #[\\Componenta\\DI\\Attribute\\%s] final class %s extends DeferredDto { public function __construct(#[%s("trusted.value")] string $value) { parent::__construct($value); } } return static fn(%s $dto): object => $dto;',
        __NAMESPACE__,
        $strategy,
        $class,
        $attribute,
        $class,
    ));
    if (!$target instanceof Closure) {
        throw new LogicException('Expected the mapped DTO target.');
    }

    [$inner, $runtime] = new ContainerBuilder()->addService('trusted.value', 'configured')->assemble();
    $resolver = new class ($inner, $runtime->objects, $route) implements EntryResolverInterface {
        public function __construct(private Container $inner, private ObjectPipeline $objects, private string $route) {}

        public function can(string $id): bool
        {
            return is_a($id, DeferredDto::class, true);
        }

        public function resolve(string $id, EntryParameters $params): mixed
        {
            if (!is_a($id, DeferredDto::class, true)) {
                throw new LogicException('Expected a lazy DTO class.');
            }
            return $this->route === 'delegated'
                ? $params->forwardTo($this->inner, $id)
                : $this->objects->create($id, resolveParameters: static fn(): EntryParameters => $params);
        }
    };
    $request = new ServerRequest('POST', '/')->withParsedBody(['value' => 'body']);
    $container = new Container($resolver, $inner);
    DeferredDto::$constructions = 0;
    $dto = mapRequest($container, new ReflectionParameter($target, 0), $request);
    if (!$dto instanceof DeferredDto) {
        throw new LogicException('Expected the mapped DTO.');
    }
    expect(new ReflectionClass($dto)->isUninitializedLazyObject($dto))->toBeTrue();

    class_alias(EntryId::class, __NAMESPACE__ . '\\' . $attribute);

    expect(static fn(): string => $dto->value)->toThrow(RequestParameterSourceConflictException::class, 'value')
        ->and(DeferredDto::$constructions)->toBe(0);
})->with(['delegated', 'deferred'])->with(['Lazy', 'Proxy']);

test('nested unmapped construction of the same DTO keeps its explicit parameters', function (): void {
    [$inner, $runtime] = (new ContainerBuilder())->assemble();
    $reflection = new ReflectionResolver($runtime->objects);
    $nested = null;
    $entryResolver = new ForwardingResolver($reflection, static function (string $id, array $params) use ($inner, &$nested): void {
        if ($id === '') {
            throw new LogicException('Expected a mapped entry ID.');
        }
        class_alias(Source::class, __NAMESPACE__ . '\\NestedSource');
        $nested = $inner->make($id, $params);
    });
    $container = new Container($entryResolver, $inner);
    $request = (new ServerRequest('POST', '/'))->withParsedBody(['value' => 'body']);
    $target = eval(sprintf(
        'namespace %s; final readonly class NestedDto { public function __construct(#[NestedSource] public string $value) {} } return static fn(NestedDto $dto): object => $dto;',
        __NAMESPACE__,
    ));
    $class = __NAMESPACE__ . '\\NestedDto';
    if (!$target instanceof Closure || !class_exists($class, false)) {
        throw new LogicException('Expected the mapped DTO target.');
    }
    $parameter = new ReflectionParameter($target, 0);

    expect(fn() => mapRequest($container, $parameter, $request))
        ->toThrow(RequestParameterSourceConflictException::class, 'value')
        ->and($nested)->toEqual(new $class('body'))
        ->and($reflection->resolve($class, $entryResolver->arguments))->toEqual(new $class('body'));
});

test('mapped provenance is private to an entry resolution suspended in a fiber', function (): void {
    [$inner, $runtime] = (new ContainerBuilder())->assemble();
    $reflection = new ReflectionResolver($runtime->objects);
    $entryResolver = new ForwardingResolver($reflection, static function (): void {
        Fiber::suspend('mapped resolution');
    });
    $container = new Container($entryResolver, $inner);
    $request = (new ServerRequest('POST', '/'))->withParsedBody(['value' => 'body']);
    $target = eval(sprintf(
        'namespace %s; final readonly class FiberDto { public function __construct(#[FiberSource] public string $value) {} } return static fn(FiberDto $dto): object => $dto;',
        __NAMESPACE__,
    ));
    $class = __NAMESPACE__ . '\\FiberDto';
    if (!$target instanceof Closure || !class_exists($class, false)) {
        throw new LogicException('Expected the mapped DTO target.');
    }
    $parameter = new ReflectionParameter($target, 0);
    $fiber = new Fiber(static fn(): mixed => mapRequest($container, $parameter, $request));

    expect($fiber->start())->toBe('mapped resolution');
    class_alias(Source::class, __NAMESPACE__ . '\\FiberSource');
    expect($reflection->resolve($class, $entryResolver->arguments))->toEqual(new $class('body'))
        ->and(fn() => $fiber->resume())->toThrow(RequestParameterSourceConflictException::class, 'value')
        ->and($fiber->isTerminated())->toBeTrue();
});

test('an abandoned mapped resolution can release a fiber referenced by its request', function (): void {
    $inner = (new ContainerBuilder())->build();
    $entryResolver = new class () implements EntryResolverInterface {
        public function can(string $id): bool
        {
            return $id === LiteralDto::class;
        }

        public function resolve(string $id, EntryParameters $params): mixed
        {
            Fiber::suspend('mapped resolution');
            return new LiteralDto('body');
        }
    };
    $container = new Container($entryResolver, $inner);
    $parameter = new ReflectionParameter(static fn(LiteralDto $dto): object => $dto, 0);
    $fiber = new Fiber(static fn(ServerRequestInterface $request): mixed => mapRequest($container, $parameter, $request));
    $request = (new ServerRequest('POST', '/'))->withParsedBody(['value' => 'body'])->withAttribute('worker', $fiber);
    expect($fiber->start($request))->toBe('mapped resolution');

    $reference = WeakReference::create($fiber);
    unset($request, $fiber);
    gc_collect_cycles();

    expect($reference->get())->toBeNull();
});
