import { settingPresetsSignalSchemas } from '../protocol/settingPresetsSignals.js'

/** A sample and a PHP test, but no browser test. */
export const KETTLE_BOILED_SIGNAL = 'kettle_boiled'

/** A sample and a browser test, but no PHP test. */
export const KETTLE_PRESETS_SIGNAL = 'kettle_presets'

/** Named only by the sample readers' own tests and by the PHP guard's fixtures. */
export const KETTLE_POURED_SIGNAL = 'kettle_poured' as const

export const KETTLE_SIGNAL_SCHEMAS: Record<string, string> = {
  [KETTLE_BOILED_SIGNAL]: 'boiled',
  [KETTLE_POURED_SIGNAL]: 'poured',
}

export const KETTLE_PRESETS_SIGNAL_SCHEMAS = settingPresetsSignalSchemas(
  KETTLE_PRESETS_SIGNAL,
)

/** A registry built by a function the guard does not read. */
export const KETTLE_MERGED_SIGNAL_SCHEMAS = mergedSchemas(KETTLE_BOILED_SIGNAL)

function mergedSchemas(signal: string): Record<string, string> {
  return { [signal]: 'merged' }
}
