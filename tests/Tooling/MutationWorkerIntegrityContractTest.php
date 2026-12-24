<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Tooling\MutationWorkerIntegrityContract;

use Componenta\DI\Tests\Support\MutationArtifactCache;
use Componenta\DI\Tests\Support\MutationReport;
use Componenta\DI\Tests\Support\MutationWorkerCheck;
use Pest\Mutate\Event\Events\TestSuite\FinishMutationSuite;
use Pest\Mutate\Mutation;
use Pest\Mutate\MutationSuite;
use Pest\Mutate\Repositories\ConfigurationRepository;
use Pest\Mutate\Repositories\TelemetryRepository;
use Pest\Mutate\Support\MutationTestResult;
use Pest\Mutate\Support\StreamWrapper;
use Pest\Support\Container;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Process\Process;

test('mutation generation rebuilds stale artifacts while retaining prior scores', function (): void {
    $active = getenv('PEST_MUTATION_TESTING') !== false;
    if ($active) {
        StreamWrapper::disable();
    }
    $directory = sys_get_temp_dir() . '/di-mutation-artifacts-' . bin2hex(random_bytes(8));
    mkdir($directory);
    try {
        $contents = '<?php return 42;';
        $replacement = $directory . '/' . hash('xxh3', $contents);
        file_put_contents($replacement, $contents);
        $file = new SplFileInfo(__FILE__, '', basename(__FILE__));
        $cache = new MutationArtifactCache($directory . '/cache');
        $cache->set('previous-run-result', ['mutation' => 'tested']);
        $cache->set('generated-mutation', [new Mutation($file, 'mutation', 'fixture', 1, 1, '', $replacement)]);
        expect($cache->has('generated-mutation'))->toBeTrue();

        unlink($replacement);
        expect($cache->has('generated-mutation'))->toBeFalse()
            ->and($cache->get('generated-mutation'))->toBeNull()
            ->and($cache->get('previous-run-result'))->toBe(['mutation' => 'tested']);

        file_put_contents($replacement, '<?php return 41;');
        $cache->set('generated-mutation', [new Mutation($file, 'mutation', 'fixture', 1, 1, '', $replacement)]);
        expect($cache->has('generated-mutation'))->toBeFalse()
            ->and($cache->get('previous-run-result'))->toBe(['mutation' => 'tested']);

        file_put_contents($replacement, $contents);
        $regenerated = new Mutation($file, 'regenerated', 'fixture', 1, 1, '', $replacement);
        $cache->set('generated-mutation', [$regenerated]);
        expect($cache->has('generated-mutation'))->toBeTrue()
            ->and($cache->get('previous-run-result'))->toBe(['mutation' => 'tested']);

        $restored = $cache->get('generated-mutation');
        Assert::assertIsArray($restored);
        Assert::assertCount(1, $restored);
        $mutation = $restored[0] ?? null;
        Assert::assertInstanceOf(Mutation::class, $mutation);
        expect($mutation->id)->toBe($regenerated->id)
            ->and($mutation->file->getRealPath())->toBe($file->getRealPath())
            ->and($mutation->mutator)->toBe($regenerated->mutator)
            ->and($mutation->startLine)->toBe($regenerated->startLine)
            ->and($mutation->endLine)->toBe($regenerated->endLine)
            ->and($mutation->diff)->toBe($regenerated->diff)
            ->and($mutation->modifiedSourcePath)->toBe($replacement)
            ->and($mutation->modifiedSource())->toBe($contents);
    } finally {
        new Filesystem()->remove($directory);
        if ($active) {
            StreamWrapper::enable();
        }
    }
});

test('the mutation gate requires an installed substitution and a valid worker outcome', function (
    bool $throwsAfterSubstitution,
    bool $emptySuite,
    string $diagnostic,
): void {
    $active = getenv('PEST_MUTATION_TESTING') !== false;
    $key = MutationWorkerCheck::ENVIRONMENT_KEY;
    $parentDirectory = getenv($key);
    if ($active) {
        StreamWrapper::disable();
    }
    $directory = sys_get_temp_dir() . '/di-mutation-startup-' . bin2hex(random_bytes(8));
    mkdir($directory);
    try {
        $root = dirname(__DIR__, 2);
        $source = realpath($root . '/src/Internal/functions.php');
        if ($source === false) {
            throw new RuntimeException('Cannot locate the Composer function file.');
        }
        $replacement = $directory . '/replacement.php';
        if ($emptySuite) {
            $replacement = $source;
        } elseif ($throwsAfterSubstitution) {
            file_put_contents($replacement, '<?php throw new RuntimeException("WORKER_REACHED_SUBSTITUTION");');
        }
        $mutation = new Mutation(new SplFileInfo($source, '', ''), 'startup', 'fixture', 1, 1, '', $replacement);
        $suite = new MutationSuite();
        $suite->repository->add($mutation);
        $test = array_values($suite->repository->all())[0]->tests()[0];
        $test->updateResult(MutationTestResult::Tested);

        $workers = new MutationWorkerCheck($directory . '/workers [current]');
        $workers->start();
        $command = [PHP_BINARY, '-d', 'opcache.enable_cli=0', $root . '/tests/mutate.php', 'tests/Container/TypedEntryContractTest.php', '--no-coverage', '--colors=never'];
        if ($emptySuite) {
            $command[] = '--filter=NoSuchDiMutationWorkerTest';
        }
        $process = new Process($command, $root, [
            'PEST_MUTATION_TESTING' => $source,
            'PEST_MUTATION_FILE' => $replacement,
        ]);
        $process->run();
        $workers->observeFallback($test, $process);
        expect($process->getExitCode())->toBeGreaterThan(0)
            ->and($process->getOutput() . $process->getErrorOutput())->toContain($diagnostic);

        $path = $directory . '/report.json';
        $reporter = new MutationReport($root, $path, workers: $workers);
        $event = new FinishMutationSuite($suite);
        expect(fn() => $reporter->notify($event))->toThrow(RuntimeException::class, 'worker startup');
        $report = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($report)) {
            throw new RuntimeException('Expected a mutation report object.');
        }
        $outcomes = $report['outcomes'] ?? null;
        $outcome = is_array($outcomes) ? ($outcomes[0] ?? null) : null;
        if (!is_array($outcome)) {
            throw new RuntimeException('Expected an outcome for the missing startup record.');
        }

        expect($report['complete'])->toBeFalse()
            ->and($report['pest_score'])->toBeNull()
            ->and($report['score_without_timeouts'])->toBeNull()
            ->and($outcome)->toHaveKey('replacement_sha256')
            ->and($outcome['replacement_sha256'])->toBe(
                is_file($replacement) ? hash_file('sha256', $replacement) : null,
            )
            ->and($report['worker_failures'] ?? [])->toBe(['startup'])
            ->and($report['worker_failure_details'] ?? [])->toBe([
                'startup' => [
                    'reason' => $throwsAfterSubstitution ? 'shutdown_record_missing' : 'startup_record_missing',
                    'exit_code' => $process->getExitCode(),
                    'signal' => null,
                ],
            ]);
    } finally {
        if ($parentDirectory === false) {
            putenv($key);
            unset($_SERVER[$key], $_ENV[$key]);
        } else {
            putenv($key . '=' . $parentDirectory);
            $_SERVER[$key] = $_ENV[$key] = $parentDirectory;
        }
        new Filesystem()->remove($directory);
        if ($active) {
            StreamWrapper::enable();
        }
    }
})->with([
    'error after substitution' => [true, false, 'WORKER_REACHED_SUBSTITUTION'],
    'missing override' => [false, false, 'Override file does not exist'],
    'empty selection' => [false, true, 'No tests found'],
]);

test('covered mutations require a valid worker termination', function (string $scenario, ?int $score, string $outcome): void {
    if (str_starts_with($scenario, 'signal') && (!function_exists('posix_kill') || !defined('SIGKILL'))) {
        Assert::markTestSkipped('Process signals require a POSIX worker.');
    }

    $active = getenv('PEST_MUTATION_TESTING') !== false;
    if ($active) {
        StreamWrapper::disable();
    }
    $key = MutationWorkerCheck::ENVIRONMENT_KEY;
    $parentDirectory = getenv($key);
    $container = Container::getInstance();
    $parentTelemetry = $container->get(TelemetryRepository::class);
    $telemetry = new TelemetryRepository();
    // Only the two deadline cases should race the five-second minimum on slow hosts.
    $telemetry->initialTestSuiteDuration(in_array($scenario, ['timeout', 'retry-timeout'], true) ? 0.0 : 20.0);
    $container->add(TelemetryRepository::class, $telemetry);
    $directory = sys_get_temp_dir() . '/di-mutation-primary-' . bin2hex(random_bytes(8));
    $filesystem = new Filesystem();
    $filesystem->mkdir($directory);
    try {
        $root = dirname(__DIR__, 2);
        $source = $directory . '/source.php';
        file_put_contents($source, '<?php return 42;');
        $source = realpath($source);
        if ($source === false) {
            throw new RuntimeException('Cannot locate the covered mutation fixture.');
        }
        $replacement = $directory . '/replacement.php';
        $changesValue = in_array($scenario, ['assertion', 'retry-assertion'], true);
        file_put_contents($replacement, $changesValue ? '<?php return 41;' : '<?php return 42;');
        $mutation = new Mutation(new SplFileInfo($source, '', ''), 'primary', 'fixture', 1, 1, '', $replacement);
        $suite = new MutationSuite();
        $suite->repository->add($mutation);
        $test = array_values($suite->repository->all())[0]->tests()[0];

        $fixture = $directory . '/MutationWorkerFixtureTest.php';
        file_put_contents($fixture, <<<'PHP'
            <?php

            use PHPUnit\Framework\TestCase;

            final class MutationWorkerFixtureTest extends TestCase
            {
                public function testReturnedValue(): void
                {
                    $source = getenv('PEST_MUTATION_TESTING');
                    self::assertIsString($source);
                    self::assertSame(42, require $source);
                }
            }
            PHP);

        $diagnostics = $directory . '/diagnostics';
        if ($scenario === 'retry-log-unavailable') {
            file_put_contents($diagnostics, 'This file prevents creation of the diagnostic directory.');
        }
        $workers = new MutationWorkerCheck($directory . '/workers', $diagnostics);
        $workers->start();
        $worker = <<<'PHP'
            require $argv[1];
            $scenario = $argv[2];
            fwrite(STDOUT, "worker-stdout:$scenario\n");
            fwrite(STDERR, "worker-stderr:$scenario\n");
            if ($scenario === 'no-startup-record') {
                exit(2);
            }
            if ($scenario === 'no-shutdown-record') {
                register_shutdown_function(static fn() => exit(1));
            }
            $source = getenv('PEST_MUTATION_TESTING');
            \Pest\Mutate\Support\StreamWrapper::start($source, getenv('PEST_MUTATION_FILE'));
            \Componenta\DI\Tests\Support\MutationWorkerCheck::acknowledgeStartup();
            if (str_starts_with($scenario, 'retry-')) {
                $attempts = $argv[3] . '.attempts';
                $attempt = is_file($attempts) ? 'retry' : 'primary';
                if ($scenario === 'retry-pass') {
                    fwrite(STDOUT, "discarded-stdout-prefix\n" . str_repeat('o', 200000));
                    fwrite(STDERR, "discarded-stderr-prefix\n" . str_repeat('e', 200000));
                }
                fwrite(STDOUT, "\nworker-stdout:$attempt\n");
                fwrite(STDERR, "\nworker-stderr:$attempt\n");
                if (!is_file($attempts)) {
                    file_put_contents($attempts, '1');
                    exit(2);
                }
                file_put_contents($attempts, '2', FILE_APPEND);
            }
            if ($scenario === 'exit-after-startup') {
                exit(1);
            }
            match ($scenario) {
                'signal' => posix_kill(getmypid(), SIGKILL),
                'signal-on-shutdown' => register_shutdown_function(static fn() => posix_kill(getmypid(), SIGKILL)),
                'exit-on-shutdown' => register_shutdown_function(static fn() => exit(1)),
                'fatal-on-shutdown' => register_shutdown_function(static fn() => throw new \RuntimeException('Unhandled shutdown fixture')),
                'timeout', 'retry-timeout' => sleep(10),
                default => null,
            };
            $testExitCode = new \PHPUnit\TextUI\Application()->run([
                'phpunit',
                '--no-configuration',
                '--no-coverage',
                \Componenta\DI\Tests\Support\MutationRuntime::historyOption(false),
                $argv[3],
            ]);
            \Pest\Mutate\Support\StreamWrapper::disable();
            \Componenta\DI\Tests\Support\MutationWorkerCheck::acknowledgeCompletion(
                \PHPUnit\TestRunner\TestResult\Facade::result()->numberOfTestsRun(),
                $testExitCode,
            );
            exit($testExitCode);
            PHP;
        $configuration = new ConfigurationRepository();
        $configuration->cliConfiguration->fromArguments(['--path=' . $source]);
        expect($test->start(
            [$source => [1 => ['P\\Tests\\Fixture::__pest_evaluable_sample']]],
            $configuration->mergedConfiguration(),
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-r', $worker, '--', $root . '/tests/bootstrap.php', $scenario, $fixture],
        ))->toBeTrue();
        while (!$test->hasFinished()) {
            usleep(1000);
        }
        expect(glob($directory . '/workers/*'))->toHaveCount($scenario === 'no-startup-record' ? 0 : 1);

        $path = $directory . '/report.json';
        $reporter = new MutationReport($directory, $path, workers: $workers);
        $event = new FinishMutationSuite($suite);
        if ($score === null) {
            expect(fn() => $reporter->notify($event))->toThrow(RuntimeException::class, 'worker startup');
        } else {
            $reporter->notify($event);
        }
        $report = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($report)) {
            throw new RuntimeException('Expected a mutation report object.');
        }
        expect($report['complete'])->toBe($score !== null)
            ->and($report['pest_score'])->toBe($score)
            ->and($report)->toHaveKey('worker_diagnostics_directory', 'diagnostics')
            ->and($report)->toHaveKey('outcomes.0.file', 'source.php')
            ->and($report)->toHaveKey('outcomes.0.result', $outcome)
            ->and($report['worker_failures'] ?? [])->toBe($score === null ? ['primary'] : []);
        if (str_starts_with($scenario, 'retry-')) {
            expect(file_get_contents($fixture . '.attempts'))->toBe('12')
                ->and($report)->toHaveKey('outcomes.0.worker_retry.primary_result', 'tested')
                ->toHaveKey('outcomes.0.worker_retry.primary_failure.reason', 'shutdown_record_missing');
            if ($scenario === 'retry-timeout') {
                expect($report)->toHaveKey('outcomes.0.worker_retry.failure.reason', 'retry_timeout')
                    ->toHaveKey('score_without_timeouts', null);
            } else {
                expect($report)->toHaveKey('outcomes.0.worker_retry.kernel_completion', [
                    'tests_run' => 1,
                    'exit_code' => $changesValue ? 1 : 0,
                ])->toHaveKey('score_without_timeouts', $score);
            }
        } elseif ($scenario === 'timeout') {
            expect($report)->not->toHaveKey('outcomes.0.worker_retry');
        } elseif ($scenario === 'exit-after-startup') {
            expect($report)->toHaveKey('outcomes.0.worker_retry.failure.reason', 'shutdown_record_missing');
        }
        $primaryLog = $diagnostics . '/primary.primary.log';
        $retryLog = $diagnostics . '/primary.retry.log';
        $requiresDiagnostics = $score === null || str_starts_with($scenario, 'retry-');
        $hasDiagnosticOutput = $requiresDiagnostics && $scenario !== 'retry-log-unavailable';
        expect(is_file($primaryLog))->toBe($hasDiagnosticOutput);
        if ($hasDiagnosticOutput) {
            $primaryOutput = (string) file_get_contents($primaryLog);
            expect($primaryOutput)->toContain('exit=', 'stdout', 'stderr');
            if ($scenario === 'retry-pass') {
                expect($primaryOutput)->toContain('worker-stdout:primary', 'worker-stderr:primary');
                expect($primaryOutput)->not->toContain('worker-stdout:retry', 'discarded-stdout-prefix', 'discarded-stderr-prefix')
                    ->and(strlen($primaryOutput))->toBeLessThan(150000);
            } else {
                expect($primaryOutput)->toContain("worker-stdout:$scenario", "worker-stderr:$scenario");
            }
            $outcomes = $report['outcomes'] ?? null;
            Assert::assertIsArray($outcomes);
            $outcome = $outcomes[0] ?? null;
            Assert::assertIsArray($outcome);
            $wasRetried = isset($outcome['worker_retry']);
            expect(is_file($retryLog))->toBe($wasRetried);
            if ($wasRetried) {
                $retryOutput = (string) file_get_contents($retryLog);
                expect($retryOutput)->toContain('exit=', 'stdout', 'stderr');
                if ($scenario === 'retry-pass') {
                    expect($retryOutput)->toContain('worker-stdout:retry', 'worker-stderr:retry');
                    expect($retryOutput)->not->toContain('worker-stdout:primary', 'discarded-stdout-prefix', 'discarded-stderr-prefix')
                        ->and(strlen($retryOutput))->toBeLessThan(150000);
                } else {
                    expect($retryOutput)->toContain("worker-stdout:$scenario", "worker-stderr:$scenario");
                }
            }
            expect((string) file_get_contents($path))->not->toContain('worker-stdout:', 'worker-stderr:');
        }
        $failureDetails = $report['worker_failure_details'] ?? [];
        $details = is_array($failureDetails) ? ($failureDetails['primary'] ?? null) : null;
        if ($scenario === 'fatal-on-shutdown') {
            expect($details)->toHaveKey('reason', 'completion_exit_mismatch')
                ->toHaveKey('exit_code', 255)
                ->toHaveKey('kernel_completion', ['tests_run' => 1, 'exit_code' => 0])
                ->toHaveKey('php_fatal.file', 'Command line code')
                ->toHaveKey('php_fatal.line');
            expect((string) file_get_contents($path))->not->toContain('Unhandled shutdown fixture');
        } elseif (str_starts_with($scenario, 'signal')) {
            expect($details)->toHaveKey('reason', 'process_signaled')->toHaveKey('signal', SIGKILL);
            if ($scenario === 'signal-on-shutdown') {
                expect($details)->toHaveKey('kernel_completion', ['tests_run' => 1, 'exit_code' => 0]);
            } else {
                expect($details)->not->toHaveKey('kernel_completion');
            }
        } else {
            expect($details)->toBe(match ($scenario) {
                'no-startup-record' => ['reason' => 'startup_record_missing', 'exit_code' => 2, 'signal' => null],
                'exit-after-startup' => ['reason' => 'shutdown_record_missing', 'exit_code' => 1, 'signal' => null],
                'retry-timeout' => ['reason' => 'shutdown_record_missing', 'exit_code' => 2, 'signal' => null],
                'no-shutdown-record' => [
                    'reason' => 'shutdown_record_missing', 'exit_code' => 1, 'signal' => null,
                    'kernel_completion' => ['tests_run' => 1, 'exit_code' => 0],
                ],
                'exit-on-shutdown' => [
                    'reason' => 'completion_exit_mismatch', 'exit_code' => 1, 'signal' => null,
                    'kernel_completion' => ['tests_run' => 1, 'exit_code' => 0],
                ],
                default => null,
            });
        }
    } finally {
        $container->add(TelemetryRepository::class, $parentTelemetry);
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
})->with([
    'unchanged fixture' => ['pass', 0, 'untested'],
    'assertion failure' => ['assertion', 100, 'tested'],
    'exit before startup confirmation' => ['no-startup-record', null, 'worker_failure'],
    'exit after startup, before running a test' => ['exit-after-startup', null, 'worker_failure'],
    'shutdown without confirmation' => ['no-shutdown-record', null, 'worker_failure'],
    'exit changed after a passing test' => ['exit-on-shutdown', null, 'worker_failure'],
    'fatal error after test completion' => ['fatal-on-shutdown', null, 'worker_failure'],
    'signal during fixture' => ['signal', null, 'worker_failure'],
    'signal during shutdown' => ['signal-on-shutdown', null, 'worker_failure'],
    'timeout' => ['timeout', 100, 'timeout'],
    'retry confirms a failing test' => ['retry-assertion', 100, 'tested'],
    'retry confirms a surviving mutation' => ['retry-pass', 0, 'untested'],
    'retry survives unavailable diagnostic storage' => ['retry-log-unavailable', 0, 'untested'],
    'retry reaches its deadline' => ['retry-timeout', null, 'worker_failure'],
]);
