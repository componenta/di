<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Tooling\MutationRuntimeContract;

use Componenta\DI\Tests\Support\MutationRuntime;
use Pest\Mutate\Support\StreamWrapper;
use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;

test('mutation workers keep positional tests and use the coverage selector', function (): void {
    $arguments = ['tests/Container/TypedEntryContractTest.php', '--exclude-filter=excluded', '--compact'];

    expect(MutationRuntime::workerArguments($arguments))->toBe($arguments)
        ->and(MutationRuntime::workerArguments(['--filter=selected method', ...$arguments]))->toBe($arguments)
        ->and(MutationRuntime::workerArguments(['--filter', 'selected method', ...$arguments]))->toBe($arguments);
});

test('mutation workers inherit the selected PHP configuration', function (): void {
    $active = getenv('PEST_MUTATION_TESTING') !== false;
    if ($active) {
        StreamWrapper::disable();
    }
    $ini = tempnam(sys_get_temp_dir(), 'mutation-ini-');
    if ($ini === false) {
        throw new \RuntimeException('Cannot create PHP configuration fixture.');
    }
    try {
        file_put_contents($ini, "precision=9\nopcache.enable_cli=0\n");
        $root = dirname(__DIR__, 2);
        $vendor = is_file($root . '/vendor/autoload.php') ? $root . '/vendor' : dirname($root) . '/var-export/vendor';
        $script = 'require ' . var_export($vendor . '/autoload.php', true) . ';'
            . 'require ' . var_export($root . '/tests/Support/MutationRuntime.php', true) . ';'
            . '$command = Componenta\\DI\\Tests\\Support\\MutationRuntime::command();'
            . '$process = new Symfony\\Component\\Process\\Process([...$command, "-r", \'echo ini_get("precision");\']);'
            . '$process->run(); echo $process->getOutput(); exit($process->getExitCode());';
        $process = new Process([PHP_BINARY, '-c', $ini, '-r', $script], $root, [
            'PHP_INI_SCAN_DIR' => '',
            'PEST_MUTATION_TESTING' => false,
            'PEST_MUTATION_FILE' => false,
            'XDEBUG_MODE' => 'off',
        ]);
        $process->run();

        expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
            ->and(trim($process->getOutput()))->toBe('9');
    } finally {
        unlink($ini);
        if ($active) {
            StreamWrapper::enable();
        }
    }
});

test('mutation workers preserve mbstring and the effective memory limit', function (bool $withIni, bool $extensionInIni, string $memoryLimit): void {
    $active = getenv('PEST_MUTATION_TESTING') !== false;
    if ($active) {
        StreamWrapper::disable();
    }
    $ini = null;
    try {
        $bareRuntime = new Process([
            PHP_BINARY, '-n', '-r', 'exit(extension_loaded("mbstring") ? 0 : 1);',
        ], timeout: 5.0);
        $bareRuntime->run();
        expect($bareRuntime->getExitCode())->toBeIn([0, 1]);

        $command = [PHP_BINARY];
        if ($withIni) {
            $created = tempnam(sys_get_temp_dir(), 'mutation-extension-ini-');
            if ($created === false) {
                throw new \RuntimeException('Cannot create PHP configuration fixture.');
            }
            $ini = $created;
            file_put_contents($ini, "precision=9\nopcache.enable_cli=0\nmemory_limit=128M\n"
                . ($extensionInIni && $bareRuntime->getExitCode() === 1 ? "extension=mbstring\n" : ''));
            array_push($command, '-c', $ini);
        } else {
            $command[] = '-n';
        }
        array_push($command, '-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'memory_limit=' . $memoryLimit);
        if ($bareRuntime->getExitCode() === 1 && !$extensionInIni) {
            array_push($command, '-d', 'extension=mbstring');
        }
        $root = dirname(__DIR__, 2);
        $vendor = is_file($root . '/vendor/autoload.php') ? $root . '/vendor' : dirname($root) . '/var-export/vendor';
        $worker = 'echo json_encode([php_ini_loaded_file(), extension_loaded("mbstring"),'
            . 'mb_strtoupper("été", "UTF-8"), filter_var(ini_get("opcache.enable_cli"), FILTER_VALIDATE_BOOL),'
            . 'ini_get("memory_limit")], JSON_THROW_ON_ERROR);';
        $script = 'require ' . var_export($vendor . '/autoload.php', true) . ';'
            . 'require ' . var_export($root . '/tests/Support/MutationRuntime.php', true) . ';'
            . '$command = Componenta\\DI\\Tests\\Support\\MutationRuntime::command();'
            . '$process = new Symfony\\Component\\Process\\Process([...$command, "-r", ' . var_export($worker, true) . ']);'
            . '$process->run(); echo $process->getOutput(); fwrite(STDERR, $process->getErrorOutput()); exit($process->getExitCode());';
        $process = new Process([...$command, '-r', $script], $root, [
            'PEST_MUTATION_TESTING' => false,
            'PEST_MUTATION_FILE' => false,
            'XDEBUG_MODE' => 'off',
            'PHP_INI_SCAN_DIR' => '',
        ], timeout: 10.0);
        $process->run();

        expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
            ->and($process->getErrorOutput())->toBe('')
            ->and($process->getOutput())->toBe(json_encode([
                $ini === null ? false : realpath($ini), true, 'ÉTÉ', false, $memoryLimit,
            ], JSON_THROW_ON_ERROR));
    } finally {
        if ($ini !== null) {
            unlink($ini);
        }
        if ($active) {
            StreamWrapper::enable();
        }
    }
})->with([
    'without an ini' => [false, false, '4G'],
    'with an ini and CLI extension' => [true, false, '768M'],
    'with an ini extension and unlimited memory' => [true, true, '-1'],
]);

test('mutation workers disable the coverage driver inherited from the coordinator', function (): void {
    if (!filter_var(ini_get('pcov.enabled'), FILTER_VALIDATE_BOOL)) {
        Assert::markTestSkipped('The coordinator needs PCOV enabled.');
    }

    $probe = 'echo json_encode([extension_loaded("pcov"), filter_var(ini_get("pcov.enabled"), FILTER_VALIDATE_BOOL)], JSON_THROW_ON_ERROR);';
    $worker = new Process([...MutationRuntime::command(), '-r', $probe], timeout: 5.0);
    $worker->run();

    expect($worker->getExitCode())->toBe(0, $worker->getErrorOutput())
        ->and($worker->getOutput())->toBe('[true,false]');
});
