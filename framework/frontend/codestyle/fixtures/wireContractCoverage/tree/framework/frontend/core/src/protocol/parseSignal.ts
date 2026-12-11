import {
  SIGNAL_TYPE_ACTION_SUCCESS,
  SIGNAL_TYPE_LAMP_DIMMED,
  SIGNAL_TYPE_LAMP_LIT,
} from './constants.js'

/** The toy parse boundary: its case labels are the frames it reads itself. */
export function parseSignalValue(value: { type: string }): string {
  switch (value.type) {
    case SIGNAL_TYPE_LAMP_LIT:
      return 'lit'
    case SIGNAL_TYPE_LAMP_DIMMED:
      return 'dimmed'
    case SIGNAL_TYPE_ACTION_SUCCESS:
      return 'action'
    case 'lamp_raw':
      return 'raw'
    default:
      return 'unknown'
  }
}
