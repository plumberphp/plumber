<script setup lang="ts">
// /blog/: every post on one pipe, newest at the top, each hung from a copper fitting at its date. The newest
// post leads with its full cover; the rest show theirs beside the text. A tag narrows the list (?tag=… keeps it
// in the URL, so a post's tag links land on the filtered list).
import { withBase } from 'vitepress'
import { computed, onMounted, ref } from 'vue'

import { blogDescription, feedPath } from '../blog'
import { track } from './analytics'
import BlogImage from './BlogImage.vue'
import { posts, tags } from './post-list'
import { coverId, coverTransition, formatDate, formatMoment } from './posts'

const allTags = tags()
const tag = ref('')
const shown = computed(() => tag.value === '' ? posts : posts.filter(post => post.tags.includes(tag.value)))

onMounted(() => {
  const wanted = new URLSearchParams(location.search).get('tag') ?? ''
  tag.value = allTags.some(t => t.tag === wanted) ? wanted : ''
})

function pick(next: string): void {
  tag.value = next
  const url = new URL(location.href)
  if (next === '') {
    url.searchParams.delete('tag')
  } else {
    url.searchParams.set('tag', next)
  }
  history.replaceState(history.state, '', url)
  track('select_content', { content_type: 'blog_tag', item_id: next })
}
</script>

<template>
  <div class="blog-index">
    <header class="intro">
      <h1>Blog</h1>
      <p class="lede">
        {{ blogDescription }}
      </p>
      <div class="filters">
        <div v-if="allTags.length > 1" class="tags" role="group" aria-label="Filter posts by tag">
          <button type="button" :aria-pressed="tag === ''" @click="pick('')">
            All posts
          </button>
          <button
            v-for="t in allTags"
            :key="t.tag"
            type="button"
            :aria-pressed="tag === t.tag"
            @click="pick(t.tag)"
          >
            {{ t.tag }} <span class="count">{{ t.count }}</span>
          </button>
        </div>
        <a class="feed" :href="withBase(feedPath)">Subscribe to the feed</a>
      </div>
    </header>

    <p v-if="posts.length === 0" class="empty">
      No posts yet. Subscribe to the feed to get the first one.
    </p>

    <ol v-else class="pipe">
      <li
        v-for="(post, i) in shown"
        :key="post.slug"
        class="entry"
        :class="{ lead: i === 0 }"
      >
        <span class="fitting" aria-hidden="true" />
        <p class="when">
          <time :datetime="post.publishedAt">{{ formatDate(post.publishedAt) }}</time>
          <span v-if="post.scheduled" class="scheduled" :title="`Goes live ${formatMoment(post.publishedAt)}`">Scheduled</span>
        </p>
        <article class="card">
          <BlogImage
            class="cover"
            :id="coverId(post)"
            :alt="post.coverAlt"
            :sizes="i === 0 ? '(min-width: 1024px) 880px, calc(100vw - 72px)' : '(min-width: 768px) 300px, calc(100vw - 72px)'"
            :priority="i === 0"
            :transition="coverTransition(post)"
          />
          <div class="text">
            <h2>
              <a :href="withBase(post.url)" @click="track('select_content', { content_type: 'blog_post', item_id: post.slug })">{{ post.title }}</a>
            </h2>
            <p class="description">
              {{ post.description }}
            </p>
            <p class="meta">
              <span>{{ post.minutes }} min read</span>
              <span v-for="t in post.tags" :key="t" class="tag">{{ t }}</span>
            </p>
          </div>
        </article>
      </li>
    </ol>
  </div>
</template>

<style scoped>
.blog-index {
  --pipe: #d3e2ef;
  --fitting: #b0743c;

  max-width: 960px;
  margin: 0 auto;
  padding: 48px 24px 96px;
}

.dark .blog-index {
  --pipe: #24364d;
  --fitting: #c98a4e;
}

.intro h1 {
  margin: 0;
  font-size: clamp(40px, 7vw, 64px);
  font-weight: 800;
  line-height: 1;
  letter-spacing: -0.03em;
}

.lede {
  max-width: 60ch;
  margin: 16px 0 0;
  color: var(--vp-c-text-2);
  font-size: 18px;
  line-height: 1.6;
}

.filters {
  display: flex;
  flex-wrap: wrap;
  gap: 12px 24px;
  align-items: center;
  justify-content: space-between;
  margin-top: 28px;
}

.tags {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.tags button {
  padding: 4px 12px;
  border: 1px solid var(--vp-c-divider);
  border-radius: 999px;
  color: var(--vp-c-text-2);
  font-size: 14px;
  transition: border-color 0.2s, color 0.2s;
}

.tags button:hover {
  border-color: var(--vp-c-brand-2);
  color: var(--vp-c-text-1);
}

.tags button[aria-pressed='true'] {
  border-color: var(--vp-c-brand-1);
  background: var(--vp-c-brand-soft);
  color: var(--vp-c-brand-1);
}

.count {
  margin-left: 2px;
  color: var(--vp-c-text-3);
}

.feed {
  color: var(--vp-c-brand-1);
  font-size: 14px;
  font-weight: 500;
}

.feed:hover {
  text-decoration: underline;
}

.empty {
  margin-top: 48px;
  color: var(--vp-c-text-2);
}

/* The pipe: one rounded run down the left edge; every post hangs off a fitting at its date. */
.pipe {
  position: relative;
  margin: 48px 0 0;
  padding: 0 0 0 36px;
  list-style: none;
}

.pipe::before {
  position: absolute;
  top: 6px;
  bottom: 0;
  left: 6px;
  width: 8px;
  border-radius: 4px;
  background: var(--pipe);
  content: '';
}

.entry {
  position: relative;
  margin: 0;
  padding-bottom: 56px;
}

.fitting {
  position: absolute;
  top: 4px;
  left: -36px;
  width: 20px;
  height: 14px;
  border-radius: 4px;
  background: var(--fitting);
  box-shadow: inset 0 -3px 0 rgb(0 0 0 / 0.18);
}

.when {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 12px;
  align-items: baseline;
  margin: 0 0 14px;
  color: var(--vp-c-text-2);
  font-size: 14px;
  font-weight: 500;
  line-height: 22px;
}

.scheduled {
  padding: 0 8px;
  border-radius: 4px;
  background: var(--vp-c-warning-soft);
  color: var(--vp-c-warning-1);
  font-size: 13px;
}

/* The whole card opens the post; the title link is the one focusable element. */
.card {
  position: relative;
  display: grid;
  grid-template-columns: minmax(0, 1fr) 300px;
  gap: 28px;
  align-items: start;
}

.card .cover {
  order: 2;
  margin: 0;
}

.lead .card {
  grid-template-columns: minmax(0, 1fr);
  gap: 20px;
}

.lead .card .cover {
  order: 0;
}

.text h2 {
  margin: 0;
  font-size: 22px;
  font-weight: 700;
  line-height: 1.3;
  letter-spacing: -0.015em;
}

.lead .text h2 {
  font-size: clamp(26px, 4vw, 36px);
  line-height: 1.15;
  letter-spacing: -0.025em;
}

.text h2 a {
  color: var(--vp-c-text-1);
}

.text h2 a::after {
  position: absolute;
  inset: 0;
  content: '';
}

.text h2 a:focus-visible {
  outline: none;
}

.card:has(a:focus-visible) {
  border-radius: 12px;
  outline: 2px solid var(--vp-c-brand-1);
  outline-offset: 8px;
}

.card:hover h2 a {
  color: var(--vp-c-brand-1);
}

.description {
  max-width: 62ch;
  margin: 10px 0 0;
  color: var(--vp-c-text-2);
  font-size: 16px;
  line-height: 1.6;
}

.lead .description {
  font-size: 18px;
}

.meta {
  display: flex;
  flex-wrap: wrap;
  gap: 6px 14px;
  margin: 14px 0 0;
  color: var(--vp-c-text-3);
  font-size: 14px;
}

.tag {
  color: var(--vp-c-brand-1);
}

@media (max-width: 767px) {
  .blog-index {
    padding-top: 32px;
  }

  .pipe {
    padding-left: 28px;
  }

  .pipe::before {
    left: 4px;
    width: 6px;
  }

  .fitting {
    left: -28px;
    width: 16px;
    height: 12px;
  }

  .card {
    grid-template-columns: minmax(0, 1fr);
    gap: 16px;
  }

  .card .cover {
    order: 0;
  }
}
</style>
