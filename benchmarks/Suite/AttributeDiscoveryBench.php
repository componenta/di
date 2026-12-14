<?php

declare(strict_types=1);

namespace Componenta\DI\Benchmarks\Suite;

use Componenta\DI\Container;
use PhpBench\Attributes as Bench;

#[Bench\Iterations(7)]
#[Bench\Revs(100)]
#[Bench\Warmup(10)]
final class AttributeDiscoveryBench
{
    private Container $container;
    private Handler $handler;
    private mixed $result;

    public function providePending(): iterable
    {
        foreach ([0 => null, 1 => OnePending::class, 8 => EightPending::class, 32 => ThirtyTwoPending::class] as $size => $fixture) {
            foreach ([false, true] as $targeted) {
                yield ($targeted ? 'targeted-' : 'default-') . $size => compact('fixture', 'targeted', 'size');
            }
        }
    }

    public function prepare(array $params): void
    {
        $this->container = Fixtures::container([], $params['targeted']);
        if ($params['fixture'] !== null) {
            $this->container->make($params['fixture']);
        }
        $this->handler = new Handler();
    }

    #[Bench\ParamProviders('providePending')]
    #[Bench\BeforeMethods('prepare')]
    #[Bench\AfterMethods('verifyMake')]
    public function benchMake(array $params): void
    {
        $this->result = $this->container->make(Leaf::class);
    }

    #[Bench\ParamProviders('providePending')]
    #[Bench\BeforeMethods('prepare')]
    #[Bench\AfterMethods('verifyCall')]
    public function benchCall(array $params): void
    {
        $this->result = $this->container->call($this->handler, ['number' => 7]);
    }

    public function verifyMake(array $params): void
    {
        Fixtures::check($this->result instanceof Leaf, 'Unexpected make() result.');
        $this->verifyLoads($params, $this->benchMake(...), 24);
    }

    public function verifyCall(array $params): void
    {
        Fixtures::check($this->result === 7, 'Unexpected call() result.');
        $this->verifyLoads($params, $this->benchCall(...), 20);
    }

    // Replay one warm operation outside the timer so the loader does not affect the measurement.
    private function verifyLoads(array $params, callable $operation, int $perName): void
    {
        $loads = [];
        $counter = static function (string $name) use (&$loads): void {
            if (str_starts_with($name, __NAMESPACE__ . '\\Pending')) {
                $loads[$name] = ($loads[$name] ?? 0) + 1;
            }
        };
        spl_autoload_register($counter, true, true);
        try {
            $operation($params);
        } finally {
            spl_autoload_unregister($counter);
        }

        $expected = $params['targeted'] ? 0 : $params['size'];
        Fixtures::check(count($loads) === $expected, 'Unexpected number of pending attributes.');
        foreach ($loads as $name => $count) {
            Fixtures::check($count === $perName, 'Unexpected number of autoload attempts for ' . $name);
        }
    }
}
