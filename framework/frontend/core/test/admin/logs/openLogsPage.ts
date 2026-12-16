import { createHilosConnection } from '../../../src/connection/createHilosConnection.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import { bindPageScope } from '../../../src/subscription/bindPageScope.js'
import { Socket } from '../../status/fixtures.js'

/** A reader whose listeners live as long as the test page. */
export interface LogsReader {
  start(): void
  dispose(): void
}

/** Open a subscribed page through the SDK connection and its registered signal schemas. */
export function openLogsPage(page: string) {
  const socket = new Socket()
  const { connection, actions } = createHilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
  })
  const scopes = new ScopeManager()
  const pages = bindPageScope(connection, scopes)
  connection.connect()
  socket.emit('open')
  pages.releaseOnSession()
  pages.subscribe(page)
  const readers: LogsReader[] = []
  return {
    socket,
    connection,
    actions,
    scopes,
    deliver(text: string, reader?: LogsReader) {
      if (reader) {
        readers.push(reader)
        reader.start()
      }
      socket.emit('message', { data: text })
    },
    close() {
      for (const reader of readers) reader.dispose()
      pages.unsubscribe()
      connection.close()
    },
  }
}
