<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Runtime\InFlightMutationContract;

use Componenta\DI\ConfigKey;
use Componenta\DI\Definition\Definition;
use Componenta\DI\Exception\ResolutionException;
use Fiber;
use LogicException;
use PHPUnit\Framework\Assert;

use function Componenta\DI\Tests\Support\container;

it('preserves a replacement made while the previous shared factory is suspended', function (): void {
    $container = container([
        ConfigKey::FACTORIES => [
            'service' => static function (): string {
                Fiber::suspend();
                return 'old';
            },
        ],
    ]);
    $fiber = new Fiber(static fn(): mixed => $container->get('service'));
    $fiber->start();
    $container->set('service', 'new');
    $fiber->resume();

    expect($fiber->getReturn())->toBe('old')
        ->and($container->get('service'))->toBe('new');
});

it('preserves alias retargeting without discarding the unchanged source instance', function (): void {
    $calls = 0;
    $container = container([
        ConfigKey::FACTORIES => [
            'old' => static function () use (&$calls): object {
                ++$calls;
                Fiber::suspend();
                return new \stdClass();
            },
        ],
    ]);
    $replacement = new \stdClass();
    $container->set('new', $replacement);
    $container->alias('service', 'old');
    $fiber = new Fiber(static fn(): mixed => $container->get('service'));
    $fiber->start();
    $container->alias('service', 'new');
    $fiber->resume();

    expect($container->get('service'))->toBe($replacement)
        ->and($container->get('old'))->toBe($fiber->getReturn())
        ->and($calls)->toBe(1);
});

it('preserves a replacement registered by its own delegator', function (): void {
    $container = container();
    $container->set('service', 'old');
    $container->delegator('service', static function (string $value) use ($container): string {
        if ($value === 'old') {
            $container->set('service', 'new');
        }
        return $value . ':decorated';
    });

    expect($container->get('service'))->toBe('old:decorated')
        ->and($container->get('service'))->toBe('new:decorated');
});

it('keeps shared instances when a factory mutates an unrelated registration', function (): void {
    $calls = 0;
    $container = container([
        ConfigKey::FACTORIES => [
            'service' => static function (\Componenta\Config\ContainerValue $container) use (&$calls): object {
                ++$calls;
                $container->service(\Componenta\DI\Container::class)->set('unrelated', 'value');
                return new \stdClass();
            },
        ],
    ]);

    expect($container->get('service'))->toBe($container->get('service'))
        ->and($container->get('unrelated'))->toBe('value')
        ->and($calls)->toBe(1);
});

it('does not restore a deferred delegator invalidated while its factory is suspended', function (): void {
    $container = container([
        ConfigKey::FACTORIES => [
            'decorator' => static function (): \Closure {
                Fiber::suspend();
                return static fn(string $value): string => $value . ':old';
            },
        ],
    ]);
    $container->set('service', 'base');
    $container->delegator('service', 'decorator');
    $fiber = new Fiber(static fn(): mixed => $container->get('service'));
    $fiber->start();
    $container->set('decorator', static fn(string $value): string => $value . ':new');
    $fiber->resume();

    expect($fiber->getReturn())->toBe('base:old')
        ->and($container->get('service'))->toBe('base:new');
});

it('recovers from a failed decorator factory without losing the source or a concurrent replacement', function (bool $replace): void {
    $failure = new LogicException('Decorator unavailable.');
    $container = container();
    $container->alias('active', 'decorator');
    $container->set('source', Definition::factory(static fn(): object => new \stdClass()));
    $container->alias('product', 'source');
    $container->delegator('product', 'active');
    $source = $container->get('source');
    $retry = false;
    $container->set('decorator', Definition::factory(static function () use (&$retry, $failure): \Closure {
        if (!$retry) {
            $retry = true;
            Fiber::suspend('creating decorator');
            throw $failure;
        }
        return static fn(object $entry): object => (object) ['source' => $entry, 'label' => 'retry'];
    }));

    $read = new Fiber(static fn(): mixed => $container->get('product'));
    expect($read->start())->toBe('creating decorator');
    if ($replace) {
        $container->set('active', static fn(object $entry): object => (object) ['source' => $entry, 'label' => 'replacement']);
    }
    try {
        $read->resume();
        Assert::fail('The failed factory must report its original error.');
    } catch (ResolutionException $error) {
        expect($error->serviceId)->toBe('decorator')->and($error->getPrevious())->toBe($failure);
    }

    $product = $container->get('product');
    Assert::assertInstanceOf(\stdClass::class, $product);
    expect($product->source)->toBe($source)
        ->and($product->label)->toBe($replace ? 'replacement' : 'retry')
        ->and($container->get('product'))->toBe($product)
        ->and($container->get('source'))->toBe($source);
})->with(['retry the factory' => false, 'replace via alias' => true]);
