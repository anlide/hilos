import { EventEmitter } from 'node:events'
import type { Frame, Page, Request, Response } from '@playwright/test'
import { describe, expect, it } from 'vitest'
import {
  PUBLIC_STATUS_FILES,
  expectedPublicStatusArchiveDays,
  watchPublicStatus,
} from '../publicStatus.js'

/** Keep the browser's asynchronous body capture independent of its headers. */
function observe(text: () => Promise<string>) {
  const page = new EventEmitter()
  const log = watchPublicStatus(page as unknown as Page)
  const request = {
    url: () => `https://example.test${PUBLIC_STATUS_FILES[0]}`,
    method: () => 'GET',
  } as unknown as Request
  const response = {
    request: () => request,
    status: () => 200,
    headers: () => ({ 'cache-control': 'no-store' }),
    text,
    json: async () => JSON.parse(await text()),
  } as unknown as Response
  page.emit('request', request)
  page.emit('response', response)
  return { page, log, read: log.reads[0][0]! }
}

describe('public Status body capture completion', () => {
  it('keeps a header-only read pending until its body is captured and drains on stop', async () => {
    const body = Promise.withResolvers<string>()
    const { page, log, read } = observe(() => body.promise)
    expect(read.status).toBe(200)
    expect(read.headers).toEqual({ 'cache-control': 'no-store' })
    expect(read.completedAt).toBeUndefined()
    expect(read.body).toBeUndefined()
    const stopped = log.stop()
    body.resolve('{"revision":"captured"}')
    await stopped
    expect(read.body).toEqual({ revision: 'captured' })
    expect(read.completedAt).toEqual(expect.any(Number))
    expect(read.failure).toBeUndefined()
    for (const event of [
      'request',
      'response',
      'requestfailed',
      'framenavigated',
      'close',
      'websocket',
    ])
      expect(page.listenerCount(event)).toBe(0)
  })

  it('retains a body lost at navigation as a failed observation without claiming completion', async () => {
    const failure = new Error(
      'Protocol error (Network.getResponseBody): No resource with given identifier found',
    )
    const { log, read } = observe(async () => {
      throw failure
    })
    await log.stop()
    expect(log.reads[0]).toEqual([read])
    expect(read.status).toBe(200)
    expect(read.body).toBeUndefined()
    expect(read.failure).toBe(String(failure))
    expect(read.completedAt).toBeUndefined()
  })

  it('marks a captured malformed body complete so strict body assertions still reject it', async () => {
    const { log, read } = observe(async () => 'not JSON')
    await log.stop()
    expect(read.status).toBe(200)
    expect(read.completedAt).toEqual(expect.any(Number))
    expect(read.failure).toContain('SyntaxError')
    expect(read.body).toBeUndefined()
  })
})

function buildStatusBody(
  revision: string,
  options: {
    schemaVersion?: 3 | 4
    generatedAt?: number
    openPeriodId?: string
  } = {},
) {
  const schemaVersion = options.schemaVersion ?? 4
  const generatedAt = options.generatedAt ?? 100
  const component = {
    componentKey: 'service',
    name: 'Service',
    description: null,
    state:
      options.openPeriodId === undefined
        ? ('operational' as const)
        : ('maintenance' as const),
  }
  return {
    schemaVersion,
    revision,
    generatedAt,
    config: { pollIntervalSeconds: 30, staleAfterSeconds: 120 },
    components: [
      schemaVersion === 4 ? { ...component, observedSince: 0 } : component,
    ],
    candidates: [],
    outages: [],
    scheduledWorks: [],
    maintenancePeriods:
      options.openPeriodId === undefined
        ? []
        : [
            {
              id: options.openPeriodId,
              workId: null,
              announcementKnown: true,
              title: 'Maintenance',
              componentKeys: [],
              startedAt: generatedAt - 10,
              lastObservedAt: generatedAt,
              endedAt: null,
              completionObservedAt: null,
            },
          ],
    silencePeriods: [],
  }
}

function buildHeartbeatBody(
  revision: string,
  aliveAt: number,
  schemaVersion: 3 | 4 = 4,
) {
  return { schemaVersion, revision, aliveAt }
}

/** Drive passive request/response events of a single public Status reader. */
function observeReader() {
  const page = new EventEmitter()
  const mainFrame = { parentFrame: () => null } as unknown as Frame
  Object.assign(page, { mainFrame: () => mainFrame })
  const log = watchPublicStatus(page as unknown as Page)
  const start = (kind: 0 | 1, frame: Frame = mainFrame) => {
    const request = {
      url: () => `https://example.test${PUBLIC_STATUS_FILES[kind]}`,
      method: () => 'GET',
      isNavigationRequest: () => false,
      frame: () => frame,
    } as unknown as Request
    page.emit('request', request)
    return {
      request,
      respond(body: unknown, status = 200) {
        const text = JSON.stringify(body)
        page.emit('response', {
          request: () => request,
          status: () => status,
          headers: () => ({ 'cache-control': 'no-store' }),
          text: async () => text,
          json: async () => JSON.parse(text),
        } as unknown as Response)
      },
      respondAsync(text: () => Promise<string>, status = 200) {
        page.emit('response', {
          request: () => request,
          status: () => status,
          headers: () => ({ 'cache-control': 'no-store' }),
          text,
          json: async () => JSON.parse(await text()),
        } as unknown as Response)
      },
      fail(errorText = 'net::ERR_ABORTED') {
        Object.assign(request, { failure: () => ({ errorText }) })
        page.emit('requestfailed', request)
      },
    }
  }
  const navigate = (frame: Frame = mainFrame) => {
    page.emit('request', {
      url: () => 'https://example.test/status',
      method: () => 'GET',
      isNavigationRequest: () => true,
      frame: () => frame,
    } as unknown as Request)
  }
  const frameNavigated = (frame: Frame = mainFrame) => {
    page.emit('framenavigated', frame)
  }
  const close = () => {
    page.emit('close')
  }
  return { page, mainFrame, log, start, navigate, frameNavigated, close }
}

describe('public Status read attempt pairing', () => {
  it.each([
    {
      label: 'first captured freeze sequence',
      initialRevision: 'efa49eaa5e25542c65ddcdc5ef4ce73b',
      initialAliveAt: 1795956314362,
      freezeRevision: '710b40d33addfb5fa4ff578e7f063c85',
      openPeriodId: 'fec3011139cbee2e3e237e55bada2da0',
      earlierAliveAt: 1795956314998,
      restoredAliveAt: 1795956315254,
    },
    {
      label: 'second captured freeze sequence',
      initialRevision: 'dcbf6c60cf45bdbed35d53bc6e632b7b',
      initialAliveAt: 1796060077967,
      freezeRevision: '2798d04870988fdfaacb2ab962102bf2',
      openPeriodId: 'a30b8f1a92225d88ec860d81f51c5cce',
      earlierAliveAt: 1796060078708,
      restoredAliveAt: 1796060079117,
    },
  ])(
    'recovers the next valid pair after a lone unanswered status request when responses finish in reverse order ($label)',
    async (sample) => {
      const { log, start } = observeReader()

      const status0 = start(0)
      const heartbeat0 = start(1)
      status0.respond(
        buildStatusBody(sample.initialRevision, {
          generatedAt: sample.initialAliveAt,
        }),
      )
      heartbeat0.respond(
        buildHeartbeatBody(sample.initialRevision, sample.initialAliveAt),
      )

      const status1 = start(0)
      const heartbeat1 = start(1)
      status1.respond(
        buildStatusBody(sample.freezeRevision, {
          generatedAt: sample.earlierAliveAt,
          openPeriodId: sample.openPeriodId,
        }),
      )
      heartbeat1.respond(
        buildHeartbeatBody(sample.freezeRevision, sample.earlierAliveAt),
      )

      // Unanswered status[2] without a companion heartbeat request.
      start(0)

      const status3 = start(0)
      const heartbeat2 = start(1)
      const status3Body = Promise.withResolvers<string>()
      const heartbeat2Body = Promise.withResolvers<string>()
      heartbeat2.respondAsync(() => heartbeat2Body.promise)
      heartbeat2Body.resolve(
        JSON.stringify(
          buildHeartbeatBody(sample.freezeRevision, sample.restoredAliveAt),
        ),
      )
      await Promise.resolve()
      expect(log.pairs().map((pair) => pair.heartbeat.aliveAt)).toEqual([
        sample.initialAliveAt,
        sample.earlierAliveAt,
      ])

      status3.respondAsync(() => status3Body.promise)
      status3Body.resolve(
        JSON.stringify(
          buildStatusBody(sample.freezeRevision, {
            generatedAt: sample.earlierAliveAt,
            openPeriodId: sample.openPeriodId,
          }),
        ),
      )
      await log.stop()

      expect(log.reads[0]).toHaveLength(4)
      expect(log.reads[1]).toHaveLength(3)
      expect(log.reads[0][2]?.path).toBe(PUBLIC_STATUS_FILES[0])
      expect(log.reads[0][2]?.status).toBeUndefined()
      expect(log.reads[0][2]?.body).toBeUndefined()
      expect(log.pairs().map((pair) => pair.heartbeat.aliveAt)).toEqual([
        sample.initialAliveAt,
        sample.earlierAliveAt,
        sample.restoredAliveAt,
      ])
      expect(log.pairs().at(-1)?.status.maintenancePeriods.at(-1)?.id).toBe(
        sample.openPeriodId,
      )
    },
  )

  it('never forms a false pair across aborted or lone reads or across documents when revision repeats', async () => {
    const revision = '710b40d33addfb5fa4ff578e7f063c85'
    const { log, start, navigate } = observeReader()

    // A lone heartbeat does not open an attempt.
    start(1).respond(buildHeartbeatBody(revision, 1001))

    // Adjacent broken attempts with the same revision cannot cross-pair.
    const statusAttemptA = start(0)
    const heartbeatAttemptA = start(1)
    statusAttemptA.respond(buildStatusBody(revision, { generatedAt: 1000 }))
    heartbeatAttemptA.fail()

    const statusAttemptB = start(0)
    const heartbeatAttemptB = start(1)
    statusAttemptB.fail()
    heartbeatAttemptB.respond(buildHeartbeatBody(revision, 1002))

    // An unfinished attempt does not carry across a document navigation.
    start(0).respond(buildStatusBody(revision, { generatedAt: 1000 }))
    navigate()
    start(1).respond(buildHeartbeatBody(revision, 1003))

    await Promise.resolve()
    expect(log.pairs()).toEqual([])

    // Heartbeat-only publications repeat revision while advancing aliveAt per attempt.
    const validStatus1 = start(0)
    const validHeartbeat1 = start(1)
    validStatus1.respond(buildStatusBody(revision, { generatedAt: 1000 }))
    validHeartbeat1.respond(buildHeartbeatBody(revision, 1004))

    // Extra lone heartbeat and replaced status start stay diagnostic-only.
    start(1).respond(buildHeartbeatBody(revision, 1005))
    start(0)

    const validStatus2 = start(0)
    const validHeartbeat2 = start(1)
    validStatus2.respond(buildStatusBody(revision, { generatedAt: 1000 }))
    validHeartbeat2.respond(buildHeartbeatBody(revision, 1006))

    await log.stop()

    expect(log.reads[0]).toHaveLength(6)
    expect(log.reads[1]).toHaveLength(7)
    expect(log.pairs().map((pair) => pair.heartbeat.aliveAt)).toEqual([
      1004, 1006,
    ])
  })

  it('rejects mixed revisions or mixed schema versions within the same read attempt', async () => {
    const { log, start } = observeReader()

    const mixedRevisionStatus = start(0)
    const mixedRevisionHeartbeat = start(1)
    mixedRevisionStatus.respond(buildStatusBody('rev-a', { schemaVersion: 4 }))
    mixedRevisionHeartbeat.respond(buildHeartbeatBody('rev-b', 2001, 4))

    const mixedV3Status = start(0)
    const mixedV4Heartbeat = start(1)
    mixedV3Status.respond(buildStatusBody('rev-upgrade', { schemaVersion: 3 }))
    mixedV4Heartbeat.respond(buildHeartbeatBody('rev-upgrade', 2002, 4))

    const mixedV4Status = start(0)
    const mixedV3Heartbeat = start(1)
    mixedV4Status.respond(buildStatusBody('rev-upgrade', { schemaVersion: 4 }))
    mixedV3Heartbeat.respond(buildHeartbeatBody('rev-upgrade', 2003, 3))

    const coherentStatus = start(0)
    const coherentHeartbeat = start(1)
    coherentStatus.respond(
      buildStatusBody('rev-coherent', { schemaVersion: 4 }),
    )
    coherentHeartbeat.respond(buildHeartbeatBody('rev-coherent', 2004, 4))

    await log.stop()

    expect(log.reads[0]).toHaveLength(4)
    expect(log.reads[1]).toHaveLength(4)
    expect(
      log.pairs().map((pair) => ({
        schemaVersion: pair.status.schemaVersion,
        revision: pair.status.revision,
        aliveAt: pair.heartbeat.aliveAt,
      })),
    ).toEqual([
      {
        schemaVersion: 4,
        revision: 'rev-coherent',
        aliveAt: 2004,
      },
    ])
  })
})

describe('public Status document navigation and page close', () => {
  it('abandons unsettled and late old-document bodies on main-frame navigation while draining the new document on stop', async () => {
    const { page, log, start, frameNavigated } = observeReader()

    // Old document: status body never settles, while its companion heartbeat completes.
    const oldStatus = start(0)
    const oldHeartbeat = start(1)
    oldStatus.respondAsync(() => new Promise<string>(() => {}))
    oldHeartbeat.respond(buildHeartbeatBody('rev-old', 1000))

    // Old document: a request whose response arrives only after navigation.
    const lateOldStatus = start(0)

    // Old document: a lone completed status must not pair across framenavigated
    // even when no navigation request preceded it.
    const oldLoneStatus = start(0)
    oldLoneStatus.respond(buildStatusBody('rev-old', { generatedAt: 1000 }))
    await Promise.resolve()

    frameNavigated()

    const abandonedRead = log.reads[0][0]!
    expect(abandonedRead.status).toBe(200)
    expect(abandonedRead.failure).toBe(
      'Response body abandoned after main-frame navigation',
    )
    expect(abandonedRead.completedAt).toBeUndefined()
    expect(abandonedRead.body).toBeUndefined()

    // Late response for the replaced document records status/headers/failure without hanging stop().
    lateOldStatus.respondAsync(() => new Promise<string>(() => {}))
    const lateRead = log.reads[0][1]!
    expect(lateRead.status).toBe(200)
    expect(lateRead.headers).toEqual({ 'cache-control': 'no-store' })
    expect(lateRead.failure).toBe(
      'Response body abandoned after main-frame navigation',
    )
    expect(lateRead.completedAt).toBeUndefined()
    expect(lateRead.body).toBeUndefined()

    // A lone heartbeat on the new document cannot pair with the old document's open status.
    start(1).respond(buildHeartbeatBody('rev-old', 1001))

    // Live responses of the new document must still drain on stop() and form a valid pair.
    const newStatus = start(0)
    const newHeartbeat = start(1)
    const newStatusBody = Promise.withResolvers<string>()
    const newHeartbeatBody = Promise.withResolvers<string>()
    newStatus.respondAsync(() => newStatusBody.promise)
    newHeartbeat.respondAsync(() => newHeartbeatBody.promise)

    let stopResolved = false
    const stopped = log.stop().then(() => {
      stopResolved = true
    })
    await Promise.resolve()
    await Promise.resolve()
    expect(stopResolved).toBe(false)

    newStatusBody.resolve(
      JSON.stringify(buildStatusBody('rev-new', { generatedAt: 2000 })),
    )
    newHeartbeatBody.resolve(
      JSON.stringify(buildHeartbeatBody('rev-new', 2000)),
    )
    await stopped

    expect(abandonedRead.completedAt).toBeUndefined()
    expect(abandonedRead.body).toBeUndefined()
    expect(
      log.pairs().map((pair) => ({
        revision: pair.status.revision,
        aliveAt: pair.heartbeat.aliveAt,
      })),
    ).toEqual([{ revision: 'rev-new', aliveAt: 2000 }])
    for (const event of [
      'request',
      'response',
      'requestfailed',
      'framenavigated',
      'close',
      'websocket',
    ])
      expect(page.listenerCount(event)).toBe(0)
  })

  it('ignores late rejection, late resolution, and late requestfailed for abandoned reads without unhandled rejections', async () => {
    const unhandled: unknown[] = []
    const onUnhandled = (reason: unknown) => {
      unhandled.push(reason)
    }
    process.on('unhandledRejection', onUnhandled)
    try {
      const { log, start, frameNavigated } = observeReader()

      const rejectedStatus = start(0)
      const rejectedBody = Promise.withResolvers<string>()
      rejectedStatus.respondAsync(() => rejectedBody.promise)

      const resolvedStatus = start(0)
      const resolvedBody = Promise.withResolvers<string>()
      resolvedStatus.respondAsync(() => resolvedBody.promise)

      // A read that already failed before navigation preserves its original failure.
      const failedBeforeNav = start(0)
      failedBeforeNav.respondAsync(() => new Promise<string>(() => {}))
      failedBeforeNav.fail('net::ERR_INCOMPLETE_CHUNKED_ENCODING')

      frameNavigated()

      const rejectedRead = log.reads[0][0]!
      const resolvedRead = log.reads[0][1]!
      const preFailedRead = log.reads[0][2]!
      expect(rejectedRead.failure).toBe(
        'Response body abandoned after main-frame navigation',
      )
      expect(resolvedRead.failure).toBe(
        'Response body abandoned after main-frame navigation',
      )
      expect(preFailedRead.failure).toBe('net::ERR_INCOMPLETE_CHUNKED_ENCODING')

      rejectedBody.reject(
        new Error('Target page, context or browser has been closed'),
      )
      rejectedStatus.fail('net::ERR_ABORTED')
      resolvedBody.resolve(
        JSON.stringify(buildStatusBody('rev-late', { generatedAt: 1500 })),
      )
      await new Promise<void>((resolve) => setTimeout(resolve, 0))
      await log.stop()

      expect(unhandled).toEqual([])
      expect(rejectedRead.failure).toBe(
        'Response body abandoned after main-frame navigation',
      )
      expect(rejectedRead.completedAt).toBeUndefined()
      expect(rejectedRead.body).toBeUndefined()
      expect(resolvedRead.failure).toBe(
        'Response body abandoned after main-frame navigation',
      )
      expect(resolvedRead.completedAt).toBeUndefined()
      expect(resolvedRead.body).toBeUndefined()
      expect(preFailedRead.failure).toBe('net::ERR_INCOMPLETE_CHUNKED_ENCODING')
      expect(preFailedRead.completedAt).toBeUndefined()
      expect(log.pairs()).toEqual([])
    } finally {
      process.off('unhandledRejection', onUnhandled)
    }
  })

  it('keeps pending main-frame reads and open attempts intact across subframe navigation', async () => {
    const { mainFrame, log, start, frameNavigated } = observeReader()
    const subframe = { parentFrame: () => mainFrame } as unknown as Frame

    const status = start(0)
    const statusBody = Promise.withResolvers<string>()
    status.respondAsync(() => statusBody.promise)

    frameNavigated(subframe)

    const statusRead = log.reads[0][0]!
    expect(statusRead.failure).toBeUndefined()
    expect(statusRead.completedAt).toBeUndefined()

    const heartbeat = start(1)
    const heartbeatBody = Promise.withResolvers<string>()
    heartbeat.respondAsync(() => heartbeatBody.promise)

    let stopResolved = false
    const stopped = log.stop().then(() => {
      stopResolved = true
    })
    await Promise.resolve()
    await Promise.resolve()
    expect(stopResolved).toBe(false)

    statusBody.resolve(
      JSON.stringify(buildStatusBody('rev-subframe', { generatedAt: 3000 })),
    )
    heartbeatBody.resolve(
      JSON.stringify(buildHeartbeatBody('rev-subframe', 3000)),
    )
    await stopped

    expect(statusRead.failure).toBeUndefined()
    expect(statusRead.completedAt).toEqual(expect.any(Number))
    expect(
      log.pairs().map((pair) => ({
        revision: pair.status.revision,
        aliveAt: pair.heartbeat.aliveAt,
      })),
    ).toEqual([{ revision: 'rev-subframe', aliveAt: 3000 }])
  })

  it('abandons unsettled and late responses on page close without blocking stop', async () => {
    const { page, log, start, close } = observeReader()

    const inFlight = start(0)
    const lateRequest = start(1)
    inFlight.respondAsync(() => new Promise<string>(() => {}))

    close()

    const inFlightRead = log.reads[0][0]!
    expect(inFlightRead.status).toBe(200)
    expect(inFlightRead.failure).toBe(
      'Response body abandoned after page close',
    )
    expect(inFlightRead.completedAt).toBeUndefined()
    expect(inFlightRead.body).toBeUndefined()

    lateRequest.respondAsync(() => new Promise<string>(() => {}))
    const lateRead = log.reads[1][0]!
    expect(lateRead.status).toBe(200)
    expect(lateRead.headers).toEqual({ 'cache-control': 'no-store' })
    expect(lateRead.failure).toBe('Response body abandoned after page close')
    expect(lateRead.completedAt).toBeUndefined()
    expect(lateRead.body).toBeUndefined()

    await log.stop()

    expect(log.pairs()).toEqual([])
    for (const event of [
      'request',
      'response',
      'requestfailed',
      'framenavigated',
      'close',
      'websocket',
    ])
      expect(page.listenerCount(event)).toBe(0)
  })

  it('unblocks stop if the page closes while draining a pending response', async () => {
    const { page, log, start, close } = observeReader()

    const inFlight = start(0)
    inFlight.respondAsync(() => new Promise<string>(() => {}))

    const stopped = log.stop()
    await Promise.resolve()
    close()
    await stopped

    const read = log.reads[0][0]!
    expect(read.status).toBe(200)
    expect(read.failure).toBe('Response body abandoned after page close')
    expect(read.completedAt).toBeUndefined()
    expect(read.body).toBeUndefined()
    for (const event of [
      'request',
      'response',
      'requestfailed',
      'framenavigated',
      'close',
      'websocket',
    ])
      expect(page.listenerCount(event)).toBe(0)
  })
})

describe('public archive silence oracle', () => {
  const status = {
    schemaVersion: 4 as const,
    revision: 'accepted',
    generatedAt: 100,
    config: { pollIntervalSeconds: 30, staleAfterSeconds: 120 },
    components: [
      {
        componentKey: 'api',
        name: 'API',
        description: null,
        state: 'operational' as const,
        observedSince: 0,
      },
    ],
    candidates: [],
    scheduledWorks: [],
    maintenancePeriods: [],
    silencePeriods: [],
    outages: [
      {
        id: 'outage',
        componentKey: 'api',
        severity: 'major_outage' as const,
        detectedAt: 10,
        publishedAt: 11,
        resolvedAt: 30,
        updates: [],
      },
    ],
  }
  const days = [
    { start: 0, end: 100, label: 'First' },
    { start: 100, end: 200, label: 'Second' },
  ]
  const saved = ['First · Major outage', 'Second · Operational']

  it('keeps every unaffected label exact and retains an event portion before the gap', () => {
    expect(
      expectedPublicStatusArchiveDays(
        saved,
        status,
        days,
        [{ startedAt: 20, endedAt: 50 }],
        200,
      ),
    ).toEqual([
      'First · No data · Major outage recorded',
      'Second · Operational',
    ])
  })
  it('does not claim an event wholly inside silence and respects half-open day boundaries', () => {
    expect(
      expectedPublicStatusArchiveDays(
        saved,
        status,
        days,
        [{ startedAt: 10, endedAt: 100 }],
        200,
      ),
    ).toEqual(['First · No data', 'Second · Operational'])
  })
  it('retains a known event after the gap and treats an open gap through the explicit clock', () => {
    expect(
      expectedPublicStatusArchiveDays(
        saved,
        status,
        days,
        [
          { startedAt: 0, endedAt: 20 },
          { startedAt: 100, endedAt: null },
        ],
        150,
      ),
    ).toEqual(['First · No data · Major outage recorded', 'Second · No data'])
  })
})
