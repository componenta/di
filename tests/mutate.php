<?php

declare(strict_types=1);

use Componenta\DI\Tests\Support\MutationRuntime;
use Componenta\DI\Tests\Support\MutationWorkerCheck;
use Pest\Contracts\Plugins\HandlesArguments;
use Pest\Kernel;
use Pest\Mutate\Support\StreamWrapper;
use Pest\Panic;
use Pest\Plugins\Cache;
use Pest\Support\Container;
use Pest\TestSuite;
use PHPUnit\TestRunner\TestResult\Facade as TestResultFacade;
use SebastianBergmann\Invoker\Invoker;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;

$packageDirectory = dirname(__DIR__);
$initialArguments = $_SERVER['argv'] ?? [];
if (getenv('PEST_MUTATION_TESTING') === false
    && is_array($initialArguments)
    && in_array('--mutate', $initialArguments, true)
) {
    // A failed bootstrap must not leave a previous run looking like the current report.
    $report = $packageDirectory . '/.phpunit.cache/mutation-report.json';
    if (is_file($report) && !unlink($report)) {
        throw new RuntimeException('Cannot remove the previous mutation report.');
    }
}

if (filter_var(ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOL)) {
    throw new RuntimeException('Mutation testing requires opcache.enable_cli=0; use composer test-mutation.');
}

$vendorDirectory = is_file($packageDirectory . '/vendor/autoload.php')
    ? $packageDirectory . '/vendor'
    : dirname($packageDirectory) . '/var-export/vendor';

if (!is_file($vendorDirectory . '/autoload.php')) {
    throw new RuntimeException('Install DI development dependencies before running mutation tests.');
}

// Composer must leave this file to PHPUnit bootstrap, after Pest enables mutation substitution.
$functions = realpath($packageDirectory . '/src/Internal/functions.php');
/** @var array<string, string> $autoloadFiles */
$autoloadFiles = require $vendorDirectory . '/composer/autoload_files.php';
$loadedFiles = $GLOBALS['__composer_autoload_files'] ?? [];
if (!is_array($loadedFiles)) {
    throw new RuntimeException('Unexpected Composer autoload state.');
}
foreach ($autoloadFiles as $identifier => $file) {
    if (realpath($file) === $functions) {
        $loadedFiles[$identifier] = true;
    }
}

$GLOBALS['__composer_autoload_files'] = $loadedFiles;
$_SERVER['COLLISION_PRINTER'] = 'DefaultPrinter';
require $vendorDirectory . '/autoload.php';
$GLOBALS['_composer_bin_dir'] = $vendorDirectory . '/bin';

/** @var list<string> $arguments */
$arguments = $_SERVER['argv'];
foreach ($arguments as $index => $argument) {
    if ($argument === '--processes' && isset($arguments[$index + 1]) && !str_starts_with($arguments[$index + 1], '-')) {
        $arguments[$index] .= '=' . $arguments[$index + 1];
        unset($arguments[$index + 1]);
    }
}
$_SERVER['argv'] = array_values($arguments);

// Mutation children receive a literal quoted filter and may inherit --processes from Pest 4.
if (getenv('PEST_MUTATION_TESTING') !== false) {
    /** @var list<string> $arguments */
    $arguments = $_SERVER['argv'];
    $arguments = array_values(array_filter(
        $arguments,
        static fn(string $argument): bool => $argument !== '--processes' && !str_starts_with($argument, '--processes='),
    ));
    foreach ($arguments as &$argument) {
        if (str_starts_with($argument, '--filter="') && str_ends_with($argument, '"')) {
            $argument = '--filter=' . substr($argument, 10, -1);
        }
    }
    unset($argument);
    if ((new Invoker())->canInvokeWithTimeout() && !in_array('--enforce-time-limit', $arguments, true)) {
        // Report a stalled scenario before Pest's deadline for the whole worker.
        array_push($arguments, '--enforce-time-limit', '--default-time-limit=20', '--stop-on-risky');
    }
    $_SERVER['argv'] = $arguments;

    // Keep Pest's cache directory, but never let a worker update the coordinator's history.
    require_once __DIR__ . '/Support/MutationRuntime.php';
    Container::getInstance()->add(Cache::class, new class () implements HandlesArguments {
        public function handleArguments(array $arguments): array
        {
            $arguments = array_diff(new Cache()->handleArguments($arguments), [
                '--cache-result', '--do-not-cache-result',
                '--record-test-run-history', '--do-not-record-test-run-history',
            ]);
            $arguments[] = MutationRuntime::historyOption(false);

            return array_values($arguments);
        }
    });

    // Restore native file operations for shutdown callbacks on Windows.
    register_shutdown_function(static function (): void {
        if (class_exists(StreamWrapper::class, false)) {
            StreamWrapper::disable();
        }
    });
}

/** @var list<string> $arguments */
$arguments = $_SERVER['argv'];
define('COMPONENTA_DI_MUTATION_ARGUMENTS', $arguments);

// Only mutation processes run in parallel; the initial coverage suite uses this bootstrap.
$_SERVER['argv'] = array_values(array_filter(
    $arguments,
    static fn(string $argument): bool => $argument !== '--parallel' && $argument !== '--processes' && !str_starts_with($argument, '--processes='),
));
if (in_array('--compact', $arguments, true)) {
    $_SERVER['COLLISION_PRINTER_COMPACT'] = 'true';
    $arguments = array_values(array_filter($arguments, static fn(string $argument): bool => $argument !== '--compact'));
}

$input = new ArgvInput($arguments);
$output = new ConsoleOutput(ConsoleOutput::VERBOSITY_NORMAL, $input->getParameterOption('--colors', 'always') !== 'never');

try {
    $kernel = Kernel::boot(TestSuite::getInstance($packageDirectory, 'tests'), $input, $output);
    require_once __DIR__ . '/Support/MutationCoverage.php';
    if (in_array('--mutate', $arguments, true)) {
        /** @var \Pest\Mutate\Repositories\ConfigurationRepository $configuration */
        $configuration = \Pest\Support\Container::getInstance()->get(\Pest\Mutate\Repositories\ConfigurationRepository::class);
        $configuration->cliConfiguration->fromArguments($arguments);
        $arguments = array_values(array_filter(
            $arguments,
            static fn(string $argument): bool => $argument !== '--processes' && !str_starts_with($argument, '--processes='),
        ));
    }
    $status = $kernel->handle($arguments, $arguments);
    if (class_exists(MutationWorkerCheck::class, false)) {
        MutationWorkerCheck::acknowledgeCompletion(TestResultFacade::result()->numberOfTestsRun(), $status);
    }
    exit($status);
} catch (Throwable $error) {
    Panic::with($error);
}
