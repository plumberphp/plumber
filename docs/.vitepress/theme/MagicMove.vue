<script setup lang="ts">
import { ShikiMagicMovePrecompiled } from '@shikijs/magic-move/vue'
import { useData } from 'vitepress'
import { computed, ref } from 'vue'

import { track } from './analytics'
import { data } from './magic-move.data'

import '@shikijs/magic-move/style.css'

// Steps through the code in ./magic-move/<set>/, tokenized at build time (see magic-move.data.ts).
const props = withDefaults(defineProps<{ set?: string; label?: string }>(), {
  set: 'home',
  label: 'From a closure route to a controller',
})

const { isDark } = useData()
const step = ref(0)

function select(i: number): void {
  if (step.value !== i) {
    step.value = i
    track('magic_move_step', { set: props.set, step: i + 1 })
  }
}
const current = computed(() => data[props.set])
const steps = computed(() => (isDark.value ? current.value.dark : current.value.light))
const labels = computed(() => current.value.labels)
</script>

<template>
  <figure class="magic-move">
    <div class="magic-move-tabs" role="tablist" :aria-label="label">
      <button
        v-for="(label, i) in labels"
        :key="label"
        role="tab"
        :aria-selected="step === i"
        :class="{ active: step === i }"
        @click="select(i)"
      >
        {{ i + 1 }}. {{ label }}
      </button>
    </div>
    <ShikiMagicMovePrecompiled
      :key="isDark ? 'dark' : 'light'"
      class="magic-move-code"
      :steps="steps"
      :step="step"
      :options="{ duration: 700, stagger: 0.2 }"
    />
    <figcaption>{{ current.captions[step] }}</figcaption>
  </figure>
</template>

<style scoped>
.magic-move {
  margin: 1.5rem 0;
  border: 1px solid var(--vp-c-divider);
  border-radius: 12px;
  overflow: hidden;
  background: var(--vp-code-block-bg);
}

.magic-move-tabs {
  display: flex;
  gap: 0.25rem;
  padding: 0.5rem 0.75rem;
  border-bottom: 1px solid var(--vp-c-divider);
}

.magic-move-tabs button {
  padding: 0.25rem 0.75rem;
  border-radius: 6px;
  font-size: 0.85rem;
  font-weight: 500;
  color: var(--vp-c-text-2);
}

.magic-move-tabs button.active {
  color: var(--vp-c-brand-1);
  background: var(--vp-c-brand-soft);
}

.magic-move-code {
  padding: 1rem 1.25rem;
  font-family: var(--vp-font-family-mono);
  font-size: 0.85rem;
  line-height: 1.6;
  overflow-x: auto;
  min-height: 27rem;
}

figcaption {
  padding: 0.55rem 0.9rem;
  border-top: 1px solid var(--vp-c-divider);
  font-size: 0.85rem;
  color: var(--vp-c-text-2);
}
</style>
