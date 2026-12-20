// The blog (docs/blog/<slug>.md, served at /blog/<slug>): what a post is, read from its frontmatter, and the tags it
// puts in <head>. Shared by the build (config.ts, the data loader, the feed) and the theme, so it imports nothing
// from Node. The contract writers follow is .claude/skills/plumber-blog/SKILL.md; keep the two in step.
import type { HeadConfig } from 'vitepress'

export const site = 'https://plumberphp.dev'
export const blogName = 'Plumber PHP blog'
export const blogDescription = 'Stories behind Plumber PHP: the problems its code solves, what goes wrong without it, and what each release changes.'
export const feedPath = '/blog/feed.xml'
const defaultAuthor = 'Nandor Dudas'

// The link preview the renderer writes for every post (docs/media-src/blog/render.mjs).
export const og = { width: 1200, height: 630 }

export interface Post {
  slug: string
  url: string
  title: string
  description: string
  /** ISO instant (UTC): the post is live from then on, and absent from every build before it. */
  publishedAt: string
  /** ISO instant (UTC), only when the post changed in a way a reader cares about. */
  updatedAt?: string
  /** Not live yet: only a preview (`pnpm docs:dev`, BLOG_PREVIEW=1) shows it. */
  scheduled: boolean
  author: string
  tags: string[]
  coverAlt: string
  /** Reading time, rounded up; 0 when the source wasn't read (the head doesn't need it). */
  minutes: number
  /** The post's knowledge base, in the author's order: shown as "Further reading", cited in its JSON-LD. */
  references: Reference[]
}

/** What a reference is, as the reader decides whether to open it: the standard itself, official docs, or a take on it. */
export const referenceKinds = { rfc: 'RFC', spec: 'Spec', docs: 'Docs', paper: 'Paper', book: 'Book', article: 'Article', code: 'Code' } as const

export interface Reference {
  title: string
  url: string
  kind: keyof typeof referenceKinds
  /** One line: what the reader gets there. */
  note?: string
}

/** The post a page is, from its served path (`blog/<slug>.md`); null for the blog's index and every other page. */
export function postSlug(relativePath: string): string | null {
  const match = relativePath.match(/^blog\/([a-z0-9]+(?:-[a-z0-9]+)*)\.md$/)
  return match && match[1] !== 'index' ? match[1] : null
}

export const postUrl = (slug: string): string => `/blog/${slug}`
export const ogImage = (slug: string): string => `${site}/media/blog/${slug}/og.jpg`

// YAML's timestamp, the same values js-yaml reads into a Date: a date (2026-12-20, midnight UTC) or a moment
// (2026-12-24T09:00+01:00, 2026-12-24 09:00:00 +01:00; without an offset it is UTC). Quoted or not, a value means
// the same moment here, in the build's scan for scheduled posts (blog-build.ts) and in bin/blog-due.mjs.
const timestampPattern = /^(\d{4})-(\d{2})-(\d{2})(?:(?:[Tt]|[ \t]+)(\d{1,2}):(\d{2})(?::(\d{2})(\.\d+)?)?[ \t]*(Z|[+-]\d{1,2}(?::?\d{2})?)?)?$/

export function instant(value: unknown): string | undefined {
  if (value instanceof Date) {
    return Number.isNaN(value.getTime()) ? undefined : value.toISOString()
  }
  const match = typeof value === 'string' ? value.trim().match(timestampPattern) : null
  if (match === null) {
    return undefined
  }

  const [, year, month, day, hour = '0', minute = '00', second = '00', fraction = '', zone = 'Z'] = match
  const offset = zone === 'Z'
    ? 'Z'
    : zone.replace(/^([+-])(\d{1,2}):?(\d{2})?$/, (_, sign: string, h: string, m = '00') => `${sign}${h.padStart(2, '0')}:${m}`)
  const time = Date.parse(`${year}-${month}-${day}T${hour.padStart(2, '0')}:${minute}:${second}${fraction}${offset}`)
  return Number.isNaN(time) ? undefined : new Date(time).toISOString()
}

const words = (markdown: string): number =>
  markdown.replace(/^---\r?\n[\s\S]*?\r?\n---\r?\n/, '').split(/\s+/).filter(Boolean).length

/** A post from its frontmatter; a missing or malformed field fails the build with the file and the fix. */
export function toPost(slug: string, frontmatter: Record<string, any>, source?: string, now: Date = new Date()): Post {
  const fail = (problem: string): never => {
    throw new Error(`docs/blog/${slug}.md: ${problem} (see .claude/skills/plumber-blog/SKILL.md)`)
  }
  const text = (field: string): string => {
    const value = frontmatter[field]
    return typeof value === 'string' && value.trim() !== '' ? value.trim() : fail(`frontmatter needs ${field}:`)
  }

  const publishedAt = instant(frontmatter.publishedAt) ?? fail('publishedAt: must be YYYY-MM-DD or YYYY-MM-DDTHH:MM+HH:MM')
  const updatedAt = frontmatter.updatedAt === undefined
    ? undefined
    : instant(frontmatter.updatedAt) ?? fail('updatedAt: must be YYYY-MM-DD or YYYY-MM-DDTHH:MM+HH:MM')
  if (updatedAt !== undefined && updatedAt < publishedAt) {
    fail('updatedAt: is before publishedAt:')
  }

  const tags = frontmatter.tags ?? []
  if (!Array.isArray(tags) || tags.length === 0 || tags.length > 4 || !tags.every(t => typeof t === 'string' && /^[a-z0-9]+(-[a-z0-9]+)*$/.test(t))) {
    fail('tags: must be 1 to 4 lowercase kebab-case words')
  }

  // The LLM copies (vitepress-plugin-llms) take the body only: the title goes in as an <llm-only> H1.
  const title = text('title')
  if (source !== undefined && source.match(/<llm-only>\s*#\s+(.+?)\s*<\/llm-only>/)?.[1] !== title) {
    fail(`the body must start with <llm-only>, a blank line, # ${title}, a blank line, </llm-only>`)
  }

  const references = frontmatter.references ?? []
  if (!Array.isArray(references) || references.length < 3 || references.length > 12) {
    fail('references: must list 3 to 12 sources, primary ones first')
  }
  references.forEach((ref: any, i: number) => {
    const at = `references[${i}]`
    if (typeof ref?.title !== 'string' || ref.title.trim() === '') fail(`${at} needs a title:`)
    if (typeof ref.url !== 'string' || !/^https:\/\/[^\s/]+\.[^\s]+$/.test(ref.url)) fail(`${at}.url must be an https:// URL`)
    if (!(ref.kind in referenceKinds)) fail(`${at}.kind must be one of ${Object.keys(referenceKinds).join(', ')}`)
    if (ref.note !== undefined && (typeof ref.note !== 'string' || ref.note.length > 160)) fail(`${at}.note must be one line, at most 160 characters`)
  })

  return {
    slug,
    url: postUrl(slug),
    title,
    description: text('description'),
    publishedAt,
    ...(updatedAt !== undefined && { updatedAt }),
    scheduled: Date.parse(publishedAt) > now.getTime(),
    author: typeof frontmatter.author === 'string' ? frontmatter.author : defaultAuthor,
    tags,
    coverAlt: text('coverAlt'),
    minutes: source === undefined ? 0 : Math.max(1, Math.ceil(words(source) / 230)),
    references: references.map((ref: Reference) => ({ title: ref.title.trim(), url: ref.url, kind: ref.kind, ...(ref.note && { note: ref.note.trim() }) })),
  }
}

/** Newest first; a tie (same day) by title, so the order never depends on the file system. */
export const byNewest = (a: Post, b: Post): number =>
  b.publishedAt.localeCompare(a.publishedAt) || a.title.localeCompare(b.title)

const publisher = {
  '@type': 'Organization',
  'name': 'Plumber PHP',
  'url': `${site}/`,
  'logo': { '@type': 'ImageObject', 'url': `${site}/logo.png` },
}

const jsonLd = (data: object): HeadConfig =>
  // `</` can't end the script early: JSON allows `<\/`.
  ['script', { type: 'application/ld+json' }, JSON.stringify(data).replace(/<\//g, '<\\/')]

/**
 * A post's head: Open Graph `article`, the X card, the author and dates (LinkedIn and Google read
 * `article:published_time`), and JSON-LD `BlogPosting` + `BreadcrumbList` for Google's rich results.
 * `cover` is the responsive cover the header shows first, preloaded so it isn't discovered late.
 */
export function postHead(post: Post, cover: { srcset: string, sizes: string } | null): HeadConfig[] {
  const url = `${site}${post.url}`
  const image = ogImage(post.slug)
  const modified = post.updatedAt ?? post.publishedAt
  return [
    // The post's own title: a preview card already names the site (og:site_name).
    ['meta', { property: 'og:title', content: post.title }],
    ['meta', { property: 'og:type', content: 'article' }],
    ['meta', { property: 'og:image', content: image }],
    ['meta', { property: 'og:image:type', content: 'image/jpeg' }],
    ['meta', { property: 'og:image:width', content: String(og.width) }],
    ['meta', { property: 'og:image:height', content: String(og.height) }],
    ['meta', { property: 'og:image:alt', content: post.coverAlt }],
    ['meta', { property: 'article:published_time', content: post.publishedAt }],
    ['meta', { property: 'article:modified_time', content: modified }],
    ['meta', { property: 'article:author', content: post.author }],
    ['meta', { property: 'article:section', content: 'Blog' }],
    // VitePress keeps one meta per property, so the tags go in one (Open Graph readers split on commas).
    ['meta', { property: 'article:tag', content: post.tags.join(', ') }],
    ['meta', { name: 'keywords', content: post.tags.join(', ') }],
    ['meta', { name: 'author', content: post.author }],
    ['meta', { name: 'twitter:card', content: 'summary_large_image' }],
    ['meta', { name: 'twitter:image', content: image }],
    ['meta', { name: 'twitter:image:alt', content: post.coverAlt }],
    // Google may show the large cover in Search and Discover.
    ['meta', { name: 'robots', content: 'max-image-preview:large' }],
    ...(cover === null
      ? []
      : [['link', { rel: 'preload', as: 'image', type: 'image/avif', imagesrcset: cover.srcset, imagesizes: cover.sizes, fetchpriority: 'high' }] as HeadConfig]),
    jsonLd({
      '@context': 'https://schema.org',
      '@type': 'BlogPosting',
      'headline': post.title,
      'description': post.description,
      'image': [image],
      'datePublished': post.publishedAt,
      'dateModified': modified,
      'author': { '@type': 'Person', 'name': post.author },
      publisher,
      'mainEntityOfPage': { '@type': 'WebPage', '@id': url },
      'url': url,
      'keywords': post.tags.join(', '),
      'inLanguage': 'en-US',
      ...(post.references.length > 0 && { citation: post.references.map(ref => ({ '@type': 'CreativeWork', 'name': ref.title, 'url': ref.url })) }),
    }),
    jsonLd({
      '@context': 'https://schema.org',
      '@type': 'BreadcrumbList',
      'itemListElement': [
        { '@type': 'ListItem', 'position': 1, 'name': 'Plumber PHP', 'item': `${site}/` },
        { '@type': 'ListItem', 'position': 2, 'name': 'Blog', 'item': `${site}/blog/` },
        { '@type': 'ListItem', 'position': 3, 'name': post.title, 'item': url },
      ],
    }),
  ]
}

/** The index's head: JSON-LD `Blog` listing every post. */
export function blogIndexHead(posts: Post[]): HeadConfig[] {
  return [
    jsonLd({
      '@context': 'https://schema.org',
      '@type': 'Blog',
      'name': blogName,
      'description': blogDescription,
      'url': `${site}/blog/`,
      publisher,
      'blogPost': posts.map(post => ({
        '@type': 'BlogPosting',
        'headline': post.title,
        'url': `${site}${post.url}`,
        'datePublished': post.publishedAt,
        'image': ogImage(post.slug),
        'author': { '@type': 'Person', 'name': post.author },
      })),
    }),
  ]
}

/**
 * The home page's JSON-LD: the site (`WebSite`, its name in results) and the project (`SoftwareSourceCode`), so
 * search and answer engines read what Plumber PHP is, its language, licence and repository without parsing the hero.
 */
export function homeHead(description: string, repository: string): HeadConfig[] {
  return [
    jsonLd({
      '@context': 'https://schema.org',
      '@graph': [
        { '@type': 'WebSite', 'name': 'Plumber PHP', 'url': `${site}/`, description, publisher },
        {
          '@type': 'SoftwareSourceCode',
          'name': 'Plumber PHP',
          description,
          'url': `${site}/`,
          'codeRepository': repository,
          'programmingLanguage': { '@type': 'ComputerLanguage', 'name': 'PHP', 'version': '8.5' },
          'runtimePlatform': 'PHP 8.5',
          'license': 'https://opensource.org/license/mit',
          publisher,
        },
      ],
    }),
  ]
}
