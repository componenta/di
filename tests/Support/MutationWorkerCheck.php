<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Support;

use Pest\Mutate\MutationTest;
use Pest\Mutate\Plugins\Mutate;
use Pest\Mutate\Support\MutationTestResult;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** Verifies installed replacements and the termination of mutation workers. */
final class MutationWorkerCheck
{
    public const string ENVIRONMENT_KEY = 'COMPONENTA_DI_MUTATION_WORKERS';

    private const string SHUTDOWN_SUFFIX = '.shutdown-';

    private const array TEST_EXIT_CODES = [0, 1, 2];

    private static ?string $startupRecord = null;

    private static ?int $completedExitCode = null;

    /** @var array<string,int>|null */
    private ?array $ready = null;

    private readonly ReflectionProperty $primaryProcess;

    public function __construct(private readonly string $directory)
    {
        // Pest's result cannot distinguish a test failure from a signal to its worker.
        // Fail at startup if this Pest adapter can no longer inspect that worker.
        $this->primaryProcess = new ReflectionProperty(MutationTest::class, 'process');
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

        $record = $directory . '/' . self::key($source, $override) . '.' . bin2hex(random_bytes(8));
        if (file_put_contents($record, '') === false) {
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

    /** @return array{reason:string,exit_code:?int,signal:?int,php_fatal?:array{file:string,line:int},kernel_completion?:array{tests_run:int,exit_code:int}}|null */
    public function consumeOutcome(MutationTest $test): ?array
    {
        $result = $test->result();
        $timedOut = $result === MutationTestResult::Timeout;
        $process = $timedOut ? null : $this->primaryProcess($test);
        $mutation = $test->mutation;
        $source = $mutation->file->getRealPath();
        $startupKey = $source === false ? null : self::key($source, $mutation->modifiedSourcePath);
        if ($process?->hasBeenSignaled()) {
            return $this->failure('process_signaled', $process, $process->getTermSignal(), $startupKey);
        }
        if ($startupKey === null) {
            return $this->failure('source_unavailable', $process);
        }
        $this->ready ??= array_count_values(array_map(
            static function (string $name): string {
                $parts = explode('.', $name, 3);
                return $parts[0] . (isset($parts[2]) ? '.' . $parts[2] : '');
            },
            scandir($this->directory, SCANDIR_SORT_NONE) ?: [],
        ));
        $started = ($this->ready[$startupKey] ?? 0) > 0;
        // Consume a timeout's startup record first so another run can claim its completed record.
        if ($timedOut && $started) {
            --$this->ready[$startupKey];
            return null;
        }

        $actualExitCode = $process?->getExitCode();
        $foundCompletion = false;
        foreach (self::TEST_EXIT_CODES as $exitCode) {
            $key = $startupKey . self::SHUTDOWN_SUFFIX . $exitCode;
            if (($this->ready[$key] ?? 0) > 0) {
                $foundCompletion = true;
                if ($timedOut || (($process === null || $exitCode === $actualExitCode)
                    && ($exitCode === 0) === ($result === MutationTestResult::Untested))) {
                    --$this->ready[$key];
                    return null;
                }
            }
        }

        return $this->failure(
            $foundCompletion ? 'completion_exit_mismatch' : ($started ? 'shutdown_record_missing' : 'startup_record_missing'),
            $process,
            recordKey: $startupKey,
        );
    }

    private function primaryProcess(MutationTest $test): ?Process
    {
        // Fallback runs manage their own process and reject unexpected signals there.
        if (!$this->primaryProcess->isInitialized($test)) {
            return null;
        }
        $process = $this->primaryProcess->getValue($test);
        if (!$process instanceof Process) {
            throw new RuntimeException('Cannot inspect the primary mutation worker with this version of Pest.');
        }

        return $process;
    }

    /** @return array{reason:string,exit_code:?int,signal:?int,php_fatal?:array{file:string,line:int},kernel_completion?:array{tests_run:int,exit_code:int}} */
    private function failure(string $reason, ?Process $process, ?int $signal = null, ?string $recordKey = null): array
    {
        $failure = ['reason' => $reason, 'exit_code' => $process?->getExitCode(), 'signal' => $signal];
        // Diagnostics belong to the failed process. Retain the PHP location,
        // without serializing exception text, stacks or worker output.
        $location = '~^(?:PHP )?Fatal error:\h+[^\r\n]*\h+in\h+(?:[^\r\n]*[/\\\\])?(?<file>[\w.-]+\.php|Command line code)(?::|\h+on line\h+)(?<line>[1-9]\d*)\r?$~m';
        if ($process !== null && !$process->isOutputDisabled()
            && (preg_match($location, $process->getErrorOutput(), $matches) === 1
                || preg_match($location, $process->getOutput(), $matches) === 1)
        ) {
            $failure['php_fatal'] = ['file' => $matches['file'], 'line' => (int) $matches['line']];
        }
        $completion = $recordKey === null ? null : $this->kernelCompletion($recordKey);
        if ($completion !== null) {
            $failure['kernel_completion'] = $completion;
        }

        return $failure;
    }

    /** @return array{tests_run:int,exit_code:int}|null */
    private function kernelCompletion(string $recordKey): ?array
    {
        $record = null;
        foreach (scandir($this->directory, SCANDIR_SORT_NONE) ?: [] as $name) {
            if (!str_starts_with($name, $recordKey . '.')) {
                continue;
            }
            if ($record !== null) {
                // Several workers may have used the same cached replacement.
                return null;
            }
            $record = $this->directory . '/' . $name;
        }
        if ($record === null || !is_readable($record)) {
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
