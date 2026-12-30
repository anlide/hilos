import { expect, test as base } from '../../test.js'
import {
  attemptUpgrade,
  cleanupFixtures,
  clusterPlacementNode,
  deliveryObject,
  expectClusterLeaderAgents,
  expectClusterLeaderUnchanged,
  expectClusterSingleAgents,
  gotoPublicStatus,
  inspectClusterNode,
  markClusterAgentLogs,
  newClusterMasterPage,
  readClusterAgentHttpLogs,
  readClusterBrowserStand,
  removeStatusSubscribersIfAny,
  subscribeToStatus,
  uniqueEmail,
  watchClusterMasterUpgrades,
  watchDeliveryFrames,
  type ClusterAgentHttpExchange,
  type ClusterAgentHttpLog,
  type ClusterAgentLogMark,
  type TestCleanup,
} from '../../../../../../framework/frontend/e2e/index.js'
import { waitForMailTo } from '../../../../../../framework/frontend/scripts/standMailbox.mjs'
import {
  STATUS_CONFIRM_SUBJECT,
  statusMailLinks,
} from '../../../../../../framework/frontend/scripts/statusMail.mjs'
import {
  sendDirectShopMcpRequest,
  sendStandHttpRequest,
  type ShopMcpRequestId,
  type StandHttpResponse,
  type StandHttpTarget,
} from '../../helpers/shopMcp.js'
import { openCatalogAdmin } from '../catalog.js'

// spec-owner: demo — the shop's MCP tool list and cluster browser stand.

const test = base.extend<{ cleanup: TestCleanup }>({ cleanup: cleanupFixtures })
const stand = readClusterBrowserStand()

const SITE_MCP_AGENT_ID = 'hilos_site_mcp'
const STATUS_AGENT_ID = 'hilos_status'
const WEBAUTHN_PATH = '/.well-known/webauthn'
const MCP_PATH = '/mcp'
const EXPECTED_SHOP_MCP_TOOLS = [
  'find_operation',
  'run_read',
  'run_change',
  'run_delete',
  'shop_open_product',
] as const

/** Read and validate the expanded installation origins against the stand entry. */
function readDeclaredOrigins(entryBaseURL: string): {
  origins: readonly string[]
  primaryOrigin: string
  entryOrigin: string
  entryHost: string
  undeclaredPortOrigin: string
  undeclaredPortHost: string
} {
  const raw = process.env.HILOS_ORIGINS ?? ''
  expect(raw.trim(), 'HILOS_ORIGINS is present in the runner').not.toBe('')
  expect(
    raw,
    'HILOS_ORIGINS is expanded, not an unexpanded template',
  ).not.toContain('${')

  const origins = raw.split(',').map((entry) => entry.trim())
  expect(
    origins.length,
    'HILOS_ORIGINS declares a primary origin and at least one additional origin',
  ).toBeGreaterThanOrEqual(2)
  for (const origin of origins) {
    expect(origin, 'Each declared origin is canonical').toBe(
      new URL(origin).origin,
    )
  }
  expect(new Set(origins).size, 'Declared origins contain no duplicates').toBe(
    origins.length,
  )

  const primaryOrigin = origins[0]
  const entryUrl = new URL(entryBaseURL)
  const entryOrigin = entryUrl.origin
  const entryHost = entryUrl.host

  expect(
    origins.slice(1),
    'BASE_URL is listed among the additional declared origins',
  ).toContain(entryOrigin)
  expect(
    entryOrigin,
    'BASE_URL differs from the primary installation origin',
  ).not.toBe(primaryOrigin)

  const wrongPort = entryUrl.port === '8443' ? '8444' : '8443'
  const undeclaredPortOrigin = `${entryUrl.protocol}//${entryUrl.hostname}:${wrongPort}`
  const undeclaredPortHost = new URL(undeclaredPortOrigin).host
  expect(
    origins,
    'Misconfigured port address is not declared in HILOS_ORIGINS',
  ).not.toContain(undeclaredPortOrigin)

  return {
    origins,
    primaryOrigin,
    entryOrigin,
    entryHost,
    undeclaredPortOrigin,
    undeclaredPortHost,
  }
}

/** Verify that a direct `POST /mcp` `tools/list` call returned the shop tool list. */
function expectControlMcpToolsAnswer(
  response: StandHttpResponse,
  expectedUpstream: string,
  expectedId: ShopMcpRequestId,
  label: string,
): void {
  expect(response.status, `${label} HTTP status`).toBe(200)
  expect(
    response.headers['x-hilos-stand-master'],
    `${label} upstream master`,
  ).toBe(expectedUpstream)

  const reply = JSON.parse(response.body) as {
    jsonrpc?: unknown
    id?: unknown
    result?: {
      resultType?: unknown
      tools?: unknown
    }
  }
  expect(reply.jsonrpc, `${label} JSON-RPC version`).toBe('2.0')
  expect(reply.id, `${label} JSON-RPC id`).toBe(expectedId)
  expect(typeof reply.id, `${label} JSON-RPC id type`).toBe(typeof expectedId)
  expect(reply.result?.resultType, `${label} resultType`).toBe('complete')
  expect(Array.isArray(reply.result?.tools), `${label} tools list`).toBe(true)

  const toolNames = (reply.result?.tools as { name?: unknown }[]).map(
    (tool) => tool.name,
  )
  expect(toolNames, `${label} tool order`).toEqual([...EXPECTED_SHOP_MCP_TOOLS])
}

/** Verify that a refused HTTP request stayed on the chosen master and set no cookie. */
function expectHttpRefusal(
  response: StandHttpResponse,
  expectedStatus: 403 | 421,
  expectedUpstream: string,
  label: string,
): void {
  expect(response.status, `${label} refusal status`).toBe(expectedStatus)
  expect(
    response.headers['x-hilos-stand-master'],
    `${label} upstream master`,
  ).toBe(expectedUpstream)
  expect(
    response.headers['set-cookie'],
    `${label} must not emit Set-Cookie`,
  ).toBeUndefined()
}

/**
 * Wait for the exact cumulative count of matched `POST /mcp` take/answer pairs
 * on the leader's `hilos_site_mcp` journal while requiring zero activity on
 * every other cluster member over the whole marked interval.
 */
async function waitForLeaderMcpExchangeCount(
  marks: readonly ClusterAgentLogMark[],
  leaderNode: string,
  expectedCount: number,
  previousCorrelationIds: readonly string[],
): Promise<ClusterAgentHttpExchange> {
  let latestLogs!: Readonly<Record<string, ClusterAgentHttpLog>>
  await expect
    .poll(
      () => {
        latestLogs = readClusterAgentHttpLogs(marks)
        const leaderLog = latestLogs[leaderNode]
        const hasOtherNodeActivity = Object.entries(latestLogs).some(
          ([node, log]) =>
            node !== leaderNode &&
            (log.exchanges.length > 0 ||
              log.pendingTook.length > 0 ||
              log.unmatchedAnswered.length > 0),
        )
        return (
          hasOtherNodeActivity ||
          leaderLog.unmatchedAnswered.length > 0 ||
          (leaderLog.exchanges.length >= expectedCount &&
            leaderLog.pendingTook.length === 0)
        )
      },
      {
        message: `Waiting for ${expectedCount} matched POST /mcp pair(s) in ${SITE_MCP_AGENT_ID} log on leader ${leaderNode}`,
      },
    )
    .toBe(true)

  for (const [node, log] of Object.entries(latestLogs)) {
    if (node === leaderNode) {
      expect(
        log.pendingTook,
        `No unfinished HTTP: took on leader ${leaderNode}`,
      ).toEqual([])
      expect(
        log.unmatchedAnswered,
        `No unmatched HTTP: answered on leader ${leaderNode}`,
      ).toEqual([])
      expect(
        log.exchanges,
        `Exact POST /mcp exchange count on leader ${leaderNode}`,
      ).toHaveLength(expectedCount)
    } else {
      expect(log, `No ${SITE_MCP_AGENT_ID} HTTP activity on ${node}`).toEqual({
        exchanges: [],
        pendingTook: [],
        unmatchedAnswered: [],
      })
    }
  }

  const exchanges = latestLogs[leaderNode].exchanges
  expect(
    exchanges
      .slice(0, previousCorrelationIds.length)
      .map((exchange) => exchange.correlationId),
    'Prior server correlation ids stay intact in the interval',
  ).toEqual(previousCorrelationIds)

  const newest = exchanges[expectedCount - 1]
  expect(newest.method).toBe('POST')
  expect(newest.path).toBe(MCP_PATH)
  expect(newest.status).toBe(200)
  expect(newest.correlationId).toMatch(/^\S+$/)
  expect(
    previousCorrelationIds,
    'Each control POST /mcp receives a fresh server correlation id',
  ).not.toContain(newest.correlationId)
  return newest
}

/** Verify both confirmation and unsubscribe links point to the primary `/status` origin. */
function expectPrimaryStatusMailLinks(
  links: ReturnType<typeof statusMailLinks>,
  primaryOrigin: string,
  label: string,
): { confirmToken: string; unsubscribeToken: string } {
  const primaryUrl = new URL(primaryOrigin)
  const expectedStatusUrl = `${primaryOrigin}/status`
  expect(links.status, `${label} status link`).toBe(expectedStatusUrl)
  expect(links.confirm, `${label} confirm link present`).toEqual(
    expect.any(String),
  )

  const confirmUrl = new URL(links.confirm!)
  const unsubscribeUrl = new URL(links.unsubscribe)
  for (const [linkLabel, parsed] of [
    ['confirm', confirmUrl],
    ['unsubscribe', unsubscribeUrl],
  ] as const) {
    expect(parsed.protocol, `${label} ${linkLabel} protocol`).toBe(
      primaryUrl.protocol,
    )
    expect(parsed.hostname, `${label} ${linkLabel} hostname`).toBe(
      primaryUrl.hostname,
    )
    expect(parsed.port, `${label} ${linkLabel} port`).toBe(primaryUrl.port)
    expect(parsed.origin, `${label} ${linkLabel} origin`).toBe(primaryOrigin)
    expect(parsed.pathname, `${label} ${linkLabel} pathname`).toBe('/status')
    expect(parsed.search, `${label} ${linkLabel} query`).toBe('')
    expect(parsed.username, `${label} ${linkLabel} username`).toBe('')
    expect(parsed.password, `${label} ${linkLabel} password`).toBe('')
  }

  const confirmMatch = /^#status-confirm=([0-9a-f]{64})$/i.exec(confirmUrl.hash)
  const unsubscribeMatch = /^#status-unsubscribe=([0-9a-f]{64})$/i.exec(
    unsubscribeUrl.hash,
  )
  expect(
    confirmMatch,
    `${label} confirm fragment carries 64 hex chars`,
  ).not.toBeNull()
  expect(
    unsubscribeMatch,
    `${label} unsubscribe fragment carries 64 hex chars`,
  ).not.toBeNull()
  expect(
    confirmMatch![1],
    `${label} confirm and unsubscribe tokens differ`,
  ).not.toBe(unsubscribeMatch![1])

  return {
    confirmToken: confirmMatch![1],
    unsubscribeToken: unsubscribeMatch![1],
  }
}

test('cluster masters enforce installation addresses across HTTP, MCP, WebSocket and status mail', async ({
  browser,
  cleanup,
}, testInfo) => {
  const {
    origins,
    primaryOrigin,
    entryOrigin,
    entryHost,
    undeclaredPortOrigin,
    undeclaredPortHost,
  } = readDeclaredOrigins(stand.baseURL)

  const httpTarget: StandHttpTarget = {
    baseURL: stand.baseURL,
    ignoreHTTPSErrors: true,
    timeoutMs: testInfo.timeout,
  }
  const wsStand = {
    baseURL: stand.baseURL,
    ignoreHTTPSErrors: true,
  }

  const { leaderBefore, statusNode } =
    await test.step('confirm leader, term and live agent placements before requests', async () => {
      const inspectedLeader = await inspectClusterNode(stand, stand.leader)
      await expectClusterLeaderUnchanged(expect, stand, inspectedLeader)
      await expectClusterSingleAgents(expect, stand, [STATUS_AGENT_ID])
      const hostedStatusNode = await clusterPlacementNode(
        expect,
        stand,
        STATUS_AGENT_ID,
      )
      expect(
        stand.slaves,
        `${STATUS_AGENT_ID} runs on a worker slave`,
      ).toContain(hostedStatusNode)
      return { leaderBefore: inspectedLeader, statusNode: hostedStatusNode }
    })

  const emails = {
    follower: uniqueEmail(),
    leader: uniqueEmail(),
  } as const
  expect(
    emails.follower,
    'Follower and leader status subscriptions use distinct recipients',
  ).not.toBe(emails.leader)

  // Register teardown for both recipients in an independent administrator
  // context before any public subscription is sent.
  const cleanupAdmin = await openCatalogAdmin(
    browser,
    stand,
    stand.leader,
    cleanup,
  )
  cleanup.defer(() =>
    removeStatusSubscribersIfAny(expect, cleanupAdmin.page, [
      emails.follower,
      emails.leader,
    ]),
  )

  const mcpLogMarks = markClusterAgentLogs(stand, SITE_MCP_AGENT_ID)
  const observedCorrelationIds: string[] = []
  const seenMailTokens = new Set<string>()
  const entries = [
    {
      role: 'follower' as const,
      node: stand.follower,
      email: emails.follower,
      controlBeforeId: 'cluster-addr-follower-before',
      controlAfterId: 201,
    },
    {
      role: 'leader' as const,
      node: stand.leader,
      email: emails.leader,
      controlBeforeId: 'cluster-addr-leader-before',
      controlAfterId: 202,
    },
  ] as const

  const summaryEntries: Record<string, unknown>[] = []

  for (const entry of entries) {
    const { role, node, email, controlBeforeId, controlAfterId } = entry
    const expectedHttpUpstream = `${stand.nodeIps[node]}:8090`
    const expectedWsUpstream = `${stand.nodeIps[node]}:8092`

    const entrySummary =
      await test.step(`verify ${role} master (${node}) across HTTP, MCP, WebSocket and status mail`, async () => {
        const webauthnOk = await sendStandHttpRequest(httpTarget, {
          method: 'GET',
          path: WEBAUTHN_PATH,
          host: entryHost,
          standMaster: node,
        })
        expect(webauthnOk.status, `${role} valid webauthn status`).toBe(200)
        expect(
          webauthnOk.headers['x-hilos-stand-master'],
          `${role} valid webauthn upstream`,
        ).toBe(expectedHttpUpstream)
        expect(
          JSON.parse(webauthnOk.body),
          `${role} valid webauthn origins order`,
        ).toEqual({ origins })

        const mcpBefore = await sendDirectShopMcpRequest(httpTarget, {
          id: controlBeforeId,
          method: 'tools/list',
          host: entryHost,
          origin: primaryOrigin,
          standMaster: node,
        })
        expectControlMcpToolsAnswer(
          mcpBefore,
          expectedHttpUpstream,
          controlBeforeId,
          `${role} control POST /mcp with primary Origin`,
        )
        const beforeExchange = await waitForLeaderMcpExchangeCount(
          mcpLogMarks,
          stand.leader,
          observedCorrelationIds.length + 1,
          observedCorrelationIds,
        )
        observedCorrelationIds.push(beforeExchange.correlationId)
        // Site MCP starts on demand on the leader upon the first /mcp hand-off.
        await expectClusterLeaderAgents(expect, stand, [SITE_MCP_AGENT_ID])

        const webauthnWrongHost = await sendStandHttpRequest(httpTarget, {
          method: 'GET',
          path: WEBAUTHN_PATH,
          host: undeclaredPortHost,
          origin: primaryOrigin,
          standMaster: node,
        })
        expectHttpRefusal(
          webauthnWrongHost,
          421,
          expectedHttpUpstream,
          `${role} GET webauthn with misconfigured Host port`,
        )

        const webauthnWrongOrigin = await sendStandHttpRequest(httpTarget, {
          method: 'GET',
          path: WEBAUTHN_PATH,
          host: entryHost,
          origin: undeclaredPortOrigin,
          standMaster: node,
        })
        expectHttpRefusal(
          webauthnWrongOrigin,
          421,
          expectedHttpUpstream,
          `${role} GET webauthn with misconfigured Origin port`,
        )

        const webauthnWrongBoth = await sendStandHttpRequest(httpTarget, {
          method: 'GET',
          path: WEBAUTHN_PATH,
          host: undeclaredPortHost,
          origin: undeclaredPortOrigin,
          standMaster: node,
        })
        expectHttpRefusal(
          webauthnWrongBoth,
          421,
          expectedHttpUpstream,
          `${role} GET webauthn with misconfigured Host and Origin ports`,
        )

        const mcpWrongHost = await sendDirectShopMcpRequest(httpTarget, {
          id: `${role}-refused-host`,
          method: 'tools/list',
          host: undeclaredPortHost,
          origin: primaryOrigin,
          standMaster: node,
        })
        expectHttpRefusal(
          mcpWrongHost,
          421,
          expectedHttpUpstream,
          `${role} POST /mcp with misconfigured Host port`,
        )

        const mcpWrongOrigin = await sendDirectShopMcpRequest(httpTarget, {
          id: `${role}-refused-origin`,
          method: 'tools/list',
          host: entryHost,
          origin: undeclaredPortOrigin,
          standMaster: node,
        })
        expectHttpRefusal(
          mcpWrongOrigin,
          403,
          expectedHttpUpstream,
          `${role} POST /mcp with misconfigured Origin port`,
        )

        const mcpWrongBoth = await sendDirectShopMcpRequest(httpTarget, {
          id: `${role}-refused-both`,
          method: 'tools/list',
          host: undeclaredPortHost,
          origin: undeclaredPortOrigin,
          standMaster: node,
        })
        expectHttpRefusal(
          mcpWrongBoth,
          421,
          expectedHttpUpstream,
          `${role} POST /mcp with misconfigured Host and Origin ports`,
        )

        const mcpAfter = await sendDirectShopMcpRequest(httpTarget, {
          id: controlAfterId,
          method: 'tools/list',
          host: entryHost,
          standMaster: node,
        })
        expectControlMcpToolsAnswer(
          mcpAfter,
          expectedHttpUpstream,
          controlAfterId,
          `${role} control POST /mcp without Origin`,
        )
        const afterExchange = await waitForLeaderMcpExchangeCount(
          mcpLogMarks,
          stand.leader,
          observedCorrelationIds.length + 1,
          observedCorrelationIds,
        )
        observedCorrelationIds.push(afterExchange.correlationId)

        const wsWrongHost = await attemptUpgrade(wsStand, {
          host: undeclaredPortHost,
          origin: primaryOrigin,
          standMaster: node,
        })
        expect(wsWrongHost.status, `${role} /ws misconfigured Host port`).toBe(
          421,
        )
        expect(
          wsWrongHost.headers['x-hilos-stand-master'],
          `${role} /ws misconfigured Host upstream`,
        ).toBe(expectedWsUpstream)
        expect(
          wsWrongHost.headers['set-cookie'],
          `${role} /ws misconfigured Host must not emit Set-Cookie`,
        ).toBeUndefined()

        const wsWrongOrigin = await attemptUpgrade(wsStand, {
          host: entryHost,
          origin: undeclaredPortOrigin,
          standMaster: node,
        })
        expect(
          wsWrongOrigin.status,
          `${role} /ws misconfigured Origin port`,
        ).toBe(421)
        expect(
          wsWrongOrigin.headers['x-hilos-stand-master'],
          `${role} /ws misconfigured Origin upstream`,
        ).toBe(expectedWsUpstream)
        expect(
          wsWrongOrigin.headers['set-cookie'],
          `${role} /ws misconfigured Origin must not emit Set-Cookie`,
        ).toBeUndefined()

        const guest = await newClusterMasterPage(browser, stand, node)
        const delivery = watchDeliveryFrames(guest)
        let upgrades:
          Awaited<ReturnType<typeof watchClusterMasterUpgrades>> | undefined
        try {
          upgrades = await watchClusterMasterUpgrades(
            expect,
            guest,
            stand,
            node,
          )
          await gotoPublicStatus(expect, guest)
          await expect(guest.getByTestId('conn-state')).toHaveText('connected')
          await upgrades.assert()
          await subscribeToStatus(expect, guest, delivery, email)

          const subscribeActions = delivery.sent
            .map(({ wire }) => deliveryObject(wire))
            .filter(
              (frame) =>
                frame.type === 'action' && frame.action === 'status_subscribe',
            )
          expect(
            subscribeActions,
            `${role} sends status_subscribe exactly once`,
          ).toHaveLength(1)
          expect(subscribeActions[0].data).toEqual({ email })
          await upgrades.assert()
        } finally {
          try {
            await upgrades?.stop()
          } finally {
            delivery.stop()
            await guest.context().close()
          }
        }

        const mail = await waitForMailTo(email, STATUS_CONFIRM_SUBJECT)
        const links = statusMailLinks(mail)
        const tokens = expectPrimaryStatusMailLinks(
          links,
          primaryOrigin,
          `${role} status confirmation mail`,
        )
        for (const token of [tokens.confirmToken, tokens.unsubscribeToken]) {
          expect(
            seenMailTokens,
            `${role} status confirmation tokens are unique across letters`,
          ).not.toContain(token)
          seenMailTokens.add(token)
        }

        return {
          role,
          entryNode: node,
          upstreamHttp: expectedHttpUpstream,
          upstreamWs: expectedWsUpstream,
          webauthnStatus: webauthnOk.status,
          mcpControlBefore: {
            jsonRpcId: controlBeforeId,
            serverCorrelationId: beforeExchange.correlationId,
            status: mcpBefore.status,
            handlerNode: stand.leader,
          },
          httpRefusals: [
            {
              method: 'GET',
              path: WEBAUTHN_PATH,
              case: 'misconfigured-host-port',
              status: webauthnWrongHost.status,
            },
            {
              method: 'GET',
              path: WEBAUTHN_PATH,
              case: 'misconfigured-origin-port',
              status: webauthnWrongOrigin.status,
            },
            {
              method: 'GET',
              path: WEBAUTHN_PATH,
              case: 'misconfigured-host-and-origin-port',
              status: webauthnWrongBoth.status,
            },
            {
              method: 'POST',
              path: MCP_PATH,
              case: 'misconfigured-host-port',
              status: mcpWrongHost.status,
            },
            {
              method: 'POST',
              path: MCP_PATH,
              case: 'misconfigured-origin-port',
              status: mcpWrongOrigin.status,
            },
            {
              method: 'POST',
              path: MCP_PATH,
              case: 'misconfigured-host-and-origin-port',
              status: mcpWrongBoth.status,
            },
          ],
          mcpControlAfter: {
            jsonRpcId: controlAfterId,
            serverCorrelationId: afterExchange.correlationId,
            status: mcpAfter.status,
            handlerNode: stand.leader,
          },
          wsRefusals: [
            {
              case: 'misconfigured-host-port',
              status: wsWrongHost.status,
            },
            {
              case: 'misconfigured-origin-port',
              status: wsWrongOrigin.status,
            },
          ],
          statusSubscription: {
            entryNode: node,
            handlerNode: statusNode,
            mailStatusUrl: links.status,
            confirmTokenLength: tokens.confirmToken.length,
            unsubscribeTokenLength: tokens.unsubscribeToken.length,
            tokensDistinct: tokens.confirmToken !== tokens.unsubscribeToken,
          },
        }
      })
    summaryEntries.push(entrySummary)
  }

  await test.step('confirm leadership, term, agent placements and MCP log interval stayed intact', async () => {
    await expectClusterLeaderAgents(expect, stand, [SITE_MCP_AGENT_ID])
    await expectClusterSingleAgents(expect, stand, [STATUS_AGENT_ID])
    expect(
      await clusterPlacementNode(expect, stand, STATUS_AGENT_ID),
      `${STATUS_AGENT_ID} stayed on the same worker`,
    ).toBe(statusNode)
    await expectClusterLeaderUnchanged(expect, stand, leaderBefore)

    const finalMcpLogs = readClusterAgentHttpLogs(mcpLogMarks)
    for (const [node, log] of Object.entries(finalMcpLogs)) {
      if (node === stand.leader) {
        expect(log.pendingTook).toEqual([])
        expect(log.unmatchedAnswered).toEqual([])
        expect(log.exchanges.map((exchange) => exchange.correlationId)).toEqual(
          observedCorrelationIds,
        )
      } else {
        expect(log).toEqual({
          exchanges: [],
          pendingTook: [],
          unmatchedAnswered: [],
        })
      }
    }
  })

  await testInfo.attach('installation-addresses-summary.json', {
    body: JSON.stringify(
      {
        leader: stand.leader,
        follower: stand.follower,
        term: leaderBefore.term,
        mcpHandler: stand.leader,
        statusHandler: statusNode,
        primaryOrigin,
        entryOrigin,
        originsCount: origins.length,
        entries: summaryEntries,
      },
      null,
      2,
    ),
    contentType: 'application/json',
  })
})
