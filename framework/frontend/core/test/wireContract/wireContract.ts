/**
 * The browser's reader of wire contract samples, twin of the PHP reader
 * `framework/tests/Fixtures/WireContract.php`. A sample is one hand-written file in git saying how
 * a frame between the browser and the server looks; a PHP test and a browser test read the same
 * file. Both readers keep one format and one list of refusals; until the rule document of the wire
 * contract category exists, this comment and the PHP reader's docblock are that format.
 *
 * Address. A sample lives at `<home>/<kind>/<name>.json`, and the test names it by the one string
 * literal `'<kind>/<name>.json'` in its `readWireContract` call — the guards that look for coverage
 * search the test text for that literal. The home of the framework is
 * `framework/tests/wire-contracts/`, counted from this file. There is one browser reader, here in
 * the core's tests: a view package or a demo imports it by a relative path, names the same literal,
 * and a demo passes its own `demo/<name>/tests/wire-contracts/` as the home. The name is the value
 * off the wire, written literally, and there are three kinds:
 * - `frame/<type>.json` — anything told apart by its `type`, in either direction; every case
 *   carries `frame.type` = `<type>`, or is a text case whose `text` is `<type>` itself: a frame
 *   that is text and not JSON is told apart by the text alone;
 * - `action/<action>.json` — an action request and its answers, as cases of one file: a browser
 *   case is `{"type": "action", "action": "<action>", ...}`, a server case is `action_success` or
 *   `action_error` whose `data.action` is `<action>`;
 * - `page/<page>.json` — a page answer: every case is sent by the server, has `type`
 *   `page_response` and `data.page` = `<page>`.
 *
 * File. One key, `cases`: an object of at least one named case. A case name is kebab-case starting
 * with a letter (`^[a-z][a-z0-9-]*$`). A case has `from` (`"browser"` or `"server"` — the side that
 * sends it), exactly one of `frame` (an object with a non-empty string `type`: the frame exactly as
 * it crosses the wire), `text` and `hex`, and an optional `any` for `frame`. The path says
 * what the contract is.
 *
 * A text case, `{"from": "browser", "text": "ping"}`, holds a frame that is text and not JSON,
 * exactly as it crosses the wire. Only a frame sample holds one, and its file name is the text
 * itself. Text that parses as JSON — any JSON value, not only an object — is refused: a JSON frame
 * is written as `frame`, so the comparison reads it key by key. A text has no pointers, so a text
 * case has no `any`.
 *
 * A binary case holds `hex`, a non-empty string of lowercase hexadecimal byte pairs. Only a
 * browser case of `frame/frame_binary.json` can hold it. The bytes are the payload after WebSocket
 * framing is removed, with no `any` pointers. A receiving proof reads `bytes`, and a sending
 * proof passes the raw bytes to `expectSent()`.
 *
 * `any` maps a JSON Pointer (RFC 6901) inside `frame` to a kind, `"time"` or `"id"` — the only
 * values a sample may leave open, because the sending side mints them anew every run. The value at
 * the pointer stays a real example: the receiving side is fed it. The sending side's check looks
 * only at whether the key is there and holds the same JSON type as the example. The pointer must
 * resolve inside `frame` and land on a string, number or boolean; an object, an array or null is
 * refused. `"any": null` is refused as not an object, not read as a case without `any`. Nor may a
 * pointer mark a field the contract is told apart by — the fields Address names for the kind and
 * the sending side: `type` of a frame file, `type` and `action` of a request, `type` and
 * `data.action` of an answer, `type` and `data.page` of a page answer. There the sample holds the
 * exact value, or the file name would prove nothing about the frame; the reader keeps these fields
 * in one table, and matches the file name against the same table.
 *
 * Refusals, each naming the file and, where there is one, the case: the address is not
 * `<kind>/<name>.json` or its kind is not frame, action or page; the file cannot be read, is not
 * JSON or is not a JSON object; a file key other than `cases`; `cases` absent, not an object or
 * empty; a case name off the pattern; a case that is not an object; an unknown case key;
 * `from` other than the two sides; a case without exactly one of `frame`, `text` and `hex`;
 * `frame` not an object or without a non-empty string `type`; `text` not a non-empty
 * string, text that is JSON, `text` in a kind other than frame, `text` that is not the file name,
 * `any` on a text case; malformed `hex` or `hex` with the wrong address, side or with `any`;
 * `any` not an object (null too), a pointer at a field the contract is told
 * apart by, a pointer that does not resolve in `frame`, a pointed value that is not a scalar, a kind
 * other than the two; the file name not matching the wire as described under Address.
 *
 * Proof. `prove()` takes one proof per case name and refuses a set of names that differs from the
 * file's, naming the cases without a proof and the proofs without a case. A proof of the sending
 * side feeds the side's real code its input as literals, takes the text handed to the socket and
 * passes it to `expectSent()`: the sent text is decoded and compared with the frame of the case as
 * a whole — the same keys, values and JSON types, none missing and none extra; key order does not
 * count, `{}` is not `[]`, numbers compare by value; a text case wants the very same string. A
 * proof of the receiving side feeds `text` to the side's own entry and compares what it read with
 * `frame`, not with literals of its own; a text case has no frame, so its receiving proof checks
 * what the side did with it.
 *
 * Nothing here writes a sample: a difference is printed as pointer, expected and sent, one line
 * each, and a person edits the file.
 */
import { readFileSync } from 'node:fs'
import { fileURLToPath, URL as NodeURL } from 'node:url'
import { assert } from 'vitest'
import {
  FIELD_ACTION,
  FIELD_DATA,
  FIELD_PAGE,
  FIELD_TYPE,
  SIGNAL_TYPE_ACTION,
  SIGNAL_TYPE_ACTION_ERROR,
  SIGNAL_TYPE_ACTION_SUCCESS,
  SIGNAL_TYPE_PAGE_RESPONSE,
} from '../../src/protocol/constants.js'

/** The side of the socket that sends a case: its `from` in the sample file. */
export type WireContractSide = 'browser' | 'server'

/** A value decoded from JSON. */
export type WireJson =
  string | number | boolean | null | WireJson[] | { [key: string]: WireJson }

/** A JSON object decoded from a sample or a sent frame. */
export type WireJsonObject = { [key: string]: WireJson }

/** One named case of a sample: a frame and the side that sends it. */
export interface WireContractCase {
  /** Case name. */
  readonly name: string
  /** Sending side. */
  readonly from: WireContractSide
  /**
   * Decoded JSON frame for reading expected values, copied on every read. Text and binary
   * cases refuse.
   */
  readonly frame: WireJsonObject
  /**
   * Literal text or frame JSON to feed the receiving side. Binary cases refuse.
   */
  readonly text: string
  /** Raw payload to feed the receiving side, copied on every read. JSON and text cases refuse. */
  readonly bytes: Uint8Array
  /**
   * Compare the whole frame. JSON checks `any` pointers for key and type, text checks exact
   * string equality, and binary checks bytes and length.
   *
   * @param sent Frame text or raw payload as the sending side handed it to the socket
   */
  expectSent(sent: string | Uint8Array): void
}

/** A proof of one case; it may be async. */
export type WireContractProof = (
  contractCase: WireContractCase,
) => void | Promise<void>

/** What a contract is told apart by for one kind and sending side: a row of `TOLD_APART_BY`. */
interface ToldApartBy {
  /** JSON Pointers inside the frame, through objects only, with the values allowed at each. */
  readonly pointers: Readonly<Record<string, readonly string[]>>
  /** Refusal of a case that holds another value or none. */
  readonly refusal: string
}

/** A sample whose every case awaits a proof. */
export interface WireContract {
  /**
   * Run one proof per case, in file order, after refusing a set of proof names that differs from
   * the file's cases.
   *
   * @param proofs Proof of every case, by case name
   */
  prove(proofs: Readonly<Record<string, WireContractProof>>): Promise<void>
}

// Keep the fixture path out of Vite's browser asset URL transform.
const DEFAULT_HOME = new NodeURL(
  '../../../../tests/wire-contracts/',
  import.meta.url,
)

const KIND_FRAME = 'frame'
const KIND_ACTION = 'action'
const KIND_PAGE = 'page'
const KINDS: readonly string[] = [KIND_FRAME, KIND_ACTION, KIND_PAGE]
const SIDES: readonly WireJson[] = [
  'browser',
  'server',
] satisfies WireContractSide[]
const ANY_KINDS: readonly string[] = ['time', 'id']
const CASES = 'cases'
const FROM = 'from'
const FRAME = 'frame'
const TEXT = 'text'
const HEX = 'hex'
const ANY = 'any'
const CASE_KEYS: readonly string[] = [FROM, FRAME, TEXT, HEX, ANY]
const CASE_NAME = /^[a-z][a-z0-9-]*$/
const ADDRESS = /^([^/]+)\/([^/]+)\.json$/
const ITEM_INDEX = /^(0|[1-9][0-9]*)$/
/** Stands in a `TOLD_APART_BY` value or refusal for the name from the address. */
const FILE_NAME = '<name>'
/** Stands in a `TOLD_APART_BY` refusal for the frame type of the case. */
const FRAME_TYPE = '<type>'

/**
 * What a contract is told apart by, one row per kind and sending side: the JSON Pointers inside the
 * frame with the values allowed at each, and the refusal of a case that holds another value or
 * none. A side without pointers never sends that kind. The file name is matched against this
 * table, and `any` may not mark a pointer of its row — a new kind adds its row here and nowhere
 * else.
 */
const TOLD_APART_BY: Readonly<
  Record<string, Readonly<Record<WireContractSide, ToldApartBy>>>
> = {
  [KIND_FRAME]: {
    browser: {
      pointers: { [`/${FIELD_TYPE}`]: [FILE_NAME] },
      refusal: 'frame type "<type>" is not the file name "<name>"',
    },
    server: {
      pointers: { [`/${FIELD_TYPE}`]: [FILE_NAME] },
      refusal: 'frame type "<type>" is not the file name "<name>"',
    },
  },
  [KIND_ACTION]: {
    browser: {
      pointers: {
        [`/${FIELD_TYPE}`]: [SIGNAL_TYPE_ACTION],
        [`/${FIELD_ACTION}`]: [FILE_NAME],
      },
      refusal:
        'a browser case of this file is not {"type": "action", "action": "<name>"}',
    },
    server: {
      pointers: {
        [`/${FIELD_TYPE}`]: [
          SIGNAL_TYPE_ACTION_SUCCESS,
          SIGNAL_TYPE_ACTION_ERROR,
        ],
        [`/${FIELD_DATA}/${FIELD_ACTION}`]: [FILE_NAME],
      },
      refusal:
        'a server case of this file is not action_success or action_error with data.action "<name>"',
    },
  },
  [KIND_PAGE]: {
    browser: {
      pointers: {},
      refusal: 'the case is not a server page_response with data.page "<name>"',
    },
    server: {
      pointers: {
        [`/${FIELD_TYPE}`]: [SIGNAL_TYPE_PAGE_RESPONSE],
        [`/${FIELD_DATA}/${FIELD_PAGE}`]: [FILE_NAME],
      },
      refusal: 'the case is not a server page_response with data.page "<name>"',
    },
  },
}

/**
 * Read a sample strictly, refusing the first departure from the format with the file and case named.
 *
 * @param path Address `'<kind>/<name>.json'`, written as one literal at the call
 * @param home Home of the samples, the framework's by default; a demo passes its own
 * @returns Sample whose every case awaits a proof
 */
export function readWireContract(
  path: string,
  home: URL = DEFAULT_HOME,
): WireContract {
  const base = home.href.endsWith('/') ? home.href : `${home.href}/`
  const file = fileURLToPath(new NodeURL(path, base))
  const place = `Wire contract ${file}`
  const address = ADDRESS.exec(path)
  if (address === null) {
    refuse(place, 'the address is not <kind>/<name>.json')
  }
  const [, kind, name] = address
  if (!KINDS.includes(kind)) {
    refuse(place, `the kind "${kind}" is not frame, action or page`)
  }
  const root = parseFile(place, file)
  for (const key of Object.keys(root)) {
    if (key !== CASES) {
      refuse(place, `unknown file key "${key}"`)
    }
  }
  const named = root[CASES]
  if (!isObject(named)) {
    refuse(place, 'cases is not an object of named cases')
  }
  const cases = Object.entries(named).map(([caseName, value]) =>
    readCase(file, caseName, value, kind, name),
  )
  if (cases.length === 0) {
    refuse(place, 'cases is empty')
  }

  return {
    async prove(proofs) {
      const names = cases.map((contractCase) => contractCase.name)
      const unproved = names.filter(
        (caseName) => !Object.hasOwn(proofs, caseName),
      )
      const strays = Object.keys(proofs).filter(
        (caseName) => !names.includes(caseName),
      )
      if (unproved.length > 0 || strays.length > 0) {
        refuse(
          place,
          `the proofs do not match the cases; without a proof: [${unproved.join(', ')}], without a case: [${strays.join(', ')}]`,
        )
      }
      for (const contractCase of cases) {
        await proofs[contractCase.name](contractCase)
      }
    },
  }
}

/**
 * @param place Sample file, for a refusal
 * @param file Sample file path
 * @returns Decoded file, a JSON object
 */
function parseFile(place: string, file: string): WireJsonObject {
  let text: string
  try {
    text = readFileSync(file, 'utf8')
  } catch {
    refuse(place, 'the file cannot be read')
  }
  let root: unknown
  try {
    root = JSON.parse(text)
  } catch (error) {
    refuse(place, `the file is not JSON: ${String(error)}`)
  }
  if (!isObject(root)) {
    refuse(place, 'the file is not a JSON object')
  }

  return root
}

/**
 * @param file Sample file
 * @param caseName Case name as written in the file
 * @param value Decoded case
 * @param kind Kind from the address
 * @param name Wire value from the address
 * @returns Case whose shape and address match the format
 */
function readCase(
  file: string,
  caseName: string,
  value: WireJson,
  kind: string,
  name: string,
): WireContractCase {
  const place = `Wire contract ${file}, case "${caseName}"`
  if (!CASE_NAME.test(caseName)) {
    refuse(place, 'the case name is not kebab-case starting with a letter')
  }
  if (!isObject(value)) {
    refuse(place, 'the case is not an object')
  }
  for (const key of Object.keys(value)) {
    if (!CASE_KEYS.includes(key)) {
      refuse(place, `unknown case key "${key}"`)
    }
  }
  const from = value[FROM]
  if (!isSide(from)) {
    refuse(place, 'from is not "browser" or "server"')
  }
  if (Object.hasOwn(value, HEX)) {
    if (Object.hasOwn(value, FRAME) || Object.hasOwn(value, TEXT)) {
      refuse(place, 'the case has hex together with frame or text')
    }

    return binaryCase(
      place,
      caseName,
      from,
      readHex(place, value, kind, name, from),
    )
  }
  if (Object.hasOwn(value, FRAME) && Object.hasOwn(value, TEXT)) {
    refuse(place, 'the case has both frame and text')
  }
  if (!Object.hasOwn(value, FRAME) && !Object.hasOwn(value, TEXT)) {
    refuse(place, 'the case has neither frame nor text')
  }
  if (Object.hasOwn(value, TEXT)) {
    return textCase(place, caseName, from, readText(place, value, kind, name))
  }
  const frame = value[FRAME]
  if (!isObject(frame)) {
    refuse(place, 'frame is not an object')
  }
  const type = frame[FIELD_TYPE]
  if (typeof type !== 'string' || type === '') {
    refuse(place, 'frame has no non-empty string type')
  }
  const toldApartBy = TOLD_APART_BY[kind][from]
  const any = readAny(
    place,
    frame,
    Object.hasOwn(value, ANY) ? value[ANY] : {},
    toldApartBy.pointers,
  )
  matchAddress(place, frame, type, name, toldApartBy)
  const text = JSON.stringify(frame)

  return {
    name: caseName,
    from,
    get frame(): WireJsonObject {
      return JSON.parse(text) as WireJsonObject
    },
    text,
    get bytes(): Uint8Array {
      return refuse(place, 'only a binary case has bytes')
    },
    expectSent(sent: string | Uint8Array): void {
      if (typeof sent !== 'string') {
        refuse(place, 'a JSON case expects sent text')
      }
      let decoded: WireJson
      try {
        decoded = JSON.parse(sent) as WireJson
      } catch (error) {
        refuse(place, `the sent text is not JSON (${String(error)}): ${sent}`)
      }
      const lines = differences(any, frame, decoded, '')
      if (lines.length > 0) {
        refuse(
          place,
          `the sent frame differs from the sample\n${lines.join('\n')}`,
        )
      }
    },
  }
}

/**
 * Read the text of a text case, refusing one that is no text frame of the file it stands in.
 *
 * @param place Sample file and case, for a refusal
 * @param value Decoded case holding `text`
 * @param kind Kind from the address
 * @param name Wire value from the address
 * @returns Text of the case, as it crosses the wire
 */
function readText(
  place: string,
  value: WireJsonObject,
  kind: string,
  name: string,
): string {
  const text = value[TEXT]
  if (typeof text !== 'string' || text === '') {
    refuse(place, 'text is not a non-empty string')
  }
  if (isJson(text)) {
    refuse(place, 'text is JSON — write it as frame')
  }
  if (kind !== KIND_FRAME) {
    refuse(place, `text in the kind "${kind}": only a frame sample holds text`)
  }
  if (text !== name) {
    refuse(place, `text "${text}" is not the file name "${name}"`)
  }
  if (Object.hasOwn(value, ANY)) {
    refuse(place, 'any on a text case: a text has no pointers')
  }

  return text
}

/**
 * @param place Sample file and case, for a refusal
 * @param caseName Case name as written in the file
 * @param from Sending side
 * @param text Text of the case, as it crosses the wire
 * @returns Text case, whose check is the exact equality of two strings and which has no frame
 */
function textCase(
  place: string,
  caseName: string,
  from: WireContractSide,
  text: string,
): WireContractCase {
  return {
    name: caseName,
    from,
    get frame(): WireJsonObject {
      return refuse(place, 'a text case has no frame')
    },
    text,
    get bytes(): Uint8Array {
      return refuse(place, 'only a binary case has bytes')
    },
    expectSent(sent: string | Uint8Array): void {
      if (typeof sent !== 'string') {
        refuse(place, 'a text case expects sent text')
      }
      if (sent !== text) {
        refuse(
          place,
          `the sent text differs from the sample: expected ${show(text)}, sent ${show(sent)}`,
        )
      }
    },
  }
}

/**
 * @param place Sample file and case, for a refusal
 * @param value Decoded case holding `hex`
 * @param kind Kind from the address
 * @param name Wire value from the address
 * @param from Sending side
 * @returns Decoded binary payload
 */
function readHex(
  place: string,
  value: WireJsonObject,
  kind: string,
  name: string,
  from: WireContractSide,
): Uint8Array {
  const hex = value[HEX]
  if (
    typeof hex !== 'string' ||
    hex.length === 0 ||
    hex.length % 2 !== 0 ||
    /[^0-9a-f]/.test(hex)
  ) {
    refuse(
      place,
      'hex is not a non-empty string of lowercase hexadecimal byte pairs',
    )
  }
  if (kind !== KIND_FRAME || name !== 'frame_binary') {
    refuse(place, 'hex is only allowed in frame/frame_binary.json')
  }
  if (from !== 'browser') {
    refuse(place, 'hex is only allowed from browser')
  }
  if (Object.hasOwn(value, ANY)) {
    refuse(place, 'any on a binary case: bytes have no pointers')
  }

  const bytes = new Uint8Array(hex.length / 2)
  for (let offset = 0; offset < bytes.length; offset++) {
    bytes[offset] = Number.parseInt(hex.slice(offset * 2, offset * 2 + 2), 16)
  }

  return bytes
}

/**
 * @param place Sample file and case, for a refusal
 * @param caseName Case name as written in the file
 * @param from Sending side
 * @param bytes Raw payload of the case
 * @returns Binary case whose sending proof compares bytes and length
 */
function binaryCase(
  place: string,
  caseName: string,
  from: WireContractSide,
  bytes: Uint8Array,
): WireContractCase {
  return {
    name: caseName,
    from,
    get frame(): WireJsonObject {
      return refuse(place, 'a binary case has no frame')
    },
    get text(): string {
      return refuse(place, 'a binary case has no text')
    },
    get bytes(): Uint8Array {
      return bytes.slice()
    },
    expectSent(sent: string | Uint8Array): void {
      if (typeof sent === 'string') {
        refuse(place, 'a binary case expects sent bytes')
      }

      const commonLength = Math.min(bytes.length, sent.length)
      for (let offset = 0; offset < commonLength; offset++) {
        if (bytes[offset] !== sent[offset]) {
          const expected = bytes[offset].toString(16).padStart(2, '0')
          const actual = sent[offset].toString(16).padStart(2, '0')
          refuse(
            place,
            `the sent bytes differ at offset ${offset}: expected ${expected}, sent ${actual}`,
          )
        }
      }
      if (bytes.length !== sent.length) {
        refuse(
          place,
          `the sent bytes differ at offset ${commonLength}: expected length ${bytes.length}, sent length ${sent.length}`,
        )
      }
    },
  }
}

/**
 * @param place Sample file and case, for a refusal
 * @param frame Frame of the case
 * @param any Decoded `any`, an empty object when the case has none
 * @param toldApartBy Pointers the contract is told apart by, for the kind and side of the case
 * @returns Kind by pointer
 */
function readAny(
  place: string,
  frame: WireJsonObject,
  any: WireJson,
  toldApartBy: ToldApartBy['pointers'],
): ReadonlyMap<string, string> {
  if (!isObject(any)) {
    refuse(place, 'any is not an object')
  }
  const kinds = new Map<string, string>()
  for (const [pointer, kind] of Object.entries(any)) {
    if (Object.hasOwn(toldApartBy, pointer)) {
      refuse(
        place,
        `any at "${pointer}" marks a field the contract is told apart by`,
      )
    }
    if (typeof kind !== 'string' || !ANY_KINDS.includes(kind)) {
      refuse(place, `any at "${pointer}" is not "time" or "id"`)
    }
    const pointed = resolve(place, frame, pointer)
    if (pointed === null || typeof pointed === 'object') {
      refuse(
        place,
        `any at "${pointer}" points at a value that is not a scalar`,
      )
    }
    kinds.set(pointer, kind)
  }

  return kinds
}

/**
 * @param place Sample file and case, for a refusal
 * @param frame Frame of the case
 * @param pointer JSON Pointer inside the frame
 * @returns Value the pointer resolves to
 */
function resolve(
  place: string,
  frame: WireJsonObject,
  pointer: string,
): WireJson {
  if (pointer === '') {
    return frame
  }
  if (!pointer.startsWith('/')) {
    refuse(place, `any at "${pointer}" does not resolve in frame`)
  }
  let value: WireJson = frame
  for (const token of tokens(pointer)) {
    if (isObject(value) && Object.hasOwn(value, token)) {
      value = value[token]
    } else if (
      Array.isArray(value) &&
      ITEM_INDEX.test(token) &&
      Number(token) < value.length
    ) {
      value = value[Number(token)]
    } else {
      refuse(place, `any at "${pointer}" does not resolve in frame`)
    }
  }

  return value
}

/**
 * Refuse a case whose frame is not the wire value its file is named after.
 *
 * @param place Sample file and case, for a refusal
 * @param frame Frame of the case
 * @param type Frame type
 * @param name Wire value from the address
 * @param toldApartBy Row of `TOLD_APART_BY` for the kind and side of the case
 */
function matchAddress(
  place: string,
  frame: WireJsonObject,
  type: string,
  name: string,
  toldApartBy: ToldApartBy,
): void {
  const pointers = Object.entries(toldApartBy.pointers)
  const matches =
    pointers.length > 0 &&
    pointers.every(([pointer, values]) =>
      values.some(
        (value) =>
          value.replaceAll(FILE_NAME, () => name) === field(frame, pointer),
      ),
    )
  if (!matches) {
    refuse(place, fill(toldApartBy.refusal, name, type))
  }
}

/**
 * Put the name and the frame type in place of their markers the way the PHP reader does: as they
 * stand, so a `$` in either is not read as a replacement pattern, and in one pass, so neither is
 * searched for the other's marker.
 *
 * @param refusal Refusal text of a `TOLD_APART_BY` row
 * @param name Wire value from the address
 * @param type Frame type
 * @returns The refusal with both markers filled
 */
function fill(refusal: string, name: string, type: string): string {
  return refusal
    .split(FILE_NAME)
    .map((part) => part.replaceAll(FRAME_TYPE, () => type))
    .join(name)
}

/**
 * @param frame Frame of the case
 * @param pointer JSON Pointer of a field through objects only, as `TOLD_APART_BY` writes it
 * @returns Value of the field, undefined when the frame has no such key
 */
function field(frame: WireJsonObject, pointer: string): WireJson | undefined {
  let value: WireJson | undefined = frame
  for (const token of tokens(pointer)) {
    value =
      isObject(value) && Object.hasOwn(value, token) ? value[token] : undefined
  }

  return value
}

/**
 * @param pointer JSON Pointer starting with `/`
 * @returns Its reference tokens, `~1` and `~0` read back as `/` and `~`
 */
function tokens(pointer: string): string[] {
  return pointer
    .slice(1)
    .split('/')
    .map((token) => token.replaceAll('~1', '/').replaceAll('~0', '~'))
}

/**
 * @param any `any` kind by pointer
 * @param expected Value of the sample at the pointer
 * @param sent Value of the sent frame at the pointer
 * @param pointer JSON Pointer of both values inside the frame
 * @returns One line per difference: pointer, expected, sent
 */
function differences(
  any: ReadonlyMap<string, string>,
  expected: WireJson,
  sent: WireJson,
  pointer: string,
): string[] {
  const at = pointer === '' ? '(frame)' : pointer
  const kind = any.get(pointer)
  if (kind !== undefined) {
    return jsonType(expected) === jsonType(sent)
      ? []
      : [
          `${at}: expected any ${kind} as a ${jsonType(expected)}, got ${show(sent)}`,
        ]
  }
  if (isObject(expected) && isObject(sent)) {
    const lines: string[] = []
    for (const [key, value] of Object.entries(expected)) {
      const path = member(pointer, key)
      lines.push(
        ...(Object.hasOwn(sent, key)
          ? differences(any, value, sent[key], path)
          : [`${path}: expected ${show(value)}, got no key`]),
      )
    }
    for (const [key, value] of Object.entries(sent)) {
      if (!Object.hasOwn(expected, key)) {
        lines.push(
          `${member(pointer, key)}: expected no key, got ${show(value)}`,
        )
      }
    }

    return lines
  }
  if (
    Array.isArray(expected) &&
    Array.isArray(sent) &&
    expected.length === sent.length
  ) {
    return expected.flatMap((item, index) =>
      differences(any, item, sent[index], `${pointer}/${index}`),
    )
  }

  return jsonType(expected) === jsonType(sent) && expected === sent
    ? []
    : [`${at}: expected ${show(expected)}, got ${show(sent)}`]
}

/**
 * @param pointer JSON Pointer of an object inside the frame
 * @param key Member of that object
 * @returns JSON Pointer of the member, `~` and `/` escaped as RFC 6901 asks
 */
function member(pointer: string, key: string): string {
  return `${pointer}/${key.replaceAll('~', '~0').replaceAll('/', '~1')}`
}

/**
 * @param value Decoded JSON value
 * @returns JSON type name
 */
function jsonType(value: WireJson): string {
  if (value === null) {
    return 'null'
  }
  if (Array.isArray(value)) {
    return 'array'
  }

  return typeof value
}

/**
 * @param value Decoded JSON value
 * @returns The value as compact JSON, `{}` kept apart from `[]`
 */
function show(value: WireJson): string {
  return JSON.stringify(value)
}

/**
 * @param text Text of a case
 * @returns Whether it parses as JSON, of any value
 */
function isJson(text: string): boolean {
  try {
    JSON.parse(text)
  } catch {
    return false
  }

  return true
}

/**
 * @param value Decoded `from` of a case
 * @returns Whether it names one of the two sides
 */
function isSide(value: WireJson): value is WireContractSide {
  return SIDES.includes(value)
}

/**
 * @param value Any decoded value
 * @returns Whether it is a JSON object, not an array and not null
 */
function isObject(value: unknown): value is WireJsonObject {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

/**
 * @param place Sample file, and case where there is one
 * @param reason What departs from the format
 */
function refuse(place: string, reason: string): never {
  assert.fail(`${place}: ${reason}`)
}
