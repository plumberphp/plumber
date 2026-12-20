import type { Theme } from 'vitepress'
import { inBrowser } from 'vitepress'
import DefaultTheme from 'vitepress/theme'
import { defineAsyncComponent } from 'vue'

import { setContentGroup } from './analytics'
import ArchifyDiagram from './ArchifyDiagram.vue'
import BlogImage from './BlogImage.vue'
import Layout from './Layout.vue'
import { transitionPages } from './view-transitions'
import '@fontsource/maple-mono/400.css'
import '@fontsource/maple-mono/400-italic.css'
import '@fontsource/maple-mono/700.css'
import '@nolebase/vitepress-plugin-enhanced-readabilities/client/style.css'
import 'virtual:group-icons.css'
import './custom.css'

export default {
  extends: DefaultTheme,
  Layout,
  enhanceApp({ app, router }) {
    app.component('ArchifyDiagram', ArchifyDiagram)
    app.component('BlogImage', BlogImage)
    app.component('BlogIndex', defineAsyncComponent(() => import('./BlogIndex.vue')))
    // Lazy: their build-time data (highlighted code) loads only on the pages that use them.
    app.component('MagicMove', defineAsyncComponent(() => import('./MagicMove.vue')))
    app.component('BenchChart', defineAsyncComponent(() => import('./BenchChart.vue')))
    app.component('ProjectTree', defineAsyncComponent(() => import('./ProjectTree.vue')))
    if (inBrowser) {
      transitionPages(router)
      // GA's page view for the next page carries its section (analytics.ts).
      router.onBeforeRouteChange = (to) => {
        setContentGroup(new URL(to, location.href).pathname)
      }
    }
  },
} satisfies Theme
