<script setup lang="ts">
// Grouped bar chart for the benchmark pages. Chart.js is tree-shaken to what a bar chart needs and the component is
// loaded lazily (see index.ts), so only pages with a chart pay for it. The canvas is browser-only: <ClientOnly> in
// the page, and the numbers always sit in a table next to it for readers without JS.
import { useData } from 'vitepress'
import { Chart, BarController, BarElement, CategoryScale, Legend, LinearScale, Tooltip } from 'chart.js'
import { computed, onMounted, ref, watch } from 'vue'
import { Bar } from 'vue-chartjs'

Chart.register(BarController, BarElement, CategoryScale, LinearScale, Legend, Tooltip)

export interface Series { label: string; data: number[]; color: string }

const props = defineProps<{
  labels: string[]
  series: Series[]
  /** axis title and tooltip suffix, e.g. "µs per request" */
  unit: string
  /** lower is better: the tooltip then says so */
  horizontal?: boolean
  height?: number
}>()

const { isDark } = useData()
const text = ref('#666')
const grid = ref('#8884')

// Read from the theme's CSS variables so the chart follows light and dark mode.
const readTheme = () => {
  const style = getComputedStyle(document.documentElement)
  text.value = style.getPropertyValue('--vp-c-text-2').trim() || text.value
  grid.value = style.getPropertyValue('--vp-c-divider').trim() || grid.value
}
onMounted(readTheme)
watch(isDark, () => requestAnimationFrame(readTheme))

const data = computed(() => ({
  labels: props.labels,
  datasets: props.series.map(s => ({
    label: s.label,
    data: s.data,
    backgroundColor: s.color,
    borderRadius: 3,
    maxBarThickness: 28,
  })),
}))

const options = computed(() => ({
  indexAxis: (props.horizontal ? 'y' : 'x') as 'x' | 'y',
  responsive: true,
  maintainAspectRatio: false,
  animation: { duration: 250 },
  plugins: {
    legend: { labels: { color: text.value, boxWidth: 12, boxHeight: 12 } },
    tooltip: {
      callbacks: { label: (ctx: any) => `${ctx.dataset.label}: ${ctx.parsed[props.horizontal ? 'x' : 'y'].toLocaleString('en-US')} ${props.unit}` },
    },
  },
  scales: {
    [props.horizontal ? 'x' : 'y']: {
      beginAtZero: true,
      title: { display: true, text: props.unit, color: text.value },
      ticks: { color: text.value },
      grid: { color: grid.value },
    },
    [props.horizontal ? 'y' : 'x']: { ticks: { color: text.value }, grid: { display: false } },
  },
}))
</script>

<template>
  <div class="bench-chart" :style="{ height: `${height ?? 320}px` }">
    <Bar :data="data" :options="options" />
  </div>
</template>

<style scoped>
.bench-chart {
  position: relative;
  margin: 16px 0;
}
</style>
