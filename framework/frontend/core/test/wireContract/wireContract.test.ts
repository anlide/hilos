// The browser reader of wire contract samples, held to the same list of cases
// as its PHP twin framework/tests/Unit/WireContractSampleTest.php: every
// refusal of the format, the closed set of proofs, the "sends exactly this"
// comparison with its `any` marks, and the frame text a receiving side is fed.
// Bad samples are written to a temporary home: the samples of the framework
// are hand-written, and the reader never writes one.
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { pathToFileURL } from 'node:url'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import {
  readWireContract,
  type WireContractCase,
  type WireJsonObject,
} from './wireContract.js'

/** A sample that passes the reader; the refusal cases depart from it in one place each. */
const HOLD =
  '{"cases": {"hold": {"from": "browser", "frame": ' +
  '{"type": "table_row_focus", "page": "hilos_settings", "tableKey": "settings", "rowKey": "site.title"}}}}'

/** A text case that passes the reader: the keepalive text the browser sends. */
const BEAT = '{"cases": {"keepalive": {"from": "browser", "text": "ping"}}}'

/** A binary case holding an upload ID and two content bytes. */
const CHUNK = { from: 'browser', hex: '02753100ff' }

/** A server case whose moment and token the sender mints anew on every run. */
const MADE =
  '{"cases": {"made": {"from": "server", "frame": ' +
  '{"type": "row_made", "data": {"createdAt": "2026-12-10T10:00:00Z", "token": "a1b2", "n": 1}}, ' +
  '"any": {"/data/createdAt": "time", "/data/token": "id"}}}}'

const browser = (frame: string): string =>
  `{"cases": {"hold": {"from": "browser", "frame": ${frame}}}}`
const server = (frame: string): string =>
  `{"cases": {"done": {"from": "server", "frame": ${frame}}}}`
const focus =
  '{"type": "table_row_focus", "rowKey": "site.title", "data": {"at": "2026-12-10", "list": [1]}}'
const withAny = (any: string): string =>
  `{"cases": {"hold": {"from": "browser", "frame": ${focus}, "any": ${any}}}}`
const marked = (text: string, any: string): string =>
  `${text.slice(0, -3)}, "any": ${any}}}}`
const focusFile = 'frame/table_row_focus.json'
const actionFile = 'action/settings_save.json'
const pageFile = 'page/hilos_settings.json'
const kebab = 'the case name is not kebab-case starting with a letter'
const side = 'from is not "browser" or "server"'
const type = 'frame has no non-empty string type'
const request =
  'a browser case of this file is not {"type": "action", "action": "settings_save"}'
const answer =
  'a server case of this file is not action_success or action_error with data.action "settings_save"'
const page =
  'the case is not a server page_response with data.page "hilos_settings"'
const beat = (contractCase: string): string =>
  `{"cases": {"keepalive": ${contractCase}}}`
const pingFile = 'frame/ping.json'
const notText = 'text is not a non-empty string'
const json = 'text is JSON — write it as frame'
const binaryFile = 'frame/frame_binary.json'
const chunkSample = (contractCase: WireJsonObject): string =>
  JSON.stringify({ cases: { 'file-chunk': contractCase } })

let home: string

beforeEach(() => {
  home = mkdtempSync(join(tmpdir(), 'hilos-wire-contract-'))
})

afterEach(() => {
  rmSync(home, { recursive: true, force: true })
})

/**
 * @param path Sample address
 * @param text Sample file text
 */
function sample(path: string, text: string): void {
  const file = join(home, path)
  mkdirSync(dirname(file), { recursive: true })
  writeFileSync(file, text)
}

/** @returns The temporary home as the URL the reader takes */
function homeUrl(): URL {
  return pathToFileURL(`${home}/`)
}

/**
 * @param path Address of a sample with one case
 * @param name Name of that case
 * @returns That case, handed over by its proof
 */
async function onlyCase(path: string, name: string): Promise<WireContractCase> {
  const cases: WireContractCase[] = []
  await readWireContract(path, homeUrl()).prove({
    [name]: (contractCase) => {
      cases.push(contractCase)
    },
  })

  return cases[0]
}

/**
 * @param act Read or comparison expected to fail
 * @returns Message of the failure
 */
function refusal(act: () => unknown): string {
  try {
    act()
  } catch (error) {
    return error instanceof Error ? error.message : String(error)
  }
  throw new Error('Expected the wire contract reader to refuse')
}

describe('readWireContract', () => {
  const badHex =
    'hex is not a non-empty string of lowercase hexadecimal byte pairs'
  const twoForms = 'the case has hex together with frame or text'
  const address = 'hex is only allowed in frame/frame_binary.json'
  const any = 'any on a binary case: bytes have no pointers'

  it.each([
    ['hex as a number', binaryFile, { hex: 275100 }, badHex],
    ['empty hex', binaryFile, { hex: '' }, badHex],
    ['unpaired hex digit', binaryFile, { hex: '02753100f' }, badHex],
    ['uppercase hex', binaryFile, { hex: '02753100FF' }, badHex],
    ['separated hex bytes', binaryFile, { hex: '02  75' }, badHex],
    [
      'hex with a trailing line break',
      binaryFile,
      { hex: '02753100ff\r\n' },
      badHex,
    ],
    ['prefixed hex', binaryFile, { hex: '0x02753100ff' }, badHex],
    [
      'hex with frame',
      binaryFile,
      { frame: { type: 'frame_binary' } },
      twoForms,
    ],
    ['hex with text', binaryFile, { text: null }, twoForms],
    ['hex under another frame name', 'frame/file_chunk.json', {}, address],
    ['hex under another kind', 'action/frame_binary.json', {}, address],
    [
      'hex from server',
      binaryFile,
      { from: 'server' },
      'hex is only allowed from browser',
    ],
    ['any on a binary case', binaryFile, { any: {} }, any],
    ['null any on a binary case', binaryFile, { any: null }, any],
  ] satisfies [string, string, WireJsonObject, string][])(
    'refuses a binary sample with %s, naming file and case',
    (_label, path, fields, reason) => {
      sample(path, chunkSample({ ...CHUNK, ...fields }))

      expect(refusal(() => readWireContract(path, homeUrl()))).toContain(
        `${join(home, path)}, case "file-chunk": ${reason}`,
      )
    },
  )

  it.each([
    ['file is not JSON', focusFile, '{"cases": ', null, 'the file is not JSON'],
    [
      'file is a JSON array',
      focusFile,
      '[]',
      null,
      'the file is not a JSON object',
    ],
    [
      'file key other than cases',
      focusFile,
      `${HOLD.slice(0, -1)}, "version": 1}`,
      null,
      'unknown file key "version"',
    ],
    [
      'cases absent',
      focusFile,
      '{}',
      null,
      'cases is not an object of named cases',
    ],
    [
      'cases is an array',
      focusFile,
      '{"cases": []}',
      null,
      'cases is not an object of named cases',
    ],
    ['cases empty', focusFile, '{"cases": {}}', null, 'cases is empty'],
    [
      'case name in capitals',
      focusFile,
      HOLD.replace('"hold"', '"Hold"'),
      'Hold',
      kebab,
    ],
    [
      'case name starts with a digit',
      focusFile,
      HOLD.replace('"hold"', '"1-hold"'),
      '1-hold',
      kebab,
    ],
    [
      'case name with an underscore',
      focusFile,
      HOLD.replace('"hold"', '"hold_on"'),
      'hold_on',
      kebab,
    ],
    [
      'case is not an object',
      focusFile,
      '{"cases": {"hold": []}}',
      'hold',
      'the case is not an object',
    ],
    [
      'unknown case key',
      focusFile,
      HOLD.replace('"from"', '"note": "why", "from"'),
      'hold',
      'unknown case key "note"',
    ],
    [
      'from is another side',
      focusFile,
      HOLD.replace('"browser"', '"client"'),
      'hold',
      side,
    ],
    [
      'from is absent',
      focusFile,
      HOLD.replace('"from": "browser", ', ''),
      'hold',
      side,
    ],
    [
      'frame is an array',
      focusFile,
      browser('[]'),
      'hold',
      'frame is not an object',
    ],
    [
      'case with both frame and text',
      pingFile,
      beat('{"from": "browser", "frame": {"type": "ping"}, "text": "ping"}'),
      'keepalive',
      'the case has both frame and text',
    ],
    [
      'case with neither frame nor text',
      pingFile,
      beat('{"from": "browser"}'),
      'keepalive',
      'the case has neither frame nor text',
    ],
    [
      'text is not a string',
      pingFile,
      beat('{"from": "browser", "text": 1}'),
      'keepalive',
      notText,
    ],
    [
      'text is empty',
      pingFile,
      beat('{"from": "browser", "text": ""}'),
      'keepalive',
      notText,
    ],
    [
      'text is a JSON object',
      pingFile,
      beat('{"from": "browser", "text": "{\\"type\\": \\"ping\\"}"}'),
      'keepalive',
      json,
    ],
    [
      'text is a JSON scalar',
      'frame/true.json',
      beat('{"from": "browser", "text": "true"}'),
      'keepalive',
      json,
    ],
    [
      'text in a kind other than frame',
      'action/ping.json',
      BEAT,
      'keepalive',
      'text in the kind "action": only a frame sample holds text',
    ],
    [
      'text is not the file name',
      'frame/pong.json',
      BEAT,
      'keepalive',
      'text "ping" is not the file name "pong"',
    ],
    [
      'any on a text case',
      pingFile,
      beat('{"from": "browser", "text": "ping", "any": {}}'),
      'keepalive',
      'any on a text case: a text has no pointers',
    ],
    [
      'frame without type',
      focusFile,
      browser('{"rowKey": "site.title"}'),
      'hold',
      type,
    ],
    ['frame type empty', focusFile, browser('{"type": ""}'), 'hold', type],
    [
      'frame type not a string',
      focusFile,
      browser('{"type": 1}'),
      'hold',
      type,
    ],
    [
      'any is not an object',
      focusFile,
      withAny('[]'),
      'hold',
      'any is not an object',
    ],
    [
      'any path off the frame',
      focusFile,
      withAny('{"/data/when": "time"}'),
      'hold',
      'any at "/data/when" does not resolve in frame',
    ],
    [
      'any path past an item',
      focusFile,
      withAny('{"/data/list/1": "id"}'),
      'hold',
      'any at "/data/list/1" does not resolve in frame',
    ],
    [
      'any path without a leading slash',
      focusFile,
      withAny('{"rowKey": "id"}'),
      'hold',
      'any at "rowKey" does not resolve in frame',
    ],
    [
      'any on an object',
      focusFile,
      withAny('{"/data": "time"}'),
      'hold',
      'any at "/data" points at a value that is not a scalar',
    ],
    [
      'any on an array',
      focusFile,
      withAny('{"/data/list": "id"}'),
      'hold',
      'any at "/data/list" points at a value that is not a scalar',
    ],
    [
      'any of another kind',
      focusFile,
      withAny('{"/data/at": "date"}'),
      'hold',
      'any at "/data/at" is not "time" or "id"',
    ],
    ['any is null', focusFile, withAny('null'), 'hold', 'any is not an object'],
    [
      'any on the frame type',
      focusFile,
      withAny('{"/type": "id"}'),
      'hold',
      'any at "/type" marks a field the contract is told apart by',
    ],
    [
      'any on the action of a request',
      actionFile,
      marked(
        browser('{"type": "action", "action": "settings_save"}'),
        '{"/action": "id"}',
      ),
      'hold',
      'any at "/action" marks a field the contract is told apart by',
    ],
    [
      'any on the action of an answer',
      actionFile,
      marked(
        server(
          '{"type": "action_success", "data": {"action": "settings_save"}}',
        ),
        '{"/data/action": "id"}',
      ),
      'done',
      'any at "/data/action" marks a field the contract is told apart by',
    ],
    [
      'any on the page of a page answer',
      pageFile,
      marked(
        server('{"type": "page_response", "data": {"page": "hilos_settings"}}'),
        '{"/data/page": "id"}',
      ),
      'done',
      'any at "/data/page" marks a field the contract is told apart by',
    ],
    [
      'frame type is not the file name',
      'frame/table_row_blur.json',
      HOLD,
      'hold',
      'frame type "table_row_focus" is not the file name "table_row_blur"',
    ],
    [
      'browser request of another type',
      actionFile,
      browser('{"type": "page_subscribe", "action": "settings_save"}'),
      'hold',
      request,
    ],
    [
      'browser request of another action',
      actionFile,
      browser('{"type": "action", "action": "settings_reset"}'),
      'hold',
      request,
    ],
    [
      'server answer of another type',
      actionFile,
      server('{"type": "page_response", "data": {"action": "settings_save"}}'),
      'done',
      answer,
    ],
    [
      'server answer of another action',
      actionFile,
      server('{"type": "action_error", "data": {"action": "settings_reset"}}'),
      'done',
      answer,
    ],
    [
      'page answer sent by the browser',
      pageFile,
      browser('{"type": "page_response", "data": {"page": "hilos_settings"}}'),
      'hold',
      page,
    ],
    [
      'page answer of another type',
      pageFile,
      server('{"type": "page_error", "data": {"page": "hilos_settings"}}'),
      'done',
      page,
    ],
    [
      'page answer of another page',
      pageFile,
      server('{"type": "page_response", "data": {"page": "hilos_users"}}'),
      'done',
      page,
    ],
    [
      'kind other than frame, action, page',
      'signal/table_row_focus.json',
      HOLD,
      null,
      'the kind "signal" is not frame, action or page',
    ],
    [
      'address without a kind',
      'table_row_focus.json',
      HOLD,
      null,
      'the address is not <kind>/<name>.json',
    ],
  ])(
    'refuses a sample where the %s, naming file and case',
    (_label, path, text, caseName, reason) => {
      sample(path, text)

      const message = refusal(() => readWireContract(path, homeUrl()))

      expect(message).toContain(join(home, path))
      expect(message).toContain(reason)
      if (caseName !== null) {
        expect(message).toContain(`case "${caseName}"`)
      }
    },
  )

  it('refuses a missing file', () => {
    const message = refusal(() => readWireContract(focusFile, homeUrl()))

    expect(message).toContain(
      `${join(home, focusFile)}: the file cannot be read`,
    )
  })

  it('reads every kind with the cases its name allows', async () => {
    sample(
      actionFile,
      '{"cases": {' +
        '"ask": {"from": "browser", "frame": {"type": "action", "action": "settings_save", "data": {}, "requestId": "r1"}}, ' +
        '"saved": {"from": "server", "frame": {"type": "action_success", "data": {"action": "settings_save"}}}, ' +
        '"refused": {"from": "server", "frame": {"type": "action_error", "data": {"action": "settings_save", "reason": "No."}}}}}',
    )
    sample(
      pageFile,
      '{"cases": {"answer": {"from": "server", "frame": {"type": "page_response", "data": {"page": "hilos_settings"}}}}}',
    )
    sample(focusFile, HOLD)
    const seen: string[] = []
    const note = (contractCase: WireContractCase): void => {
      seen.push(`${contractCase.name}:${contractCase.from}`)
    }

    await readWireContract(actionFile, homeUrl()).prove({
      ask: note,
      saved: note,
      refused: note,
    })
    await readWireContract(pageFile, homeUrl()).prove({ answer: note })
    await readWireContract(focusFile, homeUrl()).prove({ hold: note })

    expect(seen).toEqual([
      'ask:browser',
      'saved:server',
      'refused:server',
      'answer:server',
      'hold:browser',
    ])
  })
})

describe('WireContract.prove', () => {
  it('refuses a case without a proof', async () => {
    sample(
      focusFile,
      HOLD.replace(
        '}}}}',
        '}}, "release": {"from": "browser", "frame": {"type": "table_row_focus", "page": "hilos_settings", ' +
          '"tableKey": "settings", "rowKey": ""}}}}',
      ),
    )
    const proved: string[] = []

    await expect(
      readWireContract(focusFile, homeUrl()).prove({
        hold: () => {
          proved.push('hold')
        },
      }),
    ).rejects.toThrow('without a proof: [release], without a case: []')
    expect(proved).toEqual([])
  })

  it('refuses a proof without a case', async () => {
    sample(focusFile, HOLD)
    const proved: string[] = []

    await expect(
      readWireContract(focusFile, homeUrl()).prove({
        hold: () => {
          proved.push('hold')
        },
        release: () => {
          proved.push('release')
        },
      }),
    ).rejects.toThrow('without a proof: [], without a case: [release]')
    expect(proved).toEqual([])
  })

  it('awaits an async proof before the next one', async () => {
    sample(
      focusFile,
      HOLD.replace(
        '}}}}',
        '}}, "release": {"from": "server", "frame": {"type": "table_row_focus"}}}}',
      ),
    )
    const proved: string[] = []

    await readWireContract(focusFile, homeUrl()).prove({
      hold: async () => {
        await Promise.resolve()
        proved.push('hold')
      },
      release: () => {
        proved.push('release')
      },
    })

    expect(proved).toEqual(['hold', 'release'])
  })
})

describe('WireContractCase', () => {
  it('feeds the sample frame unchanged', async () => {
    const frame =
      '{"type":"table_row_focus","rowKey":"a/b","title":"Сайт","n":1.5,"empty":{},"list":[],"nested":{"x":[{}]}}'
    sample(
      focusFile,
      `{"cases": {"hold": {"from": "browser", "frame": ${frame}}}}`,
    )

    const contractCase = await onlyCase(focusFile, 'hold')

    expect(contractCase.text).toBe(frame)
    expect(contractCase.from).toBe('browser')
    expect(contractCase.frame.rowKey).toBe('a/b')
    expect(contractCase.frame.nested).toEqual({ x: [{}] })
  })

  it('feeds the text of a text case unchanged and has no frame', async () => {
    sample(pingFile, BEAT)

    const contractCase = await onlyCase(pingFile, 'keepalive')

    expect(contractCase.text).toBe('ping')
    expect(contractCase.from).toBe('browser')
    expect(refusal(() => contractCase.frame)).toContain(
      'case "keepalive": a text case has no frame',
    )
  })

  it('feeds a copy of the binary payload and accepts the same bytes', async () => {
    sample(binaryFile, chunkSample(CHUNK))
    const contractCase = await onlyCase(binaryFile, 'file-chunk')
    const expected = new Uint8Array([0x02, 0x75, 0x31, 0x00, 0xff])

    expect(contractCase.from).toBe('browser')
    const received = contractCase.bytes
    expect(received).toStrictEqual(expected)
    received[0] = 0xff
    contractCase.expectSent(expected)
    expect(refusal(() => contractCase.frame)).toContain(
      'case "file-chunk": a binary case has no frame',
    )
    expect(refusal(() => contractCase.text)).toContain(
      'case "file-chunk": a binary case has no text',
    )
  })

  it.each([
    [
      'different bytes',
      [0x02, 0x75, 0x31, 0x01, 0xfe],
      'offset 3: expected 00, sent 01',
    ],
    [
      'a missing last byte',
      [0x02, 0x75, 0x31, 0x00],
      'offset 4: expected length 5, sent length 4',
    ],
    [
      'an extra last byte',
      [0x02, 0x75, 0x31, 0x00, 0xff, 0x00],
      'offset 5: expected length 5, sent length 6',
    ],
  ] satisfies [string, number[], string][])(
    'compares sent bytes through the first difference: %s',
    async (_label, sent, difference) => {
      sample(binaryFile, chunkSample(CHUNK))
      const contractCase = await onlyCase(binaryFile, 'file-chunk')

      expect(
        refusal(() => contractCase.expectSent(new Uint8Array(sent))),
      ).toContain(`case "file-chunk": the sent bytes differ at ${difference}`)
    },
  )

  it.each([
    ['the same text', 'ping', null],
    [
      'another text',
      'pong',
      'the sent text differs from the sample: expected "ping", sent "pong"',
    ],
    [
      'the text as a JSON string',
      '"ping"',
      'the sent text differs from the sample: expected "ping", sent "\\"ping\\""',
    ],
  ])(
    'compares the sent text as the very same string: %s',
    async (_label, sent, difference) => {
      sample(pingFile, BEAT)
      const contractCase = await onlyCase(pingFile, 'keepalive')

      if (difference === null) {
        contractCase.expectSent(sent)
        expect(contractCase.text).toBe(sent)
      } else {
        const message = refusal(() => contractCase.expectSent(sent))
        expect(message).toContain(difference)
        expect(message).toContain('case "keepalive"')
      }
    },
  )

  it.each([
    [
      'the same frame',
      '{"type":"table_row_focus","page":"hilos_settings","tableKey":"settings","rowKey":"site.title"}',
      null,
    ],
    [
      'key order does not count',
      '{"rowKey":"site.title","tableKey":"settings","page":"hilos_settings","type":"table_row_focus"}',
      null,
    ],
    [
      'an extra key',
      '{"type":"table_row_focus","page":"hilos_settings","tableKey":"settings","rowKey":"site.title","x":1}',
      '/x: expected no key, got 1',
    ],
    [
      'a missing key',
      '{"type":"table_row_focus","page":"hilos_settings","tableKey":"settings"}',
      '/rowKey: expected "site.title", got no key',
    ],
    [
      'another value',
      '{"type":"table_row_focus","page":"hilos_settings","tableKey":"settings","rowKey":"site.name"}',
      '/rowKey: expected "site.title", got "site.name"',
    ],
    [
      'another type',
      '{"type":"table_row_focus","page":"hilos_settings","tableKey":["settings"],"rowKey":"site.title"}',
      '/tableKey: expected "settings", got ["settings"]',
    ],
    ['not JSON', '{"type":', 'the sent text is not JSON'],
  ])(
    'compares the sent frame whole after decoding: %s',
    async (_label, sent, difference) => {
      sample(focusFile, HOLD)
      const contractCase = await onlyCase(focusFile, 'hold')

      if (difference === null) {
        contractCase.expectSent(sent)
        expect(contractCase.frame).toEqual(JSON.parse(sent))
      } else {
        expect(refusal(() => contractCase.expectSent(sent))).toContain(
          difference,
        )
      }
    },
  )

  it('tells an empty object from an empty array and compares a number by value, not by text', async () => {
    sample(
      'frame/row_made.json',
      '{"cases": {"made": {"from": "server", "frame": {"type": "row_made", "data": {}, "n": 1}}}}',
    )
    const contractCase = await onlyCase('frame/row_made.json', 'made')

    contractCase.expectSent('{"type":"row_made","data":{},"n":1.0}')
    const message = refusal(() =>
      contractCase.expectSent('{"type":"row_made","data":[],"n":"1"}'),
    )

    expect(message).toContain('/data: expected {}, got []')
    expect(message).toContain('/n: expected 1, got "1"')
    expect(message).toContain('case "made"')
  })

  it('accepts another value of the same type where any is marked', async () => {
    sample('frame/row_made.json', MADE)
    const contractCase = await onlyCase('frame/row_made.json', 'made')

    contractCase.expectSent(
      '{"type":"row_made","data":{"createdAt":"2027-01-01T00:00:00Z","token":"ffff","n":1}}',
    )

    expect(contractCase.frame.data).toEqual({
      createdAt: '2026-12-10T10:00:00Z',
      token: 'a1b2',
      n: 1,
    })
    expect(contractCase.text).toContain('"token":"a1b2"')
  })

  it('still wants the key where any is marked', async () => {
    sample('frame/row_made.json', MADE)
    const contractCase = await onlyCase('frame/row_made.json', 'made')

    expect(
      refusal(() =>
        contractCase.expectSent(
          '{"type":"row_made","data":{"createdAt":"2027-01-01T00:00:00Z","n":1}}',
        ),
      ),
    ).toContain('/data/token: expected "a1b2", got no key')
  })

  it('still wants the key of a moment where any is marked', async () => {
    sample('frame/row_made.json', MADE)
    const contractCase = await onlyCase('frame/row_made.json', 'made')

    expect(
      refusal(() =>
        contractCase.expectSent(
          '{"type":"row_made","data":{"token":"ffff","n":1}}',
        ),
      ),
    ).toContain('/data/createdAt: expected "2026-12-10T10:00:00Z", got no key')
  })

  it('still wants the type of the example where any is marked', async () => {
    sample('frame/row_made.json', MADE)
    const contractCase = await onlyCase('frame/row_made.json', 'made')

    expect(
      refusal(() =>
        contractCase.expectSent(
          '{"type":"row_made","data":{"createdAt":1765360800,"token":"ffff","n":1}}',
        ),
      ),
    ).toContain(
      '/data/createdAt: expected any time as a string, got 1765360800',
    )
    expect(
      refusal(() =>
        contractCase.expectSent(
          '{"type":"row_made","data":{"createdAt":"2027-01-01T00:00:00Z","token":7,"n":1}}',
        ),
      ),
    ).toContain('/data/token: expected any id as a string, got 7')
  })

  it('reads a key with a slash or a tilde in any only escaped', async () => {
    const frame = '{"type": "row_made", "data": {"a/b": "x", "c~d": "y"}}'
    sample(
      'frame/row_made.json',
      `{"cases": {"made": {"from": "server", "frame": ${frame}, "any": {"/data/a~1b": "id", "/data/c~0d": "id"}}}}`,
    )
    const contractCase = await onlyCase('frame/row_made.json', 'made')
    sample(
      'frame/row_made.json',
      `{"cases": {"made": {"from": "server", "frame": ${frame}, "any": {"/data/a/b": "id"}}}}`,
    )

    contractCase.expectSent('{"type":"row_made","data":{"a/b":"z","c~d":"w"}}')
    const message = refusal(() =>
      readWireContract('frame/row_made.json', homeUrl()),
    )

    expect(message).toContain('any at "/data/a/b" does not resolve in frame')
  })
})
