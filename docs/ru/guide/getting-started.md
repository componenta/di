# Начало работы

## Требования и установка

Устанавливайте DI 6.0.1 или более позднюю совместимую версию ветки 6.x. Требуются PHP `^8.5.13` и Componenta Config 4. Команда ниже ограничивает выбор совместимой основной версией и исключает DI 6.0.0 с известным дефектом валидации HTTP-запросов.

```bash
composer require "componenta/di:^6.0.1"
```

Composer автоматически устанавливает зависимости приложения. Ограничения версий и несовместимости приведены в [README](../../../README.ru.md#установка), полный перечень требований пакета — в [composer.json](../../../composer.json). Минимальный выпуск PHP 8.5.13 содержит исправление ошибок области видимости и доступности методов при использовании ссылок на функции в атрибутах примесей.

## Создание контейнера

`Componenta\Config\ConfigFactory` вызывает провайдеры конфигурации и возвращает композицию, содержащую конфигурацию приложения в `Config` и отдельные определения зависимостей в `DependencyDefinitions`. Оба объекта передаются в `Componenta\DI\ContainerFactory::create()`. Возвращаемый `ContainerValue` содержит тот же `Config` и созданный `Container`. Его метод `get()` принимает необязательный ожидаемый класс или интерфейс и при несоответствии результата выбрасывает `InvalidContainerValueException` из Componenta Config. Для методов DI, таких как `make()` и `call()`, используйте свойство `container`; см. [справочник фабрики контейнера](../api/container.md#containerfactory).

Этот пример дополняет [быстрый старт из README](../../../README.ru.md#быстрый-старт) явной фабрикой и конфигурацией приложения. Сохраните его как `configured-greeting.php` рядом с `composer.json` приложения и запустите `php configured-greeting.php`.

```php
<?php

declare(strict_types=1);

use Componenta\Config\ConfigFactory;
use Componenta\Config\ConfigProvider;
use Componenta\Config\ContainerValue;
use Componenta\Config\Environment;
use Componenta\DI\Container;
use Componenta\DI\ContainerFactory;

require __DIR__ . '/vendor/autoload.php';

final readonly class Greeting
{
    public function __construct(public string $message) {}
}

final class AppConfigProvider extends ConfigProvider
{
    protected function getConfig(): array
    {
        return ['greeting.prefix' => 'Привет'];
    }

    protected function getFactories(): array
    {
        return [
            Greeting::class => static fn(
                ContainerValue $context,
                array $params,
            ): Greeting => new Greeting(
                ($params['prefix'] ?? $context->config->string('greeting.prefix')) . '!',
            ),
        ];
    }
}

$environment = new Environment([]);
$composition = (new ConfigFactory())->create(
    $environment,
    new AppConfigProvider(),
);
$context = (new ContainerFactory())->create(
    $composition->config,
    $composition->dependencies,
);
/** @var Container $container */
$container = $context->container;

$shared = $context->get(Greeting::class, Greeting::class);
$fresh = $container->make(Greeting::class, ['prefix' => 'Добро пожаловать']);

echo $shared->message, PHP_EOL;
echo $fresh->message, PHP_EOL;
```

Ожидаемый результат:

```text
Привет!
Добро пожаловать!
```

Фабрика получает `ContainerValue $context` и массив аргументов вызова. Метод `get()` возвращает общий локальный результат; `make()` разрешает отдельный объект с переданными аргументами и не заменяет общий результат. Фабрика может намеренно вернуть существующий экземпляр.

В примере намеренно передаётся пустой `Environment`. Для получения снимка окружения выполнения используйте `Environment::fromGlobals()`, для загрузки dotenv-файлов из каталога скрипта и переменных окружения — `(new \Componenta\Config\Loader\EnvLoader(__DIR__))->load()`. Config 4 читает `.env`, затем `.env.local`; по умолчанию существующие переменные процесса имеют приоритет. Загрузка файлов не изменяет глобальные переменные PHP.

## Объединение конфигурации

`ConfigFactory` вызывает провайдеры в указанном порядке; каждый возвращает массив конфигурации или итерируемую последовательность массивов. Зарезервированный раздел `dependencies` отделяется от конфигурации приложения. При объединении разделов зависимостей действуют следующие правила:

- фабрики, псевдонимы, готовые службы и обработчики параметров объединяются по ключам; более поздняя запись заменяет предыдущую;
- классы с созданием без внедрения: элементы с числовыми ключами добавляются, а с именованными ключами заменяются;
- цепочки обработчиков результата, определения атрибутов и ограничения их сочетаний добавляются в порядке поставщиков;
- для признаков полной замены обработчиков параметров и определений атрибутов действует последнее явно заданное логическое значение; возврат `null` соответствующим методом провайдера сохраняет предыдущее значение.

`ContainerFactory::create()` проверяет и нормализует объединённый `DependencyDefinitions` при сборке контейнера. Повторного вызова поставщиков конфигурации не происходит.

При необходимости переопределяйте следующие защищённые методы `Componenta\Config\ConfigProvider`. Метод `getConfig()` не должен содержать зарезервированный корневой ключ `dependencies`; разделы зависимостей задаются остальными методами.

```text
getConfig(): array
getFactories(): array
getServices(): array
getInvokables(): array
getAliases(): array
getDelegators(): array
getParameterResolvers(): array
shouldReplaceParameterResolvers(): ?bool
getAttributeDefinitions(): array
shouldReplaceAttributeDefinitions(): ?bool
getAttributeCapabilities(): array
```

Способы объявления зависимостей описаны в разделе [«Определения зависимостей»](definitions.md).
