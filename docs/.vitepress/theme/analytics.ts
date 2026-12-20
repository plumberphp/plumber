// Google Analytics 4, loaded only on plumberphp.dev and only after the visitor accepts it (ConsentBanner.vue).
// Until then no Google script runs and no cookie is set. GA4's enhanced measurement counts the router's page
// changes from the history API (plus scrolls, outbound links and downloads), so nothing hooks into VitePress navigation.
// Custom events go through track(); a parameter shows in GA's reports once it is registered as a custom dimension
// (Admin → Custom definitions). GA adds page_location and page_title to every event, so none of these repeat them.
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
  // Already loaded (accepted earlier in this visit): tell Google the new answer, and on a decline switch gtag.js off
  // for the rest of the visit, so it sends nothing more, not even cookieless pings.
  ;(window as unknown as Record<string, boolean>)[`ga-disable-${measurementId}`] = choice !== 'granted'
  gtag?.('consent', 'update', { analytics_storage: choice === 'granted' ? 'granted' : 'denied' })
  loadAnalytics()
}

// Kept in step with `packages` in config.ts.
const packageIds = ['codegen', 'database', 'events', 'frankenphp', 'mcp', 'rabbitmq', 'redis']

// The section a page belongs to, sent as GA's content_group with every event, so reports split by it
// (Engagement → Pages and screens → Content group).
export function contentGroup(path: string): string {
  const section = path.split('/')[1] ?? ''
  if (section === '') {
    return 'home'
  }
  if (['blog', 'cookbook', 'guide', 'reference'].includes(section)) {
    return section
  }
  return packageIds.includes(section) ? 'packages' : 'other'
}

/** Called before every client-side navigation (index.ts) and on back/forward: the page view that follows carries it. */
export function setContentGroup(path: string): void {
  gtag?.('set', { content_group: contentGroup(path) })
}

// Every event the site sends, with its parameters: one place to keep the names stable across the reports.
// `search` and `select_content` are GA recommended events, so GA's own reports (search terms) pick them up.
export interface Events {
  // The local search box, once typing pauses: what readers look for and don't find in the nav.
  search: { search_term: string }
  // A search result opened (item_id: its path), a post opened from the blog's list (its slug), or a tag picked
  // to filter the list (the tag; '' for all posts).
  select_content: { content_type: 'search_result' | 'blog_post' | 'blog_tag', item_id: string }
  // A post shared with a share button (GA recommended event): where to, and which post.
  share: { method: 'linkedin' | 'x' | 'bluesky' | 'copy_link' | 'native', content_type: 'blog_post', item_id: string }
  // A post read to its end (its last section scrolled into view), with how long the visitor had the page open
  // and the reading time it promised: the difference between a visit and a read.
  article_read: { item_id: string, reading_minutes: number, engaged_seconds: number }
  // The copy button of a code block.
  copy_code: { language: string }
  // A tab of a code group (::: code-group), e.g. which install method readers pick.
  code_tab_select: { tab: string }
  // A step of a <MagicMove> walkthrough: how far readers follow it.
  magic_move_step: { set: string, step: number }
  // A file opened in a <ProjectTree>.
  project_tree_file: { tree: string, file: string }
  // The appearance switch.
  theme_toggle: { theme: 'dark' | 'light' }
  // A 404: a dead link from somewhere, or a page that moved.
  page_not_found: { page_path: string }
}

// A search is sent once the visitor stops typing for this long, so "r", "ro", "rou"... count as one "route".
const searchPause = 1000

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
  // Consent mode: analytics only. The site has no ads, so ad storage and the ad signals stay denied for good.
  gtag('consent', 'default', {
    analytics_storage: 'granted',
    ad_storage: 'denied',
    ad_user_data: 'denied',
    ad_personalization: 'denied',
  })
  gtag('js', new Date())
  gtag('config', measurementId, {
    content_group: contentGroup(location.pathname),
    allow_google_signals: false,
    allow_ad_personalization_signals: false,
  })
  // Back and forward don't go through the router's onBeforeRouteChange; this listener is added before gtag.js
  // loads, so it runs before GA's own and the page view it sends carries the new group.
  window.addEventListener('popstate', () => setContentGroup(location.pathname))

  const script = document.createElement('script')
  script.async = true
  script.src = `https://www.googletagmanager.com/gtag/js?id=${measurementId}`
  document.head.append(script)

  // The default theme's elements have no hooks of their own: one listener on the document reads the clicks.
  document.addEventListener('click', (event) => {
    const target = event.target as Element

    // The copy button sits in `div.language-<lang>` code blocks.
    const block = target.closest('button.copy')?.parentElement
    if (block) {
      track('copy_code', { language: [...block.classList].find(c => c.startsWith('language-'))?.slice(9) ?? '' })
      return
    }

    const tab = target.closest('.vp-code-group .tabs label')
    if (tab) {
      track('code_tab_select', { tab: tab.getAttribute('data-title') ?? tab.textContent?.trim() ?? '' })
      return
    }

    // A result of the local search box (open while its input exists).
    const result = target.closest<HTMLAnchorElement>('a.result')
    if (result && document.getElementById('localsearch-input')) {
      flushSearch()
      track('select_content', { content_type: 'search_result', item_id: new URL(result.href).pathname })
    }
  })

  document.addEventListener('input', (event) => {
    const input = event.target as HTMLInputElement
    if (input.id === 'localsearch-input') {
      pendingSearch = input.value
      clearTimeout(searchTimer)
      searchTimer = setTimeout(flushSearch, searchPause)
    }
  })
}

let pendingSearch = ''
let lastSearch = ''
let searchTimer: ReturnType<typeof setTimeout> | undefined

// Sends the term typed last, unless it is too short to mean anything or was just sent.
function flushSearch(): void {
  clearTimeout(searchTimer)
  const term = pendingSearch.trim().toLowerCase().slice(0, 100)
  if (term.length >= 2 && term !== lastSearch) {
    lastSearch = term
    track('search', { search_term: term })
  }
}
