<script setup lang="ts">
import { useData, withBase } from 'vitepress'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'

// Embeds an interactive archify viewer (pan/zoom, focus, source links) from docs/public/diagrams.
// `height` holds the space until the viewer loads; then the frame takes the height of the drawn diagram
// (it is scaled to the frame's width), so there is no blank band under a wide one.
const props = withDefaults(defineProps<{ name: string; title: string; height?: number }>(), { height: 560 })

const { isDark } = useData()
const page = computed(() => withBase(`/diagrams/${props.name}.html`))
const src = computed(() => `${page.value}?embed=1&theme=${isDark.value ? 'dark' : 'light'}`)

const fitted = ref<number>()
// A skeleton (shimmering frame) holds the space until the lazy iframe has loaded; it is back for a theme switch's
// reload. Server-rendered without it: with no JavaScript the iframe still loads, and no skeleton is left on top.
const loading = ref(false)
const frame = ref<HTMLIFrameElement>()
onMounted(() => {
  // Loaded before hydration (its `load` already fired): fit it now instead of waiting for an event that won't come.
  const doc = frame.value?.contentDocument
  if (frame.value && doc && doc.readyState === 'complete' && doc.location.href !== 'about:blank') {
    fit({ target: frame.value } as unknown as Event)
    return
  }
  loading.value = true
})
watch(src, () => {
  loading.value = true
})
let observer: ResizeObserver | undefined

function fit(event: Event): void {
  loading.value = false
  observer?.disconnect()
  const diagram = (event.target as HTMLIFrameElement).contentDocument?.querySelector('.container')
  if (!diagram) return

  observer = new ResizeObserver(() => {
    fitted.value = Math.ceil(diagram.getBoundingClientRect().bottom) + 16
  })
  observer.observe(diagram)
}

onBeforeUnmount(() => observer?.disconnect())
</script>

<template>
  <figure class="archify">
    <div class="stage" :class="{ loading }">
      <iframe ref="frame" :key="src" :src="src" :title="title" :style="{ height: `${fitted ?? height}px` }" loading="lazy" @load="fit" />
      <div v-if="loading" class="skeleton" aria-hidden="true">
        <span /><span /><span />
      </div>
    </div>
    <figcaption>
      <span>{{ title }}</span>
      <a :href="page" target="_blank" rel="noopener">Open interactive view ↗</a>
    </figcaption>
  </figure>
</template>

<style scoped>
.archify {
  margin: 1.5rem 0;
  border: 1px solid var(--vp-c-divider);
  border-radius: 12px;
  overflow: hidden;
  background: var(--vp-c-bg-soft);
}

iframe {
  display: block;
  width: 100%;
  border: 0;
  transition: opacity 0.4s ease;
}

.stage {
  position: relative;
}

.stage.loading iframe {
  opacity: 0;
}

/* Three node-like blocks on a shimmering ground: the shape of a diagram, not a spinner. */
.skeleton {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 8%;
  background: linear-gradient(100deg, transparent 30%, var(--vp-c-default-soft) 50%, transparent 70%) 0 0 / 250% 100%;
  animation: archify-shimmer 1.6s ease-in-out infinite;
}

.skeleton span {
  width: 18%;
  height: 64px;
  border-radius: 10px;
  background: var(--vp-c-default-soft);
}

.skeleton span:nth-child(2) {
  height: 96px;
}

@keyframes archify-shimmer {
  from { background-position: 150% 0; }
  to { background-position: -50% 0; }
}

@media (prefers-reduced-motion: reduce) {
  .skeleton {
    animation: none;
  }
}

figcaption {
  display: flex;
  justify-content: space-between;
  gap: 1rem;
  padding: 0.55rem 0.9rem;
  border-top: 1px solid var(--vp-c-divider);
  font-size: 0.85rem;
  color: var(--vp-c-text-2);
}

figcaption a {
  font-weight: 500;
  white-space: nowrap;
}
</style>
