<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Request\RequestValidationFailureContract;

use Componenta\DI\Attribute\MapQueryString;
use Componenta\DI\ConfigKey;
use Componenta\DI\Exception\ResolutionException;
use Componenta\Validation\Exception\ValidationException;
use Componenta\Validation\Provider\ValidationProviderInterface;
use Componenta\Validation\Rule\Required;
use Componenta\Validation\Validator;
use Componenta\Validation\ValidatorInterface;
use LogicException;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\ServerRequestInterface;

use function Componenta\DI\Tests\Support\container;

final class ValidatedInput
{
    public static int $constructed = 0;

    public function __construct(public string $name)
    {
        ++self::$constructed;
    }
}

test('failed HTTP validation prevents DTO construction and preserves the validation exception', function (): void {
    ValidatedInput::$constructed = 0;
    $validation = new class () implements ValidationProviderInterface {
        public ?ValidatorInterface $override = null;

        public function provide(string $entryId): ?ValidatorInterface
        {
            return $entryId === ValidatedInput::class
                ? $this->override ?? new Validator(['name' => new Required()])
                : null;
        }
    };
    $container = container([ConfigKey::SERVICES => [ValidationProviderInterface::class => $validation]]);
    $request = (new ServerRequest('GET', '/'))->withQueryParams(['name' => '']);
    $handler = static fn(#[MapQueryString] ValidatedInput $input): ValidatedInput => $input;
    $failure = null;

    try {
        try {
            $container->call($handler, [ServerRequestInterface::class => $request]);
        } catch (ResolutionException $exception) {
            $failure = $exception;
        }

        expect($failure)->toBeInstanceOf(ResolutionException::class);
        if (!$failure instanceof ResolutionException) {
            throw new LogicException('Expected request validation to fail.');
        }
        $cause = $failure->getPrevious();
        Assert::assertInstanceOf(ValidationException::class, $cause);
        expect(ValidatedInput::$constructed)->toBe(0);

        // A cached failure from the first request must not satisfy this assertion.
        $errors = (new Validator(['name' => new Required()]))->validate(['name' => '']);
        Assert::assertNotTrue($errors);
        $rejectionCause = new ValidationException($errors);
        $rejecting = $this->createStub(ValidatorInterface::class);
        $rejecting->method('validate')->willThrowException($rejectionCause);
        $validation->override = $rejecting;
        try {
            $container->call($handler, [ServerRequestInterface::class => $request]);
            Assert::fail('Expected the validator rejection to propagate.');
        } catch (ResolutionException $rejection) {
            expect($rejection->getPrevious())->toBe($rejectionCause)
                ->and(ValidatedInput::$constructed)->toBe(0);
        } finally {
            $validation->override = null;
        }

        $result = $container->call($handler, [
            ServerRequestInterface::class => $request->withQueryParams(['name' => 'accepted']),
        ]);
        expect($result)->toBeInstanceOf(ValidatedInput::class);
        if (!$result instanceof ValidatedInput) {
            throw new LogicException('Expected a validated DTO.');
        }
        expect($result->name)->toBe('accepted')
            ->and(ValidatedInput::$constructed)->toBe(1);
    } finally {
        ValidatedInput::$constructed = 0;
    }
});

test('request mapping to an array skips DTO validation and preserves the input', function (bool $allowsDto): void {
    $validation = new class () implements ValidationProviderInterface {
        /** @var list<string> */
        public array $queried = [];

        public function provide(string $entryId): ValidatorInterface
        {
            $this->queried[] = $entryId;
            return new Validator(['name' => new Required()]);
        }
    };
    $container = container([ConfigKey::SERVICES => [ValidationProviderInterface::class => $validation]]);
    $request = (new ServerRequest('GET', '/'))->withQueryParams(['name' => '']);
    $handler = $allowsDto
        ? static fn(#[MapQueryString] array|ValidatedInput $input): array|ValidatedInput => $input
        : static fn(#[MapQueryString] array $input): array => $input;

    expect($container->call($handler, [ServerRequestInterface::class => $request]))->toBe(['name' => ''])
        ->and($validation->queried)->toBe([]);
})->with(['array' => false, 'array in a union' => true]);
