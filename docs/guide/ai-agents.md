---
description: "The Plumber PHP agent skills, the plumberphp/mcp server, llms.txt, and copy-paste prompts for starting a project with Claude Code."
---

# AI agents

Plumber PHP gives a coding agent three things, each answering a different question:

| | Answers | Install |
| --- | --- | --- |
| [Agent skills](#agent-skills) | How Plumber PHP code is written: rules, API, review checklist | `npx skills add plumberphp/plumber` |
| [MCP server](#mcp-server) | What *this* app is: its routes, its container, its responses | `composer require --dev plumberphp/mcp` |
| [llms.txt](#docs-for-llms) | Everything else in these docs, as plain text | nothing: `https://plumberphp.dev/llms.txt` |

## Agent skills

Every package ships an [agent skill](https://agentskills.io) in its `skills/` folder, for Claude Code,
Cursor, Codex, OpenCode and GitHub Copilot. Install the ones for the packages you use.

| Skill | Package | Triggers on |
| --- | --- | --- |
| `plumber-php` | core | the composition root, routes, handlers, middleware, container bindings, extensions, entry scripts |
| `plumber-events` | [events](/events/) | registering listeners, dispatching from use cases, writing listeners |
| `plumber-database` | [database](/database/) | repositories and SQL, transactions, locks, domain errors, drivers |
| `plumber-frankenphp` | [frankenphp](/frankenphp/) | `worker.php`, the Caddy worker config, state that must survive worker mode |
| `plumber-codegen` | [codegen](/codegen/) | route-handler constants, adding or renaming a controller method, setting up the generator |
| `plumber-mcp` | [mcp](/mcp/) | which MCP tool answers what, and setting the server up |
| `plumber-rabbitmq` | [rabbitmq](/rabbitmq/) | dispatching jobs, job handlers and worker scripts, publishing and subscribing to events |
| `plumber-redis` | [redis](/redis/) | the PSR-16 cache, queued jobs, counters, locks and rate limits |

::: code-group

```sh [skills CLI]
# from GitHub, for the agents you use; pick the skills (see `npx skills add --help`)
npx skills add plumberphp/plumber
npx skills add plumberphp/result-php # the Result library Plumber PHP's errors build on
```

```sh [Composer]
# each skill is included in its package, so it matches the installed version
mkdir -p .claude/skills
ln -s ../../vendor/plumberphp/core/skills/plumber-php .claude/skills/plumber-php
ln -s ../../vendor/plumberphp/database/skills/plumber-database .claude/skills/plumber-database
```

:::

The core skill keeps its API reference in `references/api.md`, loaded before the agent uses an API it
hasn't used yet.

## MCP server

[`plumberphp/mcp`](/mcp/) loads your app from `bootstrap.php` and lets the agent ask the
**running app** instead of guessing from source: routes, matching, URLs, container bindings and real
requests. `send_request` runs the real app, so a `POST` writes to whatever database it is configured with.
Setup and the tool list are on [its page](/mcp/).

## Docs for LLMs

The site follows [llmstxt.org](https://llmstxt.org):

- [`/llms.txt`](https://plumberphp.dev/llms.txt): the page index, one line per page;
- [`/llms-full.txt`](https://plumberphp.dev/llms-full.txt): every page in one file;
- every page as Markdown: add `.md` to its URL, for example
  [`/guide/container.md`](https://plumberphp.dev/guide/container.md).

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
composer require plumberphp/core
composer require --dev plumberphp/mcp pestphp/pest carthage-software/mago
```

### 3. Skills

```sh
npx skills add plumberphp/plumber
npx skills add plumberphp/result-php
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
Store users in SQLite with plumberphp/database:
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
Add plumberphp/frankenphp: a worker.php running the app with
FrankenPhpWorkerRuntime, and a Dockerfile and compose.yaml following
https://plumberphp.dev/guide/docker.md.
Check every set() binding and middleware for per-request state, and explain
each one you find. Done when docker compose up answers GET /up.
```

### Everyday prompts

The same pattern covers daily work: name the topic, say how to check the result.

**A 404 you cannot explain**

```md
GET /users/42 answers 404 but the route exists. Use match_route, then send_request,
to find where the request is refused. Explain the cause before changing code.
Done when send_request answers 200 for /users/42 and a test pins it.
```

**A side effect on an event**

```md
When a user registers, send a welcome email. Use plumberphp/events: dispatch
UserRegistered from RegisterUser after the user is stored, and a SendWelcomeEmail
listener behind a MailerInterface. Test with a fake mailer: one mail for a new user,
none when the email is taken. Done when composer check passes.
```

**A list endpoint**

```md
Add GET /users?limit=&after= with keyset pagination (id > after, ORDER BY id, limit
1 to 100, default 20). A bad limit answers 422 through HttpException. Done when
send_request shows 200 for ?limit=5 and 422 for ?limit=500.
```

### What to commit

`mise.toml`, `.mcp.json`, `CLAUDE.md` (from `/init`) and the installed skills, along with the code: the
next person, or the next agent session, starts with the same tools and rules.
