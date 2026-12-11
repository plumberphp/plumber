<script setup lang="ts">
import { onMounted, ref } from 'vue'

import { choose, consent, type Consent, loadAnalytics } from './analytics'

// Shown until the visitor answers; the answer is kept in localStorage and can be changed on /privacy.
const open = ref(false)

onMounted(() => {
  open.value = consent() === null
  loadAnalytics()
})

function answer(choice: Consent): void {
  choose(choice)
  open.value = false
}
</script>

<template>
  <div v-if="open" class="consent" role="region" aria-label="Analytics consent">
    <p>
      May we count your visit with Google Analytics? It sets cookies; nothing loads until you accept.
      <a href="/privacy">Details</a>
    </p>
    <div class="actions">
      <button type="button" @click="answer('denied')">Decline</button>
      <button type="button" class="accept" @click="answer('granted')">Accept</button>
    </div>
  </div>
</template>

<style scoped>
.consent {
  position: fixed;
  right: 16px;
  bottom: 16px;
  z-index: var(--vp-z-index-layout-top);
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  align-items: center;
  max-width: min(560px, calc(100vw - 32px));
  padding: 12px 16px;
  border: 1px solid var(--vp-c-divider);
  border-radius: 12px;
  background: var(--vp-c-bg-elv);
  box-shadow: var(--vp-shadow-3);
  font-size: 14px;
  line-height: 1.5;
}

.consent p {
  flex: 1 1 280px;
  margin: 0;
}

.consent a {
  color: var(--vp-c-brand-1);
  text-decoration: underline;
}

.actions {
  display: flex;
  gap: 8px;
}

button {
  padding: 4px 14px;
  border: 1px solid var(--vp-c-divider);
  border-radius: 20px;
  font-weight: 500;
}

button.accept {
  border-color: var(--vp-button-brand-border);
  background: var(--vp-button-brand-bg);
  color: var(--vp-button-brand-text);
}
</style>
