<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Runtime\BaseValueRetirementContract;

use Closure;
use Componenta\DI\ConfigKey;
use Componenta\DI\Container;
use Componenta\DI\Definition\Definition;
use Componenta\DI\Exception\ConcurrentResolutionException;
use Componenta\DI\Exception\DelegatorException;
use Componenta\DI\Exception\MutationRetirementException;
use Componenta\DI\Exception\NotFoundException;
use Componenta\DI\Exception\ResolutionException;
use Componenta\DI\Tests\Support\ForeignNotFoundException;
use Fiber;
use LogicException;
use PHPUnit\Framework\Assert;

use function Componenta\DI\Tests\Support\container;

final class Source
{
    public static ?Closure $retire = null;

    public function __construct(public readonly string $label) {}

    public function __destruct()
    {
        if ($this->label === 'old' && self::$retire !== null) {
            (self::$retire)();
        }
    }
}

test('a retired base value sees every invalidated alias when decorations do not retain the source', function (bool $definition): void {
    $di = container([
        ConfigKey::SERVICES => ['source' => new Source('old')],
        ConfigKey::ALIASES => ['a' => 'source', 'b' => 'source'],
        ConfigKey::DELEGATORS => [
            'a' => [static fn(Source $source): string => $source->label . ':a'],
            'b' => [static fn(Source $source): string => $source->label . ':b'],
        ],
    ]);
    expect([$di->get('a'), $di->get('b')])->toBe(['old:a', 'old:b']);

    $observed = [];
    $cause = new LogicException('Retired base value reentered the container.');
    Source::$retire = static function () use ($di, &$observed, $cause): never {
        $observed = [$di->get('a'), $di->get('b')];
        throw $cause;
    };
    $failure = null;
    try {
        $di->set('source', $definition
            ? Definition::factory(static fn(): Source => new Source('new'))
            : new Source('new'));
    } catch (MutationRetirementException $error) {
        $failure = $error;
    } finally {
        Source::$retire = null;
    }

    expect($failure)->toBeInstanceOf(MutationRetirementException::class);
    if (!$failure instanceof MutationRetirementException) {
        throw new LogicException('Expected the committed mutation to report its retirement failure.');
    }
    expect($failure->id)->toBe('source')
        ->and($failure->causes)->toBe([$cause])
        ->and($failure->getPrevious())->toBe($cause)
        ->and($observed)->toBe(['new:a', 'new:b'])
        ->and([$di->get('a'), $di->get('b')])->toBe($observed);
})->with(['raw shared replacement' => false, 'definition replacement' => true]);

test('a destructor failure during a failed delegation cannot report the requested alias as missing', function (): void {
    $di = container();
    $di->set('source', new Source('old'));
    $di->alias('product', 'source');
    $replacement = new Source('new');
    $failure = DelegatorException::forEntry('product', new LogicException('Delegation failed.'));
    $di->delegator('product', static function (Source $source) use ($di, $replacement, $failure): Source {
        if ($source->label === 'old') {
            $di->set('source', $replacement);
            throw $failure;
        }
        return $source;
    });

    $cleanup = NotFoundException::forService('dependency');
    Source::$retire = static fn(): never => throw $cleanup;
    try {
        $di->get('product');
        Assert::fail('Both failures must reach the caller.');
    } catch (ResolutionException $error) {
        expect($error->serviceId)->toBe('product')
            ->and($error->getPrevious())->toBe($cleanup)
            ->and($cleanup->getPrevious())->toBe($failure);
    } finally {
        Source::$retire = null;
    }

    expect($di->has('product'))->toBeTrue()
        ->and($di->get('product'))->toBe($replacement)
        ->and($di->get('source'))->toBe($replacement);
});

test('a foreign missing dependency while releasing an intermediate value identifies the requested product', function (): void {
    $di = container();
    $di->set('product', 'base');
    $di->set('source', new Source('old'));
    $di->delegator('product', static fn(): mixed => $di->get('source'));
    $replacement = new Source('new');
    $di->delegator('product', static function (Source $source) use ($di, $replacement): Source {
        if ($source !== $replacement) {
            $di->set('source', $replacement);
        }
        return $replacement;
    });

    assertMissingCleanupDependency($di, $replacement);
});

test('a foreign missing dependency during factory cleanup identifies the requested alias', function (): void {
    $di = container();
    $di->set('source', new Source('old'));
    $di->alias('product', 'factory');
    $replacement = new Source('new');
    $di->set('factory', Definition::factory(static function () use ($di, $replacement): Source {
        $source = $di->get('source');
        if ($source !== $replacement) {
            $di->set('source', $replacement);
            unset($source);
        }
        return $replacement;
    }));

    assertMissingCleanupDependency($di, $replacement);
});

function assertMissingCleanupDependency(Container $di, Source $replacement): void
{
    $cause = new ForeignNotFoundException('Missing cleanup dependency.');
    Source::$retire = static fn(): never => throw $cause;
    try {
        $di->get('product');
        Assert::fail('The failed cleanup must reach the caller.');
    } catch (ResolutionException $error) {
        expect($error->serviceId)->toBe('product')
            ->and($error->getPrevious())->toBe($cause);
    } finally {
        Source::$retire = null;
    }

    expect($di->get('product'))->toBe($replacement);
}

test('a factory can report its own resolution failure with a missing PSR dependency as context', function (): void {
    $di = container();
    $di->alias('product', 'factory');
    $cause = new ForeignNotFoundException('Missing dependency.');
    $failure = new ResolutionException('Application failure.', serviceId: 'factory', previous: $cause);
    $di->set('factory', Definition::factory(static fn(): never => throw $failure));

    try {
        $di->get('product');
        Assert::fail('Expected the application error.');
    } catch (ResolutionException $error) {
        expect($error)->toBe($failure)
            ->and($error->getPrevious())->toBe($cause);
    }
});

test('a later lookup preserves a failure retained from make even when the factory id is reused', function (): void {
    $di = container();
    $cause = new ForeignNotFoundException('Missing dependency.');
    $di->set('factory', Definition::factory(static fn(): never => throw $cause));
    try {
        $di->make('factory');
        Assert::fail('Expected the factory failure.');
    } catch (ResolutionException $failure) {
        expect($failure->getPrevious())->toBe($cause);
    }

    $di->alias('product', 'factory');
    $di->set('factory', Definition::factory(static fn(): never => throw $failure));
    for ($attempt = 0; $attempt < 2; ++$attempt) {
        try {
            $di->get('product');
            Assert::fail('Expected the retained failure.');
        } catch (ResolutionException $error) {
            expect($error)->toBe($failure);
        }
    }
});

function assertSuspendedResultRejected(Container $di, Source $result, Source $replacement): void
{
    $owner = new Fiber(static fn(): string => $result->label);
    Source::$retire = static fn() => $owner->start();
    try {
        expect(fn() => $di->get('product'))->toThrow(ConcurrentResolutionException::class);
    } finally {
        Source::$retire = null;
        if ($owner->isSuspended()) {
            $owner->resume();
        }
    }

    expect($owner->getReturn())->toBe('ready')
        ->and($di->get('product'))->toBe($replacement);
}

test('a replaced source cannot start initialization and expose the unfinished delegator result', function (): void {
    $di = container();
    $di->set('product', new Source('old'));
    $replacement = $di->makeLazy(Source::class, static function (Source $source): void {
        Fiber::suspend();
        $source->__construct('ready');
    });
    $di->delegator('product', static function (Source $source) use ($di, $replacement): Source {
        if ($source !== $replacement) {
            $di->set('product', $replacement);
        }
        return $replacement;
    });

    assertSuspendedResultRejected($di, $replacement, $replacement);
});

test('a replaced factory cannot expose a proxy that started initializing as its captures were released', function (): void {
    $di = container();
    $proxy = $di->makeProxy(Source::class, static function (): Source {
        Fiber::suspend();
        return new Source('ready');
    });
    $replacement = new Source('new');
    $capture = new Source('old');
    $di->alias('product', $capture->label);
    $di->set('product', Definition::factory(static function () use ($di, $capture, $replacement, $proxy): Source {
        $di->set($capture->label, Definition::factory(static fn(): Source => $replacement));
        return $proxy;
    }));
    unset($capture);

    assertSuspendedResultRejected($di, $proxy, $replacement);
});
