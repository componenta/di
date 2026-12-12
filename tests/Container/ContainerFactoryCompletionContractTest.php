<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Container\ContainerFactoryCompletionContract;

use Componenta\DI\Exception\InvalidConfigurationException;
use Componenta\DI\Tests\Support\ContainerBuilder;

use function Componenta\DI\Tests\Support\runPhpFixture;

test('container construction rejects an empty deferred factory before a lookup is attempted', function (): void {
    expect(fn() => (new ContainerBuilder())->addFactory('product', '')->build())
        ->toThrow(InvalidConfigurationException::class);
});

test('factory completion reports cold collaborator failure before returning a container and permits retry', function (): void {
    $root = dirname(__DIR__, 2);
    $result = runPhpFixture(
        $root . '/tests/Fixtures/ContainerFactoryCompletion.php',
        $root . '/vendor/autoload.php',
        $root . '/src',
    );

    expect($result['code'])->toBe(0, $result['stdout'] . $result['stderr'])
        ->and($result['stderr'])->toBe('')
        ->and(json_decode($result['stdout'], true, flags: JSON_THROW_ON_ERROR))->toBe([
            'failed_before_return' => true,
            'original_failure_preserved' => true,
            'retry_has_own_core' => true,
            'retry_has_same_config' => true,
        ]);
});
