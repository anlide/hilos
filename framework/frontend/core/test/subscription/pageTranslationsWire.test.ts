import { expect, it } from 'vitest'

import { HilosConnection } from '../../src/connection/HilosConnection.js'
import { pageTranslations } from '../../src/language/pageTranslations.js'
import {
  SIGNAL_TYPE_PAGE_RESPONSE,
  SIGNAL_TYPE_PAGE_SUBSCRIBE,
} from '../../src/protocol/constants.js'
import { type PageResponseWire } from '../../src/protocol/scopePayload.js'
import { pageIdentity } from '../../src/routing/hilosPageIdentity.js'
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

it('ingests and reads pageTranslations from the first full response without a head, keeps it across partial updates, and clears it in place', async () => {
  const socket = new Socket()
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
    projectSchemas: PAGE_SIGNAL_SCHEMAS,
  })
  const scopes = new ScopeManager()
  const texts = pageTranslations(scopes)
  const identity = pageIdentity(scopes)
  const pages = bindPageScope(connection, scopes)
  const receivedPages: PageResponseWire[] = []
  const parseFailures: unknown[] = []
  connection.on('projectSignal', (signal) => {
    if (signal.type === SIGNAL_TYPE_PAGE_RESPONSE) {
      receivedPages.push(signal.data as PageResponseWire)
    }
  })
  connection.on('parseFailure', (failure) => {
    parseFailures.push(failure)
  })

  try {
    expect(texts.string('hint', { name: 'Core' })).toBeUndefined()
    expect(texts.nounHeading('session')).toBeUndefined()
    expect(texts.nounSingle('session')).toBeUndefined()
    expect(texts.nounForCount('session', 2)).toBeUndefined()
    expect(identity.get()).toBeUndefined()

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
    expect(texts.string('hint', { name: 'Core' })).toBeUndefined()
    expect(identity.get()).toBeUndefined()

    await readWireContract('page/hilos_about.json').prove({
      translated: (sample) => {
        const expected = readSamplePageResponse(sample.frame)
        socket.emit('message', { data: sample.text })

        expect(parseFailures).toEqual([])
        expect(pages.pageKey()).toBe(expected.page)
        expect(receivedPages).toEqual([sample.frame['data']])
        expect(receivedPages[0]?.translationRevision).toBe(1)
        expect(receivedPages[0]?.translationOpening).toBe(1)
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
        expect(identity.get()).toBeUndefined()
        expect(
          scopes.page()?.data.signal('pageHeadOwner').get(),
        ).toBeUndefined()
        expect(texts.string('hint', { name: 'Core' })).toBe('О проекте Core')
        expect(texts.nounHeading('session')).toBe('Сессии')
        expect(texts.nounSingle('session')).toBe('сессия')
        expect(texts.nounForCount('session', 2)).toBe('сессии')

        socket.push(SIGNAL_TYPE_PAGE_RESPONSE, {
          page: HilosPages.ABOUT,
          payload: { data: { revisionNote: 'updated' } },
        })

        expect(parseFailures).toEqual([])
        expect(receivedPages).toHaveLength(2)
        expect(receivedPages[1]).toEqual({
          page: HilosPages.ABOUT,
          payload: { data: { revisionNote: 'updated' } },
        })
        expect(scopes.page()).toBe(subscribedScope)
        expect(scopes.page()?.data.signal('revisionNote').get()).toBe('updated')
        expect(scopes.page()?.data.signal('pageTranslations').get()).toEqual(
          expected.data['pageTranslations'],
        )
        expect(identity.get()).toBeUndefined()
        expect(texts.string('hint', { name: 'Core' })).toBe('О проекте Core')
        expect(texts.nounHeading('session')).toBe('Сессии')
        expect(texts.nounSingle('session')).toBe('сессия')
        expect(texts.nounForCount('session', 2)).toBe('сессии')
        expect(socket.send).toHaveBeenCalledTimes(1)
      },
      cleared: (sample) => {
        const expected = readSamplePageResponse(sample.frame)
        socket.emit('message', { data: sample.text })

        expect(parseFailures).toEqual([])
        expect(pages.pageKey()).toBe(expected.page)
        expect(receivedPages).toHaveLength(3)
        expect(receivedPages[2]).toEqual(sample.frame['data'])
        expect(receivedPages[2]?.translationRevision).toBe(2)
        expect(receivedPages[2]?.translationOpening).toBe(1)
        expect(scopes.page()).toBe(subscribedScope)
        expect(expected.data['pageTranslations']).toBeNull()
        expect(scopes.page()?.data.signal('pageCopyright').get()).toBe(
          expected.data['pageCopyright'],
        )
        expect(scopes.page()?.data.signal('pageTranslations').get()).toBe(
          expected.data['pageTranslations'],
        )
        expect(scopes.page()?.data.signal('revisionNote').get()).toBe('updated')
        expect(identity.get()).toBeUndefined()
        expect(texts.string('hint', { name: 'Core' })).toBeUndefined()
        expect(texts.nounHeading('session')).toBeUndefined()
        expect(texts.nounSingle('session')).toBeUndefined()
        expect(texts.nounForCount('session', 2)).toBeUndefined()
        expect(socket.send).toHaveBeenCalledTimes(1)
      },
    })
  } finally {
    pages.unsubscribe()
    connection.close()
  }
})
