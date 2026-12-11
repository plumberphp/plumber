<script setup lang="ts">
import { TreeItem, TreeRoot } from 'reka-ui'
import { withBase } from 'vitepress'
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'

import { track } from './analytics'
import { data, type ProjectFile } from './project-tree.data'
import { transition } from './view-transitions'

// A project as it is in the repository (the tree prop picks it): pick a file to read it (see project-tree.data.ts).
interface Node {
  path: string
  name: string
  file?: ProjectFile
  children?: Node[]
}

const props = withDefaults(defineProps<{ tree?: string; initial?: string }>(), { tree: 'example', initial: 'examples/app/bootstrap.php' })
const project = computed(() => data[props.tree])

const tree = computed<Node[]>(() => {
  const root: Node[] = []
  for (const file of project.value.files) {
    const parts = file.path.split('/')
    let level = root
    parts.forEach((name, i) => {
      const path = parts.slice(0, i + 1).join('/')
      let node = level.find(n => n.path === path)
      if (!node) {
        node = i === parts.length - 1 ? { path, name, file } : { path, name, children: [] }
        level.push(node)
      }
      level = node.children ?? []
    })
  }

  // Folders first, then files, each in the order of the data loader.
  const sort = (nodes: Node[]): Node[] =>
    nodes.toSorted((a, b) => Number(!a.children) - Number(!b.children)).map(n => (n.children ? { ...n, children: sort(n.children) } : n))

  return sort(root)
})

const find = (nodes: Node[], path: string): Node | undefined => {
  for (const node of nodes) {
    if (node.path === path) return node
    const found = node.children && find(node.children, path)
    if (found) return found
  }
}

const folders = (path: string): string[] => path.split('/').slice(0, -1).map((_, i, all) => all.slice(0, i + 1).join('/'))

const selected = ref<Node | undefined>(find(tree.value, props.initial))
const current = ref<ProjectFile | undefined>(selected.value?.file)
const expanded = ref<string[]>(folders(props.initial))

// A folder toggles open; only a file changes what the viewer shows.
watch(selected, (node) => {
  if (node?.file && node.file !== current.value) {
    current.value = node.file
    track('project_tree_file', { tree: props.tree, file: node.path })
  }
})

// Expanded, the panel morphs into a wide dialog over a dimmed, blurred page (a view transition where the
// browser has one); a placeholder keeps the page from jumping. Escape, the backdrop or the button close it.
const isModal = ref(false)
const toggleButton = ref<HTMLButtonElement>()

const onKeydown = (event: KeyboardEvent): void => {
  if (event.key === 'Escape') void setModal(false)
}

async function setModal(open: boolean): Promise<void> {
  if (open === isModal.value) return

  await transition('expand', async () => {
    isModal.value = open
    document.documentElement.classList.toggle('project-tree-open', open)
    await nextTick()
  })

  if (open) {
    window.addEventListener('keydown', onKeydown)
  } else {
    window.removeEventListener('keydown', onKeydown)
  }
  toggleButton.value?.focus()
}

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKeydown)
  document.documentElement.classList.remove('project-tree-open')
})
</script>

<template>
  <div class="project-tree-slot">
  <div v-if="isModal" class="backdrop" aria-hidden="true" @click="setModal(false)" />
  <figure
    class="project-tree"
    :class="{ modal: isModal }"
    :role="isModal ? 'dialog' : undefined"
    :aria-modal="isModal ? 'true' : undefined"
    :aria-label="isModal ? 'Example project files' : undefined"
  >
    <TreeRoot
      v-slot="{ flattenItems }"
      v-model="selected"
      v-model:expanded="expanded"
      class="tree"
      :items="tree"
      :get-key="(node: Node) => node.path"
      aria-label="Example project files"
    >
      <TreeItem
        v-for="item in flattenItems"
        :key="item._id"
        v-slot="{ isExpanded }"
        v-bind="item.bind"
        class="item"
        :class="{ folder: item.hasChildren, active: item.value.path === current?.path }"
        :style="{ paddingLeft: `${item.level * 0.85}rem` }"
      >
        <span class="chevron" :class="{ open: isExpanded, hidden: !item.hasChildren }" aria-hidden="true">
          <svg viewBox="0 0 24 24"><path d="m9 18 6-6-6-6" /></svg>
        </span>
        <!-- Material Icon Theme (MIT), inline SVG from project-tree.data.ts -->
        <span
          class="icon"
          v-html="item.hasChildren ? project.folders[item.value.path][isExpanded ? 'open' : 'closed'] : item.value.file?.icon"
        />
        <span class="name" :title="item.value.path">{{ item.value.name }}</span>
      </TreeItem>
    </TreeRoot>

    <div v-if="current" class="viewer">
      <header>
        <div class="title">
          <code class="path">{{ current.path }}</code>
          <button
            ref="toggleButton"
            type="button"
            class="toggle"
            :aria-label="isModal ? 'Close the expanded view' : 'Expand to a larger view'"
            :title="isModal ? 'Close (Esc)' : 'Expand'"
            @click="setModal(!isModal)"
          >
            <!-- Lucide icons (ISC): maximize-2, minimize-2 -->
            <svg viewBox="0 0 24 24" aria-hidden="true">
              <template v-if="isModal">
                <path d="m14 10 7-7" /><path d="M20 10h-6V4" /><path d="m3 21 7-7" /><path d="M4 14h6v6" />
              </template>
              <template v-else>
                <path d="M15 3h6v6" /><path d="m21 3-7 7" /><path d="m3 21 7-7" /><path d="M9 21H3v-6" />
              </template>
            </svg>
          </button>
        </div>
        <p class="note">
          {{ current.note }}
          <a v-if="current.link" :href="withBase(current.link)">Read more →</a>
        </p>
      </header>
      <div class="code" tabindex="0" :aria-label="`Contents of ${current.path}`" v-html="current.html" />
    </div>
  </figure>
  </div>
</template>

<style scoped>
.project-tree-slot {
  height: 560px;
  margin: 1.5rem 0;
}

.project-tree {
  view-transition-name: project-tree;
  display: grid;
  grid-template-columns: minmax(250px, 34%) 1fr;
  grid-template-rows: minmax(0, 1fr);
  border: 1px solid var(--vp-c-divider);
  border-radius: 12px;
  overflow: hidden;
  background: var(--vp-c-bg-soft);
  height: 100%;
}

.project-tree.modal {
  position: fixed;
  inset: 5vh max(3vw, calc((100vw - 1440px) / 2));
  z-index: 200;
  height: auto;
  grid-template-columns: minmax(280px, 22%) 1fr;
  box-shadow: var(--vp-shadow-5);
  --vp-code-font-size: 15px;
}

.backdrop {
  position: fixed;
  inset: 0;
  z-index: 199;
  background: rgba(0, 0, 0, 0.55);
  backdrop-filter: blur(6px);
}

.title {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
}

.toggle {
  display: inline-flex;
  flex: none;
  align-items: center;
  justify-content: center;
  width: 2rem;
  height: 2rem;
  border-radius: 6px;
  color: var(--vp-c-text-2);
  transition: color 0.15s, background-color 0.15s;
}

.toggle:hover {
  background: var(--vp-c-default-soft);
  color: var(--vp-c-text-1);
}

.toggle:focus-visible {
  outline: 2px solid var(--vp-c-brand-1);
  outline-offset: 1px;
}

.toggle svg {
  width: 1.1rem;
  height: 1.1rem;
  fill: none;
  stroke: currentColor;
  stroke-width: 2;
  stroke-linecap: round;
  stroke-linejoin: round;
}

.tree {
  margin: 0;
  padding: 0.5rem 0.25rem;
  list-style: none;
  min-height: 0;
  overflow: auto;
  border-right: 1px solid var(--vp-c-divider);
  font-size: 0.85rem;
}

.item {
  display: flex;
  align-items: center;
  gap: 0.25rem;
  margin: 0;
  padding-block: 0.2rem;
  padding-right: 0.5rem;
  border-radius: 6px;
  cursor: pointer;
  color: var(--vp-c-text-2);
  line-height: 1.5;
  white-space: nowrap;
  user-select: none;
}

.item:hover {
  background: var(--vp-c-default-soft);
  color: var(--vp-c-text-1);
}

.item:focus-visible {
  outline: 2px solid var(--vp-c-brand-1);
  outline-offset: -2px;
}

.item.folder {
  color: var(--vp-c-text-1);
  font-weight: 500;
}

.item.active {
  background: var(--vp-c-brand-soft);
  color: var(--vp-c-brand-1);
}

.chevron,
.icon {
  flex: none;
  width: 1rem;
  height: 1rem;
}

.chevron svg {
  fill: none;
  stroke: currentColor;
  stroke-width: 2;
  stroke-linecap: round;
  stroke-linejoin: round;
}

.chevron {
  display: inline-flex;
  transition: transform 0.15s;
}

.chevron.hidden {
  visibility: hidden;
}

.chevron.open {
  transform: rotate(90deg);
}

.icon {
  display: inline-flex;
  margin-right: 0.3rem;
}

.icon :deep(svg) {
  width: 1rem;
  height: 1rem;
}

.name {
  overflow: hidden;
  text-overflow: ellipsis;
}

.viewer {
  display: flex;
  flex-direction: column;
  min-width: 0;
  min-height: 0;
}

header {
  padding: 0.65rem 1rem;
  border-bottom: 1px solid var(--vp-c-divider);
}

.path {
  font-size: 0.85rem;
}

.note {
  margin: 0.3rem 0 0;
  font-size: 0.85rem;
  line-height: 1.5;
  color: var(--vp-c-text-2);
}

.note a {
  margin-left: 0.25rem;
  font-weight: 500;
  white-space: nowrap;
}

.code {
  flex: 1;
  min-height: 0;
  overflow: auto;
  background: var(--vp-code-block-bg);
}

.code:focus-visible {
  outline: 2px solid var(--vp-c-brand-1);
  outline-offset: -2px;
}

/* The file is a regular VitePress code block (see project-tree.data.ts); it fills the pane instead of
   floating with the page's block margins. */
.code :deep(div[class*='language-']) {
  margin: 0 !important;
  border-radius: 0 !important;
  min-height: 100%;
}

@media (max-width: 720px) {
  .project-tree-slot {
    height: 720px;
  }

  .project-tree,
  .project-tree.modal {
    grid-template-columns: 1fr;
    grid-template-rows: 200px minmax(0, 1fr);
  }

  .project-tree.modal {
    inset: 2vh 2vw;
  }

  .tree {
    border-right: 0;
    border-bottom: 1px solid var(--vp-c-divider);
  }
}
</style>

<style>
/* Global: lock the page under the expanded view, and morph the panel without the page crossfade. */
html.project-tree-open {
  overflow: hidden;
}

html[data-transition='expand']::view-transition-group(project-tree) {
  animation-duration: 0.3s;
  animation-timing-function: cubic-bezier(0.2, 0, 0, 1);
}

html[data-transition='expand']::view-transition-old(project-tree),
html[data-transition='expand']::view-transition-new(project-tree) {
  height: 100%;
  object-fit: cover;
  overflow: hidden;
}

html[data-transition='expand']::view-transition-old(root),
html[data-transition='expand']::view-transition-new(root) {
  animation-duration: 0.3s;
}
</style>
