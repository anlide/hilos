import { describe, expect, it } from 'vitest'

import { HilosConnection } from '../../src/connection/HilosConnection.js'
import {
  dashboardSections,
  pageIdentity,
} from '../../src/routing/hilosPageIdentity.js'
import { HilosPages } from '../../src/routing/hilosPages.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../src/subscription/bindPageScope.js'
import { Socket } from '../status/fixtures.js'
import {
  readWireContract,
  type WireContractCase,
} from '../wireContract/wireContract.js'

const billingBreadcrumb = [
  { page: HilosPages.DASHBOARD, label: 'Hilos' },
  { page: HilosPages.BILLING, label: 'Billing' },
]
const providerBreadcrumb = [
  ...billingBreadcrumb,
  { page: HilosPages.BILLING_PROVIDER, label: 'Provider' },
]
const providerParams = { providerId: 'example-provider' }
const mcpSkillsBreadcrumb = [
  { page: HilosPages.DASHBOARD, label: 'Hilos' },
  { page: HilosPages.MCP_SKILLS, label: 'MCP & Skills' },
]
const mcpServerBreadcrumb = [
  ...mcpSkillsBreadcrumb,
  { page: HilosPages.MCP_SKILLS_MCP, label: 'MCP server' },
]
const mcpLogsBreadcrumb = [
  ...mcpServerBreadcrumb,
  { page: HilosPages.MCP_SKILLS_MCP_LOGS, label: 'Usage logs' },
]
const mcpServerParams = { mcpId: 'example-server' }
const silBreadcrumb = [
  { page: HilosPages.DASHBOARD, label: 'Hilos' },
  { page: HilosPages.SIL, label: 'System Intelligence Layer' },
]

function assertPageAnswer(
  { text }: WireContractCase,
  page: string,
  params: Record<string, unknown>,
  assertPageData: (scopes: ScopeManager) => void,
): void {
  const socket = new Socket()
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
    projectSchemas: PAGE_SIGNAL_SCHEMAS,
  })
  const scopes = new ScopeManager()
  const pages = bindPageScope(connection, scopes)

  try {
    connection.connect()
    socket.emit('open')
    pages.releaseOnSession()
    pages.subscribe(page, params)
    expect(pages.pageLoading.get()).toBe(true)

    socket.emit('message', { data: text })

    expect(pages.pageLoading.get()).toBe(false)
    expect(pages.pageError.get()).toBeNull()
    expect(scopes.page()?.key).toBe(page)
    assertPageData(scopes)
  } finally {
    pages.unsubscribe()
    connection.close()
  }
}

describe('placeholder page wire contracts', () => {
  it('applies the answer for hilos', async () => {
    const roles = {
      page: HilosPages.ROLES,
      label: 'Roles',
      lead: 'Role catalog and the permission groups assigned to users.',
      icon: null,
    }
    const billing = {
      page: HilosPages.BILLING,
      label: 'Billing',
      lead: 'Payment providers, payments, and refunds.',
      icon: null,
    }
    const mcpSkills = {
      page: HilosPages.MCP_SKILLS,
      label: 'MCP & Skills',
      lead: 'MCP servers, skills, and their usage logs.',
      icon: null,
    }
    const sil = {
      page: HilosPages.SIL,
      label: 'System Intelligence Layer',
      lead: 'SIL dashboard, requests, and elevated automation.',
      icon: null,
    }

    await readWireContract('page/hilos.json').prove({
      admin: (example) =>
        assertPageAnswer(example, HilosPages.DASHBOARD, {}, (scopes) => {
          expect(pageIdentity(scopes).get()).toStrictEqual({
            label: 'Hilos',
            lead: 'Administrative sections for the project.',
            breadcrumb: [{ page: HilosPages.DASHBOARD, label: 'Hilos' }],
            children: [roles, billing, mcpSkills, sil],
          })
          expect(dashboardSections(scopes).get()).toStrictEqual([
            {
              title: 'People',
              description:
                'Who uses the project, what they may do, and what they agreed to.',
              items: [roles],
            },
            {
              title: 'Intelligence',
              description: 'AI tooling, superfans, and automation.',
              items: [mcpSkills, sil],
            },
            {
              title: 'Money',
              description:
                'What people pay the project, and what its AI costs.',
              items: [billing],
            },
          ])
        }),
    })
  })

  it('applies the answer for hilos_billing', async () => {
    await readWireContract('page/hilos_billing.json').prove({
      admin: (example) =>
        assertPageAnswer(example, HilosPages.BILLING, {}, (scopes) => {
          expect(pageIdentity(scopes).get()).toStrictEqual({
            label: 'Billing',
            lead: 'Payment providers, payments, and refunds.',
            breadcrumb: billingBreadcrumb,
            children: [
              {
                page: HilosPages.BILLING_PROVIDER,
                label: 'Provider',
                lead: 'A single payment provider configuration.',
                icon: null,
              },
            ],
          })
        }),
    })
  })

  it('applies the answer for hilos_billing_payments', async () => {
    await readWireContract('page/hilos_billing_payments.json').prove({
      admin: (example) =>
        assertPageAnswer(
          example,
          HilosPages.BILLING_PAYMENTS,
          providerParams,
          (scopes) => {
            expect(pageIdentity(scopes).get()).toStrictEqual({
              label: 'Payments',
              lead: 'Payments processed by a provider.',
              breadcrumb: [
                ...providerBreadcrumb,
                { page: HilosPages.BILLING_PAYMENTS, label: 'Payments' },
              ],
              children: [],
            })
          },
        ),
    })
  })

  it('applies the answer for hilos_billing_provider', async () => {
    await readWireContract('page/hilos_billing_provider.json').prove({
      admin: (example) =>
        assertPageAnswer(
          example,
          HilosPages.BILLING_PROVIDER,
          providerParams,
          (scopes) => {
            expect(pageIdentity(scopes).get()).toStrictEqual({
              label: 'Provider',
              lead: 'A single payment provider configuration.',
              breadcrumb: providerBreadcrumb,
              children: [
                {
                  page: HilosPages.BILLING_PAYMENTS,
                  label: 'Payments',
                  lead: 'Payments processed by a provider.',
                  icon: null,
                },
                {
                  page: HilosPages.BILLING_REFUNDS,
                  label: 'Refunds',
                  lead: 'Refunds issued by a provider.',
                  icon: null,
                },
              ],
            })
          },
        ),
    })
  })

  it('applies the answer for hilos_billing_refunds', async () => {
    await readWireContract('page/hilos_billing_refunds.json').prove({
      admin: (example) =>
        assertPageAnswer(
          example,
          HilosPages.BILLING_REFUNDS,
          providerParams,
          (scopes) => {
            expect(pageIdentity(scopes).get()).toStrictEqual({
              label: 'Refunds',
              lead: 'Refunds issued by a provider.',
              breadcrumb: [
                ...providerBreadcrumb,
                { page: HilosPages.BILLING_REFUNDS, label: 'Refunds' },
              ],
              children: [],
            })
          },
        ),
    })
  })

  it.each([
    {
      sample: 'page/hilos_mcp_skills.json',
      page: HilosPages.MCP_SKILLS,
      params: {},
      identity: {
        label: 'MCP & Skills',
        lead: 'MCP servers, skills, and their usage logs.',
        breadcrumb: mcpSkillsBreadcrumb,
        children: [
          {
            page: HilosPages.MCP_SKILLS_MCP,
            label: 'MCP server',
            lead: 'A single MCP server: tools and configuration.',
            icon: null,
          },
        ],
      },
    },
    {
      sample: 'page/hilos_mcp_skills_mcp.json',
      page: HilosPages.MCP_SKILLS_MCP,
      params: mcpServerParams,
      identity: {
        label: 'MCP server',
        lead: 'A single MCP server: tools and configuration.',
        breadcrumb: mcpServerBreadcrumb,
        children: [
          {
            page: HilosPages.MCP_SKILLS_MCP_LOGS,
            label: 'Usage logs',
            lead: 'Invocation history for one MCP server.',
            icon: null,
          },
        ],
      },
    },
    {
      sample: 'page/hilos_mcp_skills_mcp_logs.json',
      page: HilosPages.MCP_SKILLS_MCP_LOGS,
      params: mcpServerParams,
      identity: {
        label: 'Usage logs',
        lead: 'Invocation history for one MCP server.',
        breadcrumb: mcpLogsBreadcrumb,
        children: [
          {
            page: HilosPages.MCP_SKILLS_MCP_LOGS_VIEW,
            label: 'Log entry',
            lead: 'A single MCP invocation in detail.',
            icon: null,
          },
        ],
      },
    },
    {
      sample: 'page/hilos_mcp_skills_mcp_logs_view.json',
      page: HilosPages.MCP_SKILLS_MCP_LOGS_VIEW,
      params: mcpServerParams,
      identity: {
        label: 'Log entry',
        lead: 'A single MCP invocation in detail.',
        breadcrumb: [
          ...mcpLogsBreadcrumb,
          { page: HilosPages.MCP_SKILLS_MCP_LOGS_VIEW, label: 'Log entry' },
        ],
        children: [],
      },
    },
    {
      sample: 'page/hilos_roles.json',
      page: HilosPages.ROLES,
      params: {},
      identity: {
        label: 'Roles',
        lead: 'Role catalog and the permission groups assigned to users.',
        breadcrumb: [
          { page: HilosPages.DASHBOARD, label: 'Hilos' },
          { page: HilosPages.ROLES, label: 'Roles' },
        ],
        children: [],
      },
    },
    {
      sample: 'page/hilos_sil.json',
      page: HilosPages.SIL,
      params: {},
      identity: {
        label: 'System Intelligence Layer',
        lead: 'SIL dashboard, requests, and elevated automation.',
        breadcrumb: silBreadcrumb,
        children: [
          {
            page: HilosPages.SIL_REQUESTS,
            label: 'Requests',
            lead: 'Queued and completed SIL requests.',
            icon: null,
          },
          {
            page: HilosPages.SIL_USER_HISTORY,
            label: 'User history',
            lead: 'SIL activity for a single user.',
            icon: null,
          },
        ],
      },
    },
    {
      sample: 'page/hilos_sil_requests.json',
      page: HilosPages.SIL_REQUESTS,
      params: {},
      identity: {
        label: 'Requests',
        lead: 'Queued and completed SIL requests.',
        breadcrumb: [
          ...silBreadcrumb,
          { page: HilosPages.SIL_REQUESTS, label: 'Requests' },
        ],
        children: [],
      },
    },
    {
      sample: 'page/hilos_sil_user_history.json',
      page: HilosPages.SIL_USER_HISTORY,
      params: { userId: '42' },
      identity: {
        label: 'User history',
        lead: 'SIL activity for a single user.',
        breadcrumb: [
          ...silBreadcrumb,
          { page: HilosPages.SIL_USER_HISTORY, label: 'User history' },
        ],
        children: [],
      },
    },
  ])(
    'applies the answer for $page',
    async ({ sample, page, params, identity }) => {
      await readWireContract(sample).prove({
        admin: (example) =>
          assertPageAnswer(example, page, params, (scopes) => {
            expect(pageIdentity(scopes).get()).toStrictEqual(identity)
          }),
      })
    },
  )

  it.each([
    {
      sample: 'page/hilos_superfan.json',
      page: HilosPages.SUPERFAN,
      params: { agentId: 'example-agent' },
    },
    {
      sample: 'page/hilos_superfans.json',
      page: HilosPages.SUPERFANS,
      params: {},
    },
  ])('applies the answer for $page', async ({ sample, page, params }) => {
    await readWireContract(sample).prove({
      admin: (example) =>
        assertPageAnswer(example, page, params, (scopes) => {
          expect(pageIdentity(scopes).get()).toBeUndefined()
        }),
    })
  })
})
