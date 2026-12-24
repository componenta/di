# Интерфейс контейнера и настройка

Если не указано иное, перечисленные типы принадлежат пространству имён `Componenta\DI`. Полный пример создания контейнера приведён в разделе [«Начало работы»](../guide/getting-started.md).

## ContainerFactory

```php
public function create(Config $config, DependencyDefinitions $dependencies): ContainerValue;
public function createWithTargetedAttributeDiscovery(Config $config, DependencyDefinitions $dependencies): ContainerValue;
```

Оба метода принимают `Componenta\Config\Config` и `Componenta\Config\DependencyDefinitions` и возвращают `Componenta\Config\ContainerValue`. Его публичное свойство `container` доступно только для чтения, объявлено с типом `Psr\Container\ContainerInterface` и при создании этой фабрикой содержит `Componenta\DI\Container`; свойство `config` содержит переданный `Config`. Второй метод ограничивает проверку загрузки классов атрибутов объявлениями текущей цели. Это альтернативный способ обнаружения атрибутов.

`ContainerValue::get(string $id): mixed` передаёт запрос контейнеру. Метод `service(string $id, ?string $type = null): object` проверяет результат по типу `$type`. По умолчанию тип задаёт `$id`. При несовпадении возникает `Componenta\Config\Exception\InvalidContainerValueException`. Метод `findService()` возвращает `null` для отсутствующей записи и проверяет тип зарегистрированной службы по тем же правилам. Подробнее в [справочнике Config](https://github.com/componenta/config/blob/6fbdf331bb095c781bf94c9d052bbe91872efcfb/README.md#container-helpers).

## Container

`Container` реализует интерфейсы `Psr\Container\ContainerInterface`, `FactoryInterface`, `CallableExecutorInterface` и `ProxyFactoryInterface`.

| Метод | Назначение |
| --- | --- |
| `get(string $id): mixed` | Получение общего значения собственной записи либо значения внешнего контейнера. |
| `has(string $id): bool` | Проверка существования идентификатора, не гарантирующая успешного создания. |
| `make(string $entry, array $params = []): object` | Создание объекта через локальное определение или резервный механизм разрешения без повторного использования общего результата, внешнего поиска и делегаторов для этой записи. Вложенные зависимости могут разрешаться обычным способом. |
| `call(mixed $callable, array $params = []): mixed` | Разрешение аргументов и вызов функции или метода. |
| `resolve(mixed $callable): callable` | Получение вызываемого значения без его выполнения. |
| `makeLazy(string $class, callable\|array $initializer): object` | Создание объекта с отложенным заполнением состояния. |
| `makeProxy(string $class, callable\|array $factory): object` | Создание виртуального заместителя. |
| `set(string $id, mixed $entry): void` | Замена готового значения или регистрация определения со сбросом затронутых сохранённых значений. |
| `alias(string $alias, string $target): void` | Создание или изменение псевдонима с проверкой циклов и защищённых идентификаторов. |
| `delegator(string $id, callable\|string\|array $delegator): void` | Добавление обработчика результата собственной записи. |
| `addContainer(ContainerInterface $container): void` | Подключение внешнего контейнера стандарта PSR-11. |
| `notifyExternalEntriesChanged(ContainerInterface $provider, string ...$ids): void` | Уведомление об изменениях указанных записей подключённого контейнера. |

Если передать метод в виде массива, встроенные реализации `call()` и `resolve()` и метод регистрации `delegator()` запоминают объект или класс и имя метода до того, как автозагрузка сможет изменить элементы массива по ссылке. Сам объект сохраняет идентичность, изменения его состояния остаются видны.

`makeLazy()` и `makeProxy()` запоминают получателя и метод при создании отложенного объекта. Это относится к контейнеру, фабрике из `LazyServiceFactoryInterface::lazy()` и отдельно созданной `ProxyFactory`. В PHP 8.5 и 8.6 допустимый массив с квалифицированным именем метода предка вызывает одно `E_DEPRECATED` при создании объекта. При обращении к объекту предупреждение не повторяется. Для вызова метода предка предпочтительно замыкание.

Массив должен задавать допустимый вызов PHP. Если PHP возвращает отрицательный результат проверки, контейнер выбрасывает `TypeError` до создания объекта. Ошибки и исключения самой проверки передаются без изменений. Интерфейсы фабрик по-прежнему требуют `callable`.

При прямом создании контейнера конструктор принимает следующие параметры.

```php
public function __construct(
    EntryResolverInterface $resolver,
    CallableExecutorInterface $callableExecutor,
    array $aliases = [],
    array $services = [],
    ?ProxyFactoryInterface $proxyFactory = null,
);
```

Интерфейс `EntryResolverInterface` из конструктора принадлежит пространству имён `Componenta\DI\Resolver\Entry`. При прямом создании нужно самостоятельно подготовить взаимодействующие компоненты. В приложениях обычно используется `ContainerFactory`, настраивающий встроенные службы.

При обоих способах сборки службу можно передать по её идентификатору или псевдониму. Если два ключа в `$services` ведут к одному идентификатору, сборка завершается с `InvalidConfigurationException`, даже если первое значение равно `null`. Укажите значение один раз, а остальные имена добавьте в таблицу псевдонимов.

Обычный вызов `get()` проверяет внешние контейнеры в порядке регистрации до получения локальных записей, за исключением защищённых идентификаторов и псевдонимов, разрешающихся в них. Локальные делегаторы не обрабатывают внешние результаты. Различие между получением значения и созданием объекта описано в [руководстве](../guide/container.md#получение-значений-и-создание-объектов).

Методы `set()`, `alias()`, `delegator()` и `addContainer()` не позволяют заменить защищённые службы ядра. При изменении привязок сбрасываются затронутые сохранённые значения. `MutationRetirementException` означает, что изменение уже применено, но освобождение заменённых объектов завершилось ошибкой. См. [«Поведение и исключения»](../guide/runtime.md).

## Вспомогательные типы конфигурации

| Тип | Открытые методы и свойства | Назначение |
| --- | --- | --- |
| `Componenta\DI\ConfigKey` | Наследует константы `Componenta\Config\ConfigKey` | Имена разделов конфигурации и зависимостей. |
| `Componenta\DI\Configuration\DependencyConfiguration` | `static normalize(array $dependencies, array $defaultAliases = []): array` | Нормализация определений без создания служб. |
| `DependencyConfiguration` | `static assertShape(array &$dependencies): void` | Проверка структуры и замена исходного массива нормализованными данными после успешной проверки. |
| `FactoryInterface` | `make(string $entry, array $params = []): object` | Узкий интерфейс создания объектов с необязательными аргументами. |

Одна лишь нормализация не доказывает, что фабрика может создать объект. Типы `Config`, `DependencyDefinitions`, `Environment` и `ConfigProvider` предоставляет отдельный пакет `componenta/config`.

### Ключи конфигурации

`ConfigKey` наследует общие строковые константы из Componenta Config:

| Константа | Значение |
| --- | --- |
| `DEPENDENCIES` | `dependencies` |
| `FACTORIES` | `factories` |
| `INVOKABLES` | `invokables` |
| `ALIASES` | `aliases` |
| `DELEGATORS` | `delegators` |
| `SERVICES` | `services` |
| `PARAMETER_RESOLVERS` | `parameter_resolvers` |
| `PARAMETER_RESOLVERS_REPLACE` | `parameter_resolvers_replace` |
| `ATTRIBUTE_DEFINITIONS` | `attribute_definitions` |
| `ATTRIBUTE_DEFINITIONS_REPLACE` | `attribute_definitions_replace` |
| `ATTRIBUTE_CAPABILITIES` | `attribute_capabilities` |

Статический метод `ConfigKey::dependencyKeys(): array` возвращает ключи раздела зависимостей, исключая сам корневой ключ `DEPENDENCIES`. Константа атрибута `Componenta\DI\Attribute\Config::KEY` равна `'config'`: это защищённый псевдоним записи `Componenta\Config\Config`.

## Низкоуровневое создание объектов

`Componenta\DI\Object\ObjectPipeline` содержит:

```php
public function __construct(
    AttributeProcessor $attributes,
    ParametersResolver $parameters,
    ProxyFactoryInterface $proxies,
);
public function prepare(string|ReflectionClass $class): void;
public function canCreate(string|ReflectionClass $class): bool;
public function create(
    string|ReflectionClass $class,
    array|EntryParameters $params = [],
    ?Closure $configure = null,
    ?Closure $resolveParameters = null,
): object;
```

Класс создаёт объекты с разрешением аргументов конструктора и обработкой атрибутов. `prepare()` подготавливает сведения, `canCreate()` проверяет возможность создания, а `create()` принимает готовые параметры или функцию их отложенного предоставления и необязательное действие после инициализации.

Перечисление `Componenta\DI\Object\CreationStrategy` содержит значения `Eager`, `Lazy`, `Proxy`. Способ создания выбирают зарегистрированные обработчики через контекст создания объекта.

## Другие разделы

[Вызов функций](callables.md) · [Определения](definitions.md) · [Отложенное создание](lazy.md) · [Расширения](../guide/extensions.md).
