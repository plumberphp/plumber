// Reads the example project's real files at build time and renders each as a fenced code block through
// the site's own markdown pipeline (same Shiki themes, language label, copy button, line numbers), so the
// project tree on the Getting started page looks like every other code block and can't drift from the repo.
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

import { icons } from '@iconify-json/material-icon-theme'
import { getIconData, iconToHTML, iconToSVG, replaceIDs } from '@iconify/utils'
import { createMarkdownRenderer, type SiteConfig } from 'vitepress'

export interface ProjectFile {
  path: string
  note: string
  link?: string
  icon: string
  html: string
}

export interface ProjectTreeData {
  files: ProjectFile[]
  // Folder path to its closed and open icon.
  folders: Record<string, { closed: string; open: string }>
}

// One tree per project shown on the site, by name: <ProjectTree tree="starter" />.
declare const data: Record<string, ProjectTreeData>
export { data }

const root = fileURLToPath(new URL('../../../', import.meta.url))

// Repository paths, in display order within each folder; each note says why the file exists.
const example: Omit<ProjectFile, 'html' | 'icon'>[] = [
  { path: 'examples/app/Dockerfile', note: 'FrankenPHP on serversideup/php: a development target with SPX, a read-only production target in worker mode.', link: '/guide/deployment' },
  { path: 'examples/app/compose.yaml', note: 'Development: the app on 127.0.0.1:8080 with the repository bind-mounted, MariaDB, and oha for load tests.', link: '/guide/deployment' },
  { path: 'examples/app/compose.production.yaml', note: 'Production overrides: the production target, required secrets, no bind mount.', link: '/guide/deployment' },
  { path: 'examples/app/.env.example', note: 'The settings compose.yaml reads; copy to .env.', link: '/guide/deployment' },
  { path: 'examples/app/docker/caddy/worker.caddyfile', note: 'Sends every request to examples/app/worker.php: the app boots once per worker, not once per request.', link: '/frankenphp/#worker-mode' },
  { path: 'examples/app/docker/entrypoint.d/60-composer-install.sh', note: 'Development only: installs the example\'s dependencies on the first start of a fresh bind mount.', link: '/guide/deployment' },
  { path: 'examples/app/composer.json', note: 'The app\'s dependencies: core, events, database, frankenphp, redis and rabbitmq (through a path repository here, from Packagist in your project).', link: '/guide/packages' },
  { path: 'examples/app/bootstrap.php', note: 'The composition root: binds interfaces to implementations, adds middleware and routes, returns the App. Shared by both entry scripts.', link: '/guide/container' },
  { path: 'examples/app/public/index.php', note: 'Classic entry script: SapiRuntime, one boot per request (php-fpm, the built-in server).', link: '/guide/worker-mode#choosing-a-runtime' },
  { path: 'examples/app/worker.php', note: 'Worker entry script: FrankenPhpWorkerRuntime from plumberphp/frankenphp, boot once, serve many.', link: '/guide/worker-mode#choosing-a-runtime' },
  { path: 'examples/app/database/001_users.sql', note: 'Schema MariaDB applies on the first start of an empty volume.', link: '/database/' },
  { path: 'examples/app/src/Http/Controller/UserController.php', note: 'Attribute routes; Result errors become 404, 409 and 422 answers.', link: '/guide/handlers' },
  { path: 'examples/app/src/Http/Middleware/RequestId.php', note: 'A global PSR-15 middleware: echoes or creates an X-Request-Id.', link: '/guide/middleware' },
  { path: 'examples/app/src/Http/Middleware/ResetDatabase.php', note: 'The outermost global middleware: resets the database session after each request, so a worker hands the next one a clean connection.', link: '/database/#workers-and-production' },
  { path: 'examples/app/src/Http/Middleware/RequireApiKey.php', note: 'Group middleware for the /admin routes, built by an explicit factory: configuration can\'t be autowired.', link: '/guide/middleware' },
  { path: 'examples/app/src/User/UseCase/RegisterUser.php', note: 'Validates, stores and dispatches UserRegistered, as one Result chain.', link: '/events/' },
  { path: 'examples/app/src/User/Contract/UserRepositoryInterface.php', note: 'What the use case needs; bootstrap.php picks PDO or in-memory.', link: '/guide/container' },
  { path: 'examples/app/src/User/Repository/PdoUserRepository.php', note: 'Maps plumberphp/database results to domain errors: RowNotFound to UserNotFound, ConstraintViolation to EmailTaken.', link: '/database/' },
  { path: 'examples/app/src/User/Listener/LogRegistration.php', note: 'An event listener the container builds on demand.', link: '/events/' },
]

// The starter on the Deployment page: plumberphp/starter, a project of its own that composer create-project copies.
const starter: Omit<ProjectFile, 'html' | 'icon'>[] = [
  { path: 'examples/starter/fly.toml', note: 'The Fly app: region, HTTP service on :8080, health check on /up, the volume holding the database, Machine size.', link: '/guide/deployment#fly-toml' },
  { path: 'examples/starter/Dockerfile', note: 'The production image Fly builds: FrankenPHP worker mode, root-owned code, no Composer, /storage for the database.', link: '/guide/deployment#the-image' },
  { path: 'examples/starter/compose.yaml', note: 'The same image on your machine, with a named volume where Fly mounts its volume.', link: '/guide/deployment#run-it-locally' },
  { path: 'examples/starter/.env.example', note: 'The one setting Compose needs: API_KEY. On Fly it is a secret.', link: '/guide/deployment#run-it-locally' },
  { path: 'examples/starter/.dockerignore', note: 'Keeps vendor/, .env and the deployment files out of the build context.' },
  { path: 'examples/starter/composer.json', note: 'plumberphp/starter: plumberphp/core, plumberphp/database and plumberphp/frankenphp from Packagist, Pest to test.', link: '/guide/packages' },
  { path: 'examples/starter/bootstrap.php', note: 'The whole app: SQLite at DB_PATH, /up, GET and POST /notes.', link: '/guide/deployment#the-app' },
  { path: 'examples/starter/worker.php', note: 'Worker entry script: boot once, serve many.', link: '/guide/worker-mode#choosing-a-runtime' },
  { path: 'examples/starter/public/index.php', note: 'Classic entry script, for php -S without Docker.', link: '/guide/worker-mode#choosing-a-runtime' },
  { path: 'examples/starter/database/schema.sql', note: 'The schema, safe to apply again: CREATE TABLE IF NOT EXISTS, WAL mode.', link: '/guide/deployment#the-schema' },
  { path: 'examples/starter/bin/migrate.php', note: 'Creates the database file and applies the schema.', link: '/guide/deployment#the-schema' },
  { path: 'examples/starter/docker/start.sh', note: 'Starts as root only to give the volume Fly mounts root-owned at /storage to www-data, then drops root before any PHP runs.', link: '/guide/deployment#the-image' },
  { path: 'examples/starter/docker/entrypoint.d/50-migrate.sh', note: 'Runs bin/migrate.php on every start, before FrankenPHP: release_command would run without the volume.', link: '/guide/deployment#the-schema' },
  { path: 'examples/starter/docker/caddy/worker.caddyfile', note: 'Sends every request that isn\'t a file in public/ to worker.php.', link: '/frankenphp/#worker-mode' },
  { path: 'examples/starter/docker/caddy/request-body.caddyfile', note: 'Refuses a body over PHP_POST_MAX_SIZE with a 413 before PHP reads it.', link: '/guide/deployment#the-image' },
  { path: 'examples/starter/tests/NotesTest.php', note: 'Pest tests of the whole app, each on a fresh SQLite file: composer test.', link: '/guide/testing' },
]

// The realtime recipe (/cookbook/realtime), SSE and WebSocket: the files of the example app that make it work.
const realtime: Omit<ProjectFile, 'html' | 'icon'>[] = [
  { path: 'examples/app/src/Http/Controller/EventController.php', note: 'GET /events: a route that returns a streamed Response, one `tick` event per second.', link: '/cookbook/realtime#server-sent-events' },
  { path: 'examples/app/src/Realtime/Sse/EventStream.php', note: 'The response body: each event the generator yields becomes one SSE message, flushed before the next one is awaited.', link: '/cookbook/realtime#server-sent-events' },
  { path: 'examples/app/bin/ws-server.php', note: 'Entry script of the WebSocket server: its own long-running process, started with php, never behind php-fpm or a worker.', link: '/guide/worker-mode#choosing-a-runtime' },
  { path: 'examples/app/bin/ws-client.php', note: 'Sends one message in JSON or CBOR and prints the broadcast, with its size on the wire.' },
  { path: 'examples/app/src/Realtime/WebSocket/Server.php', note: 'The stream_select() loop: accepts, reads, writes, broadcasts to the clients of the same path.' },
  { path: 'examples/app/src/Realtime/WebSocket/Endpoint.php', note: '/json: text frames, JSON. /cbor: binary frames only, CBOR; a text frame there closes with 1003.' },
  { path: 'examples/app/src/Realtime/WebSocket/Handshake.php', note: 'Validates the upgrade request (RFC 6455 §4.2.1) and builds the 101 answer.' },
  { path: 'examples/app/src/Realtime/WebSocket/Frame.php', note: 'Frame encode and decode: masking, 7, 16 and 64-bit lengths, size limit.' },
  { path: 'examples/app/src/Realtime/WebSocket/Connection.php', note: 'One client: its buffers and the fragmented message in progress.' },
  { path: 'examples/app/src/Realtime/WebSocket/Opcode.php', note: 'The frame opcodes.' },
  { path: 'examples/app/src/Realtime/Cbor.php', note: 'A small RFC 8949 codec: integers, floats, text, bytes, booleans, null, lists and maps.' },
]

// The live collection on /cookbook/realtime: write over REST, tail a change feed, a plain ES-module client.
const live: Omit<ProjectFile, 'html' | 'icon'>[] = [
  { path: 'examples/app/src/Http/Controller/TaskController.php', note: 'Snapshot with a cursor, PUT/DELETE writes, and the SSE feed that resumes from Last-Event-ID.', link: '/cookbook/realtime#a-realtime-collection' },
  { path: 'examples/app/src/Task/Repository/PdoTaskRepository.php', note: 'Every write and its change-log row in one transaction, under a write lock so commit order is seq order.', link: '/database/' },
  { path: 'examples/app/database/002_tasks.sql', note: 'The tasks table and the append-only changes table the stream tails.', link: '/database/' },
  { path: 'examples/app/src/Http/Controller/PageController.php', note: 'Serves the document with its CSP header; the assets are static files.', link: '/guide/handlers' },
  { path: 'examples/app/public/live/index.html', note: 'Preloads the stylesheet, the module graph and the snapshot fetch so nothing waits on discovery.' },
  { path: 'examples/app/public/live/js/lib/collection.js', note: 'Server state plus pending edits: optimistic updates, revision-idempotent changes, offline queue.' },
  { path: 'examples/app/public/live/js/lib/feed.js', note: 'One EventSource per browser: a Web Lock elects the leader, a BroadcastChannel fans out.' },
  { path: 'examples/app/public/live/js/app.js', note: 'Keyed DOM updates once per frame, inside a view transition; closes the stream on pagehide.' },
  { path: 'examples/app/public/live/css/app.css', note: 'Cascade layers, nesting, light-dark(), popover and view-transition styling.' },
]

const trees = { example, starter, realtime, live }

// Fence languages by file name, then extension; anything else is plain text.
const languages: Record<string, string> = {
  Dockerfile: 'docker',
  php: 'php',
  yaml: 'yaml',
  json: 'json',
  sql: 'sql',
  js: 'js',
  css: 'css',
  html: 'html',
  sh: 'sh',
  toml: 'toml',
  example: 'dotenv',
  caddyfile: 'caddyfile', // highlighted as nginx, see languageAlias in config.ts
}

const languageOf = (path: string): string => {
  const name = path.split('/').pop() ?? ''

  return languages[name] ?? languages[name.split('.').pop() ?? ''] ?? 'txt'
}

// File-type icons from Material Icon Theme (MIT), by file name, then extension. Only the icons used here reach
// the page, as inline SVG.
const fileIcons: Record<string, string> = {
  Dockerfile: 'docker',
  'compose.yaml': 'docker',
  'compose.production.yaml': 'docker',
  '.dockerignore': 'docker',
  toml: 'toml',
  '.env.example': 'tune',
  caddyfile: 'caddy',
  php: 'php',
  yaml: 'yaml',
  json: 'json',
  sql: 'database',
  js: 'javascript',
  css: 'css',
  html: 'html',
  sh: 'console',
}

// Folder names with an icon of their own; any other folder gets the plain one.
const folderIcons: Record<string, string> = {
  docker: 'docker',
  caddy: 'server',
  'entrypoint.d': 'scripts',
  example: 'examples',
  examples: 'examples',
  bin: 'scripts',
  public: 'public',
  database: 'database',
  src: 'src',
  Http: 'api',
  Controller: 'controller',
  Middleware: 'middleware',
  Contract: 'contract',
  Repository: 'repository',
  Listener: 'event',
  Realtime: 'client',
  Sse: 'event',
  WebSocket: 'server',
}

const svg = (name: string): string => {
  const icon = getIconData(icons, name)
  if (!icon) {
    throw new Error(`material-icon-theme has no icon "${name}".`)
  }
  const { attributes, body } = iconToSVG(icon, { height: '1em' })

  return iconToHTML(replaceIDs(body), { ...attributes, 'aria-hidden': 'true' })
}

const fileIcon = (path: string): string => {
  const name = path.split('/').pop() ?? ''

  return svg(fileIcons[name] ?? fileIcons[name.split('.').pop() ?? ''] ?? 'document')
}

const folderIconsFor = (paths: string[]): ProjectTreeData['folders'] => {
  const folders = new Set(paths.flatMap(path => path.split('/').slice(0, -1).map((_, i, all) => all.slice(0, i + 1).join('/'))))

  return Object.fromEntries([...folders].map((folder) => {
    const name = folderIcons[folder.split('/').pop() ?? '']
    const base = name ? `folder-${name}` : 'folder-base'

    return [folder, { closed: svg(base), open: svg(`${base}-open`) }]
  }))
}

// A fence longer than any backtick run in the file, so the file can't close it early.
const fence = (code: string, lang: string): string => {
  const ticks = '`'.repeat(Math.max(3, ...[...code.matchAll(/`+/g)].map(m => m[0].length + 1)))

  return `${ticks}${lang}\n${code.trimEnd()}\n${ticks}\n` // line numbers: markdown.lineNumbers in config.ts
}

export default {
  watch: Object.values(trees).flat().map(file => `../../../${file.path}`),
  async load(): Promise<Record<string, ProjectTreeData>> {
    const config = (globalThis as { VITEPRESS_CONFIG?: SiteConfig }).VITEPRESS_CONFIG
    if (!config) {
      throw new Error('project-tree.data.ts must run as a VitePress data loader.')
    }

    const md = await createMarkdownRenderer(config.srcDir, config.markdown, config.site.base, config.logger)

    return Object.fromEntries(await Promise.all(Object.entries(trees).map(async ([name, files]) => [name, {
      files: await Promise.all(files.map(async file => ({
        ...file,
        icon: fileIcon(file.path),
        html: await md.renderAsync(fence(readFileSync(`${root}${file.path}`, 'utf8'), languageOf(file.path))),
      }))),
      folders: folderIconsFor(files.map(file => file.path)),
    }])))
  },
}
