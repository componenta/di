# Componenta DI

[English](README.md)

Контейнер внедрения зависимостей, соответствующий [PSR-11](https://www.php-fig.org/psr/psr-11/), с автоматическим разрешением зависимостей конструктора, явными привязками, вызовом функций и методов, атрибутами PHP, обработкой PSR-7-запросов и нативными ленивыми объектами.

## Установка

Требуется PHP `^8.5.13`. Composer устанавливает Componenta Caster `^2.0`, Config `^4.1`, Default Value `^1.0.1`, Reflection `^3.1.2`, Validation `^4.1`, PSR Container 2 и PSR HTTP Message 2. При преобразовании данных запроса используется `ValidationEnforcer`. В существующих проектах учитывайте несовместимость с `componenta/clock` ниже 2.1 и `symfony/polyfill-php83` ниже 1.30.0.

```bash
composer require "componenta/di:^6.1"
```

## Быстрый старт

Сохраните пример в `greeting.php` рядом с `composer.json` приложения и выполните `php greeting.php`. Контейнер автоматически внедряет `Greeting` в конструктор `Greeter` без явной привязки. Пример получает общий экземпляр службы, вызывает функцию с внедрённой зависимостью и явно заданным аргументом, затем создаёт отдельный объект с переопределённым аргументом конструктора.

```php
<?php

declare(strict_types=1);

use Componenta\Config\Config;
use Componenta\Config\DependencyDefinitions;
use Componenta\Config\Environment;
use Componenta\DI\Container;
use Componenta\DI\ContainerFactory;

require __DIR__ . '/vendor/autoload.php';

final readonly class Greeting
{
    public function __construct(public string $prefix = 'Hello') {}
}

final readonly class Greeter
{
    public function __construct(private Greeting $greeting) {}

    public function message(string $name): string
    {
        return $this->greeting->prefix . ', ' . $name . '!';
    }
}

$config = new Config([], new Environment([]));
/** @var Container $container */
$container = (new ContainerFactory())->create($config, new DependencyDefinitions([]))->container;

echo $container->get(Greeter::class)->message('Ada'), PHP_EOL;

echo $container->call(
    static fn(Greeter $greeter, string $name): string => $greeter->message($name),
    ['name' => 'Grace'],
), PHP_EOL;

echo $container->make(Greeter::class, [
    'greeting' => new Greeting('Welcome'),
])->message('Ada'), PHP_EOL;
```

Результат:

```text
Hello, Ada!
Hello, Grace!
Welcome, Ada!
```

`ContainerFactory::create()` принимает runtime-конфигурацию `Config` и отдельные определения зависимостей `DependencyDefinitions`, возвращая `Componenta\Config\ContainerValue` с экземпляром `Componenta\DI\Container` и переданной конфигурацией. Для приложений с провайдерами конфигурации см. [руководство по началу работы](docs/ru/guide/getting-started.md#создание-контейнера).

## Обзор публичного API

Методы `get()` и `has()` реализуют PSR-11. Остальные методы — расширения, предоставляемые `Componenta\DI\Container`.

| API | Назначение |
| --- | --- |
| `get()`, `has()` | Получить общий локальный результат (кешируемый по запрошенному идентификатору) или обратиться к внешнему контейнеру, которому принадлежит запись; проверить наличие записи. `has()` не гарантирует успешного разрешения. |
| `make()` | Разрешить объект с дополнительными аргументами через локальный механизм создания, минуя общие результаты, поиск этой записи во внешних контейнерах и делегаторы. Результат должен быть объектом; фабрика может намеренно вернуть существующий экземпляр. |
| `call()`, `resolve()` | Вызвать функцию или метод с внедрением зависимостей либо разрешить callable без вызова. |
| `makeLazy()`, `makeProxy()` | Создать ленивый объект (инициализируется на месте) или виртуальный прокси (использует отдельный экземпляр). |
| `set()`, `alias()`, `delegator()` | Изменить локальные привязки и обработчики их результатов, сбросив затронутые общие значения. |
| `addContainer()`, `notifyExternalEntriesChanged()` | Подключить внешние PSR-11-контейнеры и уведомить DI после изменения записей уже зарегистрированного контейнера. |

Регистрируйте значения, фабрики, декларативные определения классов, invokable-классы (создаются без внедрения аргументов), псевдонимы и делегаторы через определения зависимостей. Локальные явные привязки имеют приоритет над локальным автоматическим разрешением. Для незащищённых идентификаторов зарегистрированные внешние контейнеры проверяются до локального поиска и самостоятельно управляют общими результатами. Защищённые системные идентификаторы нельзя заменить или перекрыть. Явные фабрики и декларативные определения классов не запускают DI-атрибуты создаваемого объекта автоматически.

Для преобразования HTTP-запросов используются атрибуты параметров DI и явно переданный серверный запрос PSR-7. Для валидации DTO зарегистрируйте провайдер валидации: без него данные DTO не валидируются автоматически. Стандартная фабрика ленивых объектов требует хотя бы одного нестатического свойства с хранилищем значения; перед использованием отложенной инициализации см. [ограничения ленивых объектов](docs/ru/guide/lazy-objects.md).

## Документация

- [Определения зависимостей](docs/ru/guide/definitions.md) · [Интерфейс контейнера](docs/ru/guide/container.md)
- [Атрибуты](docs/ru/guide/attributes.md) · [Справочник атрибутов](docs/ru/guide/attribute-reference.md) · [Обработка PSR-7-запросов](docs/ru/guide/request-mapping.md)
- [Ленивые объекты](docs/ru/guide/lazy-objects.md) · [Точки расширения](docs/ru/guide/extensions.md) · [Поведение и исключения](docs/ru/guide/runtime.md)
- [Миграция определений с DI 5](docs/ru/migrations/di6-definitions.md) · [Миграция функций обратного вызова и объединений типов](docs/ru/migrations/di6-callbacks.md)

[Полная документация](docs/ru/index.md) · [Справочник публичного API](docs/ru/api/index.md) · [Ограничения совместимости Composer](composer.json) · [MIT](LICENSE)
