<script setup lang="ts">
import { withBase } from 'vitepress'
import { onBeforeUnmount, onMounted, ref } from 'vue'

// Plays once, the first time it is mostly in view, and stops on the end card. With reduced motion it
// never autoplays: the end card is the poster and the controls are there.
const video = ref<HTMLVideoElement>()
let observer: IntersectionObserver | undefined

onMounted(() => {
  const element = video.value
  if (!element || matchMedia('(prefers-reduced-motion: reduce)').matches) {
    return
  }

  observer = new IntersectionObserver(
    ([entry]) => {
      if (entry?.isIntersecting) {
        element.play().catch(() => {}) // autoplay refused: the controls remain
        observer?.disconnect()
      }
    },
    { threshold: 0.6 },
  )
  observer.observe(element)
})

onBeforeUnmount(() => observer?.disconnect())
</script>

<template>
  <div class="hero-video">
    <video
      ref="video"
      muted
      playsinline
      controls
      preload="metadata"
      width="1280"
      height="720"
      :poster="withBase('/media/intro-poster.webp')"
      aria-label="Animation: a plumber fixes red failing code into green passing code, then presents plumber-php: Fast. Easy. Stable."
    >
      <source :src="withBase('/media/intro.webm')" type="video/webm" />
      <source :src="withBase('/media/intro.mp4')" type="video/mp4" />
    </video>
  </div>
</template>

<style scoped>
.hero-video {
  margin: 0 auto;
  padding: 0 24px 48px;
  max-width: 880px;
}

@media (min-width: 640px) {
  .hero-video {
    padding: 0 48px 64px;
  }
}

video {
  display: block;
  width: 100%;
  height: auto;
  border-radius: 16px;
  border: 1px solid var(--vp-c-divider);
  box-shadow: 0 16px 48px rgba(31, 58, 104, 0.18);
  background: #ececec;
}
</style>
