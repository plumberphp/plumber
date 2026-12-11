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
`_ga_*`) for this. It also counts how the docs are used, to find what is missing or hard to find:

- what you type in the search box (once you pause typing) and which result you open;
- copying a code block (its language), picking a code tab, stepping through a code walkthrough or opening a
  file in a project tree;
- switching between dark and light;
- landing on a page that doesn't exist.

The data only tells us which pages and features people use; it isn't used for advertising or shared with
Google's ad products. Don't type anything personal into the search box.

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
