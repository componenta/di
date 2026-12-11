<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Architecture\PublicApiContract;

use Componenta\DI\Attribute\Cast;
use Componenta\DI\Attribute\Config as ConfigAttribute;
use Componenta\DI\Attribute\Cookie;
use Componenta\DI\Attribute\CurrentRequest;
use Componenta\DI\Attribute\CurrentUri;
use Componenta\DI\Attribute\EntryId;
use Componenta\DI\Attribute\Env;
use Componenta\DI\Attribute\Header;
use Componenta\DI\Attribute\Init;
use Componenta\DI\Attribute\Inject;
use Componenta\DI\Attribute\Lazy;
use Componenta\DI\Attribute\Make;
use Componenta\DI\Attribute\MapCookies;
use Componenta\DI\Attribute\MapHeaders;
use Componenta\DI\Attribute\MapQueryString;
use Componenta\DI\Attribute\MapRequest;
use Componenta\DI\Attribute\MapRequestAttributes;
use Componenta\DI\Attribute\MapRequestPayload;
use Componenta\DI\Attribute\MapServerParams;
use Componenta\DI\Attribute\MapUploadedFiles;
use Componenta\DI\Attribute\NoConstructor;
use Componenta\DI\Attribute\PayloadParam;
use Componenta\DI\Attribute\Proxy;
use Componenta\DI\Attribute\QueryParam;
use Componenta\DI\Attribute\RequestAttribute;
use Componenta\DI\Attribute\RequestMapper;
use Componenta\DI\Attribute\ServerParam;
use Componenta\DI\Attribute\SetUp;
use Componenta\DI\Attribute\Transform;
use Componenta\DI\Attribute\UploadedFile;
use Componenta\DI\CallableExecutor;
use Componenta\DI\CallableInvokerInterface;
use Componenta\DI\CallableResolverInterface;
use Componenta\DI\ConfigKey;
use Componenta\DI\Container;
use Componenta\DI\ContainerFactory;
use Componenta\DI\FactoryInterface;
use Componenta\DI\Resolver\Attribute\AttributeHandlerInterface;
use Componenta\DI\Resolver\Parameter\ParameterResolverInterface;

/** @return list<string> */
function publicParameterNames(string $class, string $method): array
{
    return array_map(
        static fn(\ReflectionParameter $parameter): string => $parameter->getName(),
        (new \ReflectionMethod($class, $method))->getParameters(),
    );
}

test('public resolution signatures keep their named-argument contract', function (): void {
    expect(publicParameterNames(ContainerFactory::class, 'create'))->toBe(['config', 'dependencies'])
        ->and(publicParameterNames(ContainerFactory::class, 'createWithTargetedAttributeDiscovery'))->toBe(['config', 'dependencies'])
        ->and(publicParameterNames(FactoryInterface::class, 'make'))->toBe(['entry', 'params'])
        ->and(publicParameterNames(Container::class, 'make'))->toBe(['entry', 'params'])
        ->and(publicParameterNames(CallableInvokerInterface::class, 'call'))->toBe(['callable', 'params'])
        ->and(publicParameterNames(CallableExecutor::class, 'call'))->toBe(['callable', 'params'])
        ->and(publicParameterNames(CallableResolverInterface::class, 'resolve'))->toBe(['callable'])
        ->and(publicParameterNames(ParameterResolverInterface::class, 'supports'))->toBe(['target'])
        ->and(publicParameterNames(ParameterResolverInterface::class, 'resolveParameter'))->toBe(['target', 'context'])
        ->and(publicParameterNames(AttributeHandlerInterface::class, 'handle'))
        ->toBe(['attribute', 'target', 'context']);
});

test('container factory exposes default and targeted construction', function (): void {
    $factory = new \ReflectionClass(ContainerFactory::class);
    $publicMethods = array_map(
        static fn(\ReflectionMethod $method): string => $method->getName(),
        $factory->getMethods(\ReflectionMethod::IS_PUBLIC),
    );
    $containerMethods = array_map(
        static fn(\ReflectionMethod $method): string => $method->getName(),
        (new \ReflectionClass(Container::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
    );

    sort($publicMethods, SORT_STRING);

    expect($factory->isFinal())->toBeTrue()
        ->and($publicMethods)->toBe(['__construct', 'create', 'createWithTargetedAttributeDiscovery'])
        ->and(class_exists('Componenta\\DI\\ContainerBuilder'))->toBeFalse()
        ->and(in_array('create', $containerMethods, true))->toBeFalse();
});

test('DI config keys retain the dependency schema published by Componenta Config', function (): void {
    $parent = (new \ReflectionClass(ConfigKey::class))->getParentClass();
    if (!$parent instanceof \ReflectionClass) {
        throw new \LogicException('Expected DI ConfigKey to extend Componenta Config ConfigKey.');
    }

    $keys = ConfigKey::dependencyKeys();
    expect($parent->getName())->toBe(\Componenta\Config\ConfigKey::class)
        ->and($keys)->toBe(\Componenta\Config\ConfigKey::dependencyKeys());

    // The documented schema is a set of keys, not a required iteration order.
    sort($keys, SORT_STRING);
    expect($keys)->toBe([
        'aliases',
        'attribute_capabilities',
        'attribute_definitions',
        'attribute_definitions_replace',
        'delegators',
        'factories',
        'invokables',
        'parameter_resolvers',
        'parameter_resolvers_replace',
        'services',
    ]);
});

test('attribute constructors keep their named-argument contract', function (
    string $attribute,
    array $expected,
): void {
    if (!class_exists($attribute)) {
        throw new \LogicException(sprintf('Expected attribute class "%s" to exist.', $attribute));
    }

    $constructor = (new \ReflectionClass($attribute))->getConstructor();
    $actual = $constructor === null
        ? []
        : array_map(
            static fn(\ReflectionParameter $parameter): string => $parameter->getName(),
            $constructor->getParameters(),
        );

    expect($actual)->toBe($expected);
})->with([
    'EntryId' => [EntryId::class, ['value']],
    'Config' => [ConfigAttribute::class, ['path', 'default']],
    'Env' => [Env::class, ['name', 'default']],
    'Make' => [Make::class, ['entry', 'params']],
    'Init' => [Init::class, ['callable', 'params']],
    'Inject' => [Inject::class, []],
    'Lazy' => [Lazy::class, []],
    'NoConstructor' => [NoConstructor::class, []],
    'Transform' => [Transform::class, ['callback']],
    'Cast' => [Cast::class, ['name', 'default']],
    'CurrentRequest' => [CurrentRequest::class, []],
    'CurrentUri' => [CurrentUri::class, []],
    'SetUp' => [SetUp::class, ['method', 'params']],
    'Proxy' => [Proxy::class, ['class']],
    'QueryParam' => [QueryParam::class, ['name', 'default', 'cast']],
    'PayloadParam' => [PayloadParam::class, ['name', 'default', 'cast']],
    'Header' => [Header::class, ['name', 'default', 'cast']],
    'Cookie' => [Cookie::class, ['name', 'default', 'cast']],
    'RequestAttribute' => [RequestAttribute::class, ['name', 'default', 'cast']],
    'ServerParam' => [ServerParam::class, ['name', 'default', 'cast']],
    'UploadedFile' => [UploadedFile::class, ['name']],
    'RequestMapper' => [RequestMapper::class, ['map', 'conflictPolicy']],
    'MapRequest' => [MapRequest::class, ['sources', 'map', 'exclude', 'conflictPolicy', 'defaults', 'cast', 'sortMap', 'attributes', 'files', 'afterMap']],
    'MapQueryString' => [MapQueryString::class, ['map', 'conflictPolicy']],
    'MapRequestPayload' => [MapRequestPayload::class, ['map', 'conflictPolicy']],
    'MapHeaders' => [MapHeaders::class, ['map', 'conflictPolicy']],
    'MapCookies' => [MapCookies::class, ['map', 'conflictPolicy']],
    'MapRequestAttributes' => [MapRequestAttributes::class, ['map', 'conflictPolicy']],
    'MapServerParams' => [MapServerParams::class, ['map', 'conflictPolicy']],
    'MapUploadedFiles' => [MapUploadedFiles::class, ['map', 'conflictPolicy']],
]);
