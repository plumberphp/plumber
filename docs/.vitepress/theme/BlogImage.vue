<script setup lang="ts">
// A rendered blog image (docs/media-src/blog/render.mjs) as a responsive <picture>: AVIF, then WebP, at the width
// the layout needs; its size reserved up front (no layout shift). While it loads, the frame shows the art's blurred
// 24 px preview (on its average colour) with a slow shimmer, and the image fades in over it once decoded. A priority
// image (the page's main one, its LCP) is never hidden: it paints the moment it arrives.
// In a post: <BlogImage id="<slug>/<name>" alt="…" caption="…" />.
import { onMounted, ref } from 'vue'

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

// Server-rendered as shown: without JavaScript, or once hydrated with the image already in, nothing is hidden. On
// mount a lazy image still on its way is hidden and fades in on `load` (or `error`, so a failure never stays blank).
const element = ref<HTMLImageElement>()
const pending = ref(false)
onMounted(() => {
  pending.value = !props.priority && element.value !== undefined && !element.value.complete
})
const shown = (): void => {
  pending.value = false
}
</script>

<template>
  <figure class="blog-image">
    <!-- A figure in a post (it has a caption) opens at full size: its labels are small on a phone. -->
    <component :is="caption ? 'a' : 'span'" class="open" :href="caption ? img.full : undefined" :aria-label="caption ? `${alt} (full size)` : undefined">
      <picture
        class="frame"
        :class="{ pending }"
        :style="{ 'backgroundColor': img.color, 'aspectRatio': `${img.width} / ${img.height}`, '--vt-name': transition }"
        :data-vt="transition ? '' : undefined"
      >
        <span v-if="img.placeholder" class="preview" aria-hidden="true" :style="{ backgroundImage: `url(${img.placeholder})` }" />
        <source type="image/avif" :srcset="img.avif" :sizes="sizes">
        <img
          ref="element"
          :src="img.src"
          :srcset="img.webp"
          :sizes="sizes"
          :width="img.width"
          :height="img.height"
          :alt="alt"
          :loading="priority ? 'eager' : 'lazy'"
          :fetchpriority="priority ? 'high' : 'auto'"
          decoding="async"
          @load="shown"
          @error="shown"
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
  position: relative;
  display: block;
  overflow: hidden;
  border-radius: 10px;
  isolation: isolate;
}

/* The blurred preview: scaled past the frame so the blur's soft edge stays outside it. */
.preview {
  position: absolute;
  inset: 0;
  z-index: -1;
  background-size: cover;
  background-position: center;
  filter: blur(14px);
  transform: scale(1.12);
}

/* The skeleton's shimmer: one soft band crossing the preview while the image is on its way. */
.frame.pending::after {
  content: '';
  position: absolute;
  inset: 0;
  background: linear-gradient(100deg, transparent 30%, rgb(255 255 255 / 0.14) 50%, transparent 70%);
  background-size: 250% 100%;
  animation: blog-image-shimmer 1.6s ease-in-out infinite;
}

.frame img {
  position: relative;
  display: block;
  margin: 0;
  width: 100%;
  height: 100%;
  object-fit: cover;
  transition: opacity 0.5s ease, filter 0.6s ease, transform 0.6s ease;
}

.frame.pending img {
  opacity: 0;
  filter: blur(10px);
  transform: scale(1.02);
}

@keyframes blog-image-shimmer {
  from { background-position: 150% 0; }
  to { background-position: -50% 0; }
}

@media (prefers-reduced-motion: reduce) {
  .frame.pending::after {
    animation: none;
  }

  .frame img {
    transition: opacity 0.2s linear;
  }

  .frame.pending img {
    filter: none;
    transform: none;
  }
}

figcaption {
  margin-top: 10px;
  color: var(--vp-c-text-2);
  font-size: 14px;
  line-height: 1.5;
}
</style>
