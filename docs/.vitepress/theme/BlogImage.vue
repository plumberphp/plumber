<script setup lang="ts">
// A rendered blog image (docs/media-src/blog/render.mjs) as a responsive <picture>: AVIF, then WebP, at the width
// the layout needs; its size reserved up front (no layout shift) and its average colour shown while it loads.
// In a post: <BlogImage id="<slug>/<name>" alt="…" caption="…" />.
import { useImage } from './posts'

const props = withDefaults(defineProps<{
  id: string
  alt: string
  caption?: string
  /** What the layout gives it; the default is the article column (688 px wide at most). */
  sizes?: string
  /** The page's main image: load it first instead of lazily. */
  priority?: boolean
  /** A view-transition-name, set only while a page transition runs (custom.css). */
  transition?: string
}>(), { sizes: '(min-width: 768px) 688px, calc(100vw - 48px)', priority: false })

const img = useImage(() => props.id)
</script>

<template>
  <figure class="blog-image">
    <!-- A figure in a post (it has a caption) opens at full size: its labels are small on a phone. -->
    <component :is="caption ? 'a' : 'span'" class="open" :href="caption ? img.full : undefined" :aria-label="caption ? `${alt} (full size)` : undefined">
    <picture
      class="frame"
      :style="{ 'backgroundColor': img.color, 'aspectRatio': `${img.width} / ${img.height}`, '--vt-name': transition }"
      :data-vt="transition ? '' : undefined"
    >
      <source type="image/avif" :srcset="img.avif" :sizes="sizes">
      <img
        :src="img.src"
        :srcset="img.webp"
        :sizes="sizes"
        :width="img.width"
        :height="img.height"
        :alt="alt"
        :loading="priority ? 'eager' : 'lazy'"
        :fetchpriority="priority ? 'high' : 'auto'"
        decoding="async"
      >
    </picture>
    </component>
    <figcaption v-if="caption">
      {{ caption }}
    </figcaption>
  </figure>
</template>

<style scoped>
.blog-image {
  margin: 28px 0;
}

.open {
  display: block;
}

.frame {
  display: block;
  overflow: hidden;
  border-radius: 10px;
}

.frame img {
  display: block;
  margin: 0;
  width: 100%;
  height: 100%;
  object-fit: cover;
}

figcaption {
  margin-top: 10px;
  color: var(--vp-c-text-2);
  font-size: 14px;
  line-height: 1.5;
}
</style>
