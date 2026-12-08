// View transitions for the SPA: page navigations crossfade the content while the nav and sidebar stay put,
// and the appearance switch reveals the new theme as a circle growing from the click (custom.css has the
// animations, keyed on html[data-transition]). Browsers without the API, and readers who prefer reduced
// motion, get the plain update.
import type { Router } from 'vitepress'
import { nextTick } from 'vue'

type Kind = 'page' | 'theme' | 'expand'

let mounted = false
let latest = 0

/** Called once the app is mounted: the initial render must not run inside a transition. */
export function markMounted(): void {
  mounted = true
}

function enabled(): boolean {
  return (
    mounted
    && 'startViewTransition' in document
    && window.matchMedia('(prefers-reduced-motion: no-preference)').matches
  )
}

/** Runs the DOM update inside a view transition of the given kind, or directly when transitions are off. */
export async function transition(kind: Kind, update: () => Promise<void> | void): Promise<void> {
  if (!enabled()) {
    await update()
    return
  }

  const root = document.documentElement
  const id = ++latest
  root.dataset.transition = kind

  try {
    await document.startViewTransition(update).finished
  }
  finally {
    // A newer transition may have started meanwhile; its kind stays.
    if (id === latest) {
      delete root.dataset.transition
    }
  }
}

/**
 * Wraps every client-side navigation in a page transition. VitePress awaits onAfterPageLoad before rendering
 * the new page, so the old page is captured first; the update ends once the route change has rendered.
 */
export function transitionPages(router: Router): void {
  let finish: (() => void) | undefined

  router.onAfterPageLoad = () => {
    if (!enabled()) {
      return
    }

    return new Promise<void>((render) => {
      void transition('page', () => new Promise<void>((done) => {
        finish = done
        render()
        setTimeout(done, 1000) // never hold the old page longer than a second
      }))
    })
  }

  router.onAfterRouteChange = async () => {
    await nextTick()
    finish?.()
    finish = undefined
  }
}
