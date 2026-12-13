import type { Theme } from 'vitepress'
import { inBrowser } from 'vitepress'
import DefaultTheme from 'vitepress/theme'
import { defineAsyncComponent } from 'vue'

import ArchifyDiagram from './ArchifyDiagram.vue'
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
    // Lazy: their build-time data (highlighted code) loads only on the pages that use them.
    app.component('MagicMove', defineAsyncComponent(() => import('./MagicMove.vue')))
    app.component('BenchChart', defineAsyncComponent(() => import('./BenchChart.vue')))
    app.component('ProjectTree', defineAsyncComponent(() => import('./ProjectTree.vue')))
    if (inBrowser) {
      transitionPages(router)
    }
  },
} satisfies Theme
