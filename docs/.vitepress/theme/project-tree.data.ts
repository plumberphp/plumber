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

declare const data: ProjectTreeData
export { data }

const root = fileURLToPath(new URL('../../../', import.meta.url))

// Repository paths, in display order within each folder; each note says why the file exists.
const files: Omit<ProjectFile, 'html' | 'icon'>[] = [
  { path: 'Dockerfile', note: 'FrankenPHP on serversideup/php: a development target with SPX, a read-only production target in worker mode.', link: '/guide/docker' },
  { path: 'compose.yaml', note: 'Development: the app on 127.0.0.1:8080 with the repository bind-mounted, MariaDB, and oha for load tests.', link: '/guide/docker' },
  { path: 'compose.production.yaml', note: 'Production overrides: the production target, required secrets, no bind mount.', link: '/guide/docker#production' },
  { path: '.env.example', note: 'The settings compose.yaml reads; copy to .env.', link: '/guide/docker' },
  { path: 'docker/caddy/worker.caddyfile', note: 'Sends every request to example/worker.php: the app boots once per worker, not once per request.', link: '/frankenphp/#worker-mode' },
  { path: 'docker/entrypoint.d/60-composer-install.sh', note: 'Development only: installs the example\'s dependencies on the first start of a fresh bind mount.', link: '/guide/docker' },
  { path: 'example/composer.json', note: 'The app\'s dependencies: core (here through a path repository, from Packagist in your project), plumberphp/events, plumberphp/database, plumberphp/frankenphp.', link: '/guide/packages' },
  { path: 'example/bootstrap.php', note: 'The composition root: binds interfaces to implementations, adds middleware and routes, returns the App. Shared by both entry scripts.', link: '/guide/container' },
  { path: 'example/public/index.php', note: 'Classic entry script: SapiRuntime, one boot per request (php-fpm, the built-in server).', link: '/guide/runtimes' },
  { path: 'example/worker.php', note: 'Worker entry script: FrankenPhpWorkerRuntime from plumberphp/frankenphp, boot once, serve many.', link: '/guide/runtimes' },
  { path: 'example/database/001_users.sql', note: 'Schema MariaDB applies on the first start of an empty volume.', link: '/database/' },
  { path: 'example/src/Http/Controller/UserController.php', note: 'Attribute routes; Result errors become 404, 409 and 422 answers.', link: '/guide/handlers' },
  { path: 'example/src/Http/Middleware/RequestId.php', note: 'A global PSR-15 middleware: echoes or creates an X-Request-Id.', link: '/guide/middleware' },
  { path: 'example/src/Http/Middleware/RequireApiKey.php', note: 'Group middleware for the /admin routes, built by an explicit factory: configuration can\'t be autowired.', link: '/guide/middleware' },
  { path: 'example/src/User/UseCase/RegisterUser.php', note: 'Validates, stores and dispatches UserRegistered, as one Result chain.', link: '/events/' },
  { path: 'example/src/User/Contract/UserRepositoryInterface.php', note: 'What the use case needs; bootstrap.php picks PDO or in-memory.', link: '/guide/container' },
  { path: 'example/src/User/Repository/PdoUserRepository.php', note: 'Maps plumberphp/database results to domain errors: RowNotFound to UserNotFound, ConstraintViolation to EmailTaken.', link: '/database/' },
  { path: 'example/src/User/Listener/LogRegistration.php', note: 'An event listener the container builds on demand.', link: '/events/' },
]

// Fence languages by file name, then extension; anything else is plain text.
const languages: Record<string, string> = {
  Dockerfile: 'docker',
  php: 'php',
  yaml: 'yaml',
  json: 'json',
  sql: 'sql',
  sh: 'sh',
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
  '.env.example': 'tune',
  caddyfile: 'caddy',
  php: 'php',
  yaml: 'yaml',
  json: 'json',
  sql: 'database',
  sh: 'console',
}

// Folder names with an icon of their own; any other folder gets the plain one.
const folderIcons: Record<string, string> = {
  docker: 'docker',
  caddy: 'server',
  'entrypoint.d': 'scripts',
  example: 'examples',
  public: 'public',
  database: 'database',
  src: 'src',
  Http: 'api',
  Controller: 'controller',
  Middleware: 'middleware',
  Contract: 'contract',
  Repository: 'repository',
  Listener: 'event',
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
  watch: files.map(file => `../../../${file.path}`),
  async load(): Promise<ProjectTreeData> {
    const config = (globalThis as { VITEPRESS_CONFIG?: SiteConfig }).VITEPRESS_CONFIG
    if (!config) {
      throw new Error('project-tree.data.ts must run as a VitePress data loader.')
    }

    const md = await createMarkdownRenderer(config.srcDir, config.markdown, config.site.base, config.logger)

    return {
      files: await Promise.all(files.map(async file => ({
        ...file,
        icon: fileIcon(file.path),
        html: await md.renderAsync(fence(readFileSync(`${root}${file.path}`, 'utf8'), languageOf(file.path))),
      }))),
      folders: folderIconsFor(files.map(file => file.path)),
    }
  },
}
