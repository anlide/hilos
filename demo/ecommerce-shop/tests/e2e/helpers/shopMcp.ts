import type { APIRequestContext, Expect } from '@playwright/test'

const PROTOCOL_VERSION = '2026-07-28'

/** What a tool answered, once both forms of its content are known to agree. */
export interface ShopMcpAnswer {
  readonly isError: boolean
  readonly structuredContent: Record<string, unknown>
}

/**
 * Talk to the shop's public MCP address the way a guest's AI does: one HTTP
 * client, a new JSON-RPC id for every request and no session of a browser.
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
    const response = await request.post('/mcp', {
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
    })

    expect(response.status()).toBe(200)
    const reply = await response.json()
    expect(reply).toEqual({ jsonrpc: '2.0', id, result: expect.any(Object) })
    return reply.result
  }

  /** Name the tools of the short list, in the order the shop sends them. */
  const listToolNames = async (): Promise<string[]> => {
    const result = await send('tools/list', {})
    expect(result).toMatchObject({
      resultType: 'complete',
      tools: expect.any(Array),
    })
    return (result.tools as Array<{ name: string }>).map(({ name }) => name)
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
    expect(result).toEqual({
      resultType: 'complete',
      isError: expect.any(Boolean),
      structuredContent: expect.any(Object),
      content: [{ type: 'text', text: expect.any(String) }],
    })
    const { isError, structuredContent, content } = result as {
      isError: boolean
      structuredContent: Record<string, unknown>
      content: [{ text: string }]
    }
    expect(JSON.parse(content[0].text)).toEqual(structuredContent)
    return { isError, structuredContent }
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

  return { listToolNames, callTool, runRead }
}
