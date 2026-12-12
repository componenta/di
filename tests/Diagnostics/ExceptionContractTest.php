<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Diagnostics\ExceptionContract;

use Componenta\DI\Attribute\Lazy;
use Componenta\DI\Attribute\MapRequestPayload;
use Componenta\DI\Exception\AttributeCompositionException;
use Componenta\DI\Exception\DelegatorException;
use Componenta\DI\Exception\ExceptionInterface;
use Componenta\DI\Exception\InvalidConfigurationException;
use Componenta\DI\Exception\NotFoundException;
use Componenta\DI\Exception\RequestParameterSourceConflictException;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\Resolver\Parameter\ParameterResolutionContext;
use Componenta\DI\Resolver\Parameter\ParameterResolverInterface;
use Componenta\DI\Resolver\Target\ParameterTarget;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Componenta\Validation\Exception\ValidationException;
use Componenta\Validation\Provider\ValidationProviderInterface;
use Componenta\Validation\Rule\Required;
use Componenta\Validation\Validator;
use Componenta\Validation\ValidatorInterface;
use DomainException;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Throwable;

final class ForeignDiFailure extends RuntimeException {}
final class ForeignNotFoundFailure extends RuntimeException implements NotFoundExceptionInterface {}

final readonly class ThrowingParameterResolver implements ParameterResolverInterface
{
    public function __construct(private ForeignDiFailure $failure) {}

    public function supports(ParameterTarget $target): bool
    {
        return $target->name === 'value';
    }

    public function resolveParameter(
        ParameterTarget $target,
        ParameterResolutionContext $context,
    ): ?array {
        throw $this->failure;
    }
}

final readonly class ExceptionResolutionTarget
{
    public function __construct(public string $value) {}
}

final class ThrowingConstructorTarget
{
    public static ?ForeignDiFailure $failure = null;

    public function __construct()
    {
        throw self::$failure = new ForeignDiFailure('constructor failure');
    }
}

#[Lazy]
class LazyThrowingConstructorTarget
{
    public static ?ForeignDiFailure $failure = null;

    public string $value;

    public function __construct()
    {
        throw self::$failure = new ForeignDiFailure('lazy constructor failure');
    }
}

final class OwnedConstructorFailureState
{
    public bool $fail = true;
    public int $attempts = 0;
    public int $completed = 0;
    public ?NotFoundException $failure = null;
}

class OwnedThrowingConstructorTarget
{
    public string $value;

    public function __construct(ContainerInterface $container, OwnedConstructorFailureState $state)
    {
        ++$state->attempts;
        if ($state->fail) {
            try {
                $container->get('constructor-body.missing');
            } catch (NotFoundException $error) {
                $state->failure = $error;
                throw $error;
            }
        }

        $this->value = 'ready';
        ++$state->completed;
    }
}

#[Lazy]
final class LazyOwnedThrowingConstructorTarget extends OwnedThrowingConstructorTarget {}

final readonly class ValidationDto
{
    public function __construct(public string $name) {}
}

final readonly class ValidationEnvelope
{
    public function __construct(
        #[MapRequestPayload]
        public ValidationDto $dto,
    ) {}
}

final readonly class ThrowingValidationProvider implements ValidationProviderInterface
{
    public function __construct(private ValidatorInterface $validator) {}

    public function provide(string $entryId): ?ValidatorInterface
    {
        return $entryId === ValidationDto::class ? $this->validator : null;
    }
}

final readonly class ForeignExternalContainer implements ContainerInterface
{
    public function __construct(
        private Throwable $getFailure,
        private ?ForeignDiFailure $hasFailure = null,
    ) {}

    public function get(string $id): mixed
    {
        throw $this->getFailure;
    }

    public function has(string $id): bool
    {
        if ($this->hasFailure !== null) {
            throw $this->hasFailure;
        }

        return true;
    }
}

/** @return Throwable */
function exceptionFrom(callable $operation): Throwable
{
    try {
        $operation();
    } catch (Throwable $e) {
        return $e;
    }

    throw new RuntimeException('Expected operation to throw.');
}

test('request source diagnostics include the constructor context available at detection', function (
    ?string $parameter,
    string $context,
): void {
    $error = new RequestParameterSourceConflictException(
        dtoClass: ExceptionResolutionTarget::class,
        key: 'input_label',
        source: MapRequestPayload::class,
        parameter: $parameter,
    );

    expect($error->dtoClass)->toBe(ExceptionResolutionTarget::class)
        ->and($error->key)->toBe('input_label')
        ->and($error->source)->toBe(MapRequestPayload::class)
        ->and($error->parameter)->toBe($parameter)
        ->and($error->getMessage())->toContain('input_label', MapRequestPayload::class, $context . ExceptionResolutionTarget::class);
})->with([
    'whole constructor' => [null, 'while constructing '],
    'known parameter' => ['value', 'for $value of '],
]);

test('foreign parameter resolver failures normalize identically for make and call', function (): void {
    $cause = new ForeignDiFailure('parameter failure');
    $container = (new ContainerBuilder())
        ->addParameterResolver(new ThrowingParameterResolver($cause), 2000)
        ->build();

    $make = exceptionFrom(fn() => $container->make(ExceptionResolutionTarget::class));
    $call = exceptionFrom(fn() => $container->call(static fn(string $value): string => $value));

    expect($make)->toBeInstanceOf(ResolutionException::class)
        ->and($make)->toBeInstanceOf(ExceptionInterface::class)
        ->and($make->getPrevious())->toBe($cause)
        ->and($call)->toBeInstanceOf(ResolutionException::class)
        ->and($call)->toBeInstanceOf(ExceptionInterface::class)
        ->and($call->getPrevious())->toBe($cause);
});

test('independently built containers keep the original cause of their own resolver failures', function (): void {
    $causes = [new ForeignDiFailure('first container'), new ForeignDiFailure('second container')];
    $containers = [];
    foreach ($causes as $cause) {
        $containers[] = (new ContainerBuilder())
            ->addParameterResolver(new ThrowingParameterResolver($cause), 2000)
            ->build();
    }

    foreach ([0, 1, 0, 1] as $index) {
        $error = exceptionFrom(fn() => $containers[$index]->make(ExceptionResolutionTarget::class));
        expect($error)->toBeInstanceOf(ResolutionException::class)
            ->and($error->getPrevious())->toBe($causes[$index]);
    }
});

test('exceptions thrown by the explicit user callable body propagate unchanged', function (): void {
    $container = (new ContainerBuilder())->build();
    $expected = new DomainException('application failure');

    $actual = exceptionFrom(static function () use ($container, $expected): void {
        $container->call(static function () use ($expected): never {
            throw $expected;
        });
    });

    expect($actual)->toBe($expected);
});

test('constructor failures have the same Componenta contract for get and make', function (): void {
    $container = (new ContainerBuilder())->build();

    foreach ([
        fn() => $container->get(ThrowingConstructorTarget::class),
        fn() => $container->make(ThrowingConstructorTarget::class),
    ] as $operation) {
        ThrowingConstructorTarget::$failure = null;
        try {
            $error = exceptionFrom($operation);
            expect($error)->toBeInstanceOf(ResolutionException::class)
                ->and($error)->toBeInstanceOf(ExceptionInterface::class)
                ->and($error->getPrevious())->toBeInstanceOf(ForeignDiFailure::class)
                ->and($error->getPrevious())->toBe(ThrowingConstructorTarget::$failure);
        } finally {
            ThrowingConstructorTarget::$failure = null;
        }
    }
});

test('built in lazy initialization keeps the strict exception boundary after get returns', function (): void {
    $container = (new ContainerBuilder())->build();
    LazyThrowingConstructorTarget::$failure = null;
    try {
        $entry = $container->get(LazyThrowingConstructorTarget::class);
        Assert::assertInstanceOf(LazyThrowingConstructorTarget::class, $entry);

        $error = exceptionFrom(static fn() => $entry->value);

        expect($error)->toBeInstanceOf(ResolutionException::class)
            ->and($error)->toBeInstanceOf(ExceptionInterface::class)
            ->and($error->getPrevious())->toBeInstanceOf(ForeignDiFailure::class)
            ->and($error->getPrevious())->toBe(LazyThrowingConstructorTarget::$failure);
    } finally {
        LazyThrowingConstructorTarget::$failure = null;
    }
});

test('constructor failures keep their cause and recover without a completed failed instance', function (
    string $class,
    bool $lazy,
): void {
    if (!is_a($class, OwnedThrowingConstructorTarget::class, true)) {
        throw new RuntimeException('Expected an owned constructor failure fixture.');
    }
    $state = new OwnedConstructorFailureState();
    $container = (new ContainerBuilder())
        ->addService(OwnedConstructorFailureState::class, $state)
        ->build();
    $entry = null;

    $error = exceptionFrom(static function () use ($container, $class, &$entry): string {
        $entry = $container->get($class);
        if (!$entry instanceof OwnedThrowingConstructorTarget) {
            throw new RuntimeException('Expected the constructor failure target.');
        }
        return $entry->value;
    });

    $cause = $lazy ? $error : $error->getPrevious();
    if (!$cause instanceof NotFoundException) {
        throw new RuntimeException('Expected the missing dependency of the constructor.', previous: $error);
    }
    expect($cause)->toBe($state->failure)
        ->and($cause->id)->toBe('constructor-body.missing')
        ->and($cause->getPrevious())->toBeNull()
        ->and($state->attempts)->toBe(1)
        ->and($state->completed)->toBe(0);

    if ($lazy) {
        if (!$entry instanceof OwnedThrowingConstructorTarget) {
            throw new RuntimeException('The lazy object must exist before its constructor runs.');
        }
        expect(new \ReflectionClass($class)->isUninitializedLazyObject($entry))->toBeTrue()
            ->and($container->get($class))->toBe($entry);
    } else {
        if (!$error instanceof ResolutionException) {
            throw new RuntimeException('Expected a failed service resolution.', previous: $error);
        }
        expect($entry)->toBeNull()
            ->and($error->serviceId)->toBe($class);
    }

    $state->fail = false;
    $recovered = $container->get($class);
    if (!$recovered instanceof OwnedThrowingConstructorTarget) {
        throw new RuntimeException('Expected the recovered constructor target.');
    }
    expect($recovered->value)->toBe('ready')
        ->and($state->attempts)->toBe(2)
        ->and($state->completed)->toBe(1)
        ->and($container->get($class))->toBe($recovered);
    if ($lazy) {
        expect($recovered)->toBe($entry);
    }
})->with([
    'eager' => [OwnedThrowingConstructorTarget::class, false],
    'lazy' => [LazyOwnedThrowingConstructorTarget::class, true],
]);

test('foreign delegator failures become DelegatorException with their cause preserved', function (): void {
    $cause = new ForeignDiFailure('delegator failure');
    $container = (new ContainerBuilder())
        ->addService('decorated', new \stdClass())
        ->addDelegator('decorated', static function () use ($cause): never {
            throw $cause;
        })
        ->build();

    $error = exceptionFrom(fn() => $container->get('decorated'));

    expect($error)->toBeInstanceOf(DelegatorException::class)
        ->and($error->getPrevious())->toBe($cause);
});

test('foreign external container failures are normalized to Componenta exceptions', function (): void {
    $container = (new ContainerBuilder())->build();
    $cause = new ForeignDiFailure('foreign container failure');
    $container->addContainer(new ForeignExternalContainer($cause));

    $error = exceptionFrom(fn() => $container->get('foreign'));

    expect($error)->toBeInstanceOf(ResolutionException::class)
        ->and($error->getPrevious())->toBeInstanceOf(ForeignDiFailure::class)
        ->and($error->getPrevious())->toBe($cause);
});

test('a selected external owner reports a retrieval failure if its get throws not found', function (): void {
    $container = (new ContainerBuilder())->build();
    $cause = new ForeignNotFoundFailure('foreign not found');
    $container->addContainer(new ForeignExternalContainer($cause));

    expect($container->has('foreign-missing'))->toBeTrue();
    $error = exceptionFrom(fn() => $container->get('foreign-missing'));
    if (!$error instanceof ResolutionException) {
        throw new RuntimeException('Expected a retrieval failure.');
    }

    expect($error->serviceId)->toBe('foreign-missing')
        ->and($error->getPrevious())->toBeInstanceOf(ForeignNotFoundFailure::class)
        ->and($error->getPrevious())->toBe($cause);
});

test('has and get preserve failures while checking external ownership', function (): void {
    $container = (new ContainerBuilder())->build();
    $cause = new ForeignDiFailure('foreign has failure');
    $container->addContainer(new ForeignExternalContainer(
        new ForeignDiFailure('foreign container failure'),
        $cause,
    ));

    foreach ([$container->has(...), $container->get(...)] as $lookup) {
        $error = exceptionFrom(fn() => $lookup('unstable'));
        expect($error)->toBeInstanceOf(ResolutionException::class)
            ->and($error->getPrevious())->toBeInstanceOf(ForeignDiFailure::class)
            ->and($error->getPrevious()?->getMessage())->toBe('foreign has failure')
            ->and($error->getPrevious())->toBe($cause);
    }
});

test('request validation failures are preserved as the cause of a parameter ResolutionException', function (): void {
    $rejection = (new Validator(['name' => new Required()]))->validate(['name' => '']);
    if ($rejection === true) {
        throw new RuntimeException('Expected the required rule to reject an empty name.');
    }

    $cause = new ValidationException($rejection, 'validation failure');
    $validator = $this->createMock(ValidatorInterface::class);
    $validator->expects($this->once())->method('validate')->willThrowException($cause);
    $container = (new ContainerBuilder())
        ->addService(ValidationProviderInterface::class, new ThrowingValidationProvider($validator))
        ->build();
    $request = (new ServerRequest('POST', '/'))->withParsedBody(['name' => 'Ada']);

    $error = exceptionFrom(fn() => $container->make(ValidationEnvelope::class, [
        ServerRequestInterface::class => $request,
    ]));
    if (!$error instanceof ResolutionException) {
        throw new RuntimeException('Expected a parameter ResolutionException.');
    }

    expect($error->parameter?->name)->toBe('dto')
        ->and($error->getPrevious())->toBe($cause);
});

test('extension factory failures are configuration failures with the original cause', function (): void {
    $cause = new ForeignDiFailure('extension factory failure');
    $builder = (new ContainerBuilder())
        ->addParameterResolver(static fn(ContainerInterface $_container): never => throw $cause, 2100);

    $error = exceptionFrom(fn() => $builder->build());

    expect($error)->toBeInstanceOf(InvalidConfigurationException::class)
        ->and($error->getPrevious())->toBe($cause);
});

test('container factory reclassifies runtime DI extension failures as configuration failures', function (): void {
    $cause = new ResolutionException('extension resolution failure');
    $builder = (new ContainerBuilder())->addParameterResolver(
        static function (ContainerInterface $_container) use ($cause): object {
            throw $cause;
        },
        2200,
    );

    $error = exceptionFrom(fn() => $builder->build());

    expect($error)->toBeInstanceOf(InvalidConfigurationException::class)
        ->and($error->getPrevious())->toBe($cause);
});

test('attribute composition failures are a specialized configuration failure', function (): void {
    expect(new AttributeCompositionException('incompatible attributes'))
        ->toBeInstanceOf(InvalidConfigurationException::class);
});
