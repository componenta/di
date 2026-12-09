# Componenta DI

[English](README.md)

Контейнер внедрения зависимостей, соответствующий [PSR-11](https://www.php-fig.org/psr/psr-11/), с автоматическим разрешением зависимостей конструктора, явными привязками, вызовом функций и методов, атрибутами PHP и нативными ленивыми объектами.

## Установка

Требуется PHP `^8.5.13`, Componenta Config `^4.0`, Reflection `^3.1` и Validation `^3.1 || ^4.0`. Composer устанавливает необходимые зависимости. Для корректного поведения валидации HTTP-запросов используйте DI 6.0.1 или более позднюю совместимую версию.

```bash
composer require "componenta/di:^6.0"
```

## Быстрый старт

Сохраните пример в `greeting.php` рядом с `composer.json` приложения и выполните `php greeting.php`. Контейнер разрешит зависимость по типу и передаст явно заданный аргумент `name`.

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

echo $container->call(
    static fn(Greeting $greeting, string $name): string => $greeting->message($name),
    ['name' => 'Ada'],
), PHP_EOL;

echo $container->make(Greeting::class, ['prefix' => 'Welcome'])->message('Ada'), PHP_EOL;
```

Результат:

```text
Hello, Ada!
Welcome, Ada!
```

`ContainerFactory::create()` принимает runtime-конфигурацию `Config` и отдельные определения зависимостей `DependencyDefinitions`, возвращая `ContainerValue` с контейнером и переданной конфигурацией. Для приложений с провайдерами конфигурации см. [руководство по началу работы](docs/ru/guide/getting-started.md).

## Публичный API

| API | Назначение |
| --- | --- |
| `get()`, `has()` | Получить общий результат локальной привязки или проверить, известна ли она контейнеру. Наличие привязки не гарантирует успешного разрешения. |
| `make()` | Создать объект с дополнительными аргументами, минуя общие локальные значения и делегаторы. Фабрика может намеренно вернуть существующий объект. |
| `call()`, `resolve()` | Вызвать функцию или метод с внедрением зависимостей либо разрешить callable без вызова. |
| `makeLazy()`, `makeProxy()` | Создать нативный ленивый объект или виртуальный прокси. |
| `set()`, `alias()`, `delegator()` | Изменить локальные привязки и обработчики их результатов. |
| `addContainer()`, `notifyExternalEntriesChanged()` | Подключить внешние PSR-11-контейнеры и уведомить об изменении их привязок. |

Регистрируйте службы, фабрики, декларативные определения классов, invokable-классы, псевдонимы и делегаторы через определения зависимостей. Явные привязки имеют приоритет над автоматическим разрешением. Явные фабрики и декларативные определения классов не запускают DI-атрибуты создаваемого объекта автоматически.

Для преобразования HTTP-запросов используются явные PSR-7-атрибуты параметров и переданный запрос; валидация DTO требует зарегистрированного провайдера валидации. Стандартная фабрика ленивых объектов требует наличия в классе хотя бы одного нестатического свойства с хранилищем значения.

## Документация

- [Определения зависимостей](docs/ru/guide/definitions.md) · [Интерфейс контейнера](docs/ru/guide/container.md)
- [Атрибуты](docs/ru/guide/attributes.md) · [Справочник атрибутов](docs/ru/guide/attribute-reference.md) · [Обработка PSR-7-запросов](docs/ru/guide/request-mapping.md)
- [Ленивые объекты](docs/ru/guide/lazy-objects.md) · [Точки расширения](docs/ru/guide/extensions.md) · [Поведение и исключения](docs/ru/guide/runtime.md)
- [Миграция определений с DI 5](docs/ru/migrations/di6-definitions.md) · [Миграция функций обратного вызова и объединений типов](docs/ru/migrations/di6-callbacks.md)

[Полная документация](docs/ru/index.md) · [Справочник публичного API](docs/ru/api/index.md) · [MIT](LICENSE)
