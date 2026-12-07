<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Tooling\MutationWorkerAttributionContract;

use Componenta\DI\Tests\Support\MutationFallback;
use Componenta\DI\Tests\Support\MutationWorkerCheck;
use Pest\Mutate\Event\Events\Test\Outcome\Uncovered;
use Pest\Mutate\Mutation;
use Pest\Mutate\MutationTest;
use Pest\Mutate\Repositories\ConfigurationRepository;
use Pest\Mutate\Repositories\TelemetryRepository;
use Pest\Mutate\Support\StreamWrapper;
use Pest\Support\Container;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\SplFileInfo;

test('identical replacements track each worker startup, completion and exit separately', function (string $route): void {
    $active = getenv('PEST_MUTATION_TESTING') !== false;
    if ($active) {
        StreamWrapper::disable();
    }
    $key = MutationWorkerCheck::ENVIRONMENT_KEY;
    $parentDirectory = getenv($key);
    $container = Container::getInstance();
    $previousTelemetry = $container->get(TelemetryRepository::class);
    $telemetry = new TelemetryRepository();
    $telemetry->initialTestSuiteDuration(0.0);
    $container->add(TelemetryRepository::class, $telemetry);
    $directory = sys_get_temp_dir() . '/di-mutation-attribution-' . bin2hex(random_bytes(8));
    $filesystem = new Filesystem();
    $filesystem->mkdir($directory);
    try {
        $filesystem->dumpFile($directory . '/source.php', '<?php return "catalog";');
        $replacement = $directory . '/replacement.php';
        $filesystem->dumpFile($replacement, '<?php return "catalog label";');
        $source = realpath($directory . '/source.php');
        if ($source === false) {
            throw new RuntimeException('Cannot locate the worker fixture source.');
        }
        $actions = ['early', 'complete', 'late-failure'];
        $tests = array_map(
            static fn(string $id): MutationTest => new MutationTest(new Mutation(
                new SplFileInfo($source, '', 'source.php'),
                $id,
                'fixture',
                1,
                1,
                '',
                $replacement,
            )),
            $actions,
        );
        $fixture = $directory . '/worker.php';
        $filesystem->dumpFile($fixture, <<<'PHP'
            <?php

            require $argv[1];
            if ($argv[2] === 'early') {
                exit(1);
            }
            $source = getenv('PEST_MUTATION_TESTING');
            \Pest\Mutate\Support\StreamWrapper::start($source, getenv('PEST_MUTATION_FILE'));
            register_shutdown_function(static fn() => \Pest\Mutate\Support\StreamWrapper::disable());
            \Componenta\DI\Tests\Support\MutationWorkerCheck::acknowledgeStartup();
            $label = require $source;
            if ($label !== 'catalog label') {
                throw new \LogicException('Expected the substituted catalog fixture.');
            }
            \Componenta\DI\Tests\Support\MutationWorkerCheck::acknowledgeCompletion(1, 1);
            if ($argv[2] === 'late-failure') {
                register_shutdown_function(static fn() => throw new \LogicException('Catalog fixture cleanup.'));
            }
            exit(1);
            PHP);
        $command = [PHP_BINARY, $fixture, dirname(__DIR__, 2) . '/vendor/autoload.php'];
        $workers = new MutationWorkerCheck($directory . '/workers');
        $workers->start();
        $configuration = new ConfigurationRepository();
        $configuration->cliConfiguration->fromArguments(['--path=' . $source]);
        $coverage = [$source => [1 => ['P\\Tests\\Fixture::__pest_evaluable_catalog']]];

        foreach ($tests as $index => $test) {
            $arguments = [...$command, $actions[$index]];
            if ($route === 'fallback') {
                $fallback = new MutationFallback($arguments, $directory, workers: $workers);
                $fallback->notify(new Uncovered($test));
                continue;
            }

            $processId = $route === 'parallel' ? $index + 1 : null;
            expect($test->start($coverage, $configuration->mergedConfiguration(), $arguments, $processId))->toBeTrue();
            if ($route === 'serial') {
                while (!$test->hasFinished()) {
                    usleep(1000);
                }
            }
        }
        if ($route === 'parallel') {
            foreach ($tests as $test) {
                while (!$test->hasFinished()) {
                    usleep(1000);
                }
            }
        }

        $early = $workers->consumeOutcome($tests[0]);
        $complete = $workers->consumeOutcome($tests[1]);
        $late = $workers->consumeOutcome($tests[2]);
        expect($early)->toBe(['reason' => 'startup_record_missing', 'exit_code' => 1, 'signal' => null])
            ->and($complete)->toBeNull()
            ->and($late)->toHaveKey('reason', 'completion_exit_mismatch')
            ->toHaveKey('exit_code', 255)
            ->toHaveKey('kernel_completion', ['tests_run' => 1, 'exit_code' => 1]);
        if ($route !== 'fallback') {
            expect($late)->toHaveKey('php_fatal.class', 'LogicException');
        }
    } finally {
        $container->add(TelemetryRepository::class, $previousTelemetry);
        if ($parentDirectory === false) {
            putenv($key);
            unset($_SERVER[$key], $_ENV[$key]);
        } else {
            putenv($key . '=' . $parentDirectory);
            $_SERVER[$key] = $_ENV[$key] = $parentDirectory;
        }
        $filesystem->remove($directory);
        if ($active) {
            StreamWrapper::enable();
        }
    }
})->with(['parallel', 'serial', 'fallback']);
