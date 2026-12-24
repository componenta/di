<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Runtime\RuntimeMutationRecoveryContract;

use Componenta\DI\Container;
use Componenta\DI\Definition\Definition;
use Componenta\DI\Exception\CircularDependencyException;
use Componenta\DI\Exception\InvalidConfigurationException;
use Fiber;
use LogicException;
use Psr\Container\ContainerInterface;

use function Componenta\DI\Tests\Support\container;

final class ExternalEntries implements ContainerInterface
{
    /** @param array<string, string> $entries */
    public function __construct(private readonly array $entries) {}

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->entries);
    }

    public function get(string $id): string
    {
        return $this->entries[$id] ?? throw new LogicException('Unexpected external lookup.');
    }
}

test('replacing a warmed value with a definition invalidates canonical and alias results', function (): void {
    $container = container();
    $container->alias('alias', 'entry');
    $container->set('entry', 'original');
    expect($container->get('entry'))->toBe('original')
        ->and($container->get('alias'))->toBe('original');

    $calls = 0;
    $container->set('alias', Definition::factory(static function () use (&$calls): object {
        ++$calls;
        return new \stdClass();
    }));

    $result = $container->get('entry');
    expect($result)->toBeInstanceOf(\stdClass::class)
        ->and($container->get('alias'))->toBe($result)
        ->and($container->get('entry'))->toBe($result)
        ->and($calls)->toBe(1);
});

test('adding external containers preserves earlier providers and first-owner precedence', function (): void {
    $container = container();
    $first = new ExternalEntries(['first' => 'one', 'shared' => 'earlier']);
    $second = new ExternalEntries(['second' => 'two', 'shared' => 'later']);
    $container->addContainer($first);
    $container->addContainer($second);
    expect($container->get('shared'))->toBe('earlier');

    $container->addContainer($first);

    expect($container->get('first'))->toBe('one')
        ->and($container->get('second'))->toBe('two')
        ->and($container->get('shared'))->toBe('earlier')
        ->and($container->has('first'))->toBeTrue()
        ->and($container->has('second'))->toBeTrue();
});

test('a service cycle inside a Fiber reports the complete chain and permits recovery', function (bool $fresh, bool $completedLeaf): void {
    $container = container();
    $attempts = 0;
    $leaf = new \stdClass();
    $resolvedLeaf = null;
    $container->set('leaf', Definition::factory(static fn(): object => $leaf));
    $read = static fn(): mixed => $fresh ? $container->make('first') : $container->get('first');
    $container->set('first', Definition::factory(static function () use ($container, $fresh, $completedLeaf, &$attempts, &$resolvedLeaf): mixed {
        if (++$attempts > 3) {
            throw new LogicException('The cycle was not detected.');
        }
        if ($completedLeaf) {
            $resolvedLeaf = $fresh ? $container->make('leaf') : $container->get('leaf');
        }
        return $fresh ? $container->make('second') : $container->get('second');
    }));
    $container->set('second', Definition::factory(static fn(): mixed => $read()));
    $fiber = new Fiber(static function () use ($read): CircularDependencyException {
        try {
            $read();
        } catch (CircularDependencyException $exception) {
            return $exception;
        }
        throw new LogicException('The cycle unexpectedly resolved.');
    });

    $fiber->start();
    $exception = $fiber->getReturn();
    if (!$exception instanceof CircularDependencyException) {
        throw new LogicException('Expected a circular dependency diagnostic.');
    }
    expect($exception->chain)->toBe(['first', 'second', 'first'])
        ->and($resolvedLeaf)->toBe($completedLeaf ? $leaf : null);

    $replacement = new \stdClass();
    $container->set('second', Definition::factory(static fn(): object => $replacement));
    $recovery = new Fiber(static fn(): mixed => $read());
    $recovery->start();
    expect($recovery->getReturn())->toBe($replacement);
})->with(['shared' => false, 'fresh' => true])
    ->with(['direct cycle' => false, 'after a completed nested resolution' => true]);

test('a mixed shared and fresh cycle reports every active service and releases the chain', function (bool $delegated): void {
    $container = container();
    $make = static fn(): object => $container->make('middle');
    if ($delegated) {
        $container->set('first', new \stdClass());
        $container->delegator('first', $make);
    } else {
        $container->set('first', Definition::factory($make));
    }
    $container->set('middle', Definition::factory(static fn(): mixed => $container->get('first')));
    try {
        $container->get('first');
        throw new LogicException('Expected a cycle through the fresh service.');
    } catch (CircularDependencyException $error) {
        expect($error->chain)->toBe(['first', 'middle', 'first']);
    }

    $replacement = new \stdClass();
    $container->set('middle', Definition::factory(static fn(): object => $replacement));
    expect($container->get('first'))->toBe($replacement);
})->with(['factory' => false, 'delegator' => true]);

test('a cycle crossing an external provider reports the local creation and the provider in order', function (bool $fresh): void {
    $di = container();
    $external = container();
    $external->set('external', Definition::factory(static fn(): object => $di->make('middle')));
    $di->addContainer($external);
    $di->set('middle', Definition::factory(static fn(): mixed => $di->get('external')));
    try {
        $fresh ? $di->make('middle') : $di->get('external');
        throw new LogicException('Expected an external cycle.');
    } catch (CircularDependencyException $error) {
        expect($error->chain)->toBe($fresh ? ['middle', 'external', 'middle'] : ['external', 'middle', 'external']);
    }

    $replacement = new \stdClass();
    $di->set('middle', Definition::factory(static fn(): object => $replacement));
    expect($di->get('external'))->toBe($replacement);
})->with(['local first' => true, 'external first' => false]);

test('external recursion is detected and the lookup guard is cleared after failure', function (): void {
    $container = container();
    $external = new class ($container) implements ContainerInterface {
        public bool $forward = true;
        public mixed $nestedValue = null;
        public int $nestedCalls = 0;
        private int $depth = 0;

        public function __construct(private readonly Container $parent) {}

        public function has(string $id): bool
        {
            return in_array($id, ['entry', 'independent'], true);
        }

        public function get(string $id): mixed
        {
            if ($id === 'independent') {
                ++$this->nestedCalls;
                return 'independent value';
            }
            $this->nestedValue = $this->parent->get('independent');
            if (!$this->forward) {
                return 'recovered';
            }
            if (++$this->depth > 3) {
                --$this->depth;
                throw new LogicException('External recursion was not detected.');
            }
            try {
                return $this->parent->get($id);
            } finally {
                --$this->depth;
            }
        }
    };
    $container->addContainer($external);

    try {
        $container->get('entry');
        throw new LogicException('Expected the external cycle to be rejected.');
    } catch (CircularDependencyException $error) {
        expect($error->chain)->toBe(['entry', 'entry']);
    }

    expect($external->nestedValue)->toBe('independent value')
        ->and($external->nestedCalls)->toBe(1);
    $external->forward = false;
    expect($container->get('entry'))->toBe('recovered')
        ->and($external->nestedValue)->toBe('independent value')
        ->and($external->nestedCalls)->toBe(2);
});

test('runtime registration rejects empty service ids', function (bool $delegator): void {
    $container = container();

    expect(static function () use ($container, $delegator): void {
        if ($delegator) {
            $container->delegator('', static fn(mixed $entry): mixed => $entry);
        } else {
            $container->set('', 'value');
        }
    })->toThrow(InvalidConfigurationException::class, 'empty DI id');
})->with(['value' => false, 'delegator' => true]);

test('empty alias endpoints are rejected without invalidating warmed entries and allow later recovery', function (bool $emptyAlias): void {
    $container = container();
    $source = new \stdClass();
    $replacement = new \stdClass();
    $container->set('source', $source);
    $container->set('replacement', $replacement);
    $container->alias('selected', 'source');
    $calls = 0;
    $container->delegator('selected', static function (object $entry) use (&$calls): object {
        ++$calls;
        return $entry;
    });
    expect($container->get('selected'))->toBe($source);

    expect(fn() => $container->alias($emptyAlias ? '' : 'selected', $emptyAlias ? 'source' : ''))
        ->toThrow(InvalidConfigurationException::class)
        ->and($container->get('selected'))->toBe($source)
        ->and($container->get('source'))->toBe($source)
        ->and($container->has(''))->toBeFalse()
        ->and($calls)->toBe(1);

    $container->alias('selected', 'replacement');

    expect($container->get('selected'))->toBe($replacement)
        ->and($container->get('selected'))->toBe($replacement)
        ->and($container->get('source'))->toBe($source)
        ->and($calls)->toBe(2);
})->with(['empty alias id' => true, 'empty target id' => false]);
