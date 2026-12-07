<script setup lang="ts">
import { useData, withBase } from 'vitepress'
import { computed } from 'vue'

// Embeds an interactive archify viewer (pan/zoom, focus, source links) from docs/public/diagrams.
const props = withDefaults(defineProps<{ name: string; title: string; height?: number }>(), { height: 560 })

const { isDark } = useData()
const page = computed(() => withBase(`/diagrams/${props.name}.html`))
const src = computed(() => `${page.value}?embed=1&theme=${isDark.value ? 'dark' : 'light'}`)
</script>

<template>
  <figure class="archify">
    <iframe :key="src" :src="src" :title="title" :style="{ height: `${height}px` }" loading="lazy" />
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
