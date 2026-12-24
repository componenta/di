# Исключения и сведения об ошибках

Классы исключений находятся в пространстве имён `Componenta\DI\Exception`. `ExceptionInterface` расширяет `Throwable` и `ContainerExceptionInterface` стандарта PSR-11. При преобразовании чужого исключения исходная причина доступна через `getPrevious()`. При явном вызове `call()` после начала нативного вызова ошибки привязки аргументов PHP и исключения из тела вызываемой функции передаются без изменения. Граница подготовки вызова описана в [справочнике callable](callables.md).

| Тип | Причина и открытые данные |
| --- | --- |
| `ExceptionInterface` | Общий интерфейс исключений библиотеки. |
| `NotFoundException` | Запись с указанным идентификатором не найдена; свойство `$id`, метод `forService(string $id, ?Throwable $previous = null)`. Реализует `NotFoundExceptionInterface` стандарта PSR-11. См. правила поиска и создания ниже. |
| `ResolutionException` | Ошибка создания службы, разрешения параметра или свойства; методы `forService()`, `forMissingService()`, `forNonObject()`, `forParameter()`, `forProperty()`. |
| `CircularDependencyException` | Цикл между службами или псевдонимами; свойство `$chain`, методы `forService(array $chain)`, `forAlias(array $chain)`. |
| `ConcurrentResolutionException` | Несовместимое одновременное создание общего значения; `forService(string $id)`. |
| `InvalidConfigurationException` | Недопустимое определение или конфигурация; `forSelfReferencingAlias()`, `forInvalidDefinition()`, `forUnsupportedDefinition()`. |
| `AttributeCompositionException` | Несовместимое сочетание атрибутов; наследует `InvalidConfigurationException`. |
| `DelegatorException` | Ошибка обработчика результата; свойство `$entryId`, метод `forEntry(string $id, Throwable $previous)`. |
| `InvalidCallableException` | Неправильное описание функции или метода; свойства `$callableType`, `$callableDescription`; методы `forValue()`, `forMethod()`, `forNonInvokable()`, `forMissingService()`. |
| `MutationRetirementException` | Изменение уже применено, но освобождение заменённых значений не удалось; `$id` допускает `null`, `$causes` — непустой упорядоченный список исключений. `getPrevious()` возвращает первую причину. Наследует `InvalidConfigurationException`. |
| `RequestDataConflictException` | Разные значения одного поля из различных источников запроса; `$key`, `$existingSource`, `$incomingSource`. |
| `RequestParameterSourceConflictException` | Поле HTTP-запроса конфликтует с явно указанным источником параметра объекта; `$dtoClass`, `$key`, `$source`, `$parameter`. |
| `ParameterDiagnostic` | Неизменяемые данные о параметре: `$name`, `$position`, `$type`, `$context`. |
| `PropertyDiagnostic` | Неизменяемые данные о свойстве: `$name`, `$class`, `$type`. |

## Ошибки поиска и создания

`Container::get($id)` различает отсутствие запрошенной записи (`NotFoundException`) и ошибку разрешения выбранной записи. Исключение об отсутствии записи из вложенного поиска, фабрики, делегатора или внешнего контейнера, объявившего наличие записи, оборачивается в `ResolutionException` для запрошенного идентификатора с сохранением причины в `getPrevious()`. Другие исключения DI могут передаваться непосредственно. Метод `has()` может считать запись известной, даже если её разрешение завершится ошибкой.

`Container::make($entry)` — операция создания объекта, а не поиск PSR-11. Она может передать исходный `NotFoundException` DI при отсутствии зависимости без изменения его идентификатора. Не следует считать любое исключение `NotFoundException` из `make()` доказательством отсутствия запрошенного класса или определения. Проверяйте исключение и его причину.

### Источники значений атрибутов

Если обязательный ключ `#[Env]` отсутствует, `ResolutionException` сообщает имя переменной и указывает параметр либо свойство с объявившим его классом. Для параметра доступны типы переданных и уже разрешённых аргументов. Если значение есть, но преобразование не удалось, `getPrevious()` сохраняет ошибку преобразования. Значение по умолчанию из атрибута применяется только при отсутствии ключа.

В штатной сборке контейнер защищает `Config` и снимок `Environment` от замены. Соберите контейнер с исправленным снимком. Если вы зарегистрировали `EnvHandler` с отдельным источником PSR-11, при повторном разрешении обработчик снова прочитает этот источник.

Для отсутствующей зависимости `#[EntryId]` действуют правила поиска и создания выше. Например, если при `get('client')` не хватает `storage.primary`, исключение указывает на `client`, а его причина — на `storage.primary`. Зарегистрируйте зависимость через `set('storage.primary', $storage)` и повторите запрос. При неудачном немедленном создании общий экземпляр клиента не сохраняется. Для уже выданных отложенных объектов см. [повторную инициализацию](../guide/lazy-objects.md).

## Данные ResolutionException

Конструктор принимает сообщение `$message`, необязательные `ParameterDiagnostic $parameter`, `PropertyDiagnostic $property` и исходное исключение `$previous`. Кроме того, доступны скопированные сведения: `parameterName`, `parameterPosition`, `parameterType`, `parameterContext`, `propertyName`, `propertyClass`, `propertyType`, `serviceId`, `providedParameterTypes`, `resolvedParameterTypes`, `actualType`. Для их хранения не требуется сохранять исходный запрос или создаваемый объект.

```php
use Componenta\DI\Exception\{MutationRetirementException, ResolutionException};

try {
    $container->make(Service::class);
} catch (ResolutionException $error) {
    // Проверьте $error->serviceId, $error->parameter либо getPrevious().
}

try {
    $container->set('service', new Service());
} catch (MutationRetirementException $error) {
    // Изменение применено; изучите $error->id и $error->causes.
}
```

`MutationRetirementException` следует перехватывать раньше общего `InvalidConfigurationException`. Ошибка проверки до применения изменений сохраняет предыдущую привязку. Независимо завершённые вложенные изменения не отменяются.

## Точные сигнатуры исключений


```php
// ResolutionException
public function __construct(
    string $message,
    ?ParameterDiagnostic $parameter = null,
    ?PropertyDiagnostic $property = null,
    ?string $parameterName = null,
    ?int $parameterPosition = null,
    ?string $parameterType = null,
    ?string $parameterContext = null,
    ?string $propertyName = null,
    ?string $propertyClass = null,
    ?string $propertyType = null,
    ?string $serviceId = null,
    array $providedParameterTypes = [],
    array $resolvedParameterTypes = [],
    ?string $actualType = null,
    ?Throwable $previous = null,
);
public static function forParameter(
    ReflectionParameter $parameter,
    ?string $reason = null,
    array $providedParameters = [],
    array $resolvedParameters = [],
    ?Throwable $previous = null,
): self;
public static function forProperty(
    ReflectionProperty $property,
    ?string $reason = null,
    ?Throwable $previous = null,
): self;
public static function forService(string $id, Throwable $previous): self;
public static function forMissingService(string $id): self;
public static function forNonObject(string $id, string $actualType): self;
```


| Тип | Конструктор |
| --- | --- |
| `NotFoundException` | `__construct(string $id, string $message = '', ?Throwable $previous = null)` |
| `CircularDependencyException` | `__construct(array $chain, string $message = '', ?Throwable $previous = null)` |
| `DelegatorException` | `__construct(string $message, ?string $entryId = null, ?Throwable $previous = null)` |
| `InvalidCallableException` | `__construct(mixed $callable, string $message = '', ?Throwable $previous = null)` |
| `MutationRetirementException` | `__construct(?string $id, array $causes)` |
| `RequestDataConflictException` | `__construct(string\|int $key, string $existingSource, string $incomingSource, ?Throwable $previous = null)` |
| `RequestParameterSourceConflictException` | `__construct(string $dtoClass, string $key, string $source, ?string $parameter = null)` |
| `ParameterDiagnostic` | `__construct(string $name, int $position, ?string $type, string $context)` |
| `PropertyDiagnostic` | `__construct(string $name, string $class, ?string $type)` |

У остальных исключений без собственного конструктора действуют унаследованные сигнатуры PHP. Методы создания исключений конфигурации и вызова:

```php
// InvalidConfigurationException
public static function forSelfReferencingAlias(string $alias): self;
public static function forInvalidDefinition(DefinitionInterface $definition): self;
public static function forUnsupportedDefinition(
    DefinitionInterface $definition,
    string $resolverClass,
): self;

// InvalidCallableException
public static function forValue(mixed $callable, ?Throwable $previous = null): self;
public static function forMethod(string $class, string $method): self;
public static function forNonInvokable(string $class): self;
public static function forMissingService(string $id, ?Throwable $previous = null): self;
```

См. [Поведение контейнера](../guide/runtime.md) и [Обработка HTTP-запросов](../guide/request-mapping.md).
