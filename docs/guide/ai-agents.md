---
description: "Give a coding agent the Plumber PHP skills, the plumberphp/mcp server and llms.txt: what each answers, and how to start a project with Claude Code."
---

# AI agents

Plumber PHP gives a coding agent three things, each answering a different question:

| | Answers | Install |
| --- | --- | --- |
| [Agent skills](#agent-skills) | How Plumber PHP code is written: rules, API, review checklist | `npx skills add plumberphp/plumber` |
| [MCP server](#mcp-server) | What *this* app is: its routes, container and responses | `composer require --dev plumberphp/mcp` |
| [llms.txt](#docs-for-llms) | Everything else in these docs, as plain text | nothing: `https://plumberphp.dev/llms.txt` |

## Agent skills

Every package ships an [agent skill](https://agentskills.io) in its `skills/` folder, for Claude Code, Cursor,
Codex, OpenCode and GitHub Copilot. Install the ones for the packages you use:

| Skill | Covers |
| --- | --- |
| `plumber-php` | `bootstrap.php`, routes, handlers, middleware, the container, extensions, entry scripts |
| `plumber-events` | listeners, dispatching from use cases |
| `plumber-database` | repositories and SQL, transactions, locks, drivers |
| `plumber-frankenphp` | `worker.php`, the Caddy worker config, worker-safe state |
| `plumber-codegen` | handler constants |
| `plumber-mcp` | which MCP tool answers what |
| `plumber-rabbitmq` | jobs, queue workers, events over RabbitMQ |
| `plumber-redis` | the PSR-16 cache, queued jobs, counters, locks, rate limits |

```sh
npx skills add plumberphp/plumber        # pick the skills (npx skills add --help)
npx skills add plumberphp/result-php     # the Result library expected failures build on

# or link the copy in vendor/, so it matches the installed version
mkdir -p .claude/skills
ln -s ../../vendor/plumberphp/core/skills/plumber-php .claude/skills/plumber-php
```

## MCP server

[`plumberphp/mcp`](/mcp/) loads your app from `bootstrap.php` and lets the agent ask the **running app** instead of
guessing from source: routes, matching, URLs, container bindings and real requests. `send_request` runs the real
app, so a `POST` writes to whatever database it is configured with. For Claude Code:

```sh
claude mcp add --scope project plumber -e APP_DEBUG=1 -- php vendor/bin/plumber-mcp bootstrap.php
```

It builds the app once, so reconnect (`/mcp`) after you change `bootstrap.php`. Other clients: [its page](/mcp/).

## Docs for LLMs

[`/llms.txt`](https://plumberphp.dev/llms.txt) is the page index ([llmstxt.org](https://llmstxt.org)),
[`/llms-full.txt`](https://plumberphp.dev/llms-full.txt) every page in one file, and every page is also Markdown at
its URL plus `.md` (`/guide/container.md`).

## Start a project with Claude Code

```sh
composer create-project plumberphp/starter my-api && cd my-api
git init && composer require --dev plumberphp/mcp
npx skills add plumberphp/plumber && claude
```

Name the skill in each task, and the check that ends it:

```md
Use the plumber-php skill. Add GET /users/{id:\d+} and POST /users (name, email) to bootstrap.php, with a
UserRepositoryInterface bound to an in-memory implementation and Result errors (UserNotFound, InvalidInput,
EmailTaken) mapped to 404, 422 and 409. Done when `composer test` passes with a test for every status.
```

For a 404 you can't explain: "GET /users/42 answers 404 but the route exists. Use match_route, then send_request,
to find where the request is refused, and explain the cause before changing code."

Commit `.mcp.json`, `CLAUDE.md` (from `/init`) and the installed skills with the code: the next session starts with
the same tools and rules.
