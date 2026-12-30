import { Buffer } from 'node:buffer'
import { randomUUID } from 'node:crypto'
import http from 'node:http'
import https from 'node:https'
import { URL } from 'node:url'

const STAND_HTTP_RESERVED_HEADERS = new Set([
  'authorization',
  'cookie',
  'host',
  'origin',
])

/**
 * @typedef {{baseURL: string, ignoreHTTPSErrors?: boolean, timeoutMs?: number}} StandHttpTarget
 * @typedef {{method: 'GET' | 'POST', path: string, host: string, origin?: string,
 *   standMaster?: string, headers?: Readonly<Record<string, string>>, body?: string,
 *   signal?: AbortSignal}} StandHttpRequestOptions
 * @typedef {{status: number, headers: http.IncomingHttpHeaders, body: string}} StandHttpResponse
 */

/**
 * Send one raw HTTP request to the stand entry without cookies, session state,
 * or redirect following. Only an explicit `standMaster` adds the single
 * `hilos_stand_master` cookie, and `Origin` is sent only when supplied.
 *
 * @param {StandHttpTarget} target Stand entry base URL and TLS/timeout options.
 * @param {StandHttpRequestOptions} options HTTP method, path, explicit Host, optional Origin, optional stand master, headers, body, and abort signal.
 * @param {string} masterCookie Stand master selector cookie name.
 * @returns {Promise<StandHttpResponse>}
 */
export async function sendStandHttpRequest(target, options, masterCookie) {
  const url = new URL(options.path, target.baseURL)
  if (url.protocol !== 'http:' && url.protocol !== 'https:') {
    throw new Error(`Unsupported stand HTTP protocol: ${url.protocol}`)
  }

  /** @type {Record<string, string>} */
  const headers = {}
  if (options.headers !== undefined) {
    for (const [name, value] of Object.entries(options.headers)) {
      if (STAND_HTTP_RESERVED_HEADERS.has(name.toLowerCase())) {
        throw new Error(
          `Pass ${name} through dedicated StandHttpRequestOptions fields`,
        )
      }
      headers[name] = value
    }
  }
  headers.Host = options.host
  if (options.origin !== undefined) {
    headers.Origin = options.origin
  }
  if (options.standMaster !== undefined) {
    if (!/^[a-zA-Z0-9_-]+$/.test(options.standMaster)) {
      throw new Error(`Invalid stand master: ${options.standMaster}`)
    }
    headers.Cookie = `${masterCookie}=${options.standMaster}`
  }
  if (options.body !== undefined) {
    headers['Content-Length'] = String(Buffer.byteLength(options.body, 'utf8'))
  }

  return new Promise((resolveResponse, reject) => {
    const request =
      url.protocol === 'https:'
        ? https.request(url, {
            method: options.method,
            headers,
            agent: false,
            signal: options.signal,
            rejectUnauthorized: target.ignoreHTTPSErrors !== true,
          })
        : http.request(url, {
            method: options.method,
            headers,
            agent: false,
            signal: options.signal,
          })

    if (target.timeoutMs !== undefined) {
      request.setTimeout(target.timeoutMs, () => {
        request.destroy(
          new Error(
            `Stand HTTP ${options.method} ${options.path} timed out after ${target.timeoutMs}ms`,
          ),
        )
      })
    }

    request.on('response', (response) => {
      /** @type {Buffer[]} */
      const chunks = []
      response.on('data', (chunk) => {
        chunks.push(typeof chunk === 'string' ? Buffer.from(chunk) : chunk)
      })
      response.on('error', reject)
      response.on('end', () => {
        if (response.statusCode === undefined) {
          reject(
            new Error(
              `Stand HTTP ${options.method} ${options.path} returned no status code`,
            ),
          )
          return
        }
        resolveResponse({
          status: response.statusCode,
          headers: response.headers,
          body: Buffer.concat(chunks).toString('utf8'),
        })
      })
    })
    request.on('error', reject)
    if (options.body !== undefined) {
      request.write(options.body, 'utf8')
    }
    request.end()
  })
}

/**
 * Route one guest MCP request through the selected master at the stand entry.
 *
 * @param {StandHttpTarget} target Connection settings for the stand entry.
 * @param {{master: string, masterCookie: string}} route Master and its selector cookie name.
 * @param {(upstream: string | string[] | undefined) => void} checkMaster Checks the response's upstream.
 */
export function createClusterMcpTransport(target, route, checkMaster) {
  const host = new URL(target.baseURL).host

  /**
   * @param {{path: string, headers: Readonly<Record<string, string>>, data: object}} direct Assembled MCP request.
   * @param {AbortSignal} [signal] Cancels this request's socket.
   */
  return async (direct, signal) => {
    const response = await sendStandHttpRequest(
      target,
      {
        method: 'POST',
        path: direct.path,
        host,
        standMaster: route.master,
        headers: { ...direct.headers, 'Content-Type': 'application/json' },
        body: JSON.stringify(direct.data),
        signal,
      },
      route.masterCookie,
    )
    checkMaster(response.headers['x-hilos-stand-master'])
    return { status: response.status, json: () => JSON.parse(response.body) }
  }
}

/**
 * Address one reply hold on the node whose peer server sends the reply.
 *
 * @param {(command: string, payload: Record<string, unknown>) => Promise<Record<string, unknown>>} command Sends to that node's local command socket.
 * @param {string} target Site read operation whose reply can be held.
 */
export function createClusterMcpGate(command, target) {
  const token = randomUUID()
  /** @param {'arm' | 'status' | 'release' | 'cancel'} operation Gate operation. */
  const send = (operation) =>
    command('test:cluster:mcp:gate', {
      operation,
      token,
      ...(operation === 'arm' ? { target } : {}),
    })

  return {
    token,
    arm: () => send('arm'),
    status: () => send('status'),
    release: () => send('release'),
    cancel: () => send('cancel'),
  }
}
