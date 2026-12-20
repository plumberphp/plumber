<script setup lang="ts">
// What /blog/ shows while BlogIndex.vue's chunk loads on a client-side visit (index.ts, defineAsyncComponent): the
// page's own shape (title, lede, the pipe with a lead card and two side-by-side cards), shimmering, so nothing jumps
// when the list arrives. A first visit never sees it: the list is in the server-rendered HTML.
</script>

<template>
  <div class="skeleton" aria-busy="true" aria-label="Loading posts">
    <div class="bar title" />
    <div class="bar lede" />
    <div class="bar lede short" />
    <div class="pipe">
      <div class="entry lead">
        <div class="bar date" />
        <div class="block cover" />
        <div class="bar heading" />
        <div class="bar line" />
      </div>
      <div v-for="i in 2" :key="i" class="entry side">
        <div class="bar date" />
        <div class="row">
          <div class="text">
            <div class="bar heading" />
            <div class="bar line" />
            <div class="bar line short" />
          </div>
          <div class="block thumb" />
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.skeleton {
  max-width: 960px;
  margin: 0 auto;
  padding: 48px 24px 96px;
}

.bar,
.block {
  border-radius: 8px;
  background: linear-gradient(100deg, var(--vp-c-default-soft) 30%, var(--vp-c-default-3) 50%, var(--vp-c-default-soft) 70%) 0 0 / 250% 100%;
  animation: blog-skeleton 1.6s ease-in-out infinite;
}

.bar {
  height: 14px;
  margin-bottom: 12px;
}

.title {
  width: 180px;
  height: 56px;
  margin-bottom: 24px;
}

.lede {
  width: min(60ch, 100%);
}

.short {
  width: 45%;
}

.pipe {
  margin-top: 48px;
  padding-left: 36px;
  border-left: 6px solid var(--vp-c-default-soft);
}

.entry {
  padding-bottom: 56px;
}

.date {
  width: 120px;
}

.cover {
  aspect-ratio: 1200 / 630;
  margin-bottom: 20px;
}

.heading {
  width: 70%;
  height: 24px;
}

.row {
  display: flex;
  gap: 24px;
}

.text {
  flex: 1;
}

.thumb {
  width: 300px;
  aspect-ratio: 1200 / 630;
}

@media (max-width: 767px) {
  .row {
    flex-direction: column-reverse;
  }

  .thumb {
    width: 100%;
  }
}

@keyframes blog-skeleton {
  from { background-position: 150% 0; }
  to { background-position: -50% 0; }
}

@media (prefers-reduced-motion: reduce) {
  .bar,
  .block {
    animation: none;
  }
}
</style>
