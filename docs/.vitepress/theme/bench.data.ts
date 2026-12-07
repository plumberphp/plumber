import type { Bench } from '../bench'
import { benchFiles, readBench } from '../bench'

declare const data: Bench | null
export { data }

export default {
  watch: benchFiles,
  load: (): Bench | null => readBench(),
}
