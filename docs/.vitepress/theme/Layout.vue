<script setup lang="ts">
import { useData } from 'vitepress'
import DefaultTheme from 'vitepress/theme'
import { nextTick, onMounted, provide } from 'vue'

import HeroVideo from './HeroVideo.vue'
import { markMounted, transition } from './view-transitions'

const { isDark } = useData()

onMounted(markMounted)

// The default theme's appearance switch calls this instead of flipping isDark itself.
provide('toggle-appearance', async ({ clientX, clientY }: MouseEvent) => {
  const root = document.documentElement
  const radius = Math.hypot(Math.max(clientX, innerWidth - clientX), Math.max(clientY, innerHeight - clientY))
  root.style.setProperty('--vt-x', `${clientX}px`)
  root.style.setProperty('--vt-y', `${clientY}px`)
  root.style.setProperty('--vt-r', `${radius}px`)

  await transition('theme', async () => {
    isDark.value = !isDark.value
    await nextTick()
  })
})
</script>

<template>
  <DefaultTheme.Layout>
    <template #home-hero-after>
      <HeroVideo />
    </template>
  </DefaultTheme.Layout>
</template>
