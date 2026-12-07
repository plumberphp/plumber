// Tokenizes the steps in ./magic-move/ at build time, so the browser gets plain token data
// and no Shiki. Each file's first line is its caption: `// …`.
import { readFileSync } from 'node:fs'
import { basename } from 'node:path'

import { codeToKeyedTokens, createMagicMoveMachine } from '@shikijs/magic-move/core'
import { createHighlighter } from 'shiki'

type KeyedTokensInfo = ReturnType<typeof codeToKeyedTokens>

export interface MagicMoveData {
  captions: string[]
  light: KeyedTokensInfo[]
  dark: KeyedTokensInfo[]
}

declare const data: MagicMoveData
export { data }

const themes = { light: 'github-light', dark: 'github-dark' } as const

export default {
  watch: ['./magic-move/*.php'],
  async load(files: string[]): Promise<MagicMoveData> {
    const steps = files
      .toSorted((a, b) => basename(a).localeCompare(basename(b)))
      .map((file) => {
        const [first = '', ...rest] = readFileSync(file, 'utf8').trimEnd().split('\n')
        return { caption: first.replace(/^\/\/\s*/, ''), code: rest.join('\n') }
      })

    const highlighter = await createHighlighter({ themes: Object.values(themes), langs: ['php'] })
    const compile = (theme: string): KeyedTokensInfo[] => {
      const machine = createMagicMoveMachine(code => codeToKeyedTokens(highlighter, code, { lang: 'php', theme }))
      return steps.map(step => machine.commit(step.code).current)
    }

    return { captions: steps.map(step => step.caption), light: compile(themes.light), dark: compile(themes.dark) }
  },
}
