import { describe, expect, it } from 'vitest'
import { z } from 'zod'
import {
  SIGNAL_TYPE_GROUP_RESPONSE,
  SIGNAL_TYPE_GROUP_SUBSCRIPTION_ERROR,
} from '../../src/protocol/constants.js'
import { GROUP_SIGNAL_SCHEMAS } from '../../src/protocol/groupError.js'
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
              hasRowsBefore: false,
              hasRowsAfter: false,
              sort: [],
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

  it('reads the group response frames of its wire contract sample', async () => {
    await readWireContract('frame/group_response.json').prove({
      'with-payload': (contractCase) => {
        expect(
          parseSignal(contractCase.text, GROUP_SIGNAL_SCHEMAS),
        ).toStrictEqual({
          ok: true,
          signal: {
            kind: 'project',
            type: SIGNAL_TYPE_GROUP_RESPONSE,
            data: { group: 'member_group:42', payload: { count: 3 } },
            envelope: contractCase.frame,
          },
        })
      },
      'without-payload': (contractCase) => {
        expect(
          parseSignal(contractCase.text, GROUP_SIGNAL_SCHEMAS),
        ).toStrictEqual({
          ok: true,
          signal: {
            kind: 'project',
            type: SIGNAL_TYPE_GROUP_RESPONSE,
            data: { group: 'admitting_group' },
            envelope: contractCase.frame,
          },
        })
      },
      'strings-layout': (contractCase) => {
        expect(
          parseSignal(contractCase.text, GROUP_SIGNAL_SCHEMAS),
        ).toStrictEqual({
          ok: true,
          signal: {
            kind: 'project',
            type: SIGNAL_TYPE_GROUP_RESPONSE,
            data: {
              group: 'hilos_strings:layout',
              payload: {
                strings: [
                  {
                    key: 'menu_logout',
                    tag: 'ru',
                    params: [],
                    number: null,
                    text: 'Выйти',
                  },
                ],
              },
            },
            envelope: contractCase.frame,
          },
        })
      },
      'strings-refresh': (contractCase) => {
        expect(
          parseSignal(contractCase.text, GROUP_SIGNAL_SCHEMAS),
        ).toStrictEqual({
          ok: true,
          signal: {
            kind: 'project',
            type: SIGNAL_TYPE_GROUP_RESPONSE,
            data: {
              group: 'hilos_strings:layout',
              translationRevision: 2,
              payload: {
                strings: [
                  {
                    key: 'menu_logout',
                    tag: 'ru',
                    params: [],
                    number: null,
                    text: 'Выйти',
                  },
                ],
              },
            },
            envelope: contractCase.frame,
          },
        })
      },
      'strings-cleared': (contractCase) => {
        expect(
          parseSignal(contractCase.text, GROUP_SIGNAL_SCHEMAS),
        ).toStrictEqual({
          ok: true,
          signal: {
            kind: 'project',
            type: SIGNAL_TYPE_GROUP_RESPONSE,
            data: {
              group: 'hilos_strings:layout',
              translationRevision: 3,
              payload: { strings: [] },
            },
            envelope: contractCase.frame,
          },
        })
      },
      'languages-refresh': (contractCase) => {
        expect(
          parseSignal(contractCase.text, GROUP_SIGNAL_SCHEMAS),
        ).toStrictEqual({
          ok: true,
          signal: {
            kind: 'project',
            type: SIGNAL_TYPE_GROUP_RESPONSE,
            data: {
              group: 'hilos_languages',
              translationRevision: 2,
              payload: {
                languages: [
                  {
                    id: 1,
                    code: 'en',
                    nativeName: 'English',
                    locales: [
                      {
                        id: 2,
                        code: 'en',
                        countryCode: null,
                        countryName: null,
                      },
                      {
                        id: 3,
                        code: 'en-GB',
                        countryCode: 'gb',
                        countryName: 'Великобритания',
                      },
                    ],
                  },
                ],
              },
            },
            envelope: contractCase.frame,
          },
        })
      },
    })
  })

  it('reads the group subscription error frame of its wire contract sample', async () => {
    await readWireContract('frame/subscription_group_error.json').prove({
      forbidden: (contractCase) => {
        expect(
          parseSignal(contractCase.text, GROUP_SIGNAL_SCHEMAS),
        ).toStrictEqual({
          ok: true,
          signal: {
            kind: 'project',
            type: SIGNAL_TYPE_GROUP_SUBSCRIPTION_ERROR,
            data: {
              group: 'topology_group',
              httpCode: 403,
              errorCode: 'group_forbidden',
              message: 'Group declares no admission',
            },
            envelope: contractCase.frame,
          },
        })
      },
      'strings-refresh-failed': (contractCase) => {
        expect(
          parseSignal(contractCase.text, GROUP_SIGNAL_SCHEMAS),
        ).toStrictEqual({
          ok: true,
          signal: {
            kind: 'project',
            type: SIGNAL_TYPE_GROUP_SUBSCRIPTION_ERROR,
            data: {
              group: 'hilos_strings:layout',
              translationRevision: 2,
              httpCode: 500,
              errorCode: 'internal_error',
              message: 'Internal error during group subscription',
            },
            envelope: contractCase.frame,
          },
        })
      },
    })
  })

  it('rejects invalid decision numbers on both group answers', () => {
    for (const type of [
      SIGNAL_TYPE_GROUP_RESPONSE,
      SIGNAL_TYPE_GROUP_SUBSCRIPTION_ERROR,
    ]) {
      for (const translationRevision of [null, 0, 1.5, 2 ** 53, '2']) {
        const data = {
          group: 'hilos_strings:layout',
          translationRevision,
          ...(type === SIGNAL_TYPE_GROUP_SUBSCRIPTION_ERROR
            ? { httpCode: 500, errorCode: 'internal_error', message: 'Error' }
            : { payload: { strings: [] } }),
        }
        expect(
          parseSignal(JSON.stringify({ type, data }), GROUP_SIGNAL_SCHEMAS),
        ).toMatchObject({
          ok: false,
          failure: { kind: 'invalid-signal-data', type },
        })
      }
    }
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
        analyticsEnabled: false,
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
          analyticsEnabled: data.analyticsEnabled,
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

  it('keeps the welcome when its analytics flag has the wrong type', () => {
    for (const analyticsEnabled of ['true', 1, null]) {
      expect(
        parseSignalValue({
          type: 'handshake',
          data: {
            build: 'dev',
            projectTimeZone: 'Europe/Kyiv',
            analyticsEnabled,
          },
        }),
      ).toMatchObject({
        ok: true,
        signal: {
          kind: 'handshake',
          build: 'dev',
          projectTimeZone: 'Europe/Kyiv',
          analyticsEnabled: false,
        },
      })
    }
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

  it('reads the requested and recovered table_window wire contract frames', async () => {
    const window = {
      page: 'table_freeze_page',
      tableKey: 'tableFreezeTable',
      rows: [
        {
          rowKey: 'a',
          slots: { tableFreezeRows: { key: 'a', label: 'Alpha' } },
        },
        {
          rowKey: 'b',
          slots: { tableFreezeRows: { key: 'b', label: 'Beta' } },
        },
      ],
      totalCount: 2,
      totalExact: true,
      limit: 10,
      hasRowsBefore: false,
      hasRowsAfter: false,
      sort: [],
      firstAnchor: { key: 'a' },
      lastAnchor: { key: 'b' },
      rowsBefore: 0,
    }

    await readWireContract('frame/table_window.json').prove({
      requested: (contractCase) => {
        expect(parseSignal(contractCase.text)).toStrictEqual({
          ok: true,
          signal: {
            kind: 'tableWindow',
            data: { ...window, requestId: 'before-freeze' },
            envelope: contractCase.frame,
          },
        })
      },
      recovered: (contractCase) => {
        expect(parseSignal(contractCase.text)).toStrictEqual({
          ok: true,
          signal: {
            kind: 'tableWindow',
            data: window,
            envelope: contractCase.frame,
          },
        })
      },
    })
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

  it.each(['hasRowsBefore', 'hasRowsAfter', 'sort'] as const)(
    'requires %s on a table_window frame',
    (missingField) => {
      const data: Record<string, unknown> = {
        page: 'p',
        tableKey: 'settings',
        rows: [],
        totalCount: 12,
        totalExact: true,
        limit: 10,
        hasRowsBefore: false,
        hasRowsAfter: true,
        sort: [],
        firstAnchor: null,
        lastAnchor: null,
      }
      delete data[missingField]

      const result = parseSignal(JSON.stringify({ type: 'table_window', data }))

      expect(result).toMatchObject({
        ok: false,
        failure: { kind: 'invalid-signal-data', type: 'table_window' },
      })
    },
  )

  it('reads the table_window_refused wire contract frame', async () => {
    await readWireContract('frame/table_window_refused.json').prove({
      'table-not-served': (contractCase) => {
        expect(parseSignal(contractCase.text)).toStrictEqual({
          ok: true,
          signal: {
            kind: 'tableWindowRefused',
            data: {
              page: 'table_window_unit_page',
              tableKey: 'no_such_table',
              errorCode: 'table_not_served',
              requestId: 'window-refused',
            },
            envelope: contractCase.frame,
          },
        })
      },
    })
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

  it('reads the table_viewport_frozen wire contract frame', async () => {
    await readWireContract('frame/table_viewport_frozen.json').prove({
      'change-cannot-be-built': (contractCase) => {
        expect(parseSignal(contractCase.text)).toStrictEqual({
          ok: true,
          signal: {
            kind: 'tableViewportFrozen',
            data: {
              page: 'table_freeze_page',
              tableKey: 'tableFreezeTable',
              since: 1790000000123,
            },
            envelope: contractCase.frame,
          },
        })
      },
    })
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

  it('reads the table_viewport_delta wire contract frames', async () => {
    const address = {
      page: 'viewport_delta_page',
      tableKey: 'viewportDeltaTable',
    }

    await readWireContract('frame/table_viewport_delta.json').prove({
      'row-updated': (contractCase) => {
        expect(parseSignal(contractCase.text)).toStrictEqual({
          ok: true,
          signal: {
            kind: 'tableViewportDelta',
            data: {
              ...address,
              kind: 'row_updated',
              rowKey: 'alpha',
              row: {
                rowKey: 'alpha',
                slots: { viewportDeltaRows: { key: 'alpha', label: 'Alpha' } },
              },
            },
            envelope: contractCase.frame,
          },
        })
      },
      'row-moved': (contractCase) => {
        expect(parseSignal(contractCase.text)).toStrictEqual({
          ok: true,
          signal: {
            kind: 'tableViewportDelta',
            data: {
              ...address,
              kind: 'row_moved',
              rowKey: 'mike',
              row: {
                rowKey: 'mike',
                slots: { viewportDeltaRows: { key: 'mike', label: 'Tango' } },
              },
              position: 2,
            },
            envelope: contractCase.frame,
          },
        })
      },
      'row-removed': (contractCase) => {
        expect(parseSignal(contractCase.text)).toStrictEqual({
          ok: true,
          signal: {
            kind: 'tableViewportDelta',
            data: {
              ...address,
              kind: 'row_removed',
              rowKey: 'alpha',
              reason: 'deleted',
            },
            envelope: contractCase.frame,
          },
        })
      },
    })
  })

  it('reads the table_viewport_count wire contract frames', async () => {
    const address = { page: 'viewport_count_page', tableKey: 'countingTable' }

    await readWireContract('frame/table_viewport_count.json').prove({
      'exact-recount': (contractCase) => {
        expect(parseSignal(contractCase.text)).toStrictEqual({
          ok: true,
          signal: {
            kind: 'tableViewportCount',
            data: {
              ...address,
              totalCount: 41,
              totalExact: true,
              pageCount: 5,
              hasRowsAfter: true,
            },
            envelope: contractCase.frame,
          },
        })
      },
      'past-ceiling': (contractCase) => {
        expect(parseSignal(contractCase.text)).toStrictEqual({
          ok: true,
          signal: {
            kind: 'tableViewportCount',
            data: { ...address, totalCount: 500, totalExact: false },
            envelope: contractCase.frame,
          },
        })
      },
    })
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

  it('reads the table_facet_counts wire contract frame', async () => {
    await readWireContract('frame/table_facet_counts.json').prove({
      'label-counts': (contractCase) => {
        expect(parseSignal(contractCase.text)).toStrictEqual({
          ok: true,
          signal: {
            kind: 'tableFacetCounts',
            data: {
              page: 'table_window_unit_page',
              tableKey: 'windowUnitTable',
              facets: {
                label: {
                  any: { count: 3, exact: true },
                  options: {
                    Alpha: { count: 1, exact: true },
                    Beta: { count: 2, exact: true },
                    Gamma: { count: 0, exact: true },
                  },
                },
              },
            },
            envelope: contractCase.frame,
          },
        })
      },
    })
  })

  it('accepts inexact facet counts alongside exact option counts', () => {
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

  it('reads the table_viewport_append wire contract frame', async () => {
    await readWireContract('frame/table_viewport_append.json').prove({
      'last-page-tail': (contractCase) => {
        expect(parseSignal(contractCase.text)).toStrictEqual({
          ok: true,
          signal: {
            kind: 'tableViewportAppend',
            data: {
              page: 'viewport_delta_page',
              tableKey: 'viewportDeltaTable',
              row: {
                rowKey: 'beta',
                slots: { viewportDeltaRows: { key: 'beta', label: 'Beta' } },
              },
              totalCount: 2,
              totalExact: true,
              pageCount: 1,
              firstAnchor: { key: 'alpha' },
              lastAnchor: { key: 'beta' },
            },
            envelope: contractCase.frame,
          },
        })
      },
    })
  })

  it('reads the table_viewport_own_create wire contract frames', async () => {
    const ownCreate = {
      page: 'viewport_delta_page',
      tableKey: 'viewportDeltaTable',
      row: {
        rowKey: 'beta',
        slots: { viewportDeltaRows: { key: 'beta', label: 'Beta' } },
      },
      position: 1,
      totalExact: true,
      pageCount: 1,
    }

    await readWireContract('frame/table_viewport_own_create.json').prove({
      'tracked-action': (contractCase) => {
        expect(parseSignal(contractCase.text)).toStrictEqual({
          ok: true,
          signal: {
            kind: 'tableViewportOwnCreate',
            data: {
              ...ownCreate,
              totalCount: 3,
              firstAnchor: { key: 'alpha' },
              lastAnchor: { key: 'gamma' },
              requestId: 'req-1',
            },
            envelope: contractCase.frame,
          },
        })
      },
      'untracked-write': (contractCase) => {
        expect(parseSignal(contractCase.text)).toStrictEqual({
          ok: true,
          signal: {
            kind: 'tableViewportOwnCreate',
            data: {
              ...ownCreate,
              totalCount: 2,
              firstAnchor: { key: 'alpha' },
              lastAnchor: { key: 'beta' },
              requestId: null,
            },
            envelope: contractCase.frame,
          },
        })
      },
    })
  })

  it('parses an own-create frame with null boundaries', () => {
    const result = parseSignal(
      '{"type":"table_viewport_own_create","data":{"page":"p","tableKey":"t","row":{"rowKey":"x","slots":{}},"position":0,"totalCount":1,"totalExact":true,"pageCount":1,"firstAnchor":null,"lastAnchor":null,"requestId":null}}',
    )
    if (!result.ok || result.signal.kind !== 'tableViewportOwnCreate') {
      throw new Error('Expected a tableViewportOwnCreate signal')
    }
    expect(result.signal.data.row).toStrictEqual({ rowKey: 'x', slots: {} })
    expect(result.signal.data.requestId).toBeNull()
    expect(result.signal.data.firstAnchor).toBeNull()
    expect(result.signal.data.lastAnchor).toBeNull()
  })

  it('parses an append frame with null boundaries', () => {
    const result = parseSignal(
      '{"type":"table_viewport_append","data":{"page":"p","tableKey":"t","row":{"rowKey":"x","slots":{}},"totalCount":1,"totalExact":true,"firstAnchor":null,"lastAnchor":null}}',
    )
    if (!result.ok || result.signal.kind !== 'tableViewportAppend') {
      throw new Error('Expected a tableViewportAppend signal')
    }
    expect(result.signal.data.row).toStrictEqual({ rowKey: 'x', slots: {} })
    expect(result.signal.data.firstAnchor).toBeNull()
    expect(result.signal.data.lastAnchor).toBeNull()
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

  it('reads the table_viewport_announce wire contract frame', async () => {
    await readWireContract('frame/table_viewport_announce.json').prove({
      'above-window': (contractCase) => {
        expect(parseSignal(contractCase.text)).toStrictEqual({
          ok: true,
          signal: {
            kind: 'tableViewportAnnounce',
            data: {
              page: 'viewport_delta_page',
              tableKey: 'viewportDeltaTable',
              rowKey: 'zeta',
              placement: 'above',
              totalCount: 3,
              totalExact: true,
              pageCount: 1,
            },
            envelope: contractCase.frame,
          },
        })
      },
    })
  })

  it('reads the table_viewport_unannounce wire contract frame', async () => {
    await readWireContract('frame/table_viewport_unannounce.json').prove({
      'deleted-outside-window': (contractCase) => {
        expect(parseSignal(contractCase.text)).toStrictEqual({
          ok: true,
          signal: {
            kind: 'tableViewportUnannounce',
            data: {
              page: 'viewport_delta_page',
              tableKey: 'viewportDeltaTable',
              rowKey: 'beta',
            },
            envelope: contractCase.frame,
          },
        })
      },
    })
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

  it('reads the table_progress wire contract frames', async () => {
    await readWireContract('frame/table_progress.json').prove({
      'first-row-judged': (contractCase) => {
        expect(parseSignal(contractCase.text)).toStrictEqual({
          ok: true,
          signal: {
            kind: 'tableProgress',
            data: {
              page: 'bulk_integration',
              tableKey: 'bulkIntegrationTable',
              scope: 'bulk',
              progressKey: 'bulkIntegrationTable:1',
              current: 1,
              total: 4,
            },
            envelope: contractCase.frame,
          },
        })
      },
      'run-ended': (contractCase) => {
        expect(parseSignal(contractCase.text)).toStrictEqual({
          ok: true,
          signal: {
            kind: 'tableProgress',
            data: {
              page: 'bulk_integration',
              tableKey: 'bulkIntegrationTable',
              scope: 'bulk',
              progressKey: 'bulkIntegrationTable:1',
              current: 4,
              total: 4,
              ended: true,
            },
            envelope: contractCase.frame,
          },
        })
      },
    })
  })

  it('reads the table_bulk_report wire contract frame', async () => {
    await readWireContract('frame/table_bulk_report.json').prove({
      'row-gone': (contractCase) => {
        expect(parseSignal(contractCase.text)).toStrictEqual({
          ok: true,
          signal: {
            kind: 'tableBulkReport',
            data: {
              page: 'bulk_integration',
              tableKey: 'bulkIntegrationTable',
              progressKey: 'bulkIntegrationTable:1',
              touched: 3,
              untouched: [
                {
                  rowKey: '3',
                  reason: 'The row was gone by the time its turn came',
                },
              ],
            },
            envelope: contractCase.frame,
          },
        })
      },
    })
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

  it('rejects a table_window frame with no word on its count', () => {
    const result = parseSignal(
      '{"type":"table_window","data":{"page":"p","tableKey":"t","rows":[],"totalCount":12,"limit":10,"hasRowsBefore":true,"hasRowsAfter":false,"sort":[],"firstAnchor":null,"lastAnchor":null}}',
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
