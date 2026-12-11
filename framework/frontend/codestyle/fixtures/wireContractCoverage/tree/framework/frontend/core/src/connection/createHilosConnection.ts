import { KETTLE_SIGNAL_SCHEMAS } from '../kettle/index.js'
import {
  KETTLE_MERGED_SIGNAL_SCHEMAS,
  KETTLE_PRESETS_SIGNAL_SCHEMAS,
} from '../kettle/kettleSignals.js'
import { PAGE_SIGNAL_SCHEMAS } from '../subscription/pageSignals.js'
import { HilosConnection } from './HilosConnection.js'

const SPARE_REGISTRIES = { kettle: KETTLE_SIGNAL_SCHEMAS }

export function createHilosConnection(
  options: { projectSchemas?: Record<string, string> } = {},
): HilosConnection {
  return new HilosConnection({
    projectSchemas: {
      ...PAGE_SIGNAL_SCHEMAS,
      ...KETTLE_SIGNAL_SCHEMAS,
      ...KETTLE_PRESETS_SIGNAL_SCHEMAS,
      ...KETTLE_MERGED_SIGNAL_SCHEMAS,
      ...SPARE_REGISTRIES.kettle,
      ...options.projectSchemas,
    },
  })
}
