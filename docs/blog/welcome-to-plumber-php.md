---
title: Welcome to Plumber PHP
description: "Plumber PHP 1.0 is out: a small, strictly typed PHP 8.5 framework for JSON APIs. What it is, why it exists and what this blog will publish."
publishedAt: 2026-12-20T09:00:00+01:00
tags: [announcement, release]
coverAlt: "A blue pipe junction on a dark background, its pipes leading to a copper valve, a pressure gauge, end caps and a tap with a drop of water."
references:
  - title: "PSR-7: HTTP message interfaces, 1. Specification"
    url: https://www.php-fig.org/psr/psr-7/#1-specification
    kind: spec
    note: The request, response, stream and URI contracts that core's own message classes implement.
  - title: "PSR-17: HTTP Factories, 2. Interfaces"
    url: https://www.php-fig.org/psr/psr-17/#2-interfaces
    kind: spec
    note: The six factory interfaces; a new App binds all of them to one shared HttpFactory.
  - title: "PSR-15: HTTP Server Request Handlers, 1.2 Middleware"
    url: https://www.php-fig.org/psr/psr-15/#12-middleware
    kind: spec
    note: The middleware and request handler contracts; App is itself a RequestHandlerInterface.
  - title: "PSR-11: Container interface, 1.1.2 Reading from a container"
    url: https://www.php-fig.org/psr/psr-11/#112-reading-from-a-container
    kind: spec
    note: get() and has(), the two calls behind filling a handler's parameters by type.
  - title: "PHP 8.5 Release Announcement: Clone With"
    url: https://www.php.net/releases/8.5/en.php#clone-with
    kind: docs
    note: clone() with new property values, the with*() pattern core's immutable messages are built on.
  - title: "FrankenPHP: Using FrankenPHP workers, State persistence"
    url: https://frankenphp.dev/docs/worker/#state-persistence
    kind: docs
    note: What a worker resets between requests and what it keeps, which is why boot-time objects hold no request state.
  - title: "Worker mode: State on a shared object"
    url: https://plumberphp.dev/guide/worker-mode#state-on-a-shared-object
    kind: docs
    note: How request state leaks through a shared service in a Plumber app, and how to test for it.
  - title: "Error handling: Expected failures"
    url: https://plumberphp.dev/guide/error-handling#expected-failures
    kind: docs
    note: Mapping each Err of a Result to a response where you have the request; defects are covered further down.
  - title: "Why Plumber PHP: Where it comes from"
    url: https://plumberphp.dev/guide/why#where-it-comes-from
    kind: docs
    note: The author's note this post grew from.
  - title: plumberphp/result-php
    url: https://github.com/plumberphp/result-php
    kind: code
    note: The typed Result<T, E> behind every expected failure in Plumber PHP.
  - title: plumberphp/core on Packagist
    url: https://packagist.org/packages/plumberphp/core
    kind: code
    note: The core package, its PSR requirements and its releases.
---

<llm-only>

# Welcome to Plumber PHP

</llm-only>

Plumber PHP 1.0.0 is out. It is a small, strictly typed PHP 8.5 micro-framework for JSON APIs, and this is its
blog. I'm Nandor, I wrote it, and in this first post I want to say plainly what it is, why I built it when PHP
already has good frameworks, and what you'll read here.

## What it is

The core package, `plumberphp/core`, does the few things every JSON API needs and nothing more:

- **Its own HTTP messages.** Requests, responses and their factories implement PSR-7 and PSR-17; there is no
  third-party message library underneath.
- **PSR-15 middleware** around every request, and a **PSR-11 container** that autowires constructor arguments
  and handler parameters by type.
- **Expected failures as values.** A record that isn't there or an email that's taken comes back as a
  [result-php](/guide/error-handling) `Result` with an `Err` inside, and the caller decides the status. Defects
  throw. You can tell the two apart by reading a signature.
- **Safe in FrankenPHP worker mode.** The app boots once and serves many requests from the same process, so
  nothing built at boot may hold per-request state. Core is written to that rule, and
  [Worker mode](/guide/worker-mode) shows how to keep it in your own code.

Everything that needs a server, a PHP extension or a dependency of its own is a separate package, added to the
app with `$app->extend()`:

<BlogImage id="welcome-to-plumber-php/packages" alt="A pipe network: core in the middle, seven pipes leading out to database, events, frankenphp, redis, rabbitmq, codegen and mcp; database and codegen are drawn as separate pipes that don't connect to core." caption="Core in the middle, seven packages around it. database and codegen don't even need core." />

| Package | What it adds |
| --- | --- |
| [database](/database/) | a PDO layer that returns `Result` values: MySQL, PostgreSQL, SQLite |
| [events](/events/) | PSR-14 events with listeners built by the container |
| [frankenphp](/frankenphp/) | the worker runtime: boot once, serve many |
| [redis](/redis/) | a PSR-16 cache, a job queue and Redis access |
| [rabbitmq](/rabbitmq/) | background jobs with retries, events over a topic exchange |
| [codegen](/codegen/) | typed handler constants, so an IDE completes your routes |
| [mcp](/mcp/) | an MCP server that lets a coding agent ask the running app about itself |

All eight packages share one version. 1.0.0 means the public API is now a promise:
[Versioning](/reference/versioning) says what a minor may and may not change.

## What it looks like

This route comes from the [starter project](https://github.com/plumberphp/plumber/tree/main/examples/starter),
the template you get from `composer create-project plumberphp/starter`. It is the real file, and its tests run
it on every commit:

<<< @/examples/starter/bootstrap.php#list{php}

The handler asks for `DatabaseInterface` by type and the container passes it in. `fetchAll()` returns `Row`
objects with a typed getter per column, the handler maps them to the shape the client sees, and an array return
answers `200` with JSON:

```sh
curl -s localhost:8080/notes
# [{"id":1,"text":"milk","created_at":"…"}]
```

Most of core runs under that one request. The diagram follows it from the worker that booted the app once, through
the PSR-15 middleware, to the container filling in `$db` and the array becoming JSON; its last part shows the two
ways a request fails. Press play for the guided story, or click a participant for its source:

<ArchifyDiagram name="blog/welcome-to-plumber-php/request-journey" title="GET /notes in the starter: boot once, one request, two ways to fail" :height="900" />

A closure is enough to start. When you want controllers, attribute routes and use cases, the [example app](https://github.com/plumberphp/plumber/tree/main/examples/app) has them.

## Why it exists

Plumber PHP is just another framework. Most PHP applications run on Laravel or Symfony, and more and more code is
written by AI agents, so a new micro-framework may matter very little. I built it anyway, out of almost ten years
of seeing flawed solutions, some of them mine. It is the set of patterns I wish I'd had from the start.

It is held to four things, in this order, before it is held to speed:

1. **Stable.** Safe for long-lived workers, with expected failures as values, not surprises.
2. **Secure.** The hostile-request checks pass by default, even when they cost microseconds.
3. **Easy to extend.** A new capability is a package with a narrow dependency, not a bigger core.
4. **Easy to understand.** Strict types, one type per file, documented for whoever reads it next.

Raw speed is not the goal, and I'd rather say that than hide it. The
[benchmarks page](/reference/benchmarks#compared-with-slim-and-flight) runs the same JSON API on Plumber, Slim and
Flight under the same conditions. Where the gap is inside the noise, it says **tie**. Where Plumber loses, it
shows the loss, and a case that failed stays in the table as a failure. A change that makes the framework faster
but harder to read or less safe doesn't go in.

## Built for agents, by a tradesperson's rules

A plumber doesn't forge a new pipe at every job. They are skilled because they know which fitting goes where and
bring it with them. That is the idea behind the name: most JSON APIs need the same plumbing (input validation,
auth, caching, retries, pagination, webhooks, jobs), and nobody should rebuild it from scratch, whether they type
it themselves or ask an agent to.

So Plumber PHP is AI-first in a concrete way:

- Every package ships an **agent skill** in its `skills/` folder: the rules, the API and a review checklist, for
  Claude Code, Cursor, Codex and the rest. `npx skills add plumberphp/plumber` installs them.
- The **[mcp](/mcp/) package** lets an agent ask the running app which routes exist, why a path answers 404, what
  the container resolves and what a real request returns, instead of guessing from source.
- The **[cookbook](/cookbook/)** is a set of ready patterns, each one imported from tested example code, so an
  agent (or you) copies something that works.

Agents help write Plumber PHP too, but the design decisions are mine, and every change passes strict static
analysis and a test suite with a 98% line-coverage gate. In a world where an agent can generate a framework in an
afternoon, I think the ones that still matter are the small, honest ones you can read end to end. I'd like this
to be one of them.

## What this blog will publish

- **The stories behind the cookbook.** A recipe says how; a post says why: the race two buyers lose, the webhook
  that arrives twice, the feed that runs out of memory, and what goes wrong without the fix.
- **Release write-ups.** What changed, why, and what to change in your app, written from the commits.
- **How things are measured.** Where the benchmark numbers come from, what the noise floor is and why a tie is a
  tie.

## Where to start

- [Getting started](/guide/getting-started): build the notes API above on SQLite, step by step.
- [Why Plumber PHP](/guide/why): the author's note this post grew from.
- [The cookbook](/cookbook/): fifteen recipes for common API problems.
- [The starter](https://github.com/plumberphp/plumber/tree/main/examples/starter):
  `composer create-project plumberphp/starter my-api`, with Docker and Fly.io files ready.

Thanks for reading. Issues and questions are welcome on [GitHub](https://github.com/plumberphp/plumber).
