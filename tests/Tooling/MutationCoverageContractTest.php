<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Tooling\MutationCoverageContract;

use Componenta\DI\Tests\Support\MutationCoverage;
use Pest\TestSuite;
use RuntimeException;
use SebastianBergmann\CodeCoverage\Data\ProcessedCodeCoverageData;

test('mutation selectors include registered cold contracts without inventing covered lines', function (
    string $sourceFile,
    string $contractFile,
    string $coldClass,
): void {
    $root = dirname(__DIR__, 2);
    $source = realpath($root . '/' . $sourceFile);
    $other = realpath($root . '/src/CallableExecutor.php');
    $cold = realpath($root . '/' . $contractFile);
    if ($source === false || $other === false || $cold === false) {
        throw new RuntimeException('Cannot locate mutation selection contract files.');
    }
    $class = 'P\\Tests\\Runtime\\RuntimeMutationContractTest::';
    $sourceName = basename($source);
    $otherName = basename($other);
    if ($sourceName === '' || $otherName === '') {
        throw new RuntimeException('Expected relative filenames in the coverage report.');
    }
    $data = new ProcessedCodeCoverageData();
    $data->setTestIds([3 => $class . 'first', 8 => $class . 'second', 11 => $coldClass . 'first']);
    $data->setLineCoverage([
        $sourceName => [10 => [3 => 2, 8 => 1], 11 => [], 12 => null, 13 => [11 => 1]],
        $otherName => [10 => [3 => 1], 11 => [], 12 => null],
    ]);
    $registered = array_map(realpath(...), TestSuite::getInstance()->tests->getFilenames());
    $expected = in_array($cold, $registered, true) ? [$class, $coldClass] : [$class];

    MutationCoverage::selectTestClasses($data, dirname($source));

    $lines = $data->lineCoverage();
    $ids = $data->testIds();
    $target = $lines[$sourceName];
    expect(array_values(array_intersect_key($ids, $target[10] ?? [])))->toBe($expected)
        ->and($target[11])->toBe([])
        ->and($target[12])->toBeNull()
        ->and(array_values(array_intersect_key($ids, $target[13] ?? [])))->toBe([$coldClass])
        ->and($lines[$otherName])->toBe([10 => [0 => 1], 11 => [], 12 => null]);
})->with([
    'container alias authority' => [
        'src/Container.php',
        'tests/Runtime/ContainerColdMutationContractTest.php',
        'P\\Tests\\Runtime\\ContainerColdMutationContractTest::',
    ],
    'factory completion' => [
        'src/ContainerFactory.php',
        'tests/Container/ContainerFactoryCompletionContractTest.php',
        'P\\Tests\\Container\\ContainerFactoryCompletionContractTest::',
    ],
]);
