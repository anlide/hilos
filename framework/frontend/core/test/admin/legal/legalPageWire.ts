import { expect } from 'vitest'
import { createHilosConnection } from '../../../src/connection/createHilosConnection.js'
import { type HilosLegalContext } from '../../../src/legal/legalAgreements.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import { bindPageScope } from '../../../src/subscription/bindPageScope.js'
import { Socket } from '../../status/fixtures.js'

export function withLegalPageAnswer(
  page: string,
  params: Record<string, string>,
  text: string,
  assertPage: (context: HilosLegalContext) => void,
): void {
  const socket = new Socket()
  const { connection, actions } = createHilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
  })
  const scopes = new ScopeManager()
  const pages = bindPageScope(connection, scopes)

  try {
    connection.connect()
    socket.emit('open')
    pages.releaseOnSession()
    pages.subscribe(page, params)
    expect(pages.pageLoading.get()).toBe(true)

    socket.emit('message', { data: text })

    expect(pages.pageLoading.get()).toBe(false)
    expect(scopes.page()?.key).toBe(page)
    assertPage({ connection, actions, scopes })
  } finally {
    pages.unsubscribe()
    connection.close()
  }
}
