<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Request\RequestObjectHandler;

use Attribute;
use Componenta\DI\Attribute\Composition\AttributeDefinition;
use Componenta\DI\Attribute\Composition\Capability\AuthoritativeValueProvider;
use Componenta\DI\Attribute\Composition\Capability\InvocationOnlyValueProvider;
use Componenta\DI\Container;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\Resolver\Attribute\Handler\RequestObjectHandler;
use Componenta\DI\Resolver\Parameter\Request\ConstrainedRequestObjectSourceInterface;
use Componenta\DI\Resolver\Parameter\Request\RequestObjectSourceInterface;
use Componenta\DI\Tests\Support\ContainerBuilder;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ServerRequestInterface;
use stdClass;

#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class RequestTime implements RequestObjectSourceInterface
{
    public function objectType(): string
    {
        return DateTimeInterface::class;
    }
}

#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class ImmutableRequestTime implements ConstrainedRequestObjectSourceInterface
{
    public function objectType(): string
    {
        return DateTimeInterface::class;
    }

    public function requiredType(): string
    {
        return DateTimeImmutable::class;
    }
}

/** @param class-string<RequestObjectSourceInterface> $source */
function requestObjectContainer(string $source = RequestTime::class): Container
{
    return (new ContainerBuilder())
        ->addAttributeDefinition(new AttributeDefinition(
            $source,
            new RequestObjectHandler(),
            [AuthoritativeValueProvider::class, InvocationOnlyValueProvider::class],
        ))
        ->build();
}

test('a custom source reads the object under its base type on each invocation', function (): void {
    $container = requestObjectContainer();
    $read = static fn(#[RequestTime] DateTimeImmutable $time): DateTimeImmutable => $time;
    $first = new DateTimeImmutable('2026-01-01');
    $second = new DateTimeImmutable('2026-01-02');

    foreach ([$first, $second] as $expected) {
        $request = (new ServerRequest('GET', '/'))->withAttribute(DateTimeInterface::class, $expected);

        expect($container->call($read, [
            ServerRequestInterface::class => $request,
            'time' => new DateTimeImmutable('2000-01-01'),
        ]))->toBe($expected);
    }
});

test('a required request object must be present even when the caller supplied a value', function (): void {
    expect(fn() => requestObjectContainer()->call(
        static fn(#[RequestTime] DateTimeInterface $time): DateTimeInterface => $time,
        [ServerRequestInterface::class => new ServerRequest('GET', '/'), 'time' => new DateTimeImmutable()],
    ))->toThrow(ResolutionException::class, 'request attribute "DateTimeInterface" is required but unavailable');
});

test('a nullable target still requires the current request', function (): void {
    expect(fn() => requestObjectContainer()->call(
        static fn(#[RequestTime] ?DateTimeInterface $time): ?DateTimeInterface => $time,
    ))->toThrow(ResolutionException::class, 'PSR-7 request is required for #[' . RequestTime::class . ']');
});

test('a missing object resolves to null without falling back to supplied arguments or defaults', function (): void {
    $result = requestObjectContainer()->call(
        static fn(#[RequestTime] ?DateTimeInterface $time = new DateTimeImmutable()): ?DateTimeInterface => $time,
        [ServerRequestInterface::class => new ServerRequest('GET', '/'), 0 => new DateTimeImmutable()],
    );

    expect($result)->toBeNull();
});

test('a nullable broad parameter still requires the source object to implement its base type', function (): void {
    $request = (new ServerRequest('GET', '/'))->withAttribute(DateTimeInterface::class, new stdClass());

    expect(fn() => requestObjectContainer()->call(
        static fn(#[RequestTime] ?object $time): ?object => $time,
        [ServerRequestInterface::class => $request],
    ))->toThrow(
        ResolutionException::class,
        'request attribute "DateTimeInterface" must implement DateTimeInterface; got stdClass',
    );
});

test('an optional type constraint is checked before the declared parameter type', function (): void {
    $request = (new ServerRequest('GET', '/'))
        ->withAttribute(DateTimeInterface::class, new DateTime())
        ->withAttribute(DateTimeImmutable::class, new DateTimeImmutable());

    expect(fn() => requestObjectContainer(ImmutableRequestTime::class)->call(
        static fn(#[ImmutableRequestTime] DateTimeImmutable $time): DateTimeImmutable => $time,
        [ServerRequestInterface::class => $request],
    ))->toThrow(
        ResolutionException::class,
        'request attribute "DateTimeInterface" must be an instance of DateTimeImmutable; got DateTime',
    );
});

test('a valid source object must also satisfy the declared parameter type', function (): void {
    $request = (new ServerRequest('GET', '/'))->withAttribute(DateTimeInterface::class, new DateTime());

    expect(fn() => requestObjectContainer()->call(
        static fn(#[RequestTime] DateTimeImmutable $time): DateTimeImmutable => $time,
        [ServerRequestInterface::class => $request],
    ))->toThrow(
        ResolutionException::class,
        'resolved #[' . RequestTime::class . '] value of type DateTime does not satisfy declared parameter type',
    );
});
