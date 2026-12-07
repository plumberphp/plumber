import type { Theme } from 'vitepress'
import DefaultTheme from 'vitepress/theme'
import { h } from 'vue'

import ArchifyDiagram from './ArchifyDiagram.vue'
import HeroVideo from './HeroVideo.vue'
import MagicMove from './MagicMove.vue'
import './custom.css'

export default {
  extends: DefaultTheme,
  Layout: () => h(DefaultTheme.Layout, null, { 'home-hero-after': () => h(HeroVideo) }),
  enhanceApp({ app }) {
    app.component('ArchifyDiagram', ArchifyDiagram)
    app.component('MagicMove', MagicMove)
  },
} satisfies Theme
