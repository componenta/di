# Componenta DI documentation

[Русская версия](ru/index.md) · [Repository](https://github.com/componenta/di)

Componenta DI is a PSR-11 dependency injection container requiring PHP 8.5.13 or a later compatible PHP 8.x release.

## Guide

- [Getting started](guide/getting-started.md)
- [Dependency definitions](guide/definitions.md)
- [Container API](guide/container.md)
- [Attributes and dependency injection](guide/attributes.md)
- [Built-in attribute reference](guide/attribute-reference.md)
- [PSR-7 request mapping](guide/request-mapping.md)
- [Lazy objects and proxies](guide/lazy-objects.md)
- [Extending the container](guide/extensions.md)
- [Runtime behavior and exceptions](guide/runtime.md)

## Public API reference

[Public classes, interfaces, methods, attributes and exceptions](api/index.md), organized by purpose. Types in `Componenta\DI\Internal` are implementation details.

## Migrating from version 5

- [Definitions and extension interfaces](migrations/di6-definitions.md)
- [Callbacks and union autowiring](migrations/di6-callbacks.md)

## Running checks

`composer test` runs the container tests. `composer test-coverage` measures coverage of `src` with the same suite. On Linux, `composer check-release` runs static analysis and the separate `Release` suite for the tag and publication scripts. Use `composer test-release` for the tests alone. They require Bash and Git, use temporary local repositories and simulate the GitHub CLI. A skipped release check fails the suite.

