<script setup lang="ts">
// Below a post's text (Layout.vue, doc-footer-before): share it, read the one before or after it, subscribe. Its
// top edge is also where a post counts as read (article_read, once per visit to the page).
import { withBase } from 'vitepress'
import { onBeforeUnmount, onMounted, ref } from 'vue'

import { feedPath, site } from '../blog'
import { track } from './analytics'
import BlogImage from './BlogImage.vue'
import BlogReferences from './BlogReferences.vue'
import { coverId, formatDate, type Post } from './posts'

const props = defineProps<{ post: Post, older: Post | null, newer: Post | null }>()

const end = ref<HTMLElement>()
const copied = ref(false)
const canShare = ref(false)
let observer: IntersectionObserver | undefined
const opened = Date.now()

const url = (): string => `${site}${props.post.url}`
const encoded = (): string => encodeURIComponent(url())

const networks = [
  { method: 'linkedin', label: 'LinkedIn', href: () => `https://www.linkedin.com/sharing/share-offsite/?url=${encoded()}` },
  { method: 'x', label: 'X', href: () => `https://x.com/intent/post?url=${encoded()}&text=${encodeURIComponent(props.post.title)}` },
  { method: 'bluesky', label: 'Bluesky', href: () => `https://bsky.app/intent/compose?text=${encodeURIComponent(`${props.post.title} ${url()}`)}` },
] as const

const shared = (method: 'linkedin' | 'x' | 'bluesky' | 'copy_link' | 'native'): void =>
  track('share', { method, content_type: 'blog_post', item_id: props.post.slug })

async function copy(): Promise<void> {
  await navigator.clipboard.writeText(url())
  copied.value = true
  setTimeout(() => (copied.value = false), 2000)
  shared('copy_link')
}

async function share(): Promise<void> {
  try {
    await navigator.share({ title: props.post.title, text: props.post.description, url: url() })
    shared('native')
  } catch {
    // Dismissed: nothing was shared.
  }
}

onMounted(() => {
  canShare.value = typeof navigator.share === 'function'
  observer = new IntersectionObserver((entries) => {
    if (entries.some(entry => entry.isIntersecting)) {
      track('article_read', {
        item_id: props.post.slug,
        reading_minutes: props.post.minutes,
        engaged_seconds: Math.round((Date.now() - opened) / 1000),
      })
      observer?.disconnect()
    }
  })
  if (end.value) {
    observer.observe(end.value)
  }
})

onBeforeUnmount(() => observer?.disconnect())
</script>

<template>
  <footer ref="end" class="post-footer">
    <BlogReferences :references="post.references ?? []" />
    <div class="share">
      <p class="label">
        Share this post
      </p>
      <div class="buttons">
        <a
          v-for="n in networks"
          :key="n.method"
          :href="n.href()"
          target="_blank"
          rel="noopener noreferrer"
          @click="shared(n.method)"
        >{{ n.label }}</a>
        <button type="button" @click="copy">
          {{ copied ? 'Link copied' : 'Copy link' }}
        </button>
        <button v-if="canShare" type="button" @click="share">
          More…
        </button>
      </div>
      <span class="sr-only" aria-live="polite">{{ copied ? 'Link copied' : '' }}</span>
    </div>

    <nav v-if="older || newer" class="neighbours" aria-label="More posts">
      <a v-if="newer" class="neighbour" :href="withBase(newer.url)">
        <BlogImage :id="coverId(newer)" alt="" sizes="160px" />
        <span class="direction">Newer</span>
        <span class="title">{{ newer.title }}</span>
        <time :datetime="newer.publishedAt">{{ formatDate(newer.publishedAt) }}</time>
      </a>
      <a v-if="older" class="neighbour" :href="withBase(older.url)">
        <BlogImage :id="coverId(older)" alt="" sizes="160px" />
        <span class="direction">Older</span>
        <span class="title">{{ older.title }}</span>
        <time :datetime="older.publishedAt">{{ formatDate(older.publishedAt) }}</time>
      </a>
    </nav>

    <p class="more">
      <a :href="withBase('/blog/')">All posts</a>
      <a :href="withBase(feedPath)">Subscribe to the feed</a>
    </p>
  </footer>
</template>

<style scoped>
.post-footer {
  margin-top: 56px;
  padding-top: 28px;
  border-top: 1px solid var(--vp-c-divider);
}

.label {
  margin: 0 0 12px;
  font-weight: 600;
}

.buttons {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.buttons a,
.buttons button {
  padding: 6px 14px;
  border: 1px solid var(--vp-c-divider);
  border-radius: 999px;
  color: var(--vp-c-text-1);
  font-size: 14px;
  font-weight: 500;
  transition: border-color 0.2s, color 0.2s;
}

.buttons a:hover,
.buttons button:hover {
  border-color: var(--vp-c-brand-1);
  color: var(--vp-c-brand-1);
}

.neighbours {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
  gap: 16px;
  margin-top: 36px;
}

.neighbour {
  display: grid;
  grid-template-columns: 112px minmax(0, 1fr);
  grid-template-rows: auto auto 1fr;
  column-gap: 14px;
  padding: 12px;
  border: 1px solid var(--vp-c-divider);
  border-radius: 12px;
  color: var(--vp-c-text-1);
  transition: border-color 0.2s;
}

.neighbour:hover {
  border-color: var(--vp-c-brand-1);
}

.neighbour :deep(.blog-image) {
  grid-row: 1 / 4;
  margin: 0;
}

.neighbour :deep(.frame) {
  border-radius: 6px;
}

.direction,
.neighbour time {
  color: var(--vp-c-text-2);
  font-size: 13px;
}

.title {
  margin: 2px 0;
  font-weight: 600;
  line-height: 1.35;
}

.more {
  display: flex;
  gap: 20px;
  margin-top: 28px;
  font-size: 14px;
  font-weight: 500;
}

.more a {
  color: var(--vp-c-brand-1);
}

.more a:hover {
  text-decoration: underline;
}

.sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
</style>
