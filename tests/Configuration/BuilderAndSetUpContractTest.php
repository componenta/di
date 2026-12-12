<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Configuration\BuilderAndSetUpContract;

use Componenta\Config\Config;
use Componenta\Config\DependencyDefinitions;
use Componenta\Config\Environment;
use Componenta\Config\EnvironmentEntry;
use Componenta\DI\Attribute\Config as ConfigAttribute;
use Componenta\DI\Attribute\EntryId;
use Componenta\DI\Attribute\Env;
use Componenta\DI\Attribute\SetUp;
use Componenta\DI\ConfigKey;
use Componenta\DI\ContainerFactory;
use Componenta\DI\Exception\InvalidConfigurationException;
use Componenta\DI\Tests\Support\ContainerBuilder;
use PHPUnit\Framework\Assert;

final class SetUpDependency {}

#[SetUp('configure', [
    'name' => new ConfigAttribute('name'),
    'dependency' => new EntryId('setup.dependency'),
    'flag' => new Env('FEATURE_FLAG', 'fallback'),
    'runtimeFlag' => new EnvironmentEntry('FEATURE_FLAG', 'fallback'),
    'port' => new Env('PORT', 8080),
    'runtimePort' => new EnvironmentEntry('PORT', '8080'),
    'debug' => new Env('DEBUG', false),
    'runtimeDebug' => new EnvironmentEntry('DEBUG', 'false'),
])]
final class SetUpContractTarget
{
    public string $name = '';
    public ?SetUpDependency $dependency = null;
    public string $flag = '';
    public string $runtimeFlag = '';
    public int $port = 0;
    public int $runtimePort = 0;
    public bool $debug = false;
    public bool $runtimeDebug = false;

    public function configure(
        string $name,
        SetUpDependency $dependency,
        string $flag,
        string $runtimeFlag,
        int $port,
        int $runtimePort,
        bool $debug,
        bool $runtimeDebug,
    ): void {
        $this->name = $name;
        $this->dependency = $dependency;
        $this->flag = $flag;
        $this->runtimeFlag = $runtimeFlag;
        $this->port = $port;
        $this->runtimePort = $runtimePort;
        $this->debug = $debug;
        $this->runtimeDebug = $runtimeDebug;
    }
}

test('SetUp resolves current config v3 and DI value descriptors with target types', function (): void {
    $environment = new Environment([
        'FEATURE_FLAG' => 'enabled',
        'PORT' => '9001',
        'DEBUG' => 'yes',
    ]);
    $dependency = new SetUpDependency();
    $container = ContainerBuilder::configure(new Config(
        ['name' => 'configured'],
        $environment,
    ))->addService('setup.dependency', $dependency)->build();

    $entry = $container->make(SetUpContractTarget::class);
    Assert::assertInstanceOf(SetUpContractTarget::class, $entry);

    expect($entry->name)->toBe('configured')
        ->and($entry->dependency)->toBeInstanceOf(SetUpDependency::class)
        ->and($entry->dependency)->toBe($dependency)
        ->and($entry->flag)->toBe('enabled')
        ->and($entry->runtimeFlag)->toBe('enabled')
        ->and($entry->port)->toBe(9001)
        ->and($entry->runtimePort)->toBe(9001)
        ->and($entry->debug)->toBeTrue()
        ->and($entry->runtimeDebug)->toBeTrue()
        ->and($container->get(Environment::class))->toBe($environment);
});

test('dependency normalization rejects factory ids made unreachable by aliases', function (): void {
    expect(fn() => (new ContainerFactory())->create(
        new Config([], new Environment([])),
        new DependencyDefinitions([
            ConfigKey::FACTORIES => [
                'service.alias' => static fn(): object => new \stdClass(),
            ],
            ConfigKey::ALIASES => [
                'service.alias' => \stdClass::class,
            ],
        ]),
    ))->toThrow(InvalidConfigurationException::class, 'unreachable after canonicalization');
});

test('the internal config alias cannot be replaced or decorated', function (): void {
    expect(fn() => (new ContainerBuilder())
        ->addAlias(ConfigAttribute::KEY, \stdClass::class)
        ->build())
        ->toThrow(InvalidConfigurationException::class, 'protected DI id')
        ->and(fn() => (new ContainerBuilder())->addDelegator(
            ConfigAttribute::KEY,
            static fn(object $entry): object => $entry,
        )->build())->toThrow(InvalidConfigurationException::class, 'protected DI id');
});
