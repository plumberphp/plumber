<script setup lang="ts">
import { useData } from 'vitepress'
import DefaultTheme from 'vitepress/theme'
import { nextTick, onMounted, provide, watch } from 'vue'

import HeroVideo from './HeroVideo.vue'
import { markMounted, transition } from './view-transitions'

const { isDark } = useData()

onMounted(() => {
  markMounted()

  // The head has one theme-color per system scheme; once the switch overrides the system, both follow it.
  watch(
    isDark,
    (dark) => {
      for (const meta of document.querySelectorAll('meta[name="theme-color"]')) {
        meta.setAttribute('content', dark ? '#1b1b1f' : '#ffffff')
      }
    },
    { immediate: true },
  )
})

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
