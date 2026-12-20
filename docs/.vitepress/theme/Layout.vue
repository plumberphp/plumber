<script setup lang="ts">
import { NolebaseEnhancedReadabilitiesMenu } from '@nolebase/vitepress-plugin-enhanced-readabilities/client'
import { useData } from 'vitepress'
import DefaultTheme from 'vitepress/theme'
import { nextTick, onMounted, provide, watch } from 'vue'

import { track } from './analytics'
import BlogPostFooter from './BlogPostFooter.vue'
import BlogPostHeader from './BlogPostHeader.vue'
import ConsentBanner from './ConsentBanner.vue'
import HeroVideo from './HeroVideo.vue'
import { useCurrentPost } from './posts'
import { markMounted, transition } from './view-transitions'

const { isDark, page } = useData()
const current = useCurrentPost()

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

  // A 404 is still a page view, but GA can't tell it from a page named "404": this event names the missing path.
  watch(
    () => page.value.isNotFound,
    (notFound) => {
      if (notFound) {
        track('page_not_found', { page_path: location.pathname })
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
  track('theme_toggle', { theme: isDark.value ? 'dark' : 'light' })
})
</script>

<template>
  <DefaultTheme.Layout>
    <template #nav-bar-content-after>
      <NolebaseEnhancedReadabilitiesMenu />
    </template>
    <template #doc-before>
      <BlogPostHeader v-if="current" :key="current.post.slug" :post="current.post" />
    </template>
    <template #doc-footer-before>
      <BlogPostFooter v-if="current" :key="current.post.slug" v-bind="current" />
    </template>
    <template #home-hero-after>
      <HeroVideo />
    </template>
    <template #layout-bottom>
      <ConsentBanner />
    </template>
  </DefaultTheme.Layout>
</template>
