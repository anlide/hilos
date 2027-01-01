// The analytics section agent's visit-publication probe, asked over the daemon
// command channel. The Playwright runner has no PHP and no database, so a spec
// that observed standalone openings asks here whether the publisher has proven
// every expected action occurrence together in one visit past a generation
// boundary. The caller binds the stand's address and rotates journals first;
// this module owns the strict probe, its limits and the reading of the reply.
//
// No message built here quotes the probe, the reply, or channel error text:
// failures land in run logs and never carry keys, action names or server text.

const VISIT_COMMAND = 'test:analytics:visit'

// Limits shared with Hilos\Core\Analytics\DTO\AnalyticsVisitCommandData and
// Hilos\Core\Analytics\AnalyticsVisitExpectedAction.
const MAX_ACTIONS = 16
const MAX_ACTION_NAME_CHARS = 100
const MAX_OCCURRENCE = 500
const ENTRY_KEY = /^[0-9a-f]{32}$/

const PROBE_KEYS = ['afterGeneration', 'actions']
const ACTION_KEYS = ['entryKey', 'actionName', 'occurrence']
const REPLY_KEYS = [
  'state',
  'browserSessionId',
  'visitNo',
  'publishedGeneration',
  'matchedActionCount',
]

const INVALID_PROBE = 'Invalid analytics visit probe'
const COMMAND_FAILED = `Analytics command failed: ${VISIT_COMMAND}`
const INVALID_REPLY = 'Invalid analytics visit probe reply'

/**
 * One expected action occurrence on the connection addressed by an arrival key.
 *
 * @typedef {object} AnalyticsVisitExpectedAction
 * @property {string} entryKey
 * @property {string} actionName
 * @property {number} occurrence
 */

/**
 * Input for the non-production visit publication probe.
 *
 * @typedef {object} AnalyticsVisitProbe
 * @property {number} afterGeneration
 * @property {readonly AnalyticsVisitExpectedAction[]} actions
 */

/**
 * Proven visit coordinates returned once every expected action is published together.
 *
 * @typedef {object} AnalyticsVisitReadyResult
 * @property {'ready'} state
 * @property {number} browserSessionId
 * @property {number} visitNo
 * @property {number} publishedGeneration
 * @property {number} matchedActionCount
 */

/**
 * Waiting reply returned before the visit publication proves every expected action.
 *
 * @typedef {object} AnalyticsVisitWaitingResult
 * @property {'waiting'} state
 * @property {null} browserSessionId
 * @property {null} visitNo
 * @property {null} publishedGeneration
 * @property {0} matchedActionCount
 */

/**
 * Typed result of the non-production analytics visit probe.
 *
 * @typedef {AnalyticsVisitReadyResult | AnalyticsVisitWaitingResult} AnalyticsVisitProbeResult
 */

/**
 * Ask the analytics section agent whether one published visit proves every
 * expected action occurrence past the requested generation threshold.
 *
 * A waiting result means proof is not complete yet; any invalid probe, channel
 * failure or malformed reply rejects immediately with a constant message.
 *
 * @param {(command: string, payload: Record<string, unknown>) => Promise<Record<string, unknown>>} sendCommand
 *   The stand's command-channel request function.
 * @param {AnalyticsVisitProbe} probe Generation threshold and expected action occurrences.
 * @returns {Promise<AnalyticsVisitProbeResult>} Either proven visit coordinates or waiting.
 * @throws {Error} When the probe is invalid, the command fails or the reply is malformed.
 */
export async function readAnalyticsVisit(sendCommand, probe) {
  const payload = validateProbe(probe)

  let reply
  try {
    reply = await sendCommand(VISIT_COMMAND, {
      afterGeneration: payload.afterGeneration,
      actions: payload.actions,
    })
  } catch {
    // Channel errors can carry server text, probe data or socket details.
    throw new Error(COMMAND_FAILED)
  }

  return validateReply(reply, payload.afterGeneration, payload.actions.length)
}

/**
 * @param {unknown} value Candidate value to inspect.
 * @returns {value is Record<string, unknown>} Whether value is a plain object.
 */
function isPlainObject(value) {
  if (typeof value !== 'object' || value === null || Array.isArray(value)) {
    return false
  }
  const prototype = Object.getPrototypeOf(value)
  return prototype === Object.prototype || prototype === null
}

/**
 * @param {unknown} value Candidate object to inspect.
 * @param {readonly string[]} keys Required own enumerable keys.
 * @returns {value is Record<string, unknown>} Whether value is a plain object with those exact keys.
 */
function hasExactKeys(value, keys) {
  if (!isPlainObject(value)) {
    return false
  }
  const ownKeys = Object.keys(value)
  return (
    ownKeys.length === keys.length &&
    keys.every((key) => Object.hasOwn(value, key) && ownKeys.includes(key))
  )
}

/**
 * @param {unknown} value Candidate generation threshold.
 * @returns {value is number} Whether value is an integer in 0..9007199254740991.
 */
function isNonNegativeSafeInteger(value) {
  return typeof value === 'number' && Number.isSafeInteger(value) && value >= 0
}

/**
 * @param {unknown} value Candidate positive identifier or counter.
 * @returns {value is number} Whether value is an integer in 1..9007199254740991.
 */
function isPositiveSafeInteger(value) {
  return typeof value === 'number' && Number.isSafeInteger(value) && value >= 1
}

/**
 * @param {unknown} value Candidate stored action name.
 * @returns {value is string} Whether value is 1–100 Unicode scalar values and not whitespace-only.
 */
function isValidActionName(value) {
  if (typeof value !== 'string') {
    return false
  }
  let codePoints = 0
  for (const char of value) {
    const codePoint = char.codePointAt(0)
    if (
      codePoint === undefined ||
      (codePoint >= 0xd800 && codePoint <= 0xdfff)
    ) {
      return false
    }
    codePoints += 1
    if (codePoints > MAX_ACTION_NAME_CHARS) {
      return false
    }
  }
  if (codePoints < 1) {
    return false
  }
  return value.replaceAll('\0', '').replaceAll('\u0085', '').trim() !== ''
}

/**
 * @param {unknown} probe Candidate visit probe input.
 * @returns {AnalyticsVisitProbe} Clean probe payload with exact fields.
 */
function validateProbe(probe) {
  if (!hasExactKeys(probe, PROBE_KEYS)) {
    throw new Error(INVALID_PROBE)
  }
  const { afterGeneration, actions } = probe
  if (
    !isNonNegativeSafeInteger(afterGeneration) ||
    !Array.isArray(actions) ||
    actions.length < 1 ||
    actions.length > MAX_ACTIONS
  ) {
    throw new Error(INVALID_PROBE)
  }

  /** @type {AnalyticsVisitExpectedAction[]} */
  const normalizedActions = []
  const seen = new Set()
  for (let index = 0; index < actions.length; index += 1) {
    if (!Object.hasOwn(actions, index)) {
      throw new Error(INVALID_PROBE)
    }
    const action = actions[index]
    if (!hasExactKeys(action, ACTION_KEYS)) {
      throw new Error(INVALID_PROBE)
    }
    const { entryKey, actionName, occurrence } = action
    if (
      typeof entryKey !== 'string' ||
      !ENTRY_KEY.test(entryKey) ||
      !isValidActionName(actionName) ||
      !isPositiveSafeInteger(occurrence) ||
      occurrence > MAX_OCCURRENCE
    ) {
      throw new Error(INVALID_PROBE)
    }
    const triple = `${entryKey}:${occurrence}:${actionName}`
    if (seen.has(triple)) {
      throw new Error(INVALID_PROBE)
    }
    seen.add(triple)
    normalizedActions.push({ entryKey, actionName, occurrence })
  }

  return {
    afterGeneration: afterGeneration === 0 ? 0 : afterGeneration,
    actions: normalizedActions,
  }
}

/**
 * @param {unknown} reply Raw command-channel payload.
 * @param {number} afterGeneration Requested generation threshold.
 * @param {number} expectedActionCount Number of expected actions in the probe.
 * @returns {AnalyticsVisitProbeResult} Validated ready or waiting result.
 */
function validateReply(reply, afterGeneration, expectedActionCount) {
  if (!hasExactKeys(reply, REPLY_KEYS)) {
    throw new Error(INVALID_REPLY)
  }
  const {
    state,
    browserSessionId,
    visitNo,
    publishedGeneration,
    matchedActionCount,
  } = reply

  if (state === 'waiting') {
    if (
      browserSessionId !== null ||
      visitNo !== null ||
      publishedGeneration !== null ||
      !Object.is(matchedActionCount, 0)
    ) {
      throw new Error(INVALID_REPLY)
    }
    return {
      state: 'waiting',
      browserSessionId: null,
      visitNo: null,
      publishedGeneration: null,
      matchedActionCount: 0,
    }
  }

  if (
    state === 'ready' &&
    isPositiveSafeInteger(browserSessionId) &&
    isPositiveSafeInteger(visitNo) &&
    isPositiveSafeInteger(publishedGeneration) &&
    publishedGeneration > afterGeneration &&
    typeof matchedActionCount === 'number' &&
    matchedActionCount === expectedActionCount
  ) {
    return {
      state: 'ready',
      browserSessionId,
      visitNo,
      publishedGeneration,
      matchedActionCount,
    }
  }

  throw new Error(INVALID_REPLY)
}
