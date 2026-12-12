<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Parameter\ExplicitArgumentValidationContract;

use Componenta\DI\Definition\ClassDefinition;
use Componenta\DI\Definition\Definition;
use Componenta\DI\Exception\InvalidConfigurationException;
use Componenta\DI\Tests\Support\ContainerBuilder;

final class Client
{
    public string $label = 'untouched';
    public function __construct(public int $timeout = 30) {}
    public function configure(string $label = 'default'): void
    {
        $this->label = $label;
    }
}
final class NoConstructor {}

test('ClassDefinition rejects unused configured arguments', function (
    string $class,
    array $params,
    bool $configure,
    string $unknown,
): void {
    /** @var class-string $class */
    $definition = ClassDefinition::create($class);
    $definition = $configure ? $definition->call('configure', $params) : $definition->constructor($params);

    $di = (new ContainerBuilder())->addDefinition('client', $definition)->build();
    $target = match (true) {
        $class === NoConstructor::class => 'a class without a constructor',
        $configure => Client::class . '::configure()',
        default => Client::class . '::__construct()',
    };
    try {
        $di->get('client');
        \PHPUnit\Framework\Assert::fail('Expected an unused configured argument to be rejected.');
    } catch (InvalidConfigurationException $failure) {
        expect($failure->getMessage())->toBe('Unknown ClassDefinition arguments for ' . $target . ': ' . $unknown . '.');
    }
})->with([
    'constructor typo' => [Client::class, ['timout' => 5], false, 'timout'],
    'constructor extra position' => [Client::class, [0 => 5, 1 => 10], false, '1'],
    'method typo' => [Client::class, ['lable' => 'explicit'], true, 'lable'],
    'method extra position' => [Client::class, [0 => 'explicit', 1 => 'extra'], true, '1'],
    'no constructor' => [NoConstructor::class, ['unused' => 5], false, 'unused'],
]);

test('ClassDefinition permits unused runtime arguments and skips overridden configured references', function (): void {
    $definition = ClassDefinition::create(Client::class)
        ->constructor(['timeout' => Definition::reference('missing'), 0 => Definition::reference('also.missing')])
        ->call('configure', ['label' => 'configured']);
    $di = (new ContainerBuilder())->addDefinition('client', $definition)->build();

    $entry = $di->make('client', ['timeout' => 5, 'unrelated' => 'context']);
    expect($entry)->toBeInstanceOf(Client::class);
    if (!$entry instanceof Client) {
        throw new \LogicException('Expected a client.');
    }
    expect([$entry->timeout, $entry->label])->toBe([5, 'configured']);
});
