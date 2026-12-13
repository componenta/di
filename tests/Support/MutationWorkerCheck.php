<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Support;

use Pest\Mutate\MutationTest;
use Pest\Mutate\Plugins\Mutate;
use Pest\Mutate\Support\MutationTestResult;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use WeakMap;

/**
 * Verifies installed replacements and the termination of mutation workers.
 *
 * @phpstan-type KernelCompletion array{tests_run:int,exit_code:int}
 * @phpstan-type WorkerFailure array{reason:string,exit_code:?int,signal:?int,php_fatal?:array{file:string,line:int,class?:string},kernel_completion?:KernelCompletion}
 */
final class MutationWorkerCheck
{
    public const string ENVIRONMENT_KEY = 'COMPONENTA_DI_MUTATION_WORKERS';

    private const string STARTUP_MESSAGE = 'DI mutation worker: ';

    private const string SHUTDOWN_SUFFIX = '.shutdown-';

    private const array TEST_EXIT_CODES = [0, 1, 2];

    private const int DIAGNOSTIC_STREAM_LIMIT = 65536;

    private static ?string $startupRecord = null;

    private static ?int $completedExitCode = null;

    /** @var WeakMap<MutationTest,array{?string,?int}> */
    private readonly WeakMap $fallbackWorkers;

    private readonly ReflectionProperty $primaryProcess;

    public function __construct(
        private readonly string $directory,
        private readonly ?string $reportDirectory = null,
    ) {
        // Pest's result cannot distinguish a test failure from a signal to its worker.
        // Fail at startup if this Pest adapter can no longer inspect that worker.
        $this->primaryProcess = new ReflectionProperty(MutationTest::class, 'process');
        $this->fallbackWorkers = new WeakMap();
    }

    public function start(): void
    {
        $filesystem = new Filesystem();
        $filesystem->mkdir($this->directory, 0700);
        if (!putenv(self::ENVIRONMENT_KEY . '=' . $this->directory)) {
            throw new RuntimeException('Cannot configure mutation worker verification.');
        }
        // Symfony Process uses the superglobals when inheriting the environment.
        $_SERVER[self::ENVIRONMENT_KEY] = $_ENV[self::ENVIRONMENT_KEY] = $this->directory;
        register_shutdown_function(fn() => $filesystem->remove($this->directory));
    }

    public static function acknowledgeStartup(): void
    {
        $directory = getenv(self::ENVIRONMENT_KEY);
        $source = getenv(Mutate::ENV_MUTATION_TESTING);
        if ($directory === false || $source === false) {
            return;
        }
        // A native fixture spawned by a worker is part of that worker's test.
        putenv(self::ENVIRONMENT_KEY);
        unset($_SERVER[self::ENVIRONMENT_KEY], $_ENV[self::ENVIRONMENT_KEY]);
        $override = getenv(Mutate::ENV_MUTATION_FILE);
        $hash = hash_file('xxh3', $source);
        if ($override === false || $hash === false || $hash !== hash_file('xxh3', $override)) {
            throw new RuntimeException('Mutation worker startup did not install the requested replacement.');
        }

        $nonce = bin2hex(random_bytes(16));
        $record = $directory . '/' . self::key($source, $override) . '.' . $nonce;
        $message = self::STARTUP_MESSAGE . $nonce . PHP_EOL;
        if (file_put_contents($record, '') === false || fwrite(STDERR, $message) !== strlen($message)) {
            throw new RuntimeException('Cannot record mutation worker startup.');
        }
        self::$startupRecord = $record;
        self::$completedExitCode = null;
        register_shutdown_function(static function () use ($record): void {
            $exitCode = self::$completedExitCode;
            if (self::$startupRecord === $record && $exitCode !== null
                && !rename($record, $record . self::SHUTDOWN_SUFFIX . $exitCode)
            ) {
                throw new RuntimeException('Cannot record mutation worker shutdown.');
            }
        });
    }

    public static function acknowledgeCompletion(int $testsRun, int $exitCode): void
    {
        if (self::$startupRecord === null) {
            return;
        }

        if ($testsRun > 0) {
            // A bootstrap error can reach PHP shutdown without completing any test.
            if (in_array($exitCode, self::TEST_EXIT_CODES, true)) {
                // Keep evidence that the kernel returned even if an earlier
                // shutdown handler prevents the completion rename.
                $completion = $testsRun . ':' . $exitCode;
                if (file_put_contents(self::$startupRecord, $completion) !== strlen($completion)) {
                    throw new RuntimeException('Cannot record the mutation worker test outcome.');
                }
                self::$completedExitCode = $exitCode;
            }
            return;
        }
        if (!unlink(self::$startupRecord)) {
            throw new RuntimeException('Cannot discard a mutation startup record without tests.');
        }
        self::$startupRecord = null;
    }

    public function observeFallback(MutationTest $test, Process $process): void
    {
        // Keep only the identity and status, allowing the fallback to release its output buffers.
        $this->fallbackWorkers[$test] = [self::startupNonce($process), $process->getExitCode()];
    }

    /** @return WorkerFailure|null */
    public function consumeOutcome(MutationTest $test): ?array
    {
        $process = $this->primaryProcess($test);
        $failure = $this->inspectOutcome($test, $test->result(), $process)[0];
        if ($failure !== null && $process !== null) {
            $this->report($test, $process, 'primary');
        }

        return $failure;
    }

    public function reportDirectory(): ?string
    {
        return $this->reportDirectory;
    }

    /** @return array{result:?MutationTestResult,failure:?WorkerFailure,kernel_completion:?KernelCompletion}|null */
    public function retryOutcome(MutationTest $test): ?array
    {
        $process = $this->primaryProcess($test);
        if ($process === null || !$process->isTerminated()) {
            return null;
        }

        // Symfony resets process state on clone and retains the command, filter,
        // replacement environment and deadline. Start after the other workers finish.
        $retry = clone $process;
        try {
            $retry->run();
        } catch (ProcessTimedOutException) {
            return ['result' => MutationTestResult::Timeout, 'failure' => self::failure('retry_timeout', null), 'kernel_completion' => null];
        } catch (ProcessSignaledException) {
            // Inspect the signal and the new worker's own evidence below.
        } catch (ExceptionInterface) {
            return ['result' => null, 'failure' => self::failure('retry_process_error', null), 'kernel_completion' => null];
        } finally {
            // Preserve a recovered attempt as well as a failed one. Its output
            // belongs in a bounded artifact, never in the score report.
            $this->report($test, $retry, 'retry');
        }

        $result = $retry->isSuccessful() ? MutationTestResult::Untested : MutationTestResult::Tested;
        [$failure, $completion] = $this->inspectOutcome($test, $result, $retry, requireCompletion: true);
        return ['result' => $result, 'failure' => $failure, 'kernel_completion' => $completion];
    }

    private function report(MutationTest $test, Process $process, string $attempt): void
    {
        if ($this->reportDirectory === null) {
            return;
        }

        $output = sprintf("exit=%s\nsignal=%s\n", $process->getExitCode() ?? 'unknown', $process->isTerminated() && $process->hasBeenSignaled() ? $process->getTermSignal() : 'none');
        if ($process->isStarted() && !$process->isOutputDisabled()) {
            foreach (['stdout' => $process->getOutput(), 'stderr' => $process->getErrorOutput()] as $stream => $contents) {
                $length = strlen($contents);
                $output .= sprintf("%s bytes=%d retained=%d\n", $stream, $length, min($length, self::DIAGNOSTIC_STREAM_LIMIT));
                $output .= substr($contents, -self::DIAGNOSTIC_STREAM_LIMIT) . PHP_EOL;
            }
        } else {
            $output .= "output unavailable\n";
        }

        try {
            new Filesystem()->dumpFile($this->reportDirectory . '/' . $test->getId() . '.' . $attempt . '.log', $output);
        } catch (IOExceptionInterface) {
            // Diagnostic storage must not replace the independently verified
            // worker outcome or prevent writing the score report.
            fwrite(STDERR, sprintf("Cannot save mutation worker diagnostics: %s (%s).\n", $test->getId(), $attempt));
        }
    }

    /** @return array{?WorkerFailure,?KernelCompletion} */
    private function inspectOutcome(
        MutationTest $test,
        MutationTestResult $result,
        ?Process $process,
        bool $requireCompletion = false,
    ): array {
        $timedOut = $result === MutationTestResult::Timeout;
        [$nonce, $exit] = $process === null
            ? ($this->fallbackWorkers[$test] ?? [null, null])
            : [self::startupNonce($process), $process->getExitCode()];

        $mutation = $test->mutation;
        $source = $mutation->file->getRealPath();
        $record = $source !== false && $nonce !== null
            ? $this->directory . '/' . self::key($source, $mutation->modifiedSourcePath) . '.' . $nonce
            : null;
        $completed = $record === null ? null : self::shutdownExitCode($record);
        $started = $record !== null && is_file($record);
        $evidence = $record !== null && $completed !== null
            ? $record . self::SHUTDOWN_SUFFIX . $completed
            : ($started ? $record : null);

        if (!$timedOut && $process?->hasBeenSignaled()) {
            return [self::failure('process_signaled', $exit, $process->getTermSignal(), $process, $evidence), null];
        }
        if ($source === false) {
            return [self::failure('source_unavailable', $timedOut ? null : $exit, process: $timedOut ? null : $process), null];
        }
        if ($timedOut && $evidence !== null) {
            return [null, null];
        }
        if ($completed !== null && $completed === $exit && ($completed === 0) === ($result === MutationTestResult::Untested)) {
            if (!$requireCompletion) {
                return [null, null];
            }
            $completion = $evidence === null ? null : self::kernelCompletion($evidence);
            if (($completion['exit_code'] ?? null) === $completed) {
                return [null, $completion];
            }
            return [self::failure('invalid_retry_completion', $exit, process: $process, record: $evidence), null];
        }

        return [self::failure(
            $completed !== null ? 'completion_exit_mismatch' : ($started ? 'shutdown_record_missing' : 'startup_record_missing'),
            $timedOut ? null : $exit,
            process: $timedOut ? null : $process,
            record: $evidence,
        ), null];
    }

    private function primaryProcess(MutationTest $test): ?Process
    {
        if (!$this->primaryProcess->isInitialized($test)) {
            return null;
        }
        $process = $this->primaryProcess->getValue($test);
        if (!$process instanceof Process) {
            throw new RuntimeException('Cannot inspect the primary mutation worker with this version of Pest.');
        }

        return $process;
    }

    private static function startupNonce(Process $process): ?string
    {
        if (!$process->isStarted() || $process->isOutputDisabled()) {
            return null;
        }
        $pattern = '~^' . preg_quote(self::STARTUP_MESSAGE, '~') . '([0-9a-f]{32})\r?$~m';
        return preg_match_all($pattern, $process->getErrorOutput(), $matches) === 1 ? $matches[1][0] : null;
    }

    private static function shutdownExitCode(string $record): ?int
    {
        foreach (self::TEST_EXIT_CODES as $exitCode) {
            if (is_file($record . self::SHUTDOWN_SUFFIX . $exitCode)) {
                return $exitCode;
            }
        }

        return null;
    }

    /** @return WorkerFailure */
    private static function failure(string $reason, ?int $exit, ?int $signal = null, ?Process $process = null, ?string $record = null): array
    {
        $failure = ['reason' => $reason, 'exit_code' => $exit, 'signal' => $signal];
        // Diagnostics belong to the failed process. Retain the PHP location,
        // without serializing exception text, stacks or worker output.
        $location = '~^(?:PHP )?Fatal error:\h+[^\r\n]*\h+in\h+(?:[^\r\n]*[/\\\\])?(?<file>[\w.-]+\.php|Command line code)(?::|\h+on line\h+)(?<line>[1-9]\d*)\r?$~m';
        if ($process !== null && !$process->isOutputDisabled()
            && (preg_match($location, $process->getErrorOutput(), $matches) === 1
                || preg_match($location, $process->getOutput(), $matches) === 1)
        ) {
            $failure['php_fatal'] = ['file' => $matches['file'], 'line' => (int) $matches['line']];
            $uncaught = '~^(?:PHP )?Fatal error:\h+Uncaught\h+([a-zA-Z_][a-zA-Z0-9_\\\\]{0,127}):~';
            if (preg_match($uncaught, $matches[0], $type) === 1) {
                $failure['php_fatal']['class'] = $type[1];
            }
        }
        $completion = $record === null ? null : self::kernelCompletion($record);
        if ($completion !== null) {
            $failure['kernel_completion'] = $completion;
        }

        return $failure;
    }

    /** @return KernelCompletion|null */
    private static function kernelCompletion(string $record): ?array
    {
        if (!is_readable($record)) {
            return null;
        }
        $completion = file_get_contents($record, false, null, 0, 32);
        if ($completion === false || preg_match('/\A([1-9]\d*):([012])\z/D', $completion, $matches) !== 1) {
            return null;
        }

        return ['tests_run' => (int) $matches[1], 'exit_code' => (int) $matches[2]];
    }

    private static function key(string $source, string $override): string
    {
        return hash('sha256', $source . "\0" . $override);
    }
}
