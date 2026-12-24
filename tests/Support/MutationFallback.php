<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Support;

use Pest\Mutate\Event\Events\Test\Outcome\Uncovered;
use Pest\Mutate\Event\Events\Test\Outcome\UncoveredSubscriber;
use Pest\Mutate\MutationTest;
use Pest\Mutate\Support\MutationTestResult;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

final class MutationFallback implements UncoveredSubscriber
{
    /** @var array<string,MutationTestResult> */
    private array $primed = [];
    /** @param list<string> $command */
    public function __construct(
        private readonly array $command,
        private readonly string $directory,
        // A control or uncovered mutation runs the entire suite, including subprocess tests.
        private readonly float $timeout = 360.0,
        private readonly ?string $reportDirectory = null,
        private readonly ?string $controlSource = null,
        private readonly ?MutationWorkerCheck $workers = null,
    ) {}

    public function verifyControl(): void
    {
        $process = new Process($this->command, $this->directory, [
            'PEST_MUTATION_TESTING' => $this->controlSource ?? false,
            'PEST_MUTATION_FILE' => $this->controlSource ?? false,
            'XDEBUG_MODE' => 'off',
        ], timeout: $this->timeout);
        try {
            $process->run();
        } catch (ProcessSignaledException $error) {
            $this->abortSignaledWorker($error);
        }
        $this->report('control', $process);
        if (!$process->isSuccessful()) {
            throw new \RuntimeException('Unmodified mutation worker failed: ' . $process->getOutput() . $process->getErrorOutput());
        }
    }

    /** @param list<MutationTest> $tests */
    public function prime(array $tests, int $processes): void
    {
        foreach (array_chunk($tests, max(1, $processes)) as $batch) {
            $running = [];
            try {
                foreach ($batch as $test) {
                    $process = $this->process($test);
                    try {
                        $process->start();
                        $running[] = [$test, $process];
                    } catch (ProcessTimedOutException) {
                        $this->primed[$test->getId()] = MutationTestResult::Timeout;
                        $this->report($test, $process);
                    }
                }
                while ($running !== []) {
                    foreach ($running as $index => [$test, $process]) {
                        try {
                            // Polling drains both output pipes without waiting for
                            // one worker while another is blocked on a full pipe.
                            if ($process->isRunning()) {
                                $process->checkTimeout();
                                continue;
                            }
                            $result = $this->finish($test, $process);
                        } catch (ProcessTimedOutException) {
                            $result = MutationTestResult::Timeout;
                            $this->report($test, $process);
                        }
                        $this->primed[$test->getId()] = $result;
                        unset($running[$index]);
                    }
                    if ($running !== []) {
                        usleep(1000);
                    }
                }
            } finally {
                foreach ($running as [$_test, $process]) {
                    if ($process->isRunning()) {
                        $process->stop();
                    }
                }
            }
        }
    }

    public function notify(Uncovered $event): void
    {
        $cached = $this->primed[$event->test->getId()] ?? null;
        if ($cached !== null) {
            $event->test->updateResult($cached);
            return;
        }
        $process = $this->process($event->test);
        try {
            $process->start();
        } catch (ProcessTimedOutException) {
            $this->report($event->test, $process);
            $event->test->updateResult(MutationTestResult::Timeout);
            return;
        }

        $event->test->updateResult($this->finish($event->test, $process));
    }

    private function process(MutationTest $test): Process
    {
        return new Process($this->command, $this->directory, [
            'PEST_MUTATION_TESTING' => $test->mutation->file->getRealPath(),
            'PEST_MUTATION_FILE' => $test->mutation->modifiedSourcePath,
            'XDEBUG_MODE' => 'off',
        ], timeout: $this->timeout);
    }

    private function finish(MutationTest $test, Process $process): MutationTestResult
    {
        try {
            $process->wait();
            $result = $process->isSuccessful() ? MutationTestResult::Untested : MutationTestResult::Tested;
        } catch (ProcessTimedOutException) {
            $result = MutationTestResult::Timeout;
        } catch (ProcessSignaledException $error) {
            $this->abortSignaledWorker($error, $test);
        }
        $this->report($test, $process);
        return $result;
    }

    private function abortSignaledWorker(ProcessSignaledException $error, ?MutationTest $test = null): never
    {
        $worker = 'Unmodified mutation worker';
        if ($test !== null) {
            $file = $test->mutation->file;
            $root = realpath($this->directory) ?: $this->directory;
            $source = Path::makeRelative($file->getRealPath() ?: $file->getPathname(), $root);
            $worker = sprintf('Mutation worker %s (%s:%d)', $test->getId(), $source, $test->mutation->startLine);
        }
        $message = sprintf('%s terminated by signal %d.', $worker, $error->getSignal());
        $this->report($test ?? 'control', $error->getProcess(), $message . PHP_EOL);
        throw new \RuntimeException($message, previous: $error);
    }

    private function report(string|MutationTest $case, Process $process, string $details = ''): void
    {
        if ($case instanceof MutationTest) {
            $this->workers?->observeFallback($case, $process);
        }
        if ($this->reportDirectory === null) {
            return;
        }
        if (!is_dir($this->reportDirectory) && !mkdir($this->reportDirectory, recursive: true) && !is_dir($this->reportDirectory)) {
            throw new \RuntimeException('Cannot create mutation worker report directory.');
        }
        $name = $case instanceof MutationTest ? $case->getId() : $case;
        $output = 'exit=' . $process->getExitCode() . PHP_EOL . $details . $process->getOutput() . $process->getErrorOutput();
        if (file_put_contents($this->reportDirectory . '/' . $name . '.log', $output) === false) {
            throw new \RuntimeException('Cannot save mutation worker report.');
        }
    }
}
