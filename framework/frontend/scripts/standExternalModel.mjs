// The stand's external model (HIL-263). The stand gateway answers the two
// protocols an outside model provider speaks — Chat Completions at the OpenAI
// and the compatible destination, Claude Messages at the Claude one — and what
// it answers is exactly what a spec dictated here beforehand: as with the local
// model (standModel.mjs), a call nobody dictated for is refused with a 503.
//
// A dictation names no destination. The key in the call's text finds it at any
// entrance, so a spec does not need to know where the product routes the call;
// the observations tell it afterwards — the destination, the protocol, the model
// and a fingerprint of the credential, never the text or the credential itself.
// The scenario key is `modelKey()` from standModel.mjs.

import { createHash } from 'node:crypto'
import { URLSearchParams } from 'node:url'

import { postToGateway, STAND_GATEWAY_URL } from './standGateway.mjs'

/**
 * The entrance of each destination, the path the product's provider client calls —
 * and the path `dictateGatewayBehavior` takes to delay, cut or refuse such a call.
 * A provider's error is not played there but by `dictateExternalModelError()`.
 */
export const EXTERNAL_MODEL_PATHS = /** @type {const} */ (
  Object.freeze({
    openai: '/external-model/openai/v1/chat/completions',
    compatible: '/external-model/compatible/v1/chat/completions',
    claude: '/external-model/claude/v1/messages',
  })
)

/** The protocol each destination's entrance speaks. */
const PROTOCOL_OF_DESTINATION = Object.freeze({
  openai: 'chat-completions',
  compatible: 'chat-completions',
  claude: 'messages',
})

/** Hex characters of a credential fingerprint. */
const CREDENTIAL_ID_CHARS = 8

/**
 * What a dictated answer reports besides its text. A field left out stays out of
 * the protocol's envelope: no count — no such key in `usage`, no count at all —
 * no `usage`.
 *
 * @typedef {object} ExternalModelAnswerOptions
 * @property {number} [inputTokens] Input tokens the answer reports, an integer from zero.
 * @property {number} [outputTokens] Output tokens the answer reports, an integer from zero.
 * @property {string} [stopReason] Why the model stopped, as the protocol names it; left out, the protocol's ordinary end (`stop`, `end_turn`). `refusal` makes a Messages answer a refusal.
 */

/**
 * Dictate the text the external model answers with on the next call whose text
 * contains a key, at whichever destination it arrives.
 *
 * The key is a `modelKey()` the spec puts into what the product sends the model,
 * and the gateway finds it in the call's text as a SUBSTRING. One dictation
 * answers one call; answers and errors of one key are one queue and play out in
 * the order they were dictated.
 *
 * Do not combine a dictated answer with a dictated status on the same key
 * (`dictateGatewayBehavior` with `status`): a call refused with a status never
 * reaches the model, so the dictated text would stay behind and answer the next
 * call instead. A delay, a cut or a hold combine freely. A provider's error is
 * `dictateExternalModelError()`: it comes back in the protocol's error envelope
 * and takes its place in this same queue, while the `status` lever answers the
 * house's `{"ok":false,"error":"STATUS_DICTATED"}`, which a provider client
 * cannot read as its provider's error.
 *
 * @param {string} key The string the call's text has to contain.
 * @param {string} response The raw text the model answers with; an empty string is a legitimate answer.
 * @param {ExternalModelAnswerOptions} [options] Counts and the stop reason the answer reports.
 * @returns {Promise<void>}
 * @throws {Error} When the gateway refuses the dictation.
 */
export async function dictateExternalModelAnswer(
  key,
  response,
  { inputTokens, outputTokens, stopReason } = {},
) {
  // A field the spec did not give is undefined, and JSON leaves it out of the body.
  await postToGateway('/external-model/test/answer', {
    key,
    response,
    inputTokens,
    outputTokens,
    stopReason,
  })
}

/**
 * Dictate the provider error the next call whose text contains a key fails with,
 * in the envelope of the protocol it arrives in. It takes its place in the key's
 * queue between the answers, as dictated.
 *
 * @param {string} key The string the call's text has to contain.
 * @param {number} status The status of the error, 400–599.
 * @returns {Promise<void>}
 * @throws {Error} When the gateway refuses the dictation.
 */
export async function dictateExternalModelError(key, status) {
  await postToGateway('/external-model/test/error', { key, status })
}

/**
 * Dictate the verdict the external model gives on the next moderation check that
 * mentions a key: the raw `{allow, reason}` answer the framework moderator parses,
 * as `dictateModerationVerdict` dictates it to the local model.
 *
 * @param {string} key The string the moderated text, name or file name contains.
 * @param {boolean} allow Whether the model approves the check.
 * @param {string} reason The model's raw reason.
 * @param {ExternalModelAnswerOptions} [usage] Counts and the stop reason the answer reports.
 * @returns {Promise<void>}
 * @throws {Error} When the gateway refuses the dictation.
 */
export async function dictateExternalModerationVerdict(
  key,
  allow,
  reason,
  usage = {},
) {
  await dictateExternalModelAnswer(
    key,
    JSON.stringify({ allow, reason }),
    usage,
  )
}

/**
 * @typedef {object} ExternalModelRequest
 * @property {number} ordinal Gateway arrival order within this key.
 * @property {string} key The exact test key under observation.
 * @property {'openai' | 'compatible' | 'claude'} destination The destination whose entrance the call arrived at.
 * @property {'chat-completions' | 'messages'} protocol The protocol of that entrance.
 * @property {string | null} model The model the call asked for, null when it named none as a string.
 * @property {string | null} credential The `credentialId` of the credential the call carried, null without one.
 * @property {string[]} imageHashes SHA-256 of decoded provider image bytes, empty for text.
 */

/**
 * Read actual arrivals for one owned key. Empty is evidence only after the
 * caller's causal checkpoint; this function introduces no wait or retry.
 * Preserve the gateway's ordinals and reject duplicated or reversed arrivals,
 * and an arrival whose protocol is not the one of its destination.
 *
 * @param {string} key Nonsecret key coined by this test.
 * @returns {Promise<ExternalModelRequest[]>} Ordered, validated arrivals.
 * @throws {Error} On transport, HTTP, JSON or observation-schema failure.
 */
export async function readExternalModelRequests(key) {
  requireExternalModelKey(key)
  const path = `/external-model/test/requests?${new URLSearchParams({ key })}`
  const response = await globalThis.fetch(`${STAND_GATEWAY_URL}${path}`)
  if (response.status !== 200)
    throw new Error(`stand external model refused requests: ${response.status}`)
  const arrivals = await response.json()
  if (!Array.isArray(arrivals))
    throw new Error(
      'Invalid external model request observations: expected a list',
    )
  let previous = 0
  return arrivals.map((arrival) => {
    if (
      !arrival ||
      typeof arrival !== 'object' ||
      Array.isArray(arrival) ||
      Object.keys(arrival).sort().join() !==
        'credential,destination,imageHashes,key,model,ordinal,protocol' ||
      !Number.isSafeInteger(arrival.ordinal) ||
      arrival.ordinal <= previous ||
      arrival.key !== key ||
      !Object.hasOwn(PROTOCOL_OF_DESTINATION, arrival.destination) ||
      arrival.protocol !== PROTOCOL_OF_DESTINATION[arrival.destination] ||
      (arrival.model !== null && typeof arrival.model !== 'string') ||
      (arrival.credential !== null &&
        (typeof arrival.credential !== 'string' ||
          !/^[a-f0-9]{8}$/.test(arrival.credential))) ||
      !Array.isArray(arrival.imageHashes) ||
      !arrival.imageHashes.every(
        (hash) => typeof hash === 'string' && /^[a-f0-9]{64}$/.test(hash),
      )
    )
      throw new Error('Invalid external model request observation')
    previous = arrival.ordinal
    return {
      ordinal: arrival.ordinal,
      key: arrival.key,
      destination: arrival.destination,
      protocol: arrival.protocol,
      model: arrival.model,
      credential: arrival.credential,
      imageHashes: [...arrival.imageHashes],
    }
  })
}

/**
 * Forget only this key's arrivals, unspent answers and errors, and the behavior
 * declared for it on the three entrances. Cleanup is idempotent at the gateway;
 * a failed acknowledgement still fails the test, so an unavailable API cannot
 * pass as successful cleanup.
 *
 * @param {string} key Nonsecret key owned by this test.
 * @returns {Promise<void>}
 * @throws {Error} On transport, HTTP, JSON or acknowledgement-schema failure.
 */
export async function forgetExternalModelKey(key) {
  requireExternalModelKey(key)
  const response = await globalThis.fetch(
    `${STAND_GATEWAY_URL}/external-model/test/forget`,
    {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ key }),
    },
  )
  if (response.status !== 200)
    throw new Error(`stand external model refused forget: ${response.status}`)
  const reply = await response.json()
  if (
    !reply ||
    typeof reply !== 'object' ||
    Array.isArray(reply) ||
    Object.keys(reply).join() !== 'ok' ||
    reply.ok !== true
  )
    throw new Error('Invalid external model forget acknowledgement')
}

/**
 * The fingerprint an observation names a credential by: the first eight hex
 * characters of its SHA-256, so a spec can tell which credential a call carried
 * without the gateway keeping it.
 *
 * @param {string} value The credential the spec gave the product — the Bearer value or the `x-api-key`.
 * @returns {string} The fingerprint an observation carries for it.
 */
export function credentialId(value) {
  return createHash('sha256')
    .update(value)
    .digest('hex')
    .slice(0, CREDENTIAL_ID_CHARS)
}

/** Refuse an unscoped request before it reaches the gateway. */
function requireExternalModelKey(key) {
  if (typeof key !== 'string' || key === '')
    throw new Error('An external model observation needs a nonempty test key')
}
