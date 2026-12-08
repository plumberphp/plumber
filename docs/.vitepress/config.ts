import { fileURLToPath } from 'node:url'

import { defineConfig } from 'vitepress'
import llmstxt from 'vitepress-plugin-llms'

import { cpuName, readBench, workerUs } from './bench'

const repo = 'https://github.com/plumberphp/plumber'
const base = '/' // GitHub Pages with a custom domain (public/CNAME): https://plumberphp.dev/
const site = 'https://plumberphp.dev'

// Extensions: each lives in packages/<id>, owns its docs in packages/<id>/docs and is served at /<id>/.
const packages = [
  { id: 'database', text: 'Database' },
  { id: 'events', text: 'Events' },
  { id: 'frankenphp', text: 'FrankenPHP worker' },
  { id: 'mcp', text: 'MCP server' },
  { id: 'view', text: 'View (parked)' },
]

export default defineConfig({
  title: 'Plumber PHP',
  // The whole repository is the source: the site's own pages in docs/, each package's in packages/<id>/docs/.
  srcDir: '..',
  srcExclude: ['**/vendor/**', '**/node_modules/**', '*.md', 'bench/**', 'example/**', 'packages/*/*.md', 'packages/*/skills/**', 'packages/*/src/**', 'packages/*/tests/**', '.claude/**', '.github/**', 'docs/media-src/**'],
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
    ['meta', { name: 'theme-color', content: '#2994d2' }],
    ['meta', { property: 'og:title', content: 'Plumber PHP' }],
    ['meta', { property: 'og:description', content: 'A small, strictly typed PHP 8.5 micro-framework for JSON APIs' }],
    ['meta', { property: 'og:image', content: `${site}/logo.png` }],
  ],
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
      { text: 'Guide', link: '/guide/getting-started', activeMatch: '/guide/(?!examples)' },
      { text: 'Examples', link: '/guide/examples', activeMatch: '/guide/examples' },
      { text: 'Benchmarks', link: '/reference/benchmarks', activeMatch: '/reference/benchmarks' },
      { text: 'Security', link: '/reference/security', activeMatch: '/reference/security' },
      { text: 'Packages', items: packages.map(p => ({ text: p.text, link: `/${p.id}/` })) },
      { text: 'Packagist', link: 'https://packagist.org/packages/plumberphp/' },
      { text: 'result-php', link: 'https://nandordudas.github.io/result-php/' },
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
          { text: 'Runtimes', link: '/guide/runtimes' },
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
    footer: { message: 'Released under the MIT License.', copyright: 'Copyright © 2026 Nandor Dudas' },
  },
})
