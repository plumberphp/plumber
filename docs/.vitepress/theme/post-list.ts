// Every post the build includes, newest first, for the pages that list them (BlogIndex.vue). Kept apart from
// posts.ts so the list loads only where it is shown.
import type { Post } from '../blog'
import { data } from './blog.data'

export const posts: readonly Post[] = data

/** Tags by how many posts carry them, then by name. */
export function tags(): { tag: string, count: number }[] {
  const counts = new Map<string, number>()
  for (const post of posts) {
    for (const tag of post.tags) {
      counts.set(tag, (counts.get(tag) ?? 0) + 1)
    }
  }
  return [...counts].map(([tag, count]) => ({ tag, count })).sort((a, b) => b.count - a.count || a.tag.localeCompare(b.tag))
}
