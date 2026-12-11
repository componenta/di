<?php

declare(strict_types=1);

// Diagnostic only. Do not print the unknown method string: native behavior can
// differ across PHP versions. Each route is probed in a fresh CLI process.
namespace Componenta\DI\Tests\Callable\NativeCallableInvokerContract;

use Componenta\DI\CallableInvoker;

class NativeMagicOwner
{
    public function __call(string $method, array $arguments): array
    {
        return ['instance', static::class, $method, $arguments];
    }

    public static function __callStatic(string $method, array $arguments): array
    {
        return ['static', static::class, $method, $arguments];
    }
}

final class NativeMagicChild extends NativeMagicOwner {}

final class NativeMagicReplacement extends NativeMagicOwner
{
    public static function __callStatic(string $method, array $arguments): array
    {
        return ['replacement', static::class, $method, $arguments];
    }
}

$mode = $argv[1] ?? '';
$route = $argv[2] ?? '';
if (!in_array($mode, ['native', 'di'], true) || !in_array($route, ['positional', 'named'], true)) {
    fwrite(STDERR, "Usage: php tools/audit_native_qualification.php native|di positional|named\n");
    exit(2);
}
if ($mode === 'di') {
    require dirname(__DIR__) . '/vendor/autoload.php';
}

$qualified = NativeMagicOwner::class . '::Unused';
$owner = new NativeMagicReplacement();
$method = $qualified;
$target = [&$owner, &$method];
$value = 'before';
$named = $route === 'named';
$arguments = $named ? [3 => 'positional', 'named' => &$value] : [3 => &$value];
$warnings = [];
set_error_handler(static function (int $severity) use (&$warnings, &$owner, &$method, &$value): bool {
    $warnings[] = $severity;
    $owner = new NativeMagicChild();
    $method = 'Unused';
    $value = 'after diagnostic';
    return true;
});
try {
    $result = $mode === 'native'
        ? \call_user_func_array($target, $arguments)
        : new CallableInvoker()->call($target, $arguments);
} finally {
    restore_error_handler();
}
$expectedArguments = $named ? ['positional', 'named' => 'after diagnostic'] : ['after diagnostic'];
$methodObservation = match (true) {
    !is_array($result) || !isset($result[2]) => 'missing',
    !is_string($result[2]) => 'non-string',
    $result[2] === 'Unused' => 'unqualified',
    $result[2] === $qualified => 'qualified',
    $result[2] === '' => 'empty',
    default => 'other-string',
};
$knownFieldsMatch = is_array($result)
    && array_keys($result) === [0, 1, 2, 3]
    && [$result[0], $result[1], $result[3], $warnings, $owner::class, $method] === [
        'static', NativeMagicReplacement::class, $expectedArguments, [E_DEPRECATED], NativeMagicChild::class, 'Unused',
    ];
echo json_encode([
    'php' => PHP_VERSION,
    'mode' => $mode,
    'route' => $route,
    'known_fields_match' => $knownFieldsMatch,
    'method_observation' => $methodObservation,
], JSON_THROW_ON_ERROR), PHP_EOL;
