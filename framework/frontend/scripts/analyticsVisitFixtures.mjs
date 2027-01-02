// Command-channel wrappers for live analytics visit fixtures: dropping one
// WebSocket connection by its acceptKey and starting or stopping an admin
// takeover session. The caller binds the stand's command channel; this module
// owns request validation, reply verification and sanitized error messages.
//
// No error built here echoes accept keys, session tokens, user ids, request
// bodies or raw channel messages: failures land in test logs and never carry
// credentials or server text.

import { StandCommandEndpointError } from './standCommand.mjs'

const CONNECTION_DROP_COMMAND = 'test:connection:drop'
const IMPERSONATE_START_COMMAND = 'impersonate:start'
const IMPERSONATE_STOP_COMMAND = 'impersonate:stop'

const DROP_REPLY_KEYS = ['acceptKey', 'dropped']
const START_REQUEST_KEYS = ['sessionToken', 'targetUserId', 'adminUserId']
const STOP_REQUEST_KEYS = ['sessionToken', 'adminUserId']
const REBIND_REPLY_KEYS = ['sessionToken', 'userId', 'impersonatorUserId']

const INVALID_CHANNEL = 'Invalid analytics command channel'
const INVALID_ENDPOINT = 'Analytics command endpoint is not configured'
const INVALID_DROP_REQUEST = 'Invalid analytics connection-drop request'
const INVALID_DROP_REPLY = 'Invalid analytics connection-drop reply'
const DROP_NOT_DROPPED = 'WebSocket connection was not dropped'
const INVALID_START_REQUEST = 'Invalid analytics impersonation start request'
const INVALID_START_REPLY = 'Invalid analytics impersonation start reply'
const START_IDENTITY_MISMATCH =
  'Analytics impersonation start reply did not match expected users'
const INVALID_STOP_REQUEST = 'Invalid analytics impersonation stop request'
const INVALID_STOP_REPLY = 'Invalid analytics impersonation stop reply'
const STOP_IDENTITY_MISMATCH =
  'Analytics impersonation stop reply did not match expected admin'

/**
 * Distinct error class for a definite command-channel refusal answered by the
 * daemon, as opposed to an unanswered, timed-out or indeterminate request.
 *
 * Pass `(message) => new AnalyticsVisitCommandRefusedError(message)` as the
 * `refuse` option of `createCommandChannel` or `createStandCommandChannel` when
 * cleanup needs to distinguish an explicit start refusal from a lost reply.
 * Wrappers catch and replace any raw message before rethrowing this type.
 */
export class AnalyticsVisitCommandRefusedError extends Error {
  /**
   * @param {string} message Fixed or channel refusal text.
   */
  constructor(message) {
    super(message)
    this.name = 'AnalyticsVisitCommandRefusedError'
  }
}

/**
 * @typedef {(command: string, payload: Record<string, unknown>) => Promise<Record<string, unknown>>} AnalyticsVisitFixtureCommandChannel
 */

/**
 * Confirmed result of force-closing one live WebSocket connection.
 *
 * @typedef {object} DroppedWebSocketConnection
 * @property {string} acceptKey
 * @property {true} dropped
 */

/**
 * Input for starting an admin impersonation session over the command channel.
 *
 * @typedef {object} StartImpersonationRequest
 * @property {string} sessionToken
 * @property {number} targetUserId
 * @property {number} adminUserId
 */

/**
 * Confirmed rebind reply after starting an admin impersonation session.
 *
 * @typedef {object} StartedImpersonation
 * @property {string} sessionToken
 * @property {number} userId
 * @property {number} impersonatorUserId
 */

/**
 * Input for ending an admin impersonation session over the command channel.
 *
 * @typedef {object} StopImpersonationRequest
 * @property {string} sessionToken
 * @property {number} adminUserId
 */

/**
 * Confirmed rebind reply after reverting an admin impersonation session.
 *
 * @typedef {object} StoppedImpersonation
 * @property {string} sessionToken
 * @property {number} userId
 * @property {null} impersonatorUserId
 */

/**
 * Force-close one live WebSocket connection by its exact `acceptKey`.
 *
 * Sends `test:connection:drop { acceptKey }` and requires the same non-empty
 * `acceptKey` back with `dropped: true`. A `dropped: false` reply is rejected
 * as a refusal without echoing the key.
 *
 * @param {AnalyticsVisitFixtureCommandChannel} sendCommand Bound command-channel sender.
 * @param {string} acceptKey Live WebSocket `acceptKey` to close.
 * @returns {Promise<DroppedWebSocketConnection>} Confirmed drop receipt.
 * @throws {Error} When inputs are invalid, the channel fails, `dropped` is false or the reply is malformed.
 */
export async function dropWebSocketConnection(sendCommand, acceptKey) {
  assertCommandChannel(sendCommand)
  if (!isValidOpaqueToken(acceptKey)) {
    throw new Error(INVALID_DROP_REQUEST)
  }

  const reply = await invokeFixtureCommand(
    sendCommand,
    CONNECTION_DROP_COMMAND,
    { acceptKey },
  )

  if (!hasExactKeys(reply, DROP_REPLY_KEYS)) {
    throw new Error(INVALID_DROP_REPLY)
  }
  const { acceptKey: replyKey, dropped } = reply
  if (
    !isValidOpaqueToken(replyKey) ||
    replyKey !== acceptKey ||
    typeof dropped !== 'boolean'
  ) {
    throw new Error(INVALID_DROP_REPLY)
  }
  if (!dropped) {
    throw new Error(DROP_NOT_DROPPED)
  }

  return {
    acceptKey: replyKey,
    dropped: true,
  }
}

/**
 * Start impersonating `targetUserId` from an authenticated admin session.
 *
 * Sends `impersonate:start { sessionToken, targetUserId }` and verifies that
 * the rebound session reports a non-empty live `sessionToken` (which may keep
 * the incoming token on the CLI path or carry a rotated token), `userId` equal
 * to `targetUserId`, and `impersonatorUserId` equal to `adminUserId`.
 *
 * @param {AnalyticsVisitFixtureCommandChannel} sendCommand Bound command-channel sender.
 * @param {StartImpersonationRequest} request Current token, target user A and expected admin B.
 * @returns {Promise<StartedImpersonation>} Confirmed live token and `(targetUserId, adminUserId)` pair.
 * @throws {Error} When inputs are invalid, the command fails, the reply is malformed or ids mismatch.
 */
export async function startImpersonation(sendCommand, request) {
  assertCommandChannel(sendCommand)
  if (!hasExactKeys(request, START_REQUEST_KEYS)) {
    throw new Error(INVALID_START_REQUEST)
  }
  const { sessionToken, targetUserId, adminUserId } = request
  if (
    !isValidOpaqueToken(sessionToken) ||
    !isPositiveSafeInteger(targetUserId) ||
    !isPositiveSafeInteger(adminUserId) ||
    targetUserId === adminUserId
  ) {
    throw new Error(INVALID_START_REQUEST)
  }

  const reply = await invokeFixtureCommand(
    sendCommand,
    IMPERSONATE_START_COMMAND,
    {
      sessionToken,
      targetUserId,
    },
  )

  if (!hasExactKeys(reply, REBIND_REPLY_KEYS)) {
    throw new Error(INVALID_START_REPLY)
  }
  const { sessionToken: liveToken, userId, impersonatorUserId } = reply
  if (
    !isValidOpaqueToken(liveToken) ||
    !(userId === null || isPositiveSafeInteger(userId)) ||
    !(impersonatorUserId === null || isPositiveSafeInteger(impersonatorUserId))
  ) {
    throw new Error(INVALID_START_REPLY)
  }
  if (userId !== targetUserId || impersonatorUserId !== adminUserId) {
    throw new Error(START_IDENTITY_MISMATCH)
  }

  return {
    sessionToken: liveToken,
    userId,
    impersonatorUserId,
  }
}

/**
 * Stop impersonating on a session and verify that admin B is restored.
 *
 * Sends `impersonate:stop { sessionToken }` and verifies that the rebound
 * session reports a non-empty live `sessionToken`, `userId` equal to
 * `adminUserId`, and `impersonatorUserId === null`.
 *
 * @param {AnalyticsVisitFixtureCommandChannel} sendCommand Bound command-channel sender.
 * @param {StopImpersonationRequest} request Current live session token and expected restored admin B.
 * @returns {Promise<StoppedImpersonation>} Confirmed live token and `(adminUserId, null)` pair.
 * @throws {Error} When inputs are invalid, the command fails, the reply is malformed or ids mismatch.
 */
export async function stopImpersonation(sendCommand, request) {
  assertCommandChannel(sendCommand)
  if (!hasExactKeys(request, STOP_REQUEST_KEYS)) {
    throw new Error(INVALID_STOP_REQUEST)
  }
  const { sessionToken, adminUserId } = request
  if (
    !isValidOpaqueToken(sessionToken) ||
    !isPositiveSafeInteger(adminUserId)
  ) {
    throw new Error(INVALID_STOP_REQUEST)
  }

  const reply = await invokeFixtureCommand(
    sendCommand,
    IMPERSONATE_STOP_COMMAND,
    { sessionToken },
  )

  if (!hasExactKeys(reply, REBIND_REPLY_KEYS)) {
    throw new Error(INVALID_STOP_REPLY)
  }
  const { sessionToken: liveToken, userId, impersonatorUserId } = reply
  if (
    !isValidOpaqueToken(liveToken) ||
    !(userId === null || isPositiveSafeInteger(userId)) ||
    !(impersonatorUserId === null || isPositiveSafeInteger(impersonatorUserId))
  ) {
    throw new Error(INVALID_STOP_REPLY)
  }
  if (userId !== adminUserId || impersonatorUserId !== null) {
    throw new Error(STOP_IDENTITY_MISMATCH)
  }

  return {
    sessionToken: liveToken,
    userId,
    impersonatorUserId: null,
  }
}

/**
 * @param {unknown} sendCommand Candidate command-channel function.
 * @returns {asserts sendCommand is AnalyticsVisitFixtureCommandChannel}
 */
function assertCommandChannel(sendCommand) {
  if (typeof sendCommand !== 'function') {
    throw new Error(INVALID_CHANNEL)
  }
}

/**
 * Execute one command-channel call and replace every failure message with a
 * fixed constant so tokens, keys, host details and server text never escape.
 *
 * @param {AnalyticsVisitFixtureCommandChannel} sendCommand Bound command-channel sender.
 * @param {string} command Fixed internal command identifier.
 * @param {Record<string, unknown>} payload Validated command payload.
 * @returns {Promise<unknown>} Raw command reply payload.
 */
async function invokeFixtureCommand(sendCommand, command, payload) {
  /** @type {'endpoint' | 'refused' | 'failed'} */
  let failureKind
  try {
    return await sendCommand(command, payload)
  } catch (error) {
    if (error instanceof StandCommandEndpointError) {
      failureKind = 'endpoint'
    } else if (isDefiniteCommandRefusal(error, command)) {
      failureKind = 'refused'
    } else {
      failureKind = 'failed'
    }
  }
  if (failureKind === 'endpoint') {
    throw new StandCommandEndpointError(INVALID_ENDPOINT)
  }
  if (failureKind === 'refused') {
    throw new AnalyticsVisitCommandRefusedError(
      `Analytics command refused: ${command}`,
    )
  }
  throw new Error(`Analytics command failed: ${command}`)
}

/**
 * Determine whether a caught channel error came from an explicit `status: "error"`
 * daemon refusal rather than a socket drop, timeout or indeterminate peer outcome.
 *
 * Recognizes both an explicit {@link AnalyticsVisitCommandRefusedError} and the
 * `${command} failed: ${reason}` error built by `createCommandChannel` when no
 * custom `refuse` factory was supplied.
 *
 * @param {unknown} error Caught rejection from `sendCommand`.
 * @param {string} command Fixed internal command identifier.
 * @returns {boolean} Whether the daemon definitely refused the command before applying it.
 */
function isDefiniteCommandRefusal(error, command) {
  if (error instanceof AnalyticsVisitCommandRefusedError) {
    return !isIndeterminateRefusalReason(error.message)
  }
  if (!(error instanceof Error)) {
    return false
  }
  const prefix = `${command} failed: `
  if (!error.message.startsWith(prefix)) {
    return false
  }
  const reason = error.message.slice(prefix.length).trim()
  return reason.length > 0 && !isIndeterminateRefusalReason(reason)
}

/**
 * @param {string} text Daemon or channel error message.
 * @returns {boolean} Whether `text` describes an indeterminate or timed-out outcome.
 */
function isIndeterminateRefusalReason(text) {
  return /\b(unknown|timed?\s*out)\b/i.test(text)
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
 * @param {unknown} value Candidate positive identifier.
 * @returns {value is number} Whether value is an integer in 1..9007199254740991.
 */
function isPositiveSafeInteger(value) {
  return typeof value === 'number' && Number.isSafeInteger(value) && value >= 1
}

/**
 * @param {unknown} value Candidate WebSocket acceptKey or session token.
 * @returns {value is string} Whether value is a non-empty scalar token without whitespace or control characters.
 */
function isValidOpaqueToken(value) {
  if (typeof value !== 'string' || value.length === 0) {
    return false
  }
  for (const char of value) {
    const codePoint = char.codePointAt(0)
    if (
      codePoint === undefined ||
      codePoint <= 0x20 ||
      (codePoint >= 0x7f && codePoint <= 0x9f) ||
      (codePoint >= 0xd800 && codePoint <= 0xdfff) ||
      /\s/u.test(char)
    ) {
      return false
    }
  }
  return true
}
