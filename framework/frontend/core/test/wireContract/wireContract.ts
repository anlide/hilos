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
 *   carries `frame.type` = `<type>`;
 * - `action/<action>.json` — an action request and its answers, as cases of one file: a browser
 *   case is `{"type": "action", "action": "<action>", ...}`, a server case is `action_success` or
 *   `action_error` whose `data.action` is `<action>`;
 * - `page/<page>.json` — a page answer: every case is sent by the server, has `type`
 *   `page_response` and `data.page` = `<page>`.
 *
 * File. One key, `cases`: an object of at least one named case. A case name is kebab-case starting
 * with a letter (`^[a-z][a-z0-9-]*$`). A case has `from` (`"browser"` or `"server"` — the side that
 * sends it), `frame` (an object with a non-empty string `type`: the frame exactly as it crosses the
 * wire), and an optional `any`. There is no version, contract or note key: the path says what the
 * contract is, and an old format is not read.
 *
 * `any` maps a JSON Pointer (RFC 6901) inside `frame` to a kind, `"time"` or `"id"` — the only
 * values a sample may leave open, because the sending side mints them anew every run. The value at
 * the pointer stays a real example: the receiving side is fed it. The sending side's check looks
 * only at whether the key is there and holds the same JSON type as the example. The pointer must
 * resolve inside `frame` and land on a string, number or boolean; an object, an array or null is
 * refused.
 *
 * Refusals, each naming the file and, where there is one, the case: the address is not
 * `<kind>/<name>.json` or its kind is not frame, action or page; the file cannot be read, is not
 * JSON or is not a JSON object; a file key other than `cases`; `cases` absent, not an object or
 * empty; a case name off the pattern; a case that is not an object; a case key other than `from`,
 * `frame`, `any`; `from` other than the two sides; `frame` not an object or without a non-empty
 * string `type`; `any` not an object, a pointer that does not resolve in `frame`, a pointed value
 * that is not a scalar, a kind other than the two; the file name not matching the wire as described
 * under Address.
 *
 * Proof. `prove()` takes one proof per case name and refuses a set of names that differs from the
 * file's, naming the cases without a proof and the proofs without a case. A proof of the sending
 * side feeds the side's real code its input as literals, takes the text handed to the socket and
 * passes it to `expectSent()`: the sent text is decoded and compared with the frame of the case as
 * a whole — the same keys, values and JSON types, none missing and none extra; key order does not
 * count, `{}` is not `[]`, numbers compare by value. A proof of the receiving side feeds `text` to
 * the side's own entry and compares what it read with `frame`, not with literals of its own.
 *
 * Nothing here writes a sample: a difference is printed as pointer, expected and sent, one line
 * each, and a person edits the file.
 */
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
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
  /** Frame of the case, for reading expected values; a copy of its own on every case. */
  readonly frame: WireJsonObject
  /** Frame text of the case, to feed the receiving side's own entry. */
  readonly text: string
  /**
   * Fail unless the sent text is exactly the frame of the case, `any` pointers checked for key and type.
   *
   * @param text Frame text as the sending side's real code handed it to the socket
   */
  expectSent(text: string): void
}

/** A proof of one case; it may be async. */
export type WireContractProof = (
  contractCase: WireContractCase,
) => void | Promise<void>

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

const DEFAULT_HOME = new URL(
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
const ANY = 'any'
const CASE_KEYS: readonly string[] = [FROM, FRAME, ANY]
const CASE_NAME = /^[a-z][a-z0-9-]*$/
const ADDRESS = /^([^/]+)\/([^/]+)\.json$/
const ITEM_INDEX = /^(0|[1-9][0-9]*)$/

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
  const base = home.href.endsWith('/') ? home : new URL(`${home.href}/`)
  const file = fileURLToPath(new URL(path, base))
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
  const frame = value[FRAME]
  if (!isObject(frame)) {
    refuse(place, 'frame is not an object')
  }
  const type = frame[FIELD_TYPE]
  if (typeof type !== 'string' || type === '') {
    refuse(place, 'frame has no non-empty string type')
  }
  const any = readAny(place, frame, Object.hasOwn(value, ANY) ? value[ANY] : {})
  matchAddress(place, from, frame, type, kind, name)
  const text = JSON.stringify(frame)

  return {
    name: caseName,
    from,
    get frame(): WireJsonObject {
      return JSON.parse(text) as WireJsonObject
    },
    text,
    expectSent(sent: string): void {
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
 * @param place Sample file and case, for a refusal
 * @param frame Frame of the case
 * @param any Decoded `any`, an empty object when the case has none
 * @returns Kind by pointer
 */
function readAny(
  place: string,
  frame: WireJsonObject,
  any: WireJson,
): ReadonlyMap<string, string> {
  if (!isObject(any)) {
    refuse(place, 'any is not an object')
  }
  const kinds = new Map<string, string>()
  for (const [pointer, kind] of Object.entries(any)) {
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
  for (const raw of pointer.slice(1).split('/')) {
    const token = raw.replaceAll('~1', '/').replaceAll('~0', '~')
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
 * @param side Sending side
 * @param frame Frame of the case
 * @param type Frame type
 * @param kind Kind from the address
 * @param name Wire value from the address
 */
function matchAddress(
  place: string,
  side: WireContractSide,
  frame: WireJsonObject,
  type: string,
  kind: string,
  name: string,
): void {
  const data = frame[FIELD_DATA]
  const inData = isObject(data) ? data : {}
  if (kind === KIND_FRAME && type !== name) {
    refuse(place, `frame type "${type}" is not the file name "${name}"`)
  }
  if (
    kind === KIND_ACTION &&
    side === 'browser' &&
    (type !== SIGNAL_TYPE_ACTION || frame[FIELD_ACTION] !== name)
  ) {
    refuse(
      place,
      `a browser case of this file is not {"type": "action", "action": "${name}"}`,
    )
  }
  if (
    kind === KIND_ACTION &&
    side === 'server' &&
    ((type !== SIGNAL_TYPE_ACTION_SUCCESS &&
      type !== SIGNAL_TYPE_ACTION_ERROR) ||
      inData[FIELD_ACTION] !== name)
  ) {
    refuse(
      place,
      `a server case of this file is not action_success or action_error with data.action "${name}"`,
    )
  }
  if (
    kind === KIND_PAGE &&
    (side !== 'server' ||
      type !== SIGNAL_TYPE_PAGE_RESPONSE ||
      inData[FIELD_PAGE] !== name)
  ) {
    refuse(
      place,
      `the case is not a server page_response with data.page "${name}"`,
    )
  }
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
