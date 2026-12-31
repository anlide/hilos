import { expect, it } from 'vitest'

import { HilosConnection } from '../../src/connection/HilosConnection.js'
import {
  SIGNAL_TYPE_PAGE_RESPONSE,
  SIGNAL_TYPE_PAGE_SUBSCRIBE,
} from '../../src/protocol/constants.js'
import { type PageResponseWire } from '../../src/protocol/scopePayload.js'
import { HilosPages } from '../../src/routing/hilosPages.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../src/subscription/bindPageScope.js'
import { Socket } from '../status/fixtures.js'
import {
  readWireContract,
  type WireJsonObject,
} from '../wireContract/wireContract.js'

function readSamplePageResponse(frame: WireJsonObject): {
  page: string
  data: WireJsonObject
} {
  const envelope = frame['data'] as WireJsonObject
  const payload = envelope['payload'] as WireJsonObject

  return {
    page: envelope['page'] as string,
    data: payload['data'] as WireJsonObject,
  }
}

it('ingests pageTranslations from the first full response, keeps it across partial updates, and clears it in place', async () => {
  const socket = new Socket()
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
    projectSchemas: PAGE_SIGNAL_SCHEMAS,
  })
  const scopes = new ScopeManager()
  const pages = bindPageScope(connection, scopes)
  const receivedPages: string[] = []
  const parseFailures: unknown[] = []
  connection.on('projectSignal', (signal) => {
    if (signal.type === SIGNAL_TYPE_PAGE_RESPONSE) {
      receivedPages.push((signal.data as PageResponseWire).page)
    }
  })
  connection.on('parseFailure', (failure) => {
    parseFailures.push(failure)
  })

  try {
    connection.connect()
    socket.emit('open')
    pages.releaseOnSession()
    const subscribedScope = pages.subscribe(HilosPages.ABOUT)

    expect(socket.send).toHaveBeenCalledTimes(1)
    expect(JSON.parse(String(socket.send.mock.calls[0]?.[0]))).toEqual({
      type: SIGNAL_TYPE_PAGE_SUBSCRIBE,
      page: HilosPages.ABOUT,
      params: {},
    })

    await readWireContract('page/hilos_about.json').prove({
      translated: (sample) => {
        const expected = readSamplePageResponse(sample.frame)
        socket.emit('message', { data: sample.text })

        expect(parseFailures).toEqual([])
        expect(pages.pageKey()).toBe(expected.page)
        expect(receivedPages).toEqual([expected.page])
        expect(scopes.page()).toBe(subscribedScope)
        expect(pages.pageLoading.get()).toBe(false)
        expect(scopes.page()?.data.signal('pageCopyright').get()).toBe(
          expected.data['pageCopyright'],
        )
        expect(
          scopes.page()?.data.signal('pageTranslations').get(),
        ).not.toBeNull()
        expect(scopes.page()?.data.signal('pageTranslations').get()).toEqual(
          expected.data['pageTranslations'],
        )

        socket.push(SIGNAL_TYPE_PAGE_RESPONSE, {
          page: HilosPages.ABOUT,
          payload: { data: { revisionNote: 'updated' } },
        })

        expect(parseFailures).toEqual([])
        expect(receivedPages).toEqual([expected.page, HilosPages.ABOUT])
        expect(scopes.page()).toBe(subscribedScope)
        expect(scopes.page()?.data.signal('revisionNote').get()).toBe('updated')
        expect(scopes.page()?.data.signal('pageTranslations').get()).toEqual(
          expected.data['pageTranslations'],
        )
        expect(socket.send).toHaveBeenCalledTimes(1)
      },
      cleared: (sample) => {
        const expected = readSamplePageResponse(sample.frame)
        socket.emit('message', { data: sample.text })

        expect(parseFailures).toEqual([])
        expect(pages.pageKey()).toBe(expected.page)
        expect(receivedPages).toEqual([
          HilosPages.ABOUT,
          HilosPages.ABOUT,
          expected.page,
        ])
        expect(scopes.page()).toBe(subscribedScope)
        expect(expected.data['pageTranslations']).toBeNull()
        expect(scopes.page()?.data.signal('pageCopyright').get()).toBe(
          expected.data['pageCopyright'],
        )
        expect(scopes.page()?.data.signal('pageTranslations').get()).toBe(
          expected.data['pageTranslations'],
        )
        expect(scopes.page()?.data.signal('revisionNote').get()).toBe('updated')
        expect(socket.send).toHaveBeenCalledTimes(1)
      },
    })
  } finally {
    pages.unsubscribe()
    connection.close()
  }
})
