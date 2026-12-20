// Every post the build includes, newest first (blog.ts reads and checks the frontmatter). Scheduled posts are in
// it only in a preview build (blog-build.ts); components read it through posts.ts.
import { createContentLoader } from 'vitepress'

import { byNewest, type Post, toPost } from '../blog'

const preview = process.env.BLOG_PREVIEW === '1'

declare const data: Post[]
export { data }

export default createContentLoader('docs/blog/*.md', {
  includeSrc: true,
  transform: pages => pages
    .map(page => ({ page, slug: page.url.replace(/\.html$/, '').replace(/\/$/, '').split('/').pop() ?? '' }))
    .filter(({ slug }) => slug !== '' && slug !== 'blog' && slug !== 'index')
    .map(({ page, slug }) => toPost(slug, page.frontmatter, page.src))
    .filter(post => preview || !post.scheduled)
    .sort(byNewest),
})
