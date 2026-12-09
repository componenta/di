# Componenta DI

[English](README.md)

Контейнер внедрения зависимостей, соответствующий [PSR-11](https://www.php-fig.org/psr/psr-11/), с автоматическим разрешением зависимостей конструктора, явными привязками, вызовом функций и методов, атрибутами PHP и нативными ленивыми объектами.

## Установка

Требуется PHP `^8.5.13`. Composer устанавливает Componenta Caster `^1.0`, Config `^4.0`, Reflection `^3.1`, Validation `^3.1 || ^4.0`, PSR Container 2 и PSR HTTP Message 2. Для исправленного поведения валидации HTTP-запросов устанавливайте DI 6.0.1 или более позднюю совместимую версию.

```bash
composer require "componenta/di:^6.0.1"
```

## Быстрый старт

Сохраните пример в `greeting.php` рядом с `composer.json` приложения и выполните `php greeting.php`. Пример получает общий экземпляр службы, вызывает функцию с внедрённой зависимостью и явно заданным аргументом, а затем создаёт отдельный объект с переопределённым аргументом конструктора.

```php
<?php
declare(strict_types=1);

use Componenta\Config\Config;
use Componenta\Config\DependencyDefinitions;
use Componenta\Config\Environment;
use Componenta\DI\ContainerFactory;

require __DIR__ . '/vendor/autoload.php';

final readonly class Greeting
{
    public function __construct(private string $prefix = 'Hello') {}

    public function message(string $name): string
    {
        return $this->prefix . ', ' . $name . '!';
    }
}

$config = new Config([], new Environment([]));
$container = (new ContainerFactory())->create($config, new DependencyDefinitions([]))->container;

echo $container->get(Greeting::class)->message('Ada'), PHP_EOL;

echo $container->call(
    static fn(Greeting $greeting, string $name): string => $greeting->message($name),
    ['name' => 'Grace'],
), PHP_EOL;

echo $container->make(Greeting::class, ['prefix' => 'Welcome'])->message('Ada'), PHP_EOL;
```

Результат:

```text
Hello, Ada!
Hello, Grace!
Welcome, Ada!
```

`ContainerFactory::create()` принимает runtime-конфигурацию `Config` и отдельные определения зависимостей `DependencyDefinitions`, возвращая `ContainerValue` с контейнером и переданной конфигурацией. Для приложений с провайдерами конфигурации см. [руководство по началу работы](docs/ru/guide/getting-started.md#создание-контейнера).

## Обзор публичного API

| API | Назначение |
| --- | --- |
| `get()`, `has()` | Получить общий результат локальной привязки или обратиться к внешнему контейнеру, которому принадлежит запись; проверить доступность записи, в том числе через автоматическое разрешение. `has()` не гарантирует успешного разрешения. |
| `make()` | Создать объект с дополнительными аргументами через локальные определения или автоматическое разрешение, минуя общие значения, поиск этой записи во внешних контейнерах и делегаторы. Фабрика может намеренно вернуть существующий объект. |
| `call()`, `resolve()` | Вызвать функцию или метод с внедрением зависимостей либо разрешить callable без вызова. |
| `makeLazy()`, `makeProxy()` | Создать нативный ленивый объект или виртуальный прокси. |
| `set()`, `alias()`, `delegator()` | Изменить локальные привязки и обработчики их результатов, сбросив затронутые общие значения. |
| `addContainer()`, `notifyExternalEntriesChanged()` | Подключить внешние PSR-11-контейнеры и уведомить DI после изменения записей уже зарегистрированного контейнера. |

Регистрируйте службы, фабрики, декларативные определения классов, invokable-классы, псевдонимы и делегаторы через определения зависимостей. Явные привязки имеют приоритет над автоматическим разрешением. Явные фабрики и декларативные определения классов не запускают DI-атрибуты создаваемого объекта автоматически.

Для преобразования HTTP-запросов используются атрибуты параметров DI и явно переданный серверный запрос PSR-7. Для валидации DTO зарегистрируйте провайдер валидации: без него данные DTO не валидируются автоматически. Стандартная фабрика ленивых объектов требует наличия в классе хотя бы одного нестатического свойства с хранилищем значения.

## Документация

- [Определения зависимостей](docs/ru/guide/definitions.md) · [Интерфейс контейнера](docs/ru/guide/container.md)
- [Атрибуты](docs/ru/guide/attributes.md) · [Справочник атрибутов](docs/ru/guide/attribute-reference.md) · [Обработка PSR-7-запросов](docs/ru/guide/request-mapping.md)
- [Ленивые объекты](docs/ru/guide/lazy-objects.md) · [Точки расширения](docs/ru/guide/extensions.md) · [Поведение и исключения](docs/ru/guide/runtime.md)
- [Миграция определений с DI 5](docs/ru/migrations/di6-definitions.md) · [Миграция функций обратного вызова и объединений типов](docs/ru/migrations/di6-callbacks.md)

[Полная документация](docs/ru/index.md) · [Справочник публичного API](docs/ru/api/index.md) · [Ограничения совместимости Composer](composer.json) · [MIT](LICENSE)
