<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Definition\ClassDefinitionRequestParity;

use Componenta\DI\Attribute\Header;
use Componenta\DI\Attribute\MapRequestPayload;
use Componenta\DI\Definition\ClassDefinition;
use Componenta\DI\Definition\Definition;
use Componenta\DI\Exception\RequestParameterSourceConflictException;
use Componenta\DI\Tests\Support\ContainerBuilder;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\ServerRequestInterface;

interface MappedClassDefinitionContract {}

final readonly class VariadicCommand implements MappedClassDefinitionContract
{
    /** @var array<array-key,string> */
    public array $extra;

    public function __construct(public string $name = 'guest', string ...$extra)
    {
        $this->extra = $extra;
    }
}

test('a mapped class definition forwards named variadic fields without the current request', function (): void {
    $di = (new ContainerBuilder())
        ->addDefinition(MappedClassDefinitionContract::class, ClassDefinition::create(VariadicCommand::class))
        ->build();
    $request = new ServerRequest('POST', '/');
    $read = static fn(#[MapRequestPayload] MappedClassDefinitionContract $input) => $input;

    $empty = $di->call($read, [ServerRequestInterface::class => $request]);
    $fields = $di->call($read, [ServerRequestInterface::class => $request->withParsedBody(['name' => 'Ada', 'city' => 'Lviv'])]);

    expect($empty)->toEqual(new VariadicCommand())
        ->and($fields)->toEqual(new VariadicCommand('Ada', city: 'Lviv'));
});

test('a mapped variadic field named after the request interface overrides a configured reference', function (): void {
    $definition = ClassDefinition::create(VariadicCommand::class)->constructor([
        ServerRequestInterface::class => Definition::reference('unused'),
    ]);
    $di = (new ContainerBuilder())
        ->addDefinition(MappedClassDefinitionContract::class, $definition)
        ->addFactory('unused', static fn(): never => throw new \LogicException('The request overrides this reference.'))
        ->build();
    $request = (new ServerRequest('POST', '/'))->withParsedBody(['report' => 'current', 'city' => 'Lviv']);
    $input = $di->call(
        static fn(#[MapRequestPayload(map: ['report' => ServerRequestInterface::class])] MappedClassDefinitionContract $data) => $data,
        [ServerRequestInterface::class => $request],
    );

    Assert::assertInstanceOf(VariadicCommand::class, $input);
    expect($input->extra)->toBe([ServerRequestInterface::class => 'current', 'city' => 'Lviv']);
});

final readonly class MappedClassDefinitionCommand implements MappedClassDefinitionContract
{
    public function __construct(
        public string $value = 'configured-value',
        #[Header('X-Token')]
        public string $token = 'configured-token',
    ) {}
}

final readonly class MappedClassDefinitionEnvelope
{
    public function __construct(
        #[MapRequestPayload]
        public MappedClassDefinitionContract $command,
    ) {}
}

function mappedClassDefinition(): ClassDefinition
{
    return ClassDefinition::create(MappedClassDefinitionCommand::class)->constructor([
        'token' => 'configured-token',
    ]);
}

function mappedClassDefinitionBuilder(): ContainerBuilder
{
    return (new ContainerBuilder())
        ->addDefinition(MappedClassDefinitionContract::class, mappedClassDefinition());
}

test('ClassDefinition rejects a mapped field with an explicit source on the implementation', function (): void {
    $request = (new ServerRequest('POST', '/'))
        ->withHeader('X-Token', 'trusted-token')
        ->withParsedBody([
            'value' => 'payload-value',
            'token' => 'payload-token',
        ]);

    expect(fn() => mappedClassDefinitionBuilder()->build()->make(
        MappedClassDefinitionEnvelope::class,
        [ServerRequestInterface::class => $request],
    ))->toThrow(RequestParameterSourceConflictException::class, 'token');
});

test('ClassDefinition maps other fields without activating constructor attributes', function (): void {
    $request = (new ServerRequest('POST', '/'))
        ->withHeader('X-Token', 'trusted-token')
        ->withParsedBody(['value' => 'payload-value']);
    $envelope = mappedClassDefinitionBuilder()->build()->make(
        MappedClassDefinitionEnvelope::class,
        [ServerRequestInterface::class => $request],
    );
    Assert::assertInstanceOf(MappedClassDefinitionEnvelope::class, $envelope);
    if (!$envelope->command instanceof MappedClassDefinitionCommand) {
        throw new \LogicException('Expected the explicitly configured command.');
    }
    expect($envelope->command->value)->toBe('payload-value')
        ->and($envelope->command->token)->toBe('configured-token');
});

test('ordinary programmatic ClassDefinition overrides are not treated as mapped input', function (): void {
    $container = mappedClassDefinitionBuilder()->build();
    $request = (new ServerRequest('POST', '/'))->withParsedBody(['value' => 'mapped']);
    $mapped = $container->make(MappedClassDefinitionEnvelope::class, [ServerRequestInterface::class => $request]);
    Assert::assertInstanceOf(MappedClassDefinitionEnvelope::class, $mapped);
    Assert::assertInstanceOf(MappedClassDefinitionCommand::class, $mapped->command);
    expect($mapped->command->value)->toBe('mapped')
        ->and($mapped->command->token)->toBe('configured-token');

    $command = $container->make(
        MappedClassDefinitionContract::class,
        [
            'value' => 'programmatic-value',
            'token' => 'programmatic-token',
        ],
    );
    if (!$command instanceof MappedClassDefinitionCommand) {
        throw new \LogicException('The class definition contract resolved to an unexpected type.');
    }

    expect($command)->not->toBe($mapped->command)
        ->and($command->value)->toBe('programmatic-value')
        ->and($command->token)->toBe('programmatic-token');
});
