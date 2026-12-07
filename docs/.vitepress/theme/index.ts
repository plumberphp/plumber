import type { Theme } from 'vitepress'
import { inBrowser } from 'vitepress'
import DefaultTheme from 'vitepress/theme'

import ArchifyDiagram from './ArchifyDiagram.vue'
import Layout from './Layout.vue'
import MagicMove from './MagicMove.vue'
import { transitionPages } from './view-transitions'
import './custom.css'

export default {
  extends: DefaultTheme,
  Layout,
  enhanceApp({ app, router }) {
    app.component('ArchifyDiagram', ArchifyDiagram)
    app.component('MagicMove', MagicMove)
    if (inBrowser) {
      transitionPages(router)
    }
  },
} satisfies Theme
