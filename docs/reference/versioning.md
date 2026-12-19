---
description: "What Plumber PHP 1.x keeps stable: one version for every plumberphp/* package, semantic versioning, what counts as public API, deprecations, and which releases get fixes."
---

# Versioning

Every `plumberphp/*` package shares one version, and a release tags them all together. From 1.0.0 they follow
[semantic versioning](https://semver.org/):

- a **patch** (1.0.1) fixes bugs and security issues;
- a **minor** (1.1.0) adds API and may deprecate some, and code written for 1.0 keeps working;
- a **major** (2.0.0) is the only release that breaks the promise below.

Require each package at `^1.0`. A pre-release (`1.1.0-RC1`) promises nothing.

## Public API

Every class, interface, enum, function, constant, property and method outside an `Internal\` namespace that
isn't tagged `@internal`. Also:

- **Parameter names.** Named arguments are the documented idiom (`new JsonBodyParser(maxBytes: 65_536)`), so
  renaming a parameter is a break.
- **Enum cases.** Adding one is a major: it breaks an exhaustive `match`.
- **The command lines** of `plumber-codegen` and `plumber-mcp`, the MCP tool names and input schemas, the
  generated constants' format, and the database's `DB_*` environment variables. For `plumberphp/mcp` and
  `plumberphp/codegen` that is the whole promise: their PHP classes are internal.
- **The error body:** `{"error": …}`, plus `exception` in debug mode.
- **The documented defaults:** `JsonBodyParser` is opt-in and reads at most 128 KiB, a FrankenPHP worker serves
  requests until FrankenPHP stops it (`maxRequests: 0`), an `OPTIONS` request without a route is a 405, and
  `X-Forwarded-*` headers are ignored.

Not covered: the text of messages and exceptions, the log line format, the wording of the docs and skills, the
tests and the examples.

## Interfaces

The interfaces you implement gain methods only in a major: `ExtensionInterface`, `RuntimeInterface`,
`EmitterInterface`, `DriverInterface`, `ResettableDriverInterface`, `ConnectionInterface` and
`DatabaseInterface`. `RouterInterface` and `RowsInterface` are for type hints: implementing them yourself is
unsupported, and a minor may add methods to them.

## Dependencies

A new major of a library whose types appear in Plumber's signatures (`plumberphp/result-php`, the `psr/*`
interfaces, Predis) ships only in a Plumber major. A minor may raise the lowest supported version of a
dependency within its major.

## Deprecations

A minor may deprecate an API. It gets PHP's native `#[\Deprecated]` attribute, which static analysis reports
and which raises `E_USER_DEPRECATED` when called, and it keeps working, delegating to its replacement, until the
next major removes it. [Upgrading](/guide/upgrading) lists each deprecation with what to use instead.

## Supported releases

Fixes, security fixes included, land on the latest minor only. Upgrading within 1.x is safe, so that is how you
get them. 1.x needs PHP 8.5 or later; a PHP version is dropped only in a minor, after its upstream end of life.
Report a vulnerability privately, as the
[security policy](https://github.com/plumberphp/plumber/security/policy) describes.
