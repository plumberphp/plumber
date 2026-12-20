// Which blog posts are due (their publishedAt has passed) but not on the live site yet: the Blog workflow
// (.github/workflows/blog.yml) redeploys when there is one. The live site's Atom feed lists every published post.
//
//   node bin/blog-due.mjs            prints the missing slugs; with GITHUB_OUTPUT set, writes deploy=true|false
import { appendFileSync, existsSync, readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'

import { instant } from '../docs/.vitepress/blog.ts'

const root = new URL('..', import.meta.url).pathname
const dir = join(root, 'docs/blog')
const feed = 'https://plumberphp.dev/blog/feed.xml'
const now = Date.now()

const due = existsSync(dir)
  ? readdirSync(dir)
      .filter(file => file.endsWith('.md') && file !== 'index.md')
      .filter((file) => {
        const value = readFileSync(join(dir, file), 'utf8').match(/^publishedAt:\s*['"]?([^'"\n#]+?)['"]?\s*(?:#.*)?$/m)?.[1]
        const at = instant(value)
        return at !== undefined && Date.parse(at) <= now
      })
      .map(file => file.slice(0, -3))
  : []

// No feed yet (the first post) counts as nothing live.
const response = await fetch(feed, { headers: { 'cache-control': 'no-cache' } })
if (!response.ok && response.status !== 404) {
  throw new Error(`${feed}: HTTP ${response.status}`)
}
const xml = response.ok ? await response.text() : ''
const live = new Set([...xml.matchAll(/<id>https:\/\/plumberphp\.dev\/blog\/([a-z0-9-]+)<\/id>/g)].map(m => m[1]))

const missing = due.filter(slug => !live.has(slug))
console.log(missing.length === 0 ? 'Every due post is live.' : `Due, not live: ${missing.join(', ')}`)

if (process.env.GITHUB_OUTPUT) {
  appendFileSync(process.env.GITHUB_OUTPUT, `deploy=${missing.length > 0}\n`)
}
