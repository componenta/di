<?php

declare(strict_types=1);

namespace Componenta\DI\Tests\Attribute\CasterModuleIntegration;

use Componenta\Caster\CasterProviderInterface;
use Componenta\Caster\ConfigProvider;
use Componenta\Config\ConfigFactory;
use Componenta\Config\Environment;
use Componenta\DI\Attribute\Cast;
use Componenta\DI\Attribute\MapQueryString;
use Componenta\DI\Attribute\QueryParam;
use Componenta\DI\Container;
use Componenta\DI\ContainerFactory;
use Componenta\Stdlib\Email;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\ServerRequestInterface;

final class Contact
{
    #[Cast('email')]
    public Email $email;

    /** @param list<float> $limits */
    public function __construct(#[Cast('decode:json|map:clamp:10,20')] public array $limits) {}
}

test('the configured provider resolves casts on parameters, properties and query values', function (): void {
    $composition = (new ConfigFactory())->create(new Environment([]), new ConfigProvider());
    $container = (new ContainerFactory())->create($composition->config, $composition->dependencies)->container;
    Assert::assertInstanceOf(Container::class, $container);

    $contact = $container->make(Contact::class, ['limits' => '[5,30]', 'email' => 'Alex@EXAMPLE.ORG']);
    Assert::assertInstanceOf(Contact::class, $contact);
    expect($contact->limits)->toBe([10.0, 20.0])
        ->and($contact->email->value)->toBe('Alex@example.org');

    $read = static fn(#[QueryParam(cast: 'trim|camel')] string $label): string => $label;
    $readIds = static fn(#[QueryParam(cast: 'csv_int')] array $ids): array => $ids;
    $request = (new ServerRequest('GET', '/'))->withQueryParams(['label' => ' HTTP Server ', 'ids' => '7,0,12abc']);
    expect($container->call($read, [ServerRequestInterface::class => $request]))->toBe('httpServer');
    expect($container->call($readIds, [ServerRequestInterface::class => $request]))->toBe([7, 0, 12]);
});

final class OrderQuery extends MapQueryString
{
    protected array $cast = [
        'created' => 'dates:Y-m-d',
        'sent' => 'date:rfc3339',
    ];
}

test('date selection works in both query parameters and request mappers', function (): void {
    $composition = (new ConfigFactory())->create(new Environment([]), new ConfigProvider());
    $services = (new ContainerFactory())->create($composition->config, $composition->dependencies);
    $container = $services->container;
    Assert::assertInstanceOf(Container::class, $container);
    $read = static fn(#[QueryParam(cast: 'dates:Y-m-d')] array $created): array => $created;
    $request = (new ServerRequest('GET', '/'))->withQueryParams(['created' => '2024-2-29:2024-02-30', 'sent' => '1.3.2024']);

    $mapper = new OrderQuery();
    $mapper->provider = $services->service(CasterProviderInterface::class);
    expect($container->call($read, [ServerRequestInterface::class => $request]))->toBe(['from' => '2024-02-29'])
        ->and($mapper->transform($mapper->extract($request)))->toBe([
            'created' => ['from' => '2024-02-29'],
            'sent' => '2024-03-01T00:00:00+00:00',
        ]);
});
