import { connection } from './connection.js'

// A test beside the code subscribes a fake: its listener declares nothing.
const LAMP_FORGED_SIGNAL = 'lamp_forged'

connection.on('unknownSignal', (signal) => {
  if (signal.type === LAMP_FORGED_SIGNAL) throw new Error(signal.type)
})
