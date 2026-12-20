import { execFileSync } from 'node:child_process'
import { existsSync, mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

import { type DefaultTheme, defineConfig, type HeadConfig } from 'vitepress'
import { groupIconMdPlugin, groupIconVitePlugin } from 'vitepress-plugin-group-icons'
import llmstxt from 'vitepress-plugin-llms'

import { cpuName, readBench, workerUs } from './bench'
import { blogIndexHead, blogName, feedPath, homeHead, type Post, postHead, postSlug, toPost } from './blog'
import { feedXml, images, preview, scheduledSources, writeFeed } from './blog-build'

const repo = 'https://github.com/plumberphp/plumber'
const base = '/' // GitHub Pages with a custom domain (public/CNAME): https://plumberphp.dev/
const site = 'https://plumberphp.dev'

// Extensions: each lives in packages/<id>, owns its docs in packages/<id>/docs and is served at /<id>/.
const packages = [
  { id: 'codegen', text: 'Codegen' },
  { id: 'database', text: 'Database' },
  { id: 'events', text: 'Events' },
  { id: 'frankenphp', text: 'FrankenPHP worker' },
  { id: 'mcp', text: 'MCP server' },
  { id: 'rabbitmq', text: 'RabbitMQ' },
  { id: 'redis', text: 'Redis' },
]

// Every package is released together under one tag (see AGENTS.md); the site shows the latest stable one (a
// pre-release such as v1.0.0-RC1 never names it) and the commit it was built from. The docs workflow checks out the
// full history, tags included.
const git = (...args: string[]): string => execFileSync('git', args, { encoding: 'utf8' }).trim()
const latestRelease = (): string => {
  try {
    return git('describe', '--tags', '--abbrev=0', '--match', 'v*', '--exclude', '*-*')
  } catch (cause) {
    // A fork or a shallow clone has no tags: say how to get them instead of leaving git's bare error.
    throw new Error(`The docs name the latest release, and this clone has no v* tag. Fetch them: git fetch --tags ${repo}.git`, { cause })
  }
}
const release = latestRelease()
const releaseCommit = git('rev-list', '-n', '1', release)
const commit = git('rev-parse', 'HEAD')
const commitsSinceRelease = Number(git('rev-list', '--count', `${release}..HEAD`))
const short = (sha: string): string => sha.slice(0, 7)
const published = ['core', ...packages.map(p => p.id)]

// The cookbook (docs/cookbook/<id>.md), in sidebar order.
const recipes = [
  { id: 'validate-input', text: 'Validate input' },
  { id: 'auth-and-cors', text: 'Auth and CORS' },
  { id: 'http-caching', text: 'HTTP caching' },
  { id: 'uploads', text: 'Uploads' },
  { id: 'idempotency-and-rate-limits', text: 'Idempotency and rate limits' },
  { id: 'pagination', text: 'Pagination' },
  { id: 'webhooks', text: 'Webhooks' },
  { id: 'state-transitions', text: 'State transitions' },
  { id: 'health-checks', text: 'Health checks' },
  { id: 'realtime', text: 'SSE and WebSockets' },
  { id: 'background-jobs', text: 'Background jobs' },
  { id: 'schema-and-migrations', text: 'Schema and migrations' },
  { id: 'reserve-stock', text: 'Reserve stock' },
  { id: 'encrypt-personal-data', text: 'Encrypt personal data' },
  { id: 'stream-a-large-feed', text: 'Stream a large feed' },
]

// Pages that moved in 1.0, old URL to new one. Each old URL keeps a stub page (see buildEnd): a meta refresh, a
// canonical link and a plain link, as HTML and as the .md copy agents fetch, so links in READMEs, search results and
// older answers still land.
const redirects: Record<string, string> = {
  '/guide/runtimes': '/guide/worker-mode#choosing-a-runtime',
  '/guide/docker': '/guide/deployment',
  '/guide/writing-packages': '/guide/packages#writing-a-package',
  '/guide/examples': '/cookbook/',
  '/guide/api-patterns': '/cookbook/',
  '/guide/recipes/requests': '/cookbook/validate-input',
  '/guide/recipes/auth': '/cookbook/auth-and-cors',
  '/guide/recipes/http': '/cookbook/http-caching',
  '/guide/recipes/realtime': '/cookbook/realtime',
  '/guide/api/resources': '/cookbook/pagination',
  '/guide/api/safety': '/cookbook/idempotency-and-rate-limits',
  '/guide/api/integration': '/cookbook/webhooks',
  '/reference/comparison': '/reference/benchmarks#compared-with-slim-and-flight',
  '/database/errors': '/database/query#errors-and-defects',
  '/database/production': '/database/#workers-and-production',
  '/database/example': '/cookbook/reserve-stock',
  '/database/encryption': '/cookbook/encrypt-personal-data',
  '/database/feed': '/cookbook/stream-a-large-feed',
}

// The blog's posts (theme/blog.data.ts), read once per build; a dev server rereads them, so edits show up. Imported
// on first use: a content loader can only be created once VitePress has resolved this config.
let blogCache: Promise<Post[]> | undefined
const loadPosts = async (): Promise<Post[]> => (await import('./theme/blog.data')).default.load()
const blogPosts = (): Promise<Post[]> =>
  process.env.NODE_ENV === 'production' ? (blogCache ??= loadPosts()) : loadPosts()

// The images a blog page shows, by id (`<slug>/<name>`): BlogImage.vue reads them from the frontmatter.
const blogImages = (slug: string, only?: string): Record<string, unknown> =>
  Object.fromEntries(Object.entries(images(slug)).filter(([name]) => only === undefined || name === only).map(([name, meta]) => [`${slug}/${name}`, meta]))

// The cover a post's header shows first, preloaded from the head (the same srcset and sizes as BlogPostHeader.vue).
const coverPreload = (slug: string): { srcset: string, sizes: string } | null => {
  const cover = images(slug).cover
  return cover === undefined
    ? null
    : { srcset: cover.widths.map(w => `${base}media/blog/${slug}/cover-${w}.avif ${w}w`).join(', '), sizes: '(min-width: 768px) 688px, calc(100vw - 48px)' }
}

// The posts this build leaves out until their publishedAt (none in a preview build).
const scheduled = scheduledSources()

const escapeHtml = (text: string): string =>
  text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')

export default defineConfig({
  title: 'Plumber PHP',
  // The whole repository is the source: the site's own pages in docs/, each package's in packages/<id>/docs/.
  srcDir: '..',
  srcExclude: ['**/vendor/**', '**/node_modules/**', '*.md', 'bench/**', 'examples/**', 'packages/*/*.md', 'packages/*/skills/**', 'packages/*/src/**', 'packages/*/tests/**', '.claude/**', '.github/**', 'docs/media-src/**', ...scheduled],
  // A function, not a pattern map: vitepress-plugin-llms reads `:path*` patterns differently and drops the slashes.
  rewrites: (id: string) => id.replace(/^docs\//, '').replace(/^packages\/([^/]+)\/docs\//, '$1/'),
  description: 'A small, strictly typed PHP 8.5 micro-framework for JSON APIs: PSR-7/15/17/11/3, compiled routing, FrankenPHP worker mode.',
  base,
  lang: 'en-US',
  cleanUrls: true,
  lastUpdated: true,
  head: [
    ['link', { rel: 'icon', type: 'image/png', href: `${base}favicon.png` }],
    ['link', { rel: 'apple-touch-icon', href: `${base}apple-touch-icon.png` }],
    // The browser bar (Android Chrome, older iOS Safari) in the page background, set before the first paint with
    // VitePress's own appearance check (it runs after these tags); Layout.vue follows the switch from there.
    ['meta', { name: 'theme-color', content: '#ffffff' }],
    [
      'script',
      {},
      `{const a=localStorage.getItem('vitepress-theme-appearance')||'auto';if(a==='auto'?matchMedia('(prefers-color-scheme: dark)').matches:a==='dark')document.querySelector('meta[name="theme-color"]').content='#1b1b1f'}`,
    ],
    ['meta', { property: 'og:site_name', content: 'Plumber PHP' }],
    ['meta', { property: 'og:locale', content: 'en_US' }],
    ['link', { rel: 'alternate', type: 'application/atom+xml', title: blogName, href: `${base}${feedPath.slice(1)}` }],
  ],
  // A post's lastmod is its updatedAt (else publishedAt), /blog/'s the newest post's: posts have no git date (see
  // transformPageData), and a date the reader sees beats the last commit's.
  sitemap: {
    hostname: site,
    async transformItems(items) {
      const posts = await blogPosts()
      const dates = new Map(posts.map(post => [post.url.slice(1), post.updatedAt ?? post.publishedAt]))
      const newest = posts.map(post => post.updatedAt ?? post.publishedAt).sort().at(-1)
      return items.map(item => ({ ...item, lastmod: dates.get(item.url) ?? (item.url === 'blog/' ? newest : undefined) ?? item.lastmod }))
    },
  },
  // Per page: the canonical URL and the link preview's title and description (`relativePath` is already rewritten).
  // A blog post adds its article tags, large image and JSON-LD (blog.ts); every other page is a website with the
  // site's card as its image.
  async transformHead({ pageData, siteData }) {
    const path = pageData.relativePath.replace(/(^|\/)index\.md$/, '$1').replace(/\.md$/, '')
    const url = `${site}/${path}`
    const title = pageData.title && pageData.title !== siteData.title ? `${pageData.title} | ${siteData.title}` : siteData.title
    const description = pageData.description || siteData.description
    const post = pageData.frontmatter.blog?.post as Post | undefined
    const common: HeadConfig[] = [
      ['link', { rel: 'canonical', href: url }],
      ['meta', { property: 'og:url', content: url }],
      ...(post === undefined ? [['meta', { property: 'og:title', content: title }] as HeadConfig] : []),
      ['meta', { property: 'og:description', content: description }],
    ]
    if (post !== undefined) {
      return [...common, ...postHead(post, coverPreload(post.slug))]
    }

    return [
      ...common,
      ['meta', { property: 'og:type', content: 'website' }],
      // docs/public/og.jpg, rendered from docs/media-src/og.svg (node docs/media-src/blog/render.mjs).
      ['meta', { property: 'og:image', content: `${site}/og.jpg` }],
      ['meta', { property: 'og:image:type', content: 'image/jpeg' }],
      ['meta', { property: 'og:image:width', content: '1200' }],
      ['meta', { property: 'og:image:height', content: '630' }],
      ['meta', { property: 'og:image:alt', content: 'Plumber PHP, a small, strictly typed PHP 8.5 framework for JSON APIs: the plumber mascot beside blue pipework' }],
      ['meta', { name: 'twitter:card', content: 'summary_large_image' }],
      ...(pageData.relativePath === 'blog/index.md' ? blogIndexHead(await blogPosts()) : []),
      ...(pageData.relativePath === 'index.md' ? homeHead(description, repo) : []),
    ]
  },
  // The hero quotes the measured cost and the CPU it was measured on (see bench.ts); without a measurement the
  // claim is left out.
  async transformPageData(page) {
    // A blog post: no sidebar or docs pager, its own header and footer (Layout.vue), fed from here so no page but
    // /blog/ loads the list of posts.
    const slug = postSlug(page.relativePath)
    if (slug !== null) {
      const list = await blogPosts()
      const index = list.findIndex(post => post.slug === slug)
      const post = index === -1 ? toPost(slug, page.frontmatter) : list[index]
      const older = index === -1 ? null : list[index + 1] ?? null
      const newer = index > 0 ? list[index - 1] : null
      // The header's dates replace the git one; VitePress has set it already, so the frontmatter flag is too late.
      delete page.lastUpdated
      page.frontmatter = {
        sidebar: false,
        prev: false,
        next: false,
        lastUpdated: false,
        ...page.frontmatter,
        pageClass: 'blog-post',
        blog: { post, older, newer },
        blogImages: Object.assign(
          blogImages(slug),
          ...[older, newer].filter(p => p !== null).map(p => blogImages(p.slug, 'cover')),
        ),
      }
      return
    }
    if (page.relativePath === 'blog/index.md') {
      page.frontmatter.blogImages = Object.assign({}, ...(await blogPosts()).map(p => blogImages(p.slug, 'cover')))
      return
    }

    const tagline = page.frontmatter.hero?.tagline
    if (typeof tagline !== 'string' || !tagline.includes('{workerUs}')) {
      return
    }

    const bench = readBench()
    const cpu = bench ? cpuName(bench.dispatch.environment) : ''
    page.frontmatter.hero.tagline = bench
      ? tagline
          .replace('{workerUs}', String(Math.round(workerUs(bench))))
          .replace('{onCpu}', cpu === '' ? '' : ` on ${cpu}`)
      : tagline.replace(/, about \{workerUs\} µs of framework per request\{onCpu\}/, '')
  },
  // A stub for every moved page (see redirects). One left over at a URL that is a page again is a mistake: fail.
  async buildEnd({ outDir }) {
    writeFeed(outDir, await blogPosts())
    // public/ is copied whole: a scheduled post's images and diagrams (its preview names them) wait with it.
    for (const source of scheduled) {
      const slug = source.replace(/^docs\/blog\/(.+)\.md$/, '$1')
      rmSync(join(outDir, 'media/blog', slug), { recursive: true, force: true })
      rmSync(join(outDir, 'diagrams/blog', slug), { recursive: true, force: true })
    }
    if (preview) {
      console.warn('BLOG_PREVIEW=1: this build has the scheduled blog posts in it. Never deploy it.')
    }

    for (const [from, to] of Object.entries(redirects)) {
      const html = join(outDir, `${from}.html`)
      if (existsSync(html)) {
        throw new Error(`${from} is both a page and a redirect to ${to}: remove it from redirects in config.ts.`)
      }

      const url = `${site}${to}`
      mkdirSync(dirname(html), { recursive: true })
      writeFileSync(html, `<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Moved | Plumber PHP</title>
<link rel="canonical" href="${escapeHtml(url)}">
<meta name="robots" content="noindex">
<meta http-equiv="refresh" content="0; url=${escapeHtml(to)}">
</head>
<body>
<p>This page moved to <a href="${escapeHtml(to)}">${escapeHtml(url)}</a>.</p>
</body>
</html>
`)
      writeFileSync(join(outDir, `${from}.md`), `# Moved\n\nThis page moved to [${url}](${url}).\n`)
    }
  },
  // llms.txt and llms-full.txt (https://llmstxt.org), plus a .md copy of every page, for coding agents.
  vite: {
    // srcDir is the repository root, so point Vite back at docs/public.
    publicDir: fileURLToPath(new URL('../public', import.meta.url)),
    optimizeDeps: {
      exclude: [
        '@nolebase/vitepress-plugin-enhanced-readabilities/client',
      ],
    },
    ssr: {
      noExternal: [
        '@nolebase/vitepress-plugin-enhanced-readabilities',
      ],
    },
    plugins: [
      // The dev server's feed (a build writes it in buildEnd), from the posts as they are now.
      {
        name: 'plumber-blog-feed',
        configureServer(server) {
          server.middlewares.use(feedPath, (_request, response, next) => {
            blogPosts().then((list) => {
              response.setHeader('Content-Type', 'application/atom+xml; charset=utf-8')
              response.end(feedXml(list))
            }, next)
          })
        },
      },
      groupIconVitePlugin(),
      llmstxt({
        domain: site,
        // The home page's tagline has build-time placeholders (see transformPageData); this is the plain version.
        description: 'A small, strictly typed PHP 8.5 micro-framework for JSON APIs: PSR-7/15/17/11/3/14, compiled routing, FrankenPHP worker mode.',
        details: 'Coding agents: install the skills (`npx skills add plumberphp/plumber`) and the plumberphp/mcp server, see the AI agents guide.',
        // The plugin leaves blogs out by default; the posts get their own section, newest first, and /blog/ (only a
        // component) none.
        excludeBlog: false,
        ignoreFiles: ['docs/blog/index.md'],
        sidebar: async sidebar => [
          ...(sidebar as DefaultTheme.SidebarItem[]),
          { text: 'Blog', items: (await blogPosts()).map(post => ({ text: post.title, link: post.url })) },
        ],
      }),
    ],
  },
  markdown: {
    theme: { light: 'vitesse-light', dark: 'vitesse-dark' },
    lineNumbers: true,
    // Shiki has no Caddyfile grammar; nginx's (brace blocks, `directive value`, # comments) is the closest.
    languageAlias: { caddyfile: 'nginx' },
    // Icons on the tabs of ::: code-group blocks, from the tab's title or language.
    config: (md) => {
      md.use(groupIconMdPlugin)
      // An imported region (`<<< file#region`) ends with the blank line mago's formatter puts before `// #endregion`:
      // drop trailing blank lines before highlighting, from every block.
      const highlight = md.options.highlight
      if (highlight) {
        md.options.highlight = (code: string, lang: string, attrs: string) =>
          highlight(code.replace(/(?:\n[ \t]*)+$/, '\n'), lang, attrs)
      }
    },
  },
  themeConfig: {
    logo: { src: '/logo-mark.png', alt: 'Plumber PHP' },
    nav: [
      { text: 'Guide', link: '/guide/getting-started', activeMatch: '/guide/(?!packages|upgrading|architecture|why)' },
      { text: 'Cookbook', link: '/cookbook/', activeMatch: '/cookbook/' },
      { text: 'Blog', link: '/blog/', activeMatch: '/blog/' },
      {
        text: 'Packages',
        activeMatch: '/(guide/packages|' + packages.map(p => p.id).join('|') + ')',
        items: [
          { text: 'Overview', link: '/guide/packages' },
          ...packages.map(p => ({ text: p.text, link: `/${p.id}/` })),
        ],
      },
      {
        text: 'Reference',
        activeMatch: '/(reference|guide/(upgrading|architecture|why))',
        items: [
          { text: 'API', link: '/reference/api/core' },
          { text: 'Versioning', link: '/reference/versioning' },
          { text: 'Upgrading', link: '/guide/upgrading' },
          { text: 'Architecture', link: '/guide/architecture' },
          { text: 'Security', link: '/reference/security' },
          { text: 'Benchmarks', link: '/reference/benchmarks' },
          { text: 'Glossary', link: '/reference/glossary' },
        ],
      },
      { text: 'result-php', link: 'https://plumberphp.github.io/result-php/' },
      {
        text: release,
        items: [
          {
            text: `Release ${release} · ${short(releaseCommit)}`,
            items: [
              { text: 'Release notes', link: `${repo}/releases/tag/${release}` },
              { text: 'All releases', link: `${repo}/releases` },
            ],
          },
          {
            text: `Packages at ${release}`,
            items: published.map(id => ({ text: `plumberphp/${id}`, link: `https://packagist.org/packages/plumberphp/${id}` })),
          },
          {
            text: 'This site',
            items: [{
              text: commitsSinceRelease === 0
                ? `Built from ${short(commit)}`
                : `Built from ${short(commit)}, ${commitsSinceRelease} commit${commitsSinceRelease === 1 ? '' : 's'} after ${release}`,
              link: `${repo}/commit/${commit}`,
            }],
          },
        ],
      },
    ],
    sidebar: [
      {
        text: 'Tutorial',
        items: [{ text: 'Getting started', link: '/guide/getting-started' }],
      },
      {
        text: 'Guides',
        items: [
          { text: 'Routing', link: '/guide/routing' },
          { text: 'Handlers and responses', link: '/guide/handlers' },
          { text: 'Middleware', link: '/guide/middleware' },
          { text: 'Container', link: '/guide/container' },
          { text: 'Error handling', link: '/guide/error-handling' },
          { text: 'Worker mode and runtimes', link: '/guide/worker-mode' },
          { text: 'Testing', link: '/guide/testing' },
          { text: 'Deployment (Fly.io)', link: '/guide/deployment' },
          { text: 'AI agents', link: '/guide/ai-agents' },
        ],
      },
      {
        text: 'Cookbook',
        collapsed: false,
        items: [
          { text: 'All recipes', link: '/cookbook/' },
          ...recipes.map(r => ({ text: r.text, link: `/cookbook/${r.id}` })),
        ],
      },
      {
        text: 'Packages',
        items: [
          { text: 'Overview', link: '/guide/packages' },
          ...packages.map(p => ({
            text: p.text,
            link: `/${p.id}/`,
            ...(p.id === 'database' && {
              collapsed: true,
              items: [
                { text: 'Querying', link: '/database/query' },
                { text: 'Transactions and locks', link: '/database/transactions' },
              ],
            }),
          })),
        ],
      },
      {
        text: 'Reference',
        items: [
          {
            text: 'API',
            collapsed: true,
            items: published.map(id => ({ text: `plumberphp/${id}`, link: `/reference/api/${id}` })),
          },
          { text: 'Versioning', link: '/reference/versioning' },
          { text: 'Upgrading', link: '/guide/upgrading' },
          { text: 'Architecture', link: '/guide/architecture' },
          { text: 'Security', link: '/reference/security' },
          { text: 'Benchmarks', link: '/reference/benchmarks' },
          { text: 'Glossary', link: '/reference/glossary' },
          { text: 'Why Plumber PHP', link: '/guide/why' },
        ],
      },
    ],
    socialLinks: [{ icon: 'github', link: repo }],
    editLink: { pattern: `${repo}/edit/main/:path`, text: 'Edit this page on GitHub' },
    search: { provider: 'local' },
    outline: { level: [2, 3] },
    footer: {
      message: `Released under the MIT License. <a href="${repo}/releases/tag/${release}">${release}</a> · built from <a href="${repo}/commit/${commit}"><code>${short(commit)}</code></a> · <a href="/privacy">Privacy</a>`,
      copyright: 'Copyright © 2026 Nandor Dudas',
    },
  },
})
