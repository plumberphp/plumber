---
description: "The plumber-php agent skill, the plumber-mcp server, llms.txt, and copy-paste prompts for starting a project with Claude Code."
---

# AI agents

plumber-php gives a coding agent three things, each answering a different question:

| | Answers | Install |
| --- | --- | --- |
| [Agent skill](#agent-skill) | How plumber-php code is written: rules, API, review checklist | `npx skills add nandordudas/plumber-php` |
| [MCP server](#mcp-server) | What *this* app is: its routes, its container, its responses | `composer require --dev nandordudas/plumber-mcp` |
| [llms.txt](#docs-for-llms) | Everything else in these docs, as plain text | nothing: `https://nandordudas.github.io/plumber-php/llms.txt` |

## Agent skill

The repository ships an [agent skill](https://agentskills.io) (`skills/plumber-php`) for Claude Code,
Cursor, Codex, OpenCode and GitHub Copilot. It triggers when the agent works on a plumber-php app: the
composition root, routes, handlers, middleware, container bindings, events, repositories, entry scripts.

::: code-group

```sh [skills CLI]
# from GitHub, for the agents you use (see `npx skills add --help`)
npx skills add nandordudas/plumber-php
npx skills add nandordudas/result-php # the Result library plumber-php's errors build on
```

```sh [Composer]
# the skill is included in the package, so it matches the installed version
mkdir -p .claude/skills
ln -s ../../vendor/nandordudas/plumber-php/skills/plumber-php .claude/skills/plumber-php
```

:::

| File | Loaded | Contents |
| --- | --- | --- |
| `SKILL.md` | whenever the agent works on the app | the composition root, adding a dependency, writing an endpoint, worker mode, review checklist, gotchas |
| `references/api.md` | before using an API it hasn't used yet | App, routes, handler arguments and return values, Responder, errors, middleware, container, events, runtimes |
| `references/database.md` | before writing a repository or SQL | plumber-database drivers, queries, transactions, domain errors, reconnects |

## MCP server

[plumber-mcp](https://github.com/nandordudas/plumber-mcp) loads your app from `bootstrap.php` and lets the
agent ask the **running app** instead of guessing from source.

```sh
composer require --dev nandordudas/plumber-mcp
claude mcp add --scope project plumber -- php vendor/bin/plumber-mcp bootstrap.php
```

`--scope project` writes `.mcp.json`; commit it, and teammates are asked to approve the server on first
use. Other clients take the same command in their `mcpServers` file (`.cursor/mcp.json` for Cursor):

```json
{
    "mcpServers": {
        "plumber": { "command": "php", "args": ["vendor/bin/plumber-mcp", "bootstrap.php"] }
    }
}
```

| Tool | Answers | Side effects |
| --- | --- | --- |
| `app_info` | PHP version, bootstrap path, debug flag, route count, plumber package versions | none |
| `list_routes` | every route in matching order: methods, pattern, name, handler, middleware | none |
| `match_route` | which route `METHOD /path` reaches and its parameters, or 404 / 405 | none |
| `route_url` | a named route's URL | none |
| `resolve_service` | what the container builds for an id, or the container's error | runs the binding's factory |
| `send_request` | status, headers and body of a request sent through the app in-process | **real**: writes are written |

The app is loaded when the server starts. After changing `bootstrap.php` or a route, reconnect it: `/mcp`
in Claude Code, then **Reconnect**. Point it at a development database: `send_request` runs the real app.

## Docs for LLMs

The site follows [llmstxt.org](https://llmstxt.org):

- [`/llms.txt`](https://nandordudas.github.io/plumber-php/llms.txt): the page index, one line per page;
- [`/llms-full.txt`](https://nandordudas.github.io/plumber-php/llms-full.txt): every page in one file;
- every page as Markdown: add `.md` to its URL, for example
  [`/guide/container.md`](https://nandordudas.github.io/plumber-php/guide/container.md).

## Start a project with Claude Code

A playbook from an empty folder to a tested API. Run the shell steps yourself; paste the prompts into
Claude Code. Each prompt names its own way of checking the result, so the agent knows when it's done.

### 1. Tools

[mise](https://mise.jdx.dev) pins PHP and Node per project. PHP 8.5 comes with Composer; Node runs the
skills CLI. The first PHP install compiles from source and takes a few minutes.

```sh
curl https://mise.run | sh                       # once per machine, see mise.jdx.dev for other installs
curl -fsSL https://claude.ai/install.sh | bash   # Claude Code, see code.claude.com/docs/en/setup
```

### 2. The project folder

```sh
mkdir my-api && cd my-api
git init
mise use php@8.5 node@lts                        # writes mise.toml: everyone gets the same PHP
composer init --name acme/my-api --type project --no-interaction
composer config allow-plugins.pestphp/pest-plugin true
composer config allow-plugins.carthage-software/mago true
composer config allow-plugins.php-http/discovery false   # pulled in by the MCP SDK; not needed
composer require nandordudas/plumber-php
composer require --dev nandordudas/plumber-mcp pestphp/pest carthage-software/mago
```

### 3. Skills

```sh
npx skills add nandordudas/plumber-php
npx skills add nandordudas/result-php
```

Then start Claude Code in the folder: `claude`.

### 4. Prompts

Paste them in order; each builds on the one before.

**Prompt 1: scaffold**

```md
Use the plumber-php skill. Scaffold a JSON API in this folder:
- composer.json: PSR-4 autoload `App\` → src/, `Tests\` → tests/ (autoload-dev)
- bootstrap.php: the composition root, returns the App with debug from APP_DEBUG
- public/index.php: runs the app with SapiRuntime
- a GET /up route answering {"status":"ok"}
- composer scripts: serve (php -S 127.0.0.1:8080 -t public), test (pest),
  lint (mago lint), analyze (mago analyze), check (all of them)
- a Pest test that requires bootstrap.php and sends GET /up through $app->handle()
Done when composer check passes. Then run /init.
```

Now connect the MCP server, so the agent can see the app it just wrote:

```sh
claude mcp add --scope project plumber -- php vendor/bin/plumber-mcp bootstrap.php
```

Restart Claude Code (or `/mcp` → **Reconnect**), then:

**Prompt 2: first resource**

```md
Add a users resource:
- GET /users/{id:\d+} and POST /users (name, email)
- a RegisterUser use case and a UserRepositoryInterface with an in-memory
  implementation, bound in bootstrap.php
- domain code returns Results with typed errors: UserNotFound, InvalidInput,
  EmailTaken; the controller maps them to 404, 422 and 409
- Pest tests for every status
After changing routes, ask me to reconnect the plumber MCP server, then check
the routes with list_routes and every status with send_request. Done when composer check passes and send_request shows
201, 404, 409 and 422.
```

**Prompt 3: database**

```md
Store users in SQLite with nandordudas/plumber-database:
- bind DatabaseInterface in bootstrap.php to a file database from DB_PATH
  (default var/app.db)
- database/001_users.sql with a unique email, applied by a composer script
  `migrate`
- PdoUserRepository mapping RowNotFound to UserNotFound and
  ConstraintViolation to EmailTaken
- USER_STORAGE=memory keeps the in-memory repository, and the tests use it
Use resolve_service to confirm UserRepositoryInterface resolves to the PDO
repository. Done when composer check passes and a duplicate email answers 409
through send_request.
```

**Prompt 4: review**

```md
Review the project against the plumber-php skill's review checklist and fix
every item that fails. List what you changed and why.
Done when composer check passes.
```

**Prompt 5: worker mode**

```md
Add nandordudas/plumber-frankenphp: a worker.php running the app with
FrankenPhpWorkerRuntime, and a Dockerfile and compose.yaml following
https://nandordudas.github.io/plumber-php/guide/docker.md.
Check every set() binding and middleware for per-request state, and explain
each one you find. Done when docker compose up answers GET /up.
```

### What to commit

`mise.toml`, `.mcp.json`, `CLAUDE.md` (from `/init`) and the installed skills, along with the code: the
next person, or the next agent session, starts with the same tools and rules.
