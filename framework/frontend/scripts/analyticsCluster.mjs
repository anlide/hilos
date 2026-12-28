import { Buffer } from 'node:buffer'
import crypto from 'node:crypto'
import http from 'node:http'
import { isIPv4 } from 'node:net'

const SESSIONLESS_REQUEST_COMMAND = 'test:analytics:sessionless-request'
const SETTING_CHANGES_COMMAND = 'test:analytics:setting-changes'
const HTTP_PROBE_TIMEOUT_MS = 5000

/**
 * @typedef {(command: string, payload: Record<string, unknown>) => Promise<unknown>} SendCommand
 * @typedef {{ probeId: string, expectedIpSha256: string }} SessionlessRequestProbe
 */

/**
 * Send one guest GET to the stand node and capture the proof needed to read it.
 *
 * The connection goes to the node itself, past the proxy. The daemon answers only
 * requests that name an address from HILOS_ORIGINS, so `Host` carries that name.
 *
 * @param {object} options
 * @param {string} options.nodeIp IPv4 address of the selected node.
 * @param {string} options.host `Host` of the request: an address from the stand's HILOS_ORIGINS.
 * @param {number} options.port The node's direct HTTP port.
 * @param {number} [options.timeoutMs] Total time allowed for the response headers.
 * @returns {Promise<SessionlessRequestProbe>}
 */
export async function sendAnalyticsSessionlessRequest({
  nodeIp,
  host,
  port,
  timeoutMs = HTTP_PROBE_TIMEOUT_MS,
}) {
  if (!isIPv4(nodeIp)) {
    throw new Error('Analytics HTTP probe requires a node IPv4 address')
  }

  const probeId = crypto.randomBytes(16).toString('hex')
  const request = http.request({
    host: nodeIp,
    port,
    path: `/_hilos-test/analytics/${probeId}`,
    method: 'GET',
    agent: false,
    headers: {
      Host: host,
      'User-Agent': 'HilosTest/1.0',
      'Accept-Language': 'en-US,en;q=0.8',
    },
  })

  let deadline
  try {
    const sourceAddress = await new Promise((resolve, reject) => {
      deadline = globalThis.setTimeout(() => {
        reject(new Error('Analytics HTTP probe timed out'))
      }, timeoutMs)
      request.once('error', () => {
        reject(new Error('Analytics HTTP probe request failed'))
      })
      request.once('response', (response) => {
        if (response.statusCode !== 404) {
          reject(new Error('Analytics HTTP probe expected status 404'))
          return
        }
        const { remoteAddress, localAddress } = response.socket
        if (remoteAddress !== nodeIp) {
          reject(new Error('Analytics HTTP probe reached a different node'))
          return
        }
        if (!isIPv4(localAddress)) {
          reject(new Error('Analytics HTTP probe has no local IPv4 address'))
          return
        }
        resolve(localAddress)
      })
      request.end()
    })

    // The analytics command expects the IPv4 address in network byte order.
    const expectedIpSha256 = crypto
      .createHash('sha256')
      .update(probeId + '\0', 'ascii')
      .update(Buffer.from(sourceAddress.split('.').map(Number)))
      .digest('hex')
    return { probeId, expectedIpSha256 }
  } finally {
    globalThis.clearTimeout(deadline)
    request.destroy()
  }
}

/**
 * Read the single loaded row for a guest GET. An absent row may be read again
 * by the caller while waiting for the journal to load it.
 *
 * @param {SendCommand} sendCommand Bound stand command channel.
 * @param {SessionlessRequestProbe} probe Returned by the direct HTTP request.
 * @returns {Promise<'match' | 'absent'>}
 * @throws {Error} On a duplicate, a mismatch, a refusal, or an invalid reply.
 */
export async function readAnalyticsSessionlessRequest(sendCommand, probe) {
  const { probeId, expectedIpSha256 } = probe
  const result = await readAnalyticsReply(
    sendCommand,
    SESSIONLESS_REQUEST_COMMAND,
    { probeId, expectedIpSha256 },
    'result',
  )

  switch (result) {
    case 'match':
    case 'absent':
      return result
    case 'duplicate':
    case 'mismatch':
      throw new Error(`Analytics sessionless-request probe: ${result}`)
    default:
      throw new Error('Invalid analytics sessionless-request result')
  }
}

/**
 * @param {SendCommand} sendCommand Bound stand command channel.
 * @param {string} settingKey Key whose loaded changes to count.
 * @returns {Promise<number>}
 * @throws {Error} On a refusal or a reply without a nonnegative safe count.
 */
export async function countAnalyticsSettingChanges(sendCommand, settingKey) {
  const count = await readAnalyticsReply(
    sendCommand,
    SETTING_CHANGES_COMMAND,
    { settingKey },
    'count',
  )
  if (typeof count !== 'number' || !Number.isSafeInteger(count) || count < 0) {
    throw new Error('Invalid analytics setting-changes count')
  }
  return count
}

async function readAnalyticsReply(sendCommand, command, payload, field) {
  let reply
  try {
    reply = await sendCommand(command, payload)
  } catch {
    // Channel errors can carry server text or socket details.
    throw new Error(`Analytics command failed: ${command}`)
  }
  if (
    typeof reply !== 'object' ||
    reply === null ||
    Array.isArray(reply) ||
    Object.keys(reply).length !== 1 ||
    !Object.hasOwn(reply, field)
  ) {
    throw new Error(`Invalid analytics command reply: ${command}`)
  }
  return reply[field]
}
