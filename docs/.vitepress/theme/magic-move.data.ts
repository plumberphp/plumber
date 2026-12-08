// Tokenizes the steps in ./magic-move/ at build time, so the browser gets plain token data
// and no Shiki.
import { readFileSync } from 'node:fs'
import { basename, dirname } from 'node:path'

import { codeToKeyedTokens, createMagicMoveMachine } from '@shikijs/magic-move/core'
import { createHighlighter } from 'shiki'

type KeyedTokensInfo = ReturnType<typeof codeToKeyedTokens>

export interface MagicMoveSet {
  labels: string[]
  captions: string[]
  light: KeyedTokensInfo[]
  dark: KeyedTokensInfo[]
}

// One set per directory in ./magic-move/, keyed by the directory name.
export type MagicMoveData = Record<string, MagicMoveSet>

declare const data: MagicMoveData
export { data }

const themes = { light: 'github-light', dark: 'github-dark' } as const

export default {
  watch: ['./magic-move/*/*.php'],
  async load(files: string[]): Promise<MagicMoveData> {
    const highlighter = await createHighlighter({ themes: Object.values(themes), langs: ['php'] })
    const sets: MagicMoveData = {}

    for (const set of [...new Set(files.map(file => basename(dirname(file))))]) {
      // Each file's first line is `// Label | caption`; files sort by name within their directory.
      const steps = files
        .filter(file => basename(dirname(file)) === set)
        .toSorted((a, b) => basename(a).localeCompare(basename(b)))
        .map((file) => {
          const [first = '', ...rest] = readFileSync(file, 'utf8').trimEnd().split('\n')
          const [label = '', caption = ''] = first.replace(/^\/\/\s*/, '').split(' | ')
          return { label, caption, code: rest.join('\n') }
        })
      const compile = (theme: string): KeyedTokensInfo[] => {
        const machine = createMagicMoveMachine(code => codeToKeyedTokens(highlighter, code, { lang: 'php', theme }))
        return steps.map(step => machine.commit(step.code).current)
      }

      sets[set] = {
        labels: steps.map(step => step.label),
        captions: steps.map(step => step.caption),
        light: compile(themes.light),
        dark: compile(themes.dark),
      }
    }

    return sets
  },
}
