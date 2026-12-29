// Shared network bridge from an MCP SDK transport's fetch hook to a test's
// isolated Playwright APIRequestContext.fetch.
//
// Nothing here imports Playwright at runtime or alters global TLS state: the
// demo test context already accepts the stand's self-signed certificate and
// carries no browser page cookies. Only the stand's primary /mcp endpoint is
// allowed, and Authorization/Cookie headers are refused on this guest bridge.

import { Buffer } from 'node:buffer'
import { URL } from 'node:url'

import { standAddresses } from './standAddresses.mjs'

const MCP_PATH = '/mcp'

const FORBIDDEN_HEADERS = new Set(['authorization', 'cookie'])

/**
 * Minimal subset of Playwright's APIResponse needed by the bridge, so this
 * module stays free of any import from `@playwright/test`.
 *
 * @typedef {object} StandMcpApiResponse
 * @property {() => number} status
 * @property {() => string} statusText
 * @property {() => Array<{ name: string, value: string }>} headersArray
 * @property {() => Promise<Uint8Array>} body
 * @property {() => Promise<void>} dispose
 */

/**
 * Minimal subset of Playwright's APIRequestContext needed by the bridge.
 *
 * @typedef {object} StandMcpRequestContext
 * @property {(url: string, options?: {
 *   method?: string,
 *   headers?: Record<string, string>,
 *   data?: string | Buffer,
 *   maxRedirects?: number,
 *   maxRetries?: number,
 *   failOnStatusCode?: boolean,
 *   signal?: AbortSignal,
 *   timeout?: number,
 * }) => Promise<StandMcpApiResponse>} fetch
 */

/**
 * Options for creating a stand MCP fetch bridge.
 *
 * @typedef {object} StandMcpFetchOptions
 * @property {number} timeoutMs Maximum time in milliseconds for one HTTP call, bounded by the test timeout.
 */

/**
 * Resolve the stand's primary public MCP URL from BASE_URL.
 *
 * @returns {URL} The primary origin's `/mcp` URL.
 */
export function standMcpUrl() {
  return new URL(MCP_PATH, standAddresses().primary)
}

/**
 * Create a Fetch-compatible function that forwards MCP SDK HTTP calls through
 * an isolated Playwright `request.fetch` context to the stand's primary `/mcp`
 * endpoint without rewriting JSON-RPC bodies or forging responses.
 *
 * @param {StandMcpRequestContext} request The test's isolated Playwright request context.
 * @param {StandMcpFetchOptions} options Bounds for each forwarded HTTP call.
 * @returns {(url: string | URL, init?: RequestInit) => Promise<Response>}
 */
export function createStandMcpFetch(request, options) {
  if (typeof request?.fetch !== 'function') {
    throw new Error('standMcpFetch requires a request context with fetch()')
  }
  const timeoutMs = options?.timeoutMs
  if (
    typeof timeoutMs !== 'number' ||
    !Number.isFinite(timeoutMs) ||
    timeoutMs <= 0
  ) {
    throw new Error('standMcpFetch requires a positive finite timeoutMs')
  }

  const endpoint = standMcpUrl()

  return async function standMcpFetch(url, init) {
    const target = resolveTargetUrl(url)
    if (target.href !== endpoint.href) {
      throw new Error(
        `standMcpFetch allows only ${endpoint.href}, got ${target.href}`,
      )
    }

    const headers = forwardHeaders(init?.headers)
    const data = forwardBody(init?.body)

    /**
     * @type {{
     *   method?: string,
     *   headers?: Record<string, string>,
     *   data?: string | Buffer,
     *   maxRedirects: number,
     *   maxRetries: number,
     *   failOnStatusCode: boolean,
     *   signal?: AbortSignal,
     *   timeout: number,
     * }}
     */
    const requestOptions = {
      maxRedirects: 0,
      maxRetries: 0,
      failOnStatusCode: false,
      timeout: timeoutMs,
    }
    if (init?.method !== undefined) requestOptions.method = init.method
    if (headers !== undefined) requestOptions.headers = headers
    if (data !== undefined) requestOptions.data = data
    if (init?.signal !== undefined && init.signal !== null) {
      requestOptions.signal = init.signal
    }

    const apiResponse = await request.fetch(endpoint.href, requestOptions)
    let status
    let statusText
    let responseHeaders
    let bytes
    try {
      status = apiResponse.status()
      statusText = apiResponse.statusText()
      responseHeaders = new globalThis.Headers()
      for (const { name, value } of apiResponse.headersArray()) {
        responseHeaders.append(name, value)
      }
      bytes = await apiResponse.body()
    } finally {
      await apiResponse.dispose()
    }

    const nullBodyStatus = status === 204 || status === 205 || status === 304
    const body =
      nullBodyStatus && bytes.byteLength === 0 ? null : new Uint8Array(bytes)

    return new globalThis.Response(body, {
      status,
      statusText,
      headers: responseHeaders,
    })
  }
}

/**
 * Parse a Fetch target into a URL.
 *
 * @param {string | URL} input Fetch target passed by the SDK transport.
 * @returns {URL}
 */
function resolveTargetUrl(input) {
  if (input instanceof URL) return input
  if (typeof input === 'string') return new URL(input)
  throw new Error('standMcpFetch expects a string or URL target')
}

/**
 * Convert Fetch headers to a plain map without changing values, refusing
 * Authorization and Cookie headers on the guest MCP path.
 *
 * @param {HeadersInit | undefined} input Outgoing headers from the SDK transport.
 * @returns {Record<string, string> | undefined}
 */
function forwardHeaders(input) {
  if (input === undefined) return undefined
  /** @type {Record<string, string>} */
  const forwarded = {}
  const entries = new globalThis.Headers(input)
  entries.forEach((value, name) => {
    if (FORBIDDEN_HEADERS.has(name)) {
      throw new Error(
        `standMcpFetch refuses the ${name} header on the guest stand MCP endpoint`,
      )
    }
    forwarded[name] = value
  })
  return forwarded
}

/**
 * Convert a Fetch body to the exact string or Buffer for Playwright's request.
 *
 * @param {BodyInit | null | undefined} body Outgoing body from the SDK transport.
 * @returns {string | Buffer | undefined}
 */
function forwardBody(body) {
  if (body === undefined || body === null) return undefined
  if (typeof body === 'string') return body
  if (Buffer.isBuffer(body)) return body
  if (body instanceof ArrayBuffer) return Buffer.from(body)
  if (ArrayBuffer.isView(body)) {
    return Buffer.from(body.buffer, body.byteOffset, body.byteLength)
  }
  throw new Error('standMcpFetch forwards only string or binary request bodies')
}
