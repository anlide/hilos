import { connection } from './connection.js'

/** A listener handed by name: the guard reads only an inline one. */
function logSignal(signal: { type: string }): void {
  console.info(signal.type)
}

connection.on('unknownSignal', logSignal)

connection.on('unknownSignal', (signal) => {
  console.info(signal.type)
})
