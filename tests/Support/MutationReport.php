<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Support;

use Composer\InstalledVersions;
use Pest\Mutate\Event\Events\TestSuite\FinishMutationSuite;
use Pest\Mutate\Event\Events\TestSuite\FinishMutationSuiteSubscriber;
use Pest\Mutate\Support\MutationTestResult;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

/** Records verified outcomes and any retry of an interrupted worker. */
final readonly class MutationReport implements FinishMutationSuiteSubscriber
{
    /** @param list<string> $arguments */
    public function __construct(
        private string $directory,
        private string $path,
        private array $arguments = [],
        private ?MutationWorkerCheck $workers = null,
    ) {}

    public function notify(FinishMutationSuite $event): void
    {
        $root = realpath($this->directory) ?: $this->directory;
        $formatter = new OutputFormatter(false);
        $files = [];
        $outcomes = [];
        $counts = ['tested' => 0, 'untested' => 0, 'timeout' => 0, 'uncovered' => 0, 'none' => 0];
        $workerFailures = [];
        $workerFailureDetails = [];
        foreach ($event->mutationSuite->repository->all() as $collection) {
            foreach ($collection->tests() as $test) {
                $mutation = $test->mutation;
                $source = $mutation->file->getRealPath() ?: $mutation->file->getPathname();
                $file = Path::makeRelative($source, $root);
                $files[$file] ??= ['sha256' => hash_file('sha256', $source) ?: null];
                $duration = $test->duration();
                $result = $test->result();
                $workerFailure = match ($result) {
                    MutationTestResult::None, MutationTestResult::Uncovered => null,
                    default => $this->workers?->consumeOutcome($test),
                };
                $retry = null;
                if ($workerFailure !== null && $result !== MutationTestResult::Timeout
                    && in_array($workerFailure['reason'], ['shutdown_record_missing', 'completion_exit_mismatch', 'process_signaled'], true)
                ) {
                    $attempt = $this->workers?->retryOutcome($test);
                    if ($attempt !== null) {
                        $retry = [
                            'primary_result' => $result->value,
                            'primary_failure' => $workerFailure,
                            'result' => $attempt['result']?->value,
                            'failure' => $attempt['failure'],
                            'kernel_completion' => $attempt['kernel_completion'],
                        ];
                        if ($attempt['failure'] === null && $attempt['result'] !== null) {
                            $result = $attempt['result'];
                            $workerFailure = null;
                        }
                    }
                }
                if ($workerFailure !== null) {
                    $workerFailures[] = $test->getId();
                    $workerFailureDetails[$test->getId()] = $workerFailure;
                }
                $replacement = $mutation->modifiedSourcePath;
                $replacementHash = is_file($replacement) && is_readable($replacement)
                    ? hash_file('sha256', $replacement)
                    : false;
                ++$counts[$result->value];
                $outcome = [
                    'id' => $test->getId(),
                    'file' => $file,
                    'line' => $mutation->startLine,
                    'end_line' => $mutation->endLine,
                    'mutator' => $mutation->mutator,
                    'result' => $workerFailure !== null ? 'worker_failure' : $result->value,
                    'diff' => $formatter->format($mutation->diff),
                    'replacement_sha256' => $replacementHash ?: null,
                    'duration_seconds' => $duration > 0 ? $duration : null,
                    'duration_unavailable_reason' => $duration > 0 ? null : match ($result) {
                        MutationTestResult::None => 'not_run',
                        MutationTestResult::Uncovered => 'uncovered',
                        default => 'not_recorded_by_pest',
                    },
                ];
                if ($retry !== null) {
                    $outcome['worker_retry'] = $retry;
                }
                $outcomes[] = $outcome;
            }
        }

        $tools = [];
        foreach (['pestphp/pest', 'pestphp/pest-plugin-mutate', 'phpunit/phpunit', 'nikic/php-parser'] as $package) {
            $tools[$package] = InstalledVersions::isInstalled($package) ? InstalledVersions::getPrettyVersion($package) : null;
        }
        $total = count($outcomes);
        $complete = $counts['none'] === 0 && $workerFailures === [];
        $report = [
            'schema_version' => 1,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'complete' => $complete,
            'head' => $this->head(),
            'root' => Path::canonicalize($root),
            'php' => ['version' => PHP_VERSION, 'binary' => PHP_BINARY, 'os' => PHP_OS_FAMILY],
            'tools' => $tools,
            'arguments' => $this->arguments,
            'files' => $files,
            'counts' => ['total' => $total, ...$counts],
            'pest_score' => $workerFailures === [] ? ($counts['tested'] + $counts['timeout']) / max(1, $total) * 100 : null,
            // Pest counts timeouts as detected mutations. Keep that metric
            // intact, but require a complete, nonempty run for the stricter score.
            'score_without_timeouts' => $complete && $total > 0
                ? $counts['tested'] / $total * 100
                : null,
            'outcomes' => $outcomes,
        ];
        $workerDirectory = $this->workers?->reportDirectory();
        if ($workerDirectory !== null) {
            // Both paths use the caller's spelling. Resolving only the root
            // expands Windows short names or symlinks before comparison.
            $report['worker_diagnostics_directory'] = Path::makeRelative($workerDirectory, $this->directory);
        }
        if ($workerFailures !== []) {
            $report['worker_failures'] = $workerFailures;
            $report['worker_failure_details'] = $workerFailureDetails;
        }

        new Filesystem()->dumpFile(
            $this->path,
            json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL,
        );
        if ($workerFailures !== []) {
            // Keep the complete machine-readable report, but also identify
            // failed replacements in CI logs without requiring an artifact download.
            foreach ($outcomes as $outcome) {
                if ($outcome['result'] === 'worker_failure') {
                    $details = $workerFailureDetails[$outcome['id']];
                    fwrite(STDERR, sprintf(
                        "Mutation worker failure: %s:%d %s (ID: %s, reason: %s, exit: %s, signal: %s)\n",
                        $outcome['file'],
                        $outcome['line'],
                        $outcome['mutator'],
                        $outcome['id'],
                        $details['reason'],
                        $details['exit_code'] ?? 'unknown',
                        $details['signal'] ?? 'none',
                    ));
                }
            }
            throw new RuntimeException(sprintf('Mutation worker startup or termination failed for %d replacements. See %s.', count($workerFailures), $this->path));
        }
    }

    private function head(): ?string
    {
        try {
            $process = new Process(['git', 'rev-parse', 'HEAD'], $this->directory, timeout: 5.0);
            $process->run();
            if ($process->isSuccessful()) {
                return trim($process->getOutput());
            }
        } catch (ExceptionInterface) {
        }

        $head = getenv('GITHUB_SHA');
        return $head !== false && preg_match('/\A[0-9a-f]{40,64}\z/i', $head) === 1 ? $head : null;
    }
}
