import { defineConfig } from 'vitepress'
import llmstxt from 'vitepress-plugin-llms'

import { cpuName, readBench, workerUs } from './bench'

const repo = 'https://github.com/nandordudas/plumber-php'
const base = '/plumber-php/' // GitHub Pages project site: https://nandordudas.github.io/plumber-php/

export default defineConfig({
  title: 'plumber-php',
  description: 'A small, strictly typed PHP 8.5 micro-framework for JSON APIs: PSR-7/15/17/11/3, compiled routing, FrankenPHP worker mode.',
  base,
  lang: 'en-US',
  cleanUrls: true,
  lastUpdated: true,
  head: [
    ['link', { rel: 'icon', type: 'image/png', href: `${base}favicon.png` }],
    ['link', { rel: 'apple-touch-icon', href: `${base}apple-touch-icon.png` }],
    ['meta', { name: 'theme-color', content: '#2994d2' }],
    ['meta', { property: 'og:title', content: 'plumber-php' }],
    ['meta', { property: 'og:description', content: 'A small, strictly typed PHP 8.5 micro-framework for JSON APIs' }],
    ['meta', { property: 'og:image', content: `https://nandordudas.github.io${base}logo.png` }],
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
    plugins: [
      llmstxt({
        domain: 'https://nandordudas.github.io',
        // The home page's tagline has build-time placeholders (see transformPageData); this is the plain version.
        description: 'A small, strictly typed PHP 8.5 micro-framework for JSON APIs: PSR-7/15/17/11/3/14, compiled routing, FrankenPHP worker mode.',
        details: 'Coding agents: install the plumber-php skill (`npx skills add nandordudas/plumber-php`) and the plumber-mcp server, see the AI agents guide.',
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
    logo: { src: '/logo-mark.png', alt: 'plumber-php mascot' },
    nav: [
      { text: 'Guide', link: '/guide/getting-started', activeMatch: '/guide/(?!examples)' },
      { text: 'Examples', link: '/guide/examples', activeMatch: '/guide/examples' },
      { text: 'Benchmarks', link: '/reference/benchmarks', activeMatch: '/reference/benchmarks' },
      { text: 'Security', link: '/reference/security', activeMatch: '/reference/security' },
      { text: 'Packagist', link: 'https://packagist.org/packages/nandordudas/plumber-php' },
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
          { text: 'Events', link: '/guide/events' },
          { text: 'Examples', link: '/guide/examples' },
          { text: 'Database', link: '/guide/database' },
          { text: 'Runtimes', link: '/guide/runtimes' },
          { text: 'Docker', link: '/guide/docker' },
          { text: 'Packages', link: '/guide/packages' },
          { text: 'AI agents', link: '/guide/ai-agents' },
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
    editLink: { pattern: `${repo}/edit/main/docs/:path`, text: 'Edit this page on GitHub' },
    search: { provider: 'local' },
    outline: { level: [2, 3] },
    footer: { message: 'Released under the MIT License.', copyright: 'Copyright © 2026 Nandor Dudas' },
  },
})
