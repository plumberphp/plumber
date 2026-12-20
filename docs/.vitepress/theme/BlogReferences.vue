<script setup lang="ts">
// A post's knowledge base (frontmatter `references:`, validated in blog.ts): the standards, official docs and
// write-ups it stands on, in the author's order. Each says what it is (RFC, Docs…) and where it leads (the host)
// before the reader leaves the page; the header links here ("5 sources").
import { referenceKinds, type Reference } from '../blog'

defineProps<{ references: Reference[] }>()

const host = (url: string): string => new URL(url).hostname.replace(/^www\./, '')
</script>

<template>
  <section v-if="references.length > 0" id="further-reading" class="references" aria-labelledby="further-reading-title">
    <h2 id="further-reading-title">
      Further reading
    </h2>
    <ol>
      <li v-for="ref in references" :key="ref.url" :class="`kind-${ref.kind}`">
        <span class="kind">{{ referenceKinds[ref.kind] }}</span>
        <div class="body">
          <a :href="ref.url" target="_blank" rel="noopener">{{ ref.title }}</a>
          <span class="host">{{ host(ref.url) }}</span>
          <p v-if="ref.note" class="note">
            {{ ref.note }}
          </p>
        </div>
      </li>
    </ol>
  </section>
</template>

<style scoped>
.references {
  margin-top: 48px;
  padding-top: 28px;
  border-top: 1px solid var(--vp-c-divider);
}

h2 {
  margin: 0 0 18px;
  font-size: 20px;
  font-weight: 700;
  letter-spacing: -0.01em;
}

ol {
  margin: 0;
  padding: 0;
  list-style: none;
  counter-reset: ref;
}

/* A run of pipe joining the entries, the blog list's motif at a smaller bore. */
li {
  position: relative;
  display: grid;
  grid-template-columns: 64px 1fr;
  gap: 14px;
  padding: 0 0 18px;
}

li:not(:last-child)::before {
  content: '';
  position: absolute;
  top: 24px;
  bottom: 0;
  left: 31px;
  width: 2px;
  background: var(--vp-c-divider);
}

.kind {
  position: relative;
  align-self: start;
  padding: 3px 0;
  border-radius: 6px;
  background: var(--vp-c-default-soft);
  color: var(--vp-c-text-2);
  font-size: 12px;
  font-weight: 600;
  text-align: center;
}

/* The standards themselves stand out from what is written about them. */
.kind-rfc .kind,
.kind-spec .kind {
  background: var(--vp-c-brand-soft);
  color: var(--vp-c-brand-1);
}

.body {
  min-width: 0;
  line-height: 1.5;
}

.body a {
  color: var(--vp-c-text-1);
  font-weight: 600;
  text-decoration: underline;
  text-decoration-color: var(--vp-c-divider);
  text-underline-offset: 3px;
  transition: text-decoration-color 0.2s;
}

.body a:hover {
  color: var(--vp-c-brand-1);
  text-decoration-color: currentColor;
}

.host {
  margin-left: 8px;
  color: var(--vp-c-text-3);
  font-size: 13px;
}

.note {
  margin: 2px 0 0;
  color: var(--vp-c-text-2);
  font-size: 14px;
}

@media (max-width: 480px) {
  li {
    grid-template-columns: 1fr;
    gap: 4px;
  }

  li::before {
    display: none;
  }

  .kind {
    justify-self: start;
    padding: 2px 8px;
  }
}
</style>
