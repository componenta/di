<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Pest\Mutate\Cache\NullStore;
use Pest\Mutate\Mutation;
use Pest\Mutate\Mutators\Sets\DefaultSet;
use Pest\Mutate\Support\FileFinder;
use Pest\Mutate\Support\MutationGenerator;
use Pest\Support\Container;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

if (!chdir($root) || !is_file('composer.lock')) {
    throw new RuntimeException('Run the mutation inventory with installed, locked dependencies.');
}

$pluginSource = new ReflectionClass(Mutation::class)->getFileName();
if ($pluginSource === false) {
    throw new RuntimeException('Cannot locate the Pest mutation generator.');
}
new Filesystem()->mkdir(dirname($pluginSource, 2) . '/.temp/mutations');
Container::getInstance()->add(CacheInterface::class, new NullStore());

$generator = new MutationGenerator();
$mutators = DefaultSet::mutators();
$files = [];
foreach (FileFinder::files(['src'], []) as $file) {
    $source = $file->getPathname();
    $path = Path::makeRelative($source, $root);
    $occurrences = [];
    foreach ($generator->generate($file, $mutators) as $mutation) {
        $occurrences[] = [
            $mutation->startLine,
            $mutation->endLine,
            $mutation->mutator,
            hash('sha256', $mutation->modifiedSource()),
        ];
    }
    $files[$path] = ['sha256' => hash_file('sha256', $source), 'occurrences' => $occurrences];
}
ksort($files);

$tools = [];
foreach (['pestphp/pest', 'pestphp/pest-plugin-mutate', 'phpunit/phpunit', 'nikic/php-parser'] as $package) {
    $tools[$package] = InstalledVersions::getPrettyVersion($package);
}

echo json_encode([
    'files' => $files,
    'lock_sha256' => hash_file('sha256', 'composer.lock'),
    'php_version' => PHP_VERSION,
    'php_os' => PHP_OS_FAMILY,
    'tools' => $tools,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
