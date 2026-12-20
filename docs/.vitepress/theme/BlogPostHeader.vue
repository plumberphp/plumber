<script setup lang="ts">
// Above a post's text (Layout.vue, doc-before): the way back to the list, the title (posts have no # heading of
// their own), the description as the lede, who and when, and the cover, which carries its view-transition name
// from the list's card.
import { withBase } from 'vitepress'

import BlogImage from './BlogImage.vue'
import { coverId, coverTransition, formatDate, formatMoment, type Post } from './posts'

defineProps<{ post: Post }>()
</script>

<template>
  <header class="post-header">
    <a class="back" :href="withBase('/blog/')">All posts</a>
    <p v-if="post.scheduled" class="scheduled">
      Scheduled: this post goes live {{ formatMoment(post.publishedAt) }}. Only previews show it until then.
    </p>
    <h1>{{ post.title }}</h1>
    <p class="lede">
      {{ post.description }}
    </p>
    <div class="byline">
      <span class="author">{{ post.author }}</span>
      <span>
        <time :datetime="post.publishedAt">{{ formatDate(post.publishedAt) }}</time><template v-if="post.updatedAt">, updated
          <time :datetime="post.updatedAt">{{ formatDate(post.updatedAt) }}</time></template>
      </span>
      <span>{{ post.minutes }} min read</span>
      <a v-if="post.references?.length" class="sources" href="#further-reading">{{ post.references.length }} {{ post.references.length === 1 ? 'source' : 'sources' }}</a>
    </div>
    <ul class="tags" aria-label="Tags">
      <li v-for="tag in post.tags" :key="tag">
        <a :href="withBase(`/blog/?tag=${encodeURIComponent(tag)}`)">{{ tag }}</a>
      </li>
    </ul>
    <BlogImage
      class="cover"
      :id="coverId(post)"
      :alt="post.coverAlt"
      sizes="(min-width: 768px) 688px, calc(100vw - 48px)"
      priority
      :transition="coverTransition(post)"
    />
  </header>
</template>

<style scoped>
.post-header {
  margin-bottom: 40px;
}

.back {
  color: var(--vp-c-text-2);
  font-size: 14px;
  font-weight: 500;
}

.back::before {
  margin-right: 6px;
  content: '←';
}

.back:hover {
  color: var(--vp-c-brand-1);
}

.scheduled {
  margin: 16px 0 0;
  padding: 10px 14px;
  border-radius: 8px;
  background: var(--vp-c-warning-soft);
  color: var(--vp-c-text-1);
  font-size: 14px;
}

h1 {
  margin: 20px 0 0;
  font-size: clamp(32px, 5vw, 44px);
  font-weight: 800;
  line-height: 1.12;
  letter-spacing: -0.03em;
  text-wrap: balance;
}

.lede {
  margin: 16px 0 0;
  color: var(--vp-c-text-2);
  font-size: 19px;
  line-height: 1.55;
  text-wrap: pretty;
}

.sources {
  color: var(--vp-c-text-2);
  text-decoration: underline;
  text-decoration-color: var(--vp-c-divider);
  text-underline-offset: 3px;
}

.sources:hover {
  color: var(--vp-c-brand-1);
}

.byline {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 18px;
  margin-top: 22px;
  color: var(--vp-c-text-2);
  font-size: 14px;
}

.author {
  color: var(--vp-c-text-1);
  font-weight: 600;
}

.tags {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin: 14px 0 0;
  padding: 0;
  list-style: none;
}

.tags a {
  display: inline-block;
  padding: 2px 10px;
  border-radius: 999px;
  background: var(--vp-c-brand-soft);
  color: var(--vp-c-brand-1);
  font-size: 13px;
  font-weight: 500;
}

.tags a:hover {
  background: var(--vp-c-brand-2);
  color: var(--vp-c-white);
}

.cover {
  margin: 28px 0 0;
}
</style>
