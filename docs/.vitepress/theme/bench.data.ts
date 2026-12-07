import type { Machines } from '../bench'
import { benchFiles, readMachines } from '../bench'

declare const data: Machines
export { data }

export default {
  watch: benchFiles,
  load: (): Machines => readMachines(),
}
