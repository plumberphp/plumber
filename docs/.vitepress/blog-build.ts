// The blog's build-time side (Node only): which posts this build leaves out, the cover the head preloads, and the
// Atom feed. A post is live from its publishedAt on: a build before then has no page for it at all (no URL,
// sitemap entry, search hit, llms.txt line or feed entry). The Blog workflow (.github/workflows/blog.yml)
// redeploys once a post falls due. A preview build shows every post, scheduled ones marked:
//
//   pnpm docs:dev                       (sets BLOG_PREVIEW=1)
//   BLOG_PREVIEW=1 pnpm docs:build
import { existsSync, mkdirSync, readdirSync, readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

import { blogDescription, blogName, feedPath, instant, ogImage, type Post, site } from './blog'

export const preview = process.env.BLOG_PREVIEW === '1'

const root = new URL('../..', import.meta.url).pathname
const posts = join(root, 'docs/blog')

/** The post sources a build leaves out (srcExclude): every one not live yet, unless this is a preview. */
export function scheduledSources(now: Date = new Date()): string[] {
  if (preview || !existsSync(posts)) {
    return []
  }

  return readdirSync(posts)
    .filter(file => file.endsWith('.md') && file !== 'index.md')
    .filter((file) => {
      const value = readFileSync(join(posts, file), 'utf8').match(/^publishedAt:\s*['"]?([^'"\n#]+?)['"]?\s*(?:#.*)?$/m)?.[1]
      const at = instant(value)
      // Fail closed: a post whose date this can't read must not slip into a build early.
      if (at === undefined) {
        throw new Error(`docs/blog/${file}: publishedAt: must be YYYY-MM-DD or YYYY-MM-DDTHH:MM+HH:MM (see .claude/skills/plumber-blog/SKILL.md)`)
      }
      return Date.parse(at) > now.getTime()
    })
    .map(file => `docs/blog/${file}`)
}

export interface ImageMeta {
  width: number
  height: number
  widths: number[]
  color: string
  placeholder?: string
}

/** The rendered images of a post (docs/media-src/blog/render.mjs), by name; empty before the first render. */
export function images(slug: string): Record<string, ImageMeta> {
  const file = join(root, 'docs/.vitepress/theme/blog-images', `${slug}.json`)
  return existsSync(file) ? JSON.parse(readFileSync(file, 'utf8')) : {}
}

const escapeXml = (text: string): string =>
  text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')

/** The Atom feed of every live post, newest first: title, summary and cover, linking to the page. */
export function feedXml(list: Post[]): string {
  const live = list.filter(post => !post.scheduled)
  const updated = live.map(post => post.updatedAt ?? post.publishedAt).sort().at(-1) ?? new Date(0).toISOString()
  const entries = live.map((post) => {
    const url = `${site}${post.url}`
    const content = `<p><img src="${ogImage(post.slug)}" alt="${escapeXml(post.coverAlt)}" width="1200" height="630"></p>`
      + `<p>${escapeXml(post.description)}</p><p><a href="${url}">Read the post</a></p>`
    return `  <entry>
    <title>${escapeXml(post.title)}</title>
    <link rel="alternate" type="text/html" href="${url}"/>
    <id>${url}</id>
    <published>${post.publishedAt}</published>
    <updated>${post.updatedAt ?? post.publishedAt}</updated>
    <author><name>${escapeXml(post.author)}</name></author>
${post.tags.map(tag => `    <category term="${escapeXml(tag)}"/>`).join('\n')}
    <summary type="text">${escapeXml(post.description)}</summary>
    <content type="html">${escapeXml(content)}</content>
  </entry>`
  })

  return `<?xml version="1.0" encoding="utf-8"?>
<feed xmlns="http://www.w3.org/2005/Atom">
  <title>${escapeXml(blogName)}</title>
  <subtitle>${escapeXml(blogDescription)}</subtitle>
  <link rel="self" type="application/atom+xml" href="${site}${feedPath}"/>
  <link rel="alternate" type="text/html" href="${site}/blog/"/>
  <id>${site}/blog/</id>
  <updated>${updated}</updated>
  <icon>${site}/favicon.png</icon>
${entries.join('\n')}
</feed>
`
}

/** Writes the feed into the build; the dev server serves it from feedPlugin() instead. */
export function writeFeed(outDir: string, list: Post[]): void {
  mkdirSync(join(outDir, 'blog'), { recursive: true })
  writeFileSync(join(outDir, feedPath), feedXml(list))
}
