import { readFileSync } from 'node:fs'
import http from 'node:http'
import https from 'node:https'
import { createRequire } from 'node:module'
import { dirname, resolve } from 'node:path'

import {
  Client,
  StreamableHTTPClientTransport,
  type DiscoverResult,
} from '@modelcontextprotocol/client'
import type { APIRequestContext, Expect } from '@playwright/test'

import { STAND_MASTER_COOKIE } from '../../../../../framework/frontend/e2e/index.js'
import {
  createStandMcpFetch,
  standMcpUrl,
} from '../../../../../framework/frontend/scripts/standMcpFetch.mjs'

const PROTOCOL_VERSION = '2026-07-28'
const EXPECTED_SDK_VERSION = '2.6.0'
const MCP_CLIENT_PACKAGE = '@modelcontextprotocol/client'
const STAND_HTTP_RESERVED_HEADERS = new Set([
  'authorization',
  'cookie',
  'host',
  'origin',
])

const require = createRequire(import.meta.url)

/** JSON-RPC request identifier allowed by the direct MCP helper. */
export type ShopMcpRequestId = string | number

/** Headers and JSON-RPC body of one direct `POST /mcp` request. */
export interface ShopMcpDirectRequest {
  readonly path: '/mcp'
  readonly headers: Readonly<Record<string, string>>
  readonly data: {
    readonly jsonrpc: '2.0'
    readonly id: ShopMcpRequestId
    readonly method: string
    readonly params: Record<string, unknown>
  }
}

/** Target stand connection details for direct, sessionless HTTP requests. */
export interface StandHttpTarget {
  readonly baseURL: string
  readonly ignoreHTTPSErrors?: boolean
  readonly timeoutMs?: number
}

/** One direct, sessionless, non-redirecting HTTP request to the stand entry. */
export interface StandHttpRequestOptions {
  readonly method: 'GET' | 'POST'
  readonly path: string
  readonly host: string
  readonly origin?: string
  readonly standMaster?: string
  readonly headers?: Readonly<Record<string, string>>
  readonly body?: string
}

/** Raw HTTP answer from the stand entry without following redirects. */
export interface StandHttpResponse {
  readonly status: number
  readonly headers: http.IncomingHttpHeaders
  readonly body: string
}

/** Options for one raw, sessionless `POST /mcp` call through the stand entry. */
export interface DirectShopMcpRequestOptions {
  readonly id: ShopMcpRequestId
  readonly method: string
  readonly params?: Record<string, unknown>
  readonly host: string
  readonly origin?: string
  readonly standMaster?: string
  readonly headers?: Readonly<Record<string, string>>
}

/**
 * Build the headers and JSON-RPC body for a direct `POST /mcp` call.
 *
 * @param options Request id, MCP method, method params, and optional extra headers.
 */
export function buildShopMcpDirectRequest(options: {
  readonly id: ShopMcpRequestId
  readonly method: string
  readonly params?: Record<string, unknown>
  readonly headers?: Readonly<Record<string, string>>
}): ShopMcpDirectRequest {
  const { id, method, params = {}, headers = {} } = options
  return {
    path: '/mcp',
    headers: {
      'MCP-Protocol-Version': PROTOCOL_VERSION,
      'Mcp-Method': method,
      ...headers,
    },
    data: {
      jsonrpc: '2.0',
      id,
      method,
      params: {
        ...params,
        _meta: {
          'io.modelcontextprotocol/protocolVersion': PROTOCOL_VERSION,
          'io.modelcontextprotocol/clientCapabilities': {},
        },
      },
    },
  }
}

/**
 * Send one raw HTTP request to the stand entry without cookies, session state,
 * or redirect following. Only an explicit `standMaster` adds the single
 * `hilos_stand_master` cookie, and `Origin` is sent only when supplied.
 *
 * @param target Stand entry base URL and TLS/timeout options.
 * @param options HTTP method, path, explicit Host, optional Origin, optional stand master, headers, and body.
 */
export async function sendStandHttpRequest(
  target: StandHttpTarget,
  options: StandHttpRequestOptions,
): Promise<StandHttpResponse> {
  const url = new URL(options.path, target.baseURL)
  if (url.protocol !== 'http:' && url.protocol !== 'https:') {
    throw new Error(`Unsupported stand HTTP protocol: ${url.protocol}`)
  }

  const headers: Record<string, string> = {}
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
    headers.Cookie = `${STAND_MASTER_COOKIE}=${options.standMaster}`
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
            rejectUnauthorized: target.ignoreHTTPSErrors !== true,
          })
        : http.request(url, {
            method: options.method,
            headers,
            agent: false,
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
      const chunks: Buffer[] = []
      response.on('data', (chunk: Buffer | string) => {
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
 * Send one direct `POST /mcp` request without a session or redirects and
 * return the raw HTTP response (status, headers, and body) unchanged.
 *
 * @param target Stand entry base URL and TLS/timeout options.
 * @param options JSON-RPC id, MCP method/params, Host, optional Origin, and optional stand master.
 */
export async function sendDirectShopMcpRequest(
  target: StandHttpTarget,
  options: DirectShopMcpRequestOptions,
): Promise<StandHttpResponse> {
  const direct = buildShopMcpDirectRequest({
    id: options.id,
    method: options.method,
    params: options.params,
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      ...options.headers,
    },
  })
  return sendStandHttpRequest(target, {
    method: 'POST',
    path: direct.path,
    host: options.host,
    origin: options.origin,
    standMaster: options.standMaster,
    headers: direct.headers,
    body: JSON.stringify(direct.data),
  })
}

/** What a tool answered, once both forms of its content are known to agree. */
export interface ShopMcpAnswer {
  readonly isError: boolean
  readonly structuredContent: Record<string, unknown>
}

/** Wire-level facts observed on one JSON-RPC exchange with the shop's /mcp. */
export interface ShopMcpWireExchange {
  readonly method: string
  readonly id: string | number
  readonly status: number
  readonly resultType: string
}

/** Connection facts confirmed once by the official MCP SDK handshake. */
export interface ShopMcpLiveConnection {
  readonly sdkVersion: string
  readonly protocolVersion: string
  readonly discover: DiscoverResult
}

/**
 * Read the installed `@modelcontextprotocol/client` version from its package
 * manifest without relying on a package-exports entry for `package.json`.
 */
function installedMcpClientVersion(): string {
  const entryPath = require.resolve(MCP_CLIENT_PACKAGE)
  const manifestPath = resolve(dirname(entryPath), '..', 'package.json')
  const manifest = JSON.parse(readFileSync(manifestPath, 'utf8')) as {
    name?: unknown
    version?: unknown
  }
  if (
    manifest.name !== MCP_CLIENT_PACKAGE ||
    typeof manifest.version !== 'string'
  ) {
    throw new Error(`Unexpected MCP client package manifest at ${manifestPath}`)
  }
  return manifest.version
}

/**
 * Check the agreed `tools/call` payload shape after both JSON forms are parsed.
 *
 * @param expect The calling spec's Playwright expect.
 * @param result Parsed tool result (with or without wire `resultType`).
 * @param options Whether wire `resultType: 'complete'` must still be present on `result`.
 */
function assertToolAnswer(
  expect: Expect,
  result: unknown,
  options: { requireResultType: boolean },
): ShopMcpAnswer {
  const expectedShape: Record<string, unknown> = {
    isError: expect.any(Boolean),
    structuredContent: expect.any(Object),
    content: [{ type: 'text', text: expect.any(String) }],
  }
  if (options.requireResultType) {
    expectedShape.resultType = 'complete'
  }
  expect(result).toEqual(expectedShape)
  const { isError, structuredContent, content } = result as {
    isError: boolean
    structuredContent: Record<string, unknown>
    content: [{ type: 'text'; text: string }]
  }
  expect(JSON.parse(content[0].text)).toEqual(structuredContent)
  return { isError, structuredContent }
}

/**
 * Talk to the shop's public MCP address directly over HTTP without discovery:
 * used by the direct-request specs (`shop-front.spec.ts` and
 * `admin-products.spec.ts`).
 *
 * @param expect The calling spec's Playwright expect.
 * @param request The spec's own request context, which shares no cookies with its pages.
 */
export function createShopMcpClient(
  expect: Expect,
  request: APIRequestContext,
) {
  let requests = 0

  const send = async (
    method: string,
    params: Record<string, unknown>,
    headers: Record<string, string> = {},
  ): Promise<Record<string, unknown>> => {
    requests += 1
    const id = `shop-mcp-${requests}`
    const direct = buildShopMcpDirectRequest({ id, method, params, headers })
    const response = await request.post(direct.path, {
      headers: { ...direct.headers },
      data: direct.data,
    })

    expect(response.status()).toBe(200)
    const reply = await response.json()
    expect(reply).toEqual({ jsonrpc: '2.0', id, result: expect.any(Object) })
    return reply.result
  }

  /**
   * Call a tool of the short list by its own name.
   *
   * @param name The tool name, repeated in the request header.
   * @param args The arguments of the tool.
   */
  const callTool = async (
    name: string,
    args: Record<string, unknown>,
  ): Promise<ShopMcpAnswer> => {
    const result = await send(
      'tools/call',
      { name, arguments: args },
      { 'Mcp-Name': name },
    )
    return assertToolAnswer(expect, result, { requireResultType: true })
  }

  /**
   * Run a read operation that the short list leaves out.
   *
   * @param operation The exact operation name.
   * @param params The parameters of the operation.
   */
  const runRead = (
    operation: string,
    params: Record<string, unknown>,
  ): Promise<ShopMcpAnswer> => callTool('run_read', { operation, params })

  return { callTool, runRead }
}

/**
 * Connect the official `@modelcontextprotocol/client` SDK to the stand's
 * primary `/mcp` endpoint over `StreamableHTTPClientTransport`, pinning
 * revision `2026-07-28` through `server/discover` with no fallback, no
 * reconnect, and no browser cookies or `Authorization`.
 *
 * Register `cleanup.defer(() => mcp.close())` before calling `connect()`.
 *
 * @param expect The calling spec's Playwright expect.
 * @param request The spec's own isolated Playwright request context.
 * @param options Request timeout bounded to the test timeout.
 */
export function createLiveShopMcpClient(
  expect: Expect,
  request: APIRequestContext,
  options: { timeoutMs: number },
) {
  const { timeoutMs } = options
  const standFetch = createStandMcpFetch(request, { timeoutMs })
  const exchanges: ShopMcpWireExchange[] = []
  const transportErrors: Error[] = []
  let connected = false

  const observedFetch = async (
    url: string | URL,
    init?: RequestInit,
  ): Promise<Response> => {
    const outgoingHeaders = new Headers(init?.headers)
    expect(outgoingHeaders.has('authorization')).toBe(false)
    expect(outgoingHeaders.has('cookie')).toBe(false)
    expect(typeof init?.body).toBe('string')
    const sent = JSON.parse(init?.body as string) as {
      jsonrpc?: unknown
      id?: unknown
      method?: unknown
    }
    expect(sent.jsonrpc).toBe('2.0')
    expect(typeof sent.method).toBe('string')
    expect(typeof sent.id === 'string' || typeof sent.id === 'number').toBe(
      true,
    )

    const response = await standFetch(url, init)

    expect(response.status).toBe(200)
    const reply = JSON.parse(await response.clone().text()) as {
      jsonrpc?: unknown
      id?: unknown
      result?: { resultType?: unknown }
    }
    expect(reply).toEqual({
      jsonrpc: '2.0',
      id: sent.id,
      result: expect.any(Object),
    })
    expect(reply.result).toMatchObject({ resultType: 'complete' })

    exchanges.push({
      method: sent.method as string,
      id: sent.id as string | number,
      status: response.status,
      resultType: reply.result?.resultType as string,
    })

    return response
  }

  const transport = new StreamableHTTPClientTransport(standMcpUrl(), {
    fetch: observedFetch,
  })
  const client = new Client(
    { name: 'hilos-ecommerce-shop-e2e', version: '1.0.0' },
    {
      versionNegotiation: {
        mode: { pin: PROTOCOL_VERSION },
      },
    },
  )
  client.onerror = (error) => {
    transportErrors.push(error)
  }

  /**
   * Perform the single pinned `2026-07-28` handshake via `server/discover` and
   * confirm client version, protocol revision, and advertised `tools`.
   */
  const connect = async (): Promise<ShopMcpLiveConnection> => {
    if (connected) {
      throw new Error('Live shop MCP client must connect only once')
    }
    connected = true
    const sdkVersion = installedMcpClientVersion()
    expect(sdkVersion).toBe(EXPECTED_SDK_VERSION)

    await client.connect(transport, { timeout: timeoutMs })

    expect(transportErrors).toEqual([])
    const negotiated = client.getNegotiatedProtocolVersion()
    expect(negotiated).toBe(PROTOCOL_VERSION)
    expect(client.getProtocolEra()).toBe('modern')
    expect(exchanges).toEqual([
      {
        method: 'server/discover',
        id: expect.anything(),
        status: 200,
        resultType: 'complete',
      },
    ])

    const discover = client.getDiscoverResult()
    expect(discover).toBeDefined()
    expect(discover?.supportedVersions).toContain(PROTOCOL_VERSION)
    expect(discover?.capabilities?.tools).toBeDefined()
    expect(client.getServerCapabilities()?.tools).toBeDefined()

    return {
      sdkVersion,
      protocolVersion: negotiated as string,
      discover: discover as DiscoverResult,
    }
  }

  /** Name the tools of the short list, in the order the shop sends them. */
  const listToolNames = async (): Promise<string[]> => {
    const before = exchanges.length
    const { tools } = await client.listTools(undefined, { timeout: timeoutMs })
    expect(exchanges).toHaveLength(before + 1)
    expect(exchanges[before].method).toBe('tools/list')
    expect(transportErrors).toEqual([])
    return tools.map(({ name }) => name)
  }

  /**
   * Call a tool of the short list through the SDK. Wire `resultType=complete`
   * is checked before the SDK strips it during `CallToolResult` parsing.
   *
   * @param name The tool name.
   * @param args The arguments of the tool.
   */
  const callTool = async (
    name: string,
    args: Record<string, unknown>,
  ): Promise<ShopMcpAnswer> => {
    const before = exchanges.length
    const result = await client.callTool(
      { name, arguments: args },
      { timeout: timeoutMs },
    )
    expect(exchanges).toHaveLength(before + 1)
    expect(exchanges[before].method).toBe('tools/call')
    expect(transportErrors).toEqual([])
    return assertToolAnswer(expect, result, { requireResultType: false })
  }

  /**
   * Run a read operation that the short list leaves out.
   *
   * @param operation The exact operation name.
   * @param params The parameters of the operation.
   */
  const runRead = (
    operation: string,
    params: Record<string, unknown>,
  ): Promise<ShopMcpAnswer> => callTool('run_read', { operation, params })

  /** Close the SDK client and its underlying HTTP transport. */
  const close = async (): Promise<void> => {
    try {
      await client.close()
    } finally {
      await transport.close()
    }
  }

  return { connect, listToolNames, callTool, runRead, close, exchanges }
}
