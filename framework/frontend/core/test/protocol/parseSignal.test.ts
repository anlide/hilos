import { describe, expect, it } from 'vitest'
import { z } from 'zod'
import {
  parseSignal,
  parseSignalValue,
} from '../../src/protocol/parseSignal.js'
import {
  toProtectedModeStatus,
  type ProtectedModeBlock,
} from '../../src/protocol/protectedMode.js'
import {
  toRtStalenessStatus,
  type RtStalenessBlock,
} from '../../src/protocol/rtStaleness.js'
import { SESSION_SIGNAL_SCHEMAS } from '../../src/session/sessionScope.js'
import {
  readWireContract,
  type WireContractCase,
  type WireJsonObject,
} from '../wireContract/wireContract.js'

describe('parseSignal', () => {
  it.each(['table_window', 'table_window_refused'])(
    'reads optional nonempty window correlation in %s data independently of envelope metadata',
    (type) => {
      const payload =
        type === 'table_window'
          ? {
              page: 'p',
              tableKey: 't',
              rows: [],
              totalCount: 0,
              totalExact: true,
              limit: 10,
              firstAnchor: null,
              lastAnchor: null,
            }
          : { page: 'p', tableKey: 't', errorCode: 'internal_error' }
      for (const requestId of [undefined, 'mount:2']) {
        const data = {
          ...payload,
          ...(requestId === undefined ? {} : { requestId }),
        }
        const envelope = { type, data, time: 42 }
        expect(parseSignal(JSON.stringify(envelope))).toEqual({
          ok: true,
          signal: {
            kind:
              type === 'table_window' ? 'tableWindow' : 'tableWindowRefused',
            data,
            envelope,
          },
        })
      }
      for (const requestId of ['', 1, false, null, []]) {
        expect(
          parseSignal(
            JSON.stringify({ type, data: { ...payload, requestId } }),
          ),
        ).toMatchObject({
          ok: false,
          failure: { kind: 'invalid-signal-data', type },
        })
      }
    },
  )

  it('shares the decoded-value reader, including failures and metadata', () => {
    const schemas = { changed: z.object({ count: z.number() }) }
    for (const value of [
      { type: 'handshake', data: { build: 'dev' } },
      {
        type: 'changed',
        data: { count: 2 },
        requestId: 'req',
        outcome: 'success',
        time: 42,
      },
      { type: 'changed', data: { count: 'bad' } },
      { type: 'unknown', data: { extra: true } },
      { type: 'signal_batch', data: { frames: [] } },
      { type: 'action_success', data: { action: 'save' }, outcome: 'bad' },
      null,
    ]) {
      expect(parseSignalValue(value, schemas)).toEqual(
        parseSignal(JSON.stringify(value), schemas),
      )
    }
  })

  it('parses page recovery before project schemas, including empty params', () => {
    for (const params of [{}, { roomId: '42', nested: { a: [1, true] } }]) {
      const data = { page: 'picture', params }
      const result = parseSignal(
        JSON.stringify({ type: 'page_resubscribe', data }),
        { page_resubscribe: z.never() },
      )
      expect(result).toMatchObject({
        ok: true,
        signal: { kind: 'pageResubscribe', data },
      })
    }
  })

  it('reads the page recovery frames of its wire contract sample', async () => {
    const accept = (contractCase: WireContractCase): void => {
      expect(parseSignal(contractCase.text)).toEqual({
        ok: true,
        signal: {
          kind: 'pageResubscribe',
          data: contractCase.frame.data,
          envelope: contractCase.frame,
        },
      })
    }

    await readWireContract('frame/page_resubscribe.json').prove({
      'with-params': accept,
      'empty-params': accept,
    })
  })

  it('rejects malformed page recovery at the typed boundary', () => {
    for (const data of [
      null,
      {},
      { page: '', params: {} },
      { page: 42, params: {} },
      { page: 'picture' },
      { page: 'picture', params: null },
      { page: 'picture', params: [] },
      { page: 'picture', params: '42' },
    ]) {
      expect(
        parseSignal(JSON.stringify({ type: 'page_resubscribe', data })),
      ).toMatchObject({
        ok: false,
        failure: { kind: 'invalid-signal-data', type: 'page_resubscribe' },
      })
    }
  })

  it('rejects non-text frames', () => {
    const result = parseSignal(new ArrayBuffer(4))
    expect(result).toEqual({ ok: false, failure: { kind: 'non-text-frame' } })
  })

  it('rejects malformed JSON', () => {
    const result = parseSignal('{nope')
    expect(result).toEqual({
      ok: false,
      failure: { kind: 'malformed-json', raw: '{nope' },
    })
  })

  it('rejects frames violating the envelope shape', () => {
    // `data` is required at the envelope layer — the daemon always sends it.
    for (const raw of [
      '"just a string"',
      '42',
      '{}',
      '{"type":""}',
      '{"type":7,"data":{}}',
      '{"type":"handshake"}',
    ]) {
      const result = parseSignal(raw)
      expect(result.ok, raw).toBe(false)
      if (!result.ok) {
        expect(result.failure.kind, raw).toBe('invalid-envelope')
      }
    }
  })

  it('parses the frozen-replica frame', () => {
    const result = parseSignal(
      '{"type":"rt_staleness","data":{"stale":true,"since":1760000000000}}',
    )
    expect(result.ok).toBe(true)
    if (result.ok) {
      expect(result.signal).toMatchObject({
        kind: 'rtStaleness',
        state: { stale: true, since: 1760000000000 },
      })
    }
  })

  it('reads a frozen-replica frame with no moment as nothing frozen', () => {
    // Which is what the backend sends when the mark is lifted: the two fields
    // move together, so `since` is null exactly when `stale` is false.
    const result = parseSignal(
      '{"type":"rt_staleness","data":{"stale":false,"since":null}}',
    )
    expect(result.ok).toBe(true)
    if (result.ok) {
      expect(result.signal).toMatchObject({
        kind: 'rtStaleness',
        state: { stale: false, since: undefined },
      })
    }
  })

  it('rejects a frozen-replica frame that cannot say whether anything is frozen', () => {
    // Unreadable, the frame would leave the client showing the wrong answer about
    // how old its data is, so the last known state stands instead.
    const result = parseSignal('{"type":"rt_staleness","data":{"since":1}}')
    expect(result.ok).toBe(false)
    if (!result.ok) {
      expect(result.failure.kind).toBe('invalid-signal-data')
    }
  })

  it('reads the frozen-replica frames of its wire contract sample', async () => {
    const accept = (contractCase: WireContractCase): void => {
      expect(parseSignal(contractCase.text)).toEqual({
        ok: true,
        signal: {
          kind: 'rtStaleness',
          state: toRtStalenessStatus(
            contractCase.frame.data as RtStalenessBlock,
          ),
          envelope: contractCase.frame,
        },
      })
    }

    await readWireContract('frame/rt_staleness.json').prove({
      stale: accept,
      fresh: accept,
    })
  })

  it('parses the framework welcome', () => {
    const result = parseSignal(
      '{"type":"handshake","data":{"build":"1718000000"}}',
    )
    expect(result.ok).toBe(true)
    if (result.ok) {
      expect(result.signal).toMatchObject({
        kind: 'handshake',
        build: '1718000000',
        sessionCookieDomain: undefined,
        projectTimeZone: undefined,
      })
    }
  })

  it('reads the welcome frames of its wire contract sample', async () => {
    const accept = (contractCase: WireContractCase): void => {
      const data = contractCase.frame.data as WireJsonObject
      expect(parseSignal(contractCase.text)).toEqual({
        ok: true,
        signal: {
          kind: 'handshake',
          build: data.build,
          sessionCookieName: data.sessionCookieName,
          sessionCookieDomain: data.sessionCookieDomain ?? undefined,
          projectTimeZone: data.projectTimeZone,
          protectedMode: toProtectedModeStatus(
            data.protectedMode as ProtectedModeBlock,
          ),
          envelope: contractCase.frame,
        },
      })
    }

    await readWireContract('frame/handshake.json').prove({
      free: accept,
      'locked-out': accept,
      admitted: accept,
    })
  })

  it('reads a session cookie domain and normalizes null or unusable values to undefined', () => {
    const withDomain = parseSignal(
      '{"type":"handshake","data":{"build":"1718000000","sessionCookieDomain":"chat.test"}}',
    )
    expect(withDomain.ok).toBe(true)
    if (withDomain.ok) {
      expect(withDomain.signal).toMatchObject({
        kind: 'handshake',
        build: '1718000000',
        sessionCookieDomain: 'chat.test',
      })
    }

    for (const raw of [
      '{"type":"handshake","data":{"build":"1718000000"}}',
      '{"type":"handshake","data":{"build":"1718000000","sessionCookieDomain":null}}',
      '{"type":"handshake","data":{"build":"1718000000","sessionCookieDomain":""}}',
      '{"type":"handshake","data":{"build":"1718000000","sessionCookieDomain":3}}',
    ]) {
      const result = parseSignal(raw)
      expect(result.ok, raw).toBe(true)
      if (result.ok) {
        expect(result.signal, raw).toMatchObject({
          kind: 'handshake',
          build: '1718000000',
          sessionCookieDomain: undefined,
        })
      }
    }
  })

  it('reads a project time zone and drops an unusable one without losing the welcome', () => {
    const withZone = parseSignal(
      '{"type":"handshake","data":{"build":"1718000000","projectTimeZone":"Europe/Kyiv"}}',
    )
    expect(withZone.ok).toBe(true)
    if (withZone.ok) {
      expect(withZone.signal).toMatchObject({
        kind: 'handshake',
        build: '1718000000',
        projectTimeZone: 'Europe/Kyiv',
      })
    }

    for (const raw of [
      '{"type":"handshake","data":{"build":"1718000000"}}',
      '{"type":"handshake","data":{"build":"1718000000","projectTimeZone":""}}',
      '{"type":"handshake","data":{"build":"1718000000","projectTimeZone":3}}',
    ]) {
      const result = parseSignal(raw)
      expect(result.ok, raw).toBe(true)
      if (result.ok) {
        expect(result.signal, raw).toMatchObject({
          kind: 'handshake',
          build: '1718000000',
          projectTimeZone: undefined,
        })
      }
    }
  })

  it('rejects a welcome with bad data as invalid-signal-data', () => {
    for (const raw of [
      '{"type":"handshake","data":{}}',
      '{"type":"handshake","data":{"build":""}}',
      '{"type":"handshake","data":{"build":3}}',
      '{"type":"handshake","data":[]}',
    ]) {
      const result = parseSignal(raw)
      expect(result.ok, raw).toBe(false)
      if (!result.ok) {
        expect(result.failure, raw).toMatchObject({
          kind: 'invalid-signal-data',
          type: 'handshake',
        })
      }
    }
  })

  it('parses signals with an unknown type instead of failing', () => {
    // Realistic: the chat demo's project-level welcome rides the same socket.
    const result = parseSignal(
      '{"type":"handshake_response","data":{"selfId":7,"pageCatalog":{}}}',
    )
    expect(result.ok).toBe(true)
    if (result.ok) {
      expect(result.signal).toMatchObject({
        kind: 'unknown',
        type: 'handshake_response',
      })
      expect(result.signal.envelope.data).toEqual({
        selfId: 7,
        pageCatalog: {},
      })
    }
  })

  it.each([
    ['a string', 'Europe/Warsaw'],
    ['an explicit null', null],
  ])(
    'preserves currentUser.timeZone as %s in handshake_response',
    (_description, timeZone) => {
      const result = parseSignal(
        JSON.stringify({
          type: 'handshake_response',
          data: {
            entities: { currentUser: { id: 7, timeZone } },
            data: { accessLossReason: null },
          },
        }),
        SESSION_SIGNAL_SCHEMAS,
      )
      expect(result).toMatchObject({
        ok: true,
        signal: {
          kind: 'project',
          type: 'handshake_response',
          data: { entities: { currentUser: { id: 7, timeZone } } },
        },
      })
      if (result.ok && result.signal.kind === 'project') {
        expect(result.signal.data).toHaveProperty('entities.currentUser.id', 7)
        expect(result.signal.data).toHaveProperty(
          'entities.currentUser.timeZone',
          timeZone,
        )
      }
    },
  )

  it('tolerates envelope metadata and extra keys', () => {
    const result = parseSignal(
      '{"type":"message::success","data":{},"outcome":"success","time":1718000000000,"extra":"x"}',
    )
    expect(result.ok).toBe(true)
    if (result.ok && result.signal.kind === 'unknown') {
      expect(result.signal.envelope.outcome).toBe('success')
      expect(result.signal.envelope.time).toBe(1718000000000)
    }
  })

  it('rejects an invalid outcome marker', () => {
    const result = parseSignal('{"type":"x","data":{},"outcome":"maybe"}')
    expect(result.ok).toBe(false)
  })

  it('parses a type with a project schema as a project signal', () => {
    const result = parseSignal('{"type":"greet","data":{"who":"hilos"}}', {
      greet: z.looseObject({ who: z.string() }),
    })
    expect(result.ok).toBe(true)
    if (result.ok) {
      expect(result.signal).toMatchObject({
        kind: 'project',
        type: 'greet',
        data: { who: 'hilos' },
      })
    }
  })

  it('rejects a project signal violating its schema', () => {
    const result = parseSignal('{"type":"greet","data":{"who":7}}', {
      greet: z.looseObject({ who: z.string() }),
    })
    expect(result.ok).toBe(false)
    if (!result.ok) {
      expect(result.failure).toMatchObject({
        kind: 'invalid-signal-data',
        type: 'greet',
      })
    }
  })

  it('keeps framework types ahead of a shadowing project schema', () => {
    const result = parseSignal(
      '{"type":"handshake","data":{"build":"1718000000"}}',
      { handshake: z.looseObject({ hijacked: z.string() }) },
    )
    expect(result.ok).toBe(true)
    if (result.ok) {
      expect(result.signal.kind).toBe('handshake')
    }
  })

  it('reads the action success frames of its wire contract sample', async () => {
    const accept = ({ frame, text, name }: WireContractCase): void => {
      const data = z.record(z.string(), z.unknown()).parse(frame['data'])
      expect(parseSignal(text), name).toStrictEqual({
        ok: true,
        signal: {
          kind: 'actionSuccess',
          action: data['action'],
          message: data['message'],
          reply: data['reply'],
          requestId: data['requestId'],
          envelope: { ...frame, type: 'action_success', outcome: 'success' },
        },
      })
    }

    await readWireContract('frame/action_success.json').prove({
      plain: accept,
      'with-message': accept,
      'with-reply': accept,
    })
  })

  it('reads the action error frames of its wire contract sample', async () => {
    const accept = ({ frame, text, name }: WireContractCase): void => {
      const data = z.record(z.string(), z.unknown()).parse(frame['data'])
      expect(parseSignal(text), name).toStrictEqual({
        ok: true,
        signal: {
          kind: 'actionError',
          action: data['action'],
          reason: data['reason'],
          errorCode: data['errorCode'],
          errorType: data['errorType'],
          errorDetail: data['errorDetail'],
          requestId: data['requestId'],
          envelope: { ...frame, type: 'action_error', outcome: 'fail' },
        },
      })
    }

    await readWireContract('frame/action_error.json').prove({
      tracked: accept,
      untracked: accept,
      'rate-limited': accept,
      'admin-detail': accept,
    })
  })

  it('parses an action_error frame as a framework signal without registration', () => {
    const result = parseSignal(
      '{"type":"action_error","data":{"action":"message","reason":"Message rate limit is active"},"outcome":"fail"}',
    )
    expect(result.ok).toBe(true)
    if (result.ok) {
      expect(result.signal).toMatchObject({
        kind: 'actionError',
        action: 'message',
        reason: 'Message rate limit is active',
      })
      expect(result.signal.envelope.outcome).toBe('fail')
      if (result.signal.kind === 'actionError') {
        expect(result.signal.errorCode).toBeUndefined()
      }
    }
  })

  it('surfaces the machine-readable errorCode on an action_error frame', () => {
    const result = parseSignal(
      '{"type":"action_error","data":{"action":"message","reason":"Authentication required","errorCode":"unauthorized"},"outcome":"fail"}',
    )
    expect(result.ok).toBe(true)
    if (result.ok && result.signal.kind === 'actionError') {
      expect(result.signal.errorCode).toBe('unauthorized')
    }
  })

  it('rejects an action_error frame missing its reason', () => {
    const result = parseSignal(
      '{"type":"action_error","data":{"action":"message"}}',
    )
    expect(result.ok).toBe(false)
    if (!result.ok) {
      expect(result.failure).toMatchObject({
        kind: 'invalid-signal-data',
        type: 'action_error',
      })
    }
  })

  it('parses an action_success frame and surfaces the correlating requestId', () => {
    const result = parseSignal(
      '{"type":"action_success","data":{"action":"moderator_piece_update"},"outcome":"success","requestId":"req-9"}',
    )
    expect(result.ok).toBe(true)
    if (result.ok) {
      expect(result.signal).toMatchObject({
        kind: 'actionSuccess',
        action: 'moderator_piece_update',
        message: undefined,
        requestId: 'req-9',
      })
      expect(result.signal.envelope.outcome).toBe('success')
    }
  })

  it('surfaces the backend success message on an action_success frame', () => {
    const result = parseSignal(
      '{"type":"action_success","data":{"action":"moderator_piece_update","message":"Piece approved."},"outcome":"success","requestId":"req-9"}',
    )
    expect(result.ok).toBe(true)
    if (result.ok) {
      expect(result.signal).toMatchObject({
        kind: 'actionSuccess',
        action: 'moderator_piece_update',
        message: 'Piece approved.',
      })
    }
  })

  it('echoes the requestId on an action_error reply', () => {
    const result = parseSignal(
      '{"type":"action_error","data":{"action":"message","reason":"boom"},"outcome":"fail","requestId":"req-4"}',
    )
    expect(result.ok).toBe(true)
    if (result.ok && result.signal.kind === 'actionError') {
      expect(result.signal.requestId).toBe('req-4')
    }
  })

  it('parses a table_window frame as a framework signal', () => {
    const result = parseSignal(
      '{"type":"table_window","data":{"page":"hilos_settings","tableKey":"settings","rows":[{"rowKey":"theme","slots":{"settings":{"key":"theme"}}}],"totalCount":12,"totalExact":true,"limit":10,"firstAnchor":{"key":"theme"},"lastAnchor":{"key":"theme"}}}',
    )
    expect(result.ok).toBe(true)
    if (result.ok && result.signal.kind === 'tableWindow') {
      expect(result.signal.data).toMatchObject({
        page: 'hilos_settings',
        tableKey: 'settings',
        totalCount: 12,
        totalExact: true,
        limit: 10,
        firstAnchor: { key: 'theme' },
        lastAnchor: { key: 'theme' },
      })
      expect(result.signal.data.rows[0]).toEqual({
        rowKey: 'theme',
        slots: { settings: { key: 'theme' } },
      })
    }
  })

  it('rejects a table_window frame missing its metadata', () => {
    const result = parseSignal(
      '{"type":"table_window","data":{"tableKey":"settings","rows":[]}}',
    )
    expect(result.ok).toBe(false)
    if (!result.ok) {
      expect(result.failure).toMatchObject({
        kind: 'invalid-signal-data',
        type: 'table_window',
      })
    }
  })

  it('parses a table_window_refused frame as a framework signal', () => {
    const result = parseSignal(
      '{"type":"table_window_refused","data":{"page":"hilos_settings","tableKey":"settings","errorCode":"internal_error"}}',
    )
    expect(result.ok).toBe(true)
    if (result.ok && result.signal.kind === 'tableWindowRefused') {
      expect(result.signal.data).toEqual({
        page: 'hilos_settings',
        tableKey: 'settings',
        errorCode: 'internal_error',
      })
    }
  })

  it('rejects a table_window_refused frame without errorCode', () => {
    const result = parseSignal(
      '{"type":"table_window_refused","data":{"page":"hilos_settings","tableKey":"settings"}}',
    )
    expect(result.ok).toBe(false)
    if (!result.ok) {
      expect(result.failure).toMatchObject({
        kind: 'invalid-signal-data',
        type: 'table_window_refused',
      })
    }
  })

  it('parses a table_viewport_frozen frame as a framework signal', () => {
    const result = parseSignal(
      '{"type":"table_viewport_frozen","data":{"page":"hilos_settings","tableKey":"settings","since":1790000000123}}',
    )
    expect(result.ok).toBe(true)
    if (result.ok && result.signal.kind === 'tableViewportFrozen') {
      expect(result.signal.data).toEqual({
        page: 'hilos_settings',
        tableKey: 'settings',
        since: 1790000000123,
      })
    }
  })

  it('rejects a table_viewport_frozen frame whose since is not an integer', () => {
    const result = parseSignal(
      '{"type":"table_viewport_frozen","data":{"page":"hilos_settings","tableKey":"settings","since":"1790000000123"}}',
    )
    expect(result.ok).toBe(false)
    if (!result.ok) {
      expect(result.failure).toMatchObject({
        kind: 'invalid-signal-data',
        type: 'table_viewport_frozen',
      })
    }
  })

  it('parses a table_viewport_delta row_updated frame', () => {
    const result = parseSignal(
      '{"type":"table_viewport_delta","data":{"page":"hilos_settings","tableKey":"settings","kind":"row_updated","rowKey":"theme","row":{"rowKey":"theme","slots":{"settings":{"key":"theme"}}}}}',
    )
    expect(result.ok).toBe(true)
    if (result.ok && result.signal.kind === 'tableViewportDelta') {
      expect(result.signal.data.kind).toBe('row_updated')
      expect(result.signal.data.rowKey).toBe('theme')
      expect(result.signal.data.row).toEqual({
        rowKey: 'theme',
        slots: { settings: { key: 'theme' } },
      })
    }
  })

  it('parses a table_viewport_count frame', () => {
    const result = parseSignal(
      '{"type":"table_viewport_count","data":{"page":"p","tableKey":"t","totalCount":3,"totalExact":true,"pageCount":1}}',
    )
    expect(result.ok).toBe(true)
    if (result.ok && result.signal.kind === 'tableViewportCount') {
      expect(result.signal.data).toMatchObject({
        totalCount: 3,
        totalExact: true,
        pageCount: 1,
      })
    }
  })

  it.each([true, false, undefined])(
    'parses the optional window edge %s',
    (hasRowsAfter) => {
      const result = parseSignal(
        JSON.stringify({
          type: 'table_viewport_count',
          data: {
            page: 'p',
            tableKey: 't',
            totalCount: 3,
            totalExact: true,
            hasRowsAfter,
          },
        }),
      )
      expect(result.ok).toBe(true)
      if (result.ok && result.signal.kind === 'tableViewportCount') {
        expect(result.signal.data.hasRowsAfter).toBe(hasRowsAfter)
      }
    },
  )

  it('rejects a count whose word on the edge is not a boolean', () => {
    const result = parseSignal(
      '{"type":"table_viewport_count","data":{"page":"p","tableKey":"t","totalCount":3,"totalExact":true,"hasRowsAfter":"false"}}',
    )
    expect(result.ok).toBe(false)
  })

  it('parses a table_facet_counts frame', () => {
    const result = parseSignal(
      '{"type":"table_facet_counts","data":{"page":"p","tableKey":"t","facets":{"channel":{"any":{"count":500,"exact":false},"options":{"email":{"count":412,"exact":true},"sms":{"count":0,"exact":true}}}}}}',
    )
    expect(result.ok).toBe(true)
    if (result.ok && result.signal.kind === 'tableFacetCounts') {
      expect(result.signal.data.facets.channel).toEqual({
        any: { count: 500, exact: false },
        options: {
          email: { count: 412, exact: true },
          sms: { count: 0, exact: true },
        },
      })
    }
  })

  it('refuses a table_facet_counts frame whose count is not a whole number', () => {
    const result = parseSignal(
      '{"type":"table_facet_counts","data":{"page":"p","tableKey":"t","facets":{"channel":{"any":{"count":"many","exact":false},"options":{}}}}}',
    )
    expect(result.ok).toBe(false)
    if (!result.ok) {
      expect(result.failure.kind).toBe('invalid-signal-data')
    }
  })

  it('parses a table_viewport_append frame', () => {
    const result = parseSignal(
      '{"type":"table_viewport_append","data":{"page":"p","tableKey":"t","row":{"rowKey":"x","slots":{}},"totalCount":4,"totalExact":true,"pageCount":1,"firstAnchor":{"key":"a"},"lastAnchor":{"key":"x"}}}',
    )
    expect(result.ok).toBe(true)
    if (result.ok && result.signal.kind === 'tableViewportAppend') {
      expect(result.signal.data).toMatchObject({
        row: { rowKey: 'x', slots: {} },
        totalCount: 4,
        totalExact: true,
        pageCount: 1,
        firstAnchor: { key: 'a' },
        lastAnchor: { key: 'x' },
      })
    }
  })

  it('parses a table_viewport_own_create frame', () => {
    const result = parseSignal(
      '{"type":"table_viewport_own_create","data":{"page":"p","tableKey":"t","row":{"rowKey":"x","slots":{}},"position":2,"totalCount":4,"totalExact":true,"pageCount":1,"firstAnchor":{"key":"a"},"lastAnchor":{"key":"x"},"requestId":"req-1"}}',
    )
    expect(result.ok).toBe(true)
    if (result.ok && result.signal.kind === 'tableViewportOwnCreate') {
      expect(result.signal.data).toMatchObject({
        row: { rowKey: 'x', slots: {} },
        position: 2,
        totalCount: 4,
        totalExact: true,
        pageCount: 1,
        firstAnchor: { key: 'a' },
        lastAnchor: { key: 'x' },
        requestId: 'req-1',
      })
    }
  })

  it('parses a table_viewport_own_create frame whose write was not tracked', () => {
    const result = parseSignal(
      '{"type":"table_viewport_own_create","data":{"page":"p","tableKey":"t","row":{"rowKey":"x","slots":{}},"position":0,"totalCount":1,"totalExact":true,"pageCount":1,"firstAnchor":null,"lastAnchor":null,"requestId":null}}',
    )
    expect(result.ok).toBe(true)
    if (result.ok && result.signal.kind === 'tableViewportOwnCreate') {
      expect(result.signal.data.requestId).toBeNull()
      expect(result.signal.data.firstAnchor).toBeNull()
      expect(result.signal.data.lastAnchor).toBeNull()
    }
  })

  it('parses an append frame with null boundaries', () => {
    const result = parseSignal(
      '{"type":"table_viewport_append","data":{"page":"p","tableKey":"t","row":{"rowKey":"x","slots":{}},"totalCount":1,"totalExact":true,"firstAnchor":null,"lastAnchor":null}}',
    )
    expect(result.ok).toBe(true)
    if (result.ok && result.signal.kind === 'tableViewportAppend') {
      expect(result.signal.data.firstAnchor).toBeNull()
      expect(result.signal.data.lastAnchor).toBeNull()
    }
  })

  it.each(['table_viewport_append', 'table_viewport_own_create'])(
    'rejects a %s frame without boundary keys',
    (type) => {
      const data = {
        page: 'p',
        tableKey: 't',
        row: { rowKey: 'x', slots: {} },
        totalCount: 1,
        totalExact: true,
        ...(type === 'table_viewport_own_create' ? { position: 0 } : {}),
      }
      const result = parseSignal(JSON.stringify({ type, data }))
      expect(result.ok).toBe(false)
      if (!result.ok) {
        expect(result.failure.kind).toBe('invalid-signal-data')
      }
    },
  )

  it('parses a table_viewport_announce frame', () => {
    const result = parseSignal(
      '{"type":"table_viewport_announce","data":{"page":"p","tableKey":"t","rowKey":"x","placement":"above","totalCount":4,"totalExact":true,"pageCount":1}}',
    )
    expect(result.ok).toBe(true)
    if (result.ok && result.signal.kind === 'tableViewportAnnounce') {
      expect(result.signal.data).toMatchObject({
        rowKey: 'x',
        placement: 'above',
        totalCount: 4,
        totalExact: true,
        pageCount: 1,
      })
    }
  })

  it('parses a table_viewport_unannounce frame', () => {
    const result = parseSignal(
      '{"type":"table_viewport_unannounce","data":{"page":"p","tableKey":"t","rowKey":"x"}}',
    )
    expect(result.ok).toBe(true)
    if (result.ok) {
      expect(result.signal.kind).toBe('tableViewportUnannounce')
      expect('data' in result.signal && result.signal.data).toEqual({
        page: 'p',
        tableKey: 't',
        rowKey: 'x',
      })
    }
  })

  it('rejects a table_viewport_unannounce frame without the row key', () => {
    const result = parseSignal(
      '{"type":"table_viewport_unannounce","data":{"page":"p","tableKey":"t"}}',
    )
    expect(result.ok).toBe(false)
    if (!result.ok) {
      expect(result.failure.kind).toBe('invalid-signal-data')
    }
  })

  it('rejects a table_viewport_announce frame naming a place the window can show', () => {
    const result = parseSignal(
      '{"type":"table_viewport_announce","data":{"page":"p","tableKey":"t","rowKey":"x","placement":"tail","totalCount":4,"totalExact":true,"pageCount":1}}',
    )
    expect(result.ok).toBe(false)
    if (!result.ok) {
      expect(result.failure.kind).toBe('invalid-signal-data')
    }
  })

  it('parses a table_progress frame', () => {
    const result = parseSignal(
      '{"type":"table_progress","data":{"page":"p","tableKey":"t","scope":"row","progressKey":"backup-17","rowKey":"x","current":3,"total":11,"detail":{"caption":"packing"}}}',
    )
    expect(result.ok).toBe(true)
    if (result.ok && result.signal.kind === 'tableProgress') {
      expect(result.signal.data).toMatchObject({
        scope: 'row',
        progressKey: 'backup-17',
        rowKey: 'x',
        current: 3,
        total: 11,
        detail: { caption: 'packing' },
      })
      expect(result.signal.data.ended).toBeUndefined()
    }
  })

  it('parses a table_progress frame with no estimate and no detail', () => {
    const result = parseSignal(
      '{"type":"table_progress","data":{"page":"p","tableKey":"t","scope":"bulk","progressKey":"delete-40","current":12}}',
    )
    expect(result.ok).toBe(true)
    if (result.ok && result.signal.kind === 'tableProgress') {
      expect(result.signal.data.total).toBeUndefined()
      expect(result.signal.data.detail).toBeUndefined()
    }
  })

  it('rejects a table_progress frame naming a place no bar stands in', () => {
    const result = parseSignal(
      '{"type":"table_progress","data":{"page":"p","tableKey":"t","scope":"footer","progressKey":"backup-17","current":3}}',
    )
    expect(result.ok).toBe(false)
    if (!result.ok) {
      expect(result.failure).toMatchObject({
        kind: 'invalid-signal-data',
        type: 'table_progress',
      })
    }
  })

  it('parses a table_viewport_count frame that carries no page count', () => {
    const result = parseSignal(
      '{"type":"table_viewport_count","data":{"page":"p","tableKey":"t","totalCount":500,"totalExact":false}}',
    )
    expect(result.ok).toBe(true)
    if (result.ok && result.signal.kind === 'tableViewportCount') {
      expect(result.signal.data.totalCount).toBe(500)
      expect(result.signal.data.totalExact).toBe(false)
      expect(result.signal.data.pageCount).toBeUndefined()
    }
  })

  it('rejects a table_window frame with no word on its count', () => {
    const result = parseSignal(
      '{"type":"table_window","data":{"page":"p","tableKey":"t","rows":[],"totalCount":12,"limit":10,"firstAnchor":null,"lastAnchor":null}}',
    )
    expect(result.ok).toBe(false)
    if (!result.ok) {
      expect(result.failure).toMatchObject({
        kind: 'invalid-signal-data',
        type: 'table_window',
      })
    }
  })

  it('rejects a table_viewport_own_create frame missing its position', () => {
    const result = parseSignal(
      '{"type":"table_viewport_own_create","data":{"page":"p","tableKey":"t","row":{"rowKey":"x","slots":{}},"totalCount":4,"totalExact":true,"pageCount":1}}',
    )
    expect(result.ok).toBe(false)
    if (!result.ok) {
      expect(result.failure).toMatchObject({
        kind: 'invalid-signal-data',
        type: 'table_viewport_own_create',
      })
    }
  })
})
