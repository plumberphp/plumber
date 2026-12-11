---
description: What plumberphp.dev collects (Google Analytics, only with your consent) and how to change your choice.
---

<script setup>
import { choose } from './.vitepress/theme/analytics'

function reset() {
  choose(null)
  location.reload()
}
</script>

# Privacy

This site is static documentation hosted on GitHub Pages. It has no accounts, forms or comments.

## Analytics

With your consent, the site loads [Google Analytics 4](https://policies.google.com/technologies/partner-sites) to
count visits: pages viewed, referrer, country, device and browser. Google sets first-party cookies (`_ga`,
`_ga_*`) for this. The data only tells us which pages people read; it isn't used for advertising or shared
with Google's ad products.

Until you accept, no Google script loads and no cookie is set. Your answer is stored in your browser's local
storage (`plumber-analytics`), not in a cookie.

<button type="button" class="vp-privacy-reset" @click="reset">Change my choice</button>

## Hosting

GitHub Pages serves the site and may log your IP address for security; see
[GitHub's privacy statement](https://docs.github.com/site-policy/privacy-policies/github-general-privacy-statement).

<style>
.vp-privacy-reset {
  padding: 4px 14px;
  border: 1px solid var(--vp-c-divider);
  border-radius: 20px;
  font-weight: 500;
}
</style>
