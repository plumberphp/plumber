// Google Analytics 4, loaded only on plumberphp.dev and only after the visitor accepts it (ConsentBanner.vue).
// Until then no Google script runs and no cookie is set. GA4's enhanced measurement counts the router's page
// changes from the history API (plus scrolls, outbound links and downloads), so nothing hooks into VitePress navigation.
// Custom events go through track(); a parameter shows in GA's reports once it is registered as a custom dimension
// (Admin → Custom definitions).
const measurementId = 'G-2RG82VVJQP'
const key = 'plumber-analytics'

export type Consent = 'granted' | 'denied'

export const consent = (): Consent | null => localStorage.getItem(key) as Consent | null

export function choose(choice: Consent | null): void {
  if (choice === null) {
    localStorage.removeItem(key)
  } else {
    localStorage.setItem(key, choice)
  }
  loadAnalytics()
}

// Custom events and their parameters. Not every one is sent yet: a name here reserves it, so the reports keep one
// spelling when it is wired.
export interface Events {
  copy_code: { language: string }
  theme_toggle: { theme: 'dark' | 'light' }
  search: { search_term: string } // GA's recommended event; not sent yet (the local search box has no hook).
}

let gtag: ((...args: unknown[]) => void) | null = null

// A no-op until the visitor has accepted and the script is loaded.
export function track<E extends keyof Events>(event: E, params: Events[E]): void {
  gtag?.('event', event, params)
}

export function loadAnalytics(): void {
  if (gtag !== null || location.hostname !== 'plumberphp.dev' || consent() !== 'granted') {
    return
  }

  const w = window as unknown as { dataLayer: unknown[] }
  w.dataLayer = w.dataLayer ?? []
  // gtag.js reads the arguments object, not an array, from the data layer.
  gtag = function (..._: unknown[]): void {
    w.dataLayer.push(arguments)
  }
  gtag('js', new Date())
  gtag('config', measurementId)

  const script = document.createElement('script')
  script.async = true
  script.src = `https://www.googletagmanager.com/gtag/js?id=${measurementId}`
  document.head.append(script)

  // The default theme's copy button sits in `div.language-<lang>` code blocks.
  document.addEventListener('click', (event) => {
    const button = (event.target as Element).closest('button.copy')
    const block = button?.parentElement
    if (block) {
      track('copy_code', { language: [...block.classList].find(c => c.startsWith('language-'))?.slice(9) ?? '' })
    }
  })
}
