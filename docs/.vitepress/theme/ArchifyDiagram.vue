<script setup lang="ts">
import { useData, withBase } from 'vitepress'
import { computed, onBeforeUnmount, ref } from 'vue'

// Embeds an interactive archify viewer (pan/zoom, focus, source links) from docs/public/diagrams.
// `height` holds the space until the viewer loads; then the frame takes the height of the drawn diagram
// (it is scaled to the frame's width), so there is no blank band under a wide one.
const props = withDefaults(defineProps<{ name: string; title: string; height?: number }>(), { height: 560 })

const { isDark } = useData()
const page = computed(() => withBase(`/diagrams/${props.name}.html`))
const src = computed(() => `${page.value}?embed=1&theme=${isDark.value ? 'dark' : 'light'}`)

const fitted = ref<number>()
let observer: ResizeObserver | undefined

function fit(event: Event): void {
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
    <iframe :key="src" :src="src" :title="title" :style="{ height: `${fitted ?? height}px` }" loading="lazy" @load="fit" />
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
