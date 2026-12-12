<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Container\EntryCachePublicationContract;

use Componenta\DI\ConfigKey;
use Componenta\DI\Definition\Definition;
use Fiber;
use LogicException;
use stdClass;
use WeakReference;

use function Componenta\DI\Tests\Support\container;

final readonly class Value
{
    public function __construct(public string $label) {}
}

test('a suspended source cannot republish its base after a new definition is installed', function (bool $replaceRaw): void {
    $di = container([
        ConfigKey::FACTORIES => [
            'source' => static function (): Value {
                Fiber::suspend('old factory selected');
                return new Value('old');
            },
        ],
        ConfigKey::ALIASES => ['first' => 'source', 'second' => 'source'],
    ]);
    $fiber = new Fiber(static fn(): mixed => $di->get('first'));

    expect($fiber->start())->toBe('old factory selected');
    $di->set('source', Definition::factory(static fn(): Value => new Value('new')));
    if ($replaceRaw) {
        $di->set('source', new Value('raw'));
    }
    $fiber->resume();
    $current = $di->get('second');

    expect($fiber->getReturn())->toEqual(new Value('old'))
        ->and($current)->toEqual(new Value($replaceRaw ? 'raw' : 'new'))
        ->and($di->get('first'))->toBe($current)
        ->and($di->get('source'))->toBe($current)
        ->and($di->make('source'))->toEqual(new Value('new'));
})->with(['definition only' => false, 'definition then shared override' => true]);

test('a suspended factory can return its result after aliasing without retaining it in an unreachable base', function (): void {
    $replacement = new Value('replacement');
    $di = container([
        ConfigKey::FACTORIES => [
            'source' => static function (): Value {
                Fiber::suspend('source selected');
                return new Value('original');
            },
        ],
        ConfigKey::SERVICES => ['replacement' => $replacement],
    ]);
    $fiber = new Fiber(static fn(): mixed => $di->get('source'));
    expect($fiber->start())->toBe('source selected');

    $di->alias('source', 'replacement');
    $fiber->resume();
    $old = $fiber->getReturn();
    if (!$old instanceof Value) {
        throw new LogicException('Expected the original in-flight value.');
    }
    $reference = WeakReference::create($old);
    expect($old->label)->toBe('original');
    unset($fiber, $old);

    expect($di->get('source'))->toBe($replacement)
        ->and($reference->get())->toBeNull();
});

test('a null decorated value is shared until its source is replaced', function (): void {
    $calls = 0;
    $original = new stdClass();
    $replacement = new stdClass();
    $observed = [];
    $di = container([
        ConfigKey::SERVICES => ['source' => $original],
        ConfigKey::ALIASES => ['alias' => 'source'],
        ConfigKey::DELEGATORS => [
            'alias' => [static function (object $source) use (&$calls, &$observed): null {
                ++$calls;
                $observed[] = $source;
                return null;
            }],
        ],
    ]);

    expect($di->get('alias'))->toBeNull()
        ->and($di->get('alias'))->toBeNull()
        ->and($calls)->toBe(1)
        ->and($observed)->toBe([$original]);

    $di->set('source', $replacement);

    expect($di->get('alias'))->toBeNull()
        ->and($di->get('alias'))->toBeNull()
        ->and($calls)->toBe(2)
        ->and($observed)->toBe([$original, $replacement]);
});
