import { execFileSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'

import { defineConfig } from 'vitepress'
import llmstxt from 'vitepress-plugin-llms'

import { cpuName, readBench, workerUs } from './bench'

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
]

// Every package is released together under one tag (see AGENTS.md); the site shows that tag and the commit it was
// built from. The docs workflow checks out the full history, tags included.
const git = (...args: string[]): string => execFileSync('git', args, { encoding: 'utf8' }).trim()
const latestRelease = (): string => {
  try {
    return git('describe', '--tags', '--abbrev=0', '--match', 'v*')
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

export default defineConfig({
  title: 'Plumber PHP',
  // The whole repository is the source: the site's own pages in docs/, each package's in packages/<id>/docs/.
  srcDir: '..',
  srcExclude: ['**/vendor/**', '**/node_modules/**', '*.md', 'bench/**', 'examples/app/**', 'packages/*/*.md', 'packages/*/skills/**', 'packages/*/src/**', 'packages/*/tests/**', '.claude/**', '.github/**', 'docs/media-src/**'],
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
    ['meta', { property: 'og:type', content: 'website' }],
    ['meta', { property: 'og:image', content: `${site}/logo.png` }],
    ['meta', { name: 'twitter:card', content: 'summary' }],
  ],
  sitemap: { hostname: site },
  // Per page: the canonical URL and the link preview's title and description (`relativePath` is already rewritten).
  transformHead({ pageData, siteData }) {
    const path = pageData.relativePath.replace(/(^|\/)index\.md$/, '$1').replace(/\.md$/, '')
    const url = `${site}/${path}`
    const title = pageData.title && pageData.title !== siteData.title ? `${pageData.title} | ${siteData.title}` : siteData.title
    const description = pageData.description || siteData.description
    return [
      ['link', { rel: 'canonical', href: url }],
      ['meta', { property: 'og:url', content: url }],
      ['meta', { property: 'og:title', content: title }],
      ['meta', { property: 'og:description', content: description }],
    ]
  },
  // The hero quotes the measured cost and the CPU it was measured on (see bench.ts); without a measurement the
  // claim is left out.
  transformPageData(page) {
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
  // llms.txt and llms-full.txt (https://llmstxt.org), plus a .md copy of every page, for coding agents.
  vite: {
    // srcDir is the repository root, so point Vite back at docs/public.
    publicDir: fileURLToPath(new URL('../public', import.meta.url)),
    plugins: [
      llmstxt({
        domain: site,
        // The home page's tagline has build-time placeholders (see transformPageData); this is the plain version.
        description: 'A small, strictly typed PHP 8.5 micro-framework for JSON APIs: PSR-7/15/17/11/3/14, compiled routing, FrankenPHP worker mode.',
        details: 'Coding agents: install the skills (`npx skills add plumberphp/plumber`) and the plumberphp/mcp server, see the AI agents guide.',
      }),
    ],
  },
  markdown: {
    theme: { light: 'github-light', dark: 'github-dark' },
    lineNumbers: true,
    // Shiki has no Caddyfile grammar; nginx's (brace blocks, `directive value`, # comments) is the closest.
    languageAlias: { caddyfile: 'nginx' },
  },
  themeConfig: {
    logo: { src: '/logo-mark.png', alt: 'Plumber PHP' },
    nav: [
      { text: 'Guide', link: '/guide/getting-started', activeMatch: '/guide/(?!examples|api-patterns)' },
      { text: 'Examples', link: '/guide/examples', activeMatch: '/guide/(examples|api-patterns)' },
      { text: 'Benchmarks', link: '/reference/benchmarks', activeMatch: '/reference/benchmarks' },
      { text: 'Security', link: '/reference/security', activeMatch: '/reference/security' },
      { text: 'Packages', items: packages.map(p => ({ text: p.text, link: `/${p.id}/` })) },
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
        text: 'Guide',
        items: [
          { text: 'Getting started', link: '/guide/getting-started' },
          { text: 'Architecture', link: '/guide/architecture' },
          { text: 'Routing', link: '/guide/routing' },
          { text: 'Handlers and responses', link: '/guide/handlers' },
          { text: 'Middleware', link: '/guide/middleware' },
          { text: 'Container', link: '/guide/container' },
          { text: 'Examples', link: '/guide/examples' },
          { text: 'API patterns', link: '/guide/api-patterns' },
          { text: 'Error handling', link: '/guide/error-handling' },
          { text: 'Runtimes', link: '/guide/runtimes' },
          { text: 'Testing', link: '/guide/testing' },
          { text: 'Docker', link: '/guide/docker' },
          { text: 'Deployment', link: '/guide/deployment' },
          { text: 'AI agents', link: '/guide/ai-agents' },
        ],
      },
      {
        text: 'Packages',
        items: [
          { text: 'Overview and writing one', link: '/guide/packages' },
          ...packages.map(p => ({ text: p.text, link: `/${p.id}/` })),
        ],
      },
      {
        text: 'Reference',
        items: [
          { text: 'Benchmarks', link: '/reference/benchmarks' },
          { text: 'Security and failure handling', link: '/reference/security' },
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
