// The page of operations that ask for confirmation (HIL-1204): it opens the
// hilosSecurityStepUp window on its own page rather than on two-factor, its
// switch sends the one-operation action, and the table carries no title of
// its own — the page heading names it.
import { mount } from '@vue/test-utils'
import { markRaw, nextTick } from 'vue'
import { afterEach, describe, expect, it } from 'vitest'
import {
  ActionLifecycle,
  HilosPages,
  ScopeManager,
  bindAdminAccess,
  bindSessionScope,
  createSignal,
  createAppPageRouter,
  pageIdentity,
} from '@hilos/core/base'
import type {
  HilosConnection,
  HilosRouter,
  PageRouteMatch,
  ProjectSignal,
} from '@hilos/core/base'
import type { HilosTwoFactorContext } from '@hilos/core/admin/security'

import HilosSecurityStepUpPage from './HilosSecurityStepUpPage.vue'
import { hilosRouterKey } from '../../hilosRouterKey.js'

const STEP_UP_TABLE = 'hilosSecurityStepUp'

function router(scopes: ScopeManager): HilosRouter {
  const scope = scopes.page()
  if (!scope) throw new Error('The Security page scope must be open.')
  scope.data.set('pageLabel', 'Operations that ask for confirmation')
  scope.data.set('pageLead', 'Asked right before an operation.')
  scope.data.set('pageHeadOwner', {
    page: HilosPages.SECURITY,
    label: 'Security Center',
    lead: 'Security policies and sign-in.',
    icon: 'bi-shield-lock',
  })
  scope.data.set('pageBreadcrumb', [
    { page: HilosPages.DASHBOARD, label: 'Hilos' },
    { page: HilosPages.SECURITY, label: 'Security Center' },
  ])
  scope.data.set('pageTabs', [
    { page: HilosPages.SECURITY, label: 'Overview' },
    { page: HilosPages.SECURITY_2FA, label: 'Two-factor' },
    {
      page: HilosPages.SECURITY_STEP_UP,
      label: 'Operations that ask for confirmation',
    },
    { page: HilosPages.SECURITY_OAUTH, label: 'OAuth providers' },
    { page: HilosPages.SECURITY_SIGN_IN_METHODS, label: 'Sign-in methods' },
    { page: HilosPages.SECURITY_IMPERSONATION, label: 'Impersonation' },
  ])
  scope.data.set('pageChildren', [])
  const paths = createAppPageRouter({})
  return {
    currentRoute: createSignal<PageRouteMatch>({
      page: HilosPages.SECURITY_STEP_UP,
      params: {},
      admin: true,
    }),
    currentPath: createSignal(''),
    currentTitle: createSignal(''),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: pageIdentity(scopes),
    dashboardSections: createSignal(undefined),
    resolvePath: (page, params) => paths.path(page, params),
    clearPageError: () => {},
    denyCurrentPage: () => {},
    awaitPageAnswer: () => {},
    onLeave: () => () => {},
    navigate: () => {},
    replacePath: () => {},
    start: () => {},
    stop: () => {},
  }
}

/**
 * A context whose connection answers a window on the step-up page with one
 * operation, and records every action sent.
 */
function seededContext(enabledValue: unknown = false): {
  context: HilosTwoFactorContext
  sent: Array<{ action: string; payload: Record<string, unknown> }>
} {
  const scopes = new ScopeManager()
  scopes.openPage(HilosPages.SECURITY_STEP_UP)
  const windowListeners = new Set<(signal: { data: unknown }) => void>()
  const serveWindow = (tableKey: string): void => {
    const rows =
      tableKey === STEP_UP_TABLE
        ? [
            {
              rowKey: 'change_name',
              slots: {
                operation: {
                  operationKey: 'change_name',
                  label: 'Change name',
                  owner: 'framework',
                  enabled: enabledValue,
                },
              },
            },
          ]
        : []
    const data = {
      page: HilosPages.SECURITY_STEP_UP,
      tableKey,
      rows,
      totalCount: rows.length,
      totalExact: true,
      firstAnchor: null,
      lastAnchor: null,
      offset: 0,
      limit: 10,
      hasRowsBefore: false,
      hasRowsAfter: false,
      sort: [],
    }
    for (const listener of windowListeners) {
      listener({ data })
    }
  }
  const connection = {
    registerTableWindow(tableKey: string): void {
      serveWindow(tableKey)
    },
    unregisterTableWindow(): void {},
    tableWindowDescriptors: () => ({}),
    sendTableViewport(_page: string, tableKey: string): boolean {
      serveWindow(tableKey)

      return true
    },
    sendTableRendered(): boolean {
      return true
    },
    on(
      event: string,
      listener: (signal: { data: unknown }) => void,
    ): () => void {
      if (event === 'tableWindow') {
        windowListeners.add(listener)

        return () => windowListeners.delete(listener)
      }

      return () => {}
    },
  }
  const sent: Array<{ action: string; payload: Record<string, unknown> }> = []
  const actions = new ActionLifecycle({
    sendAction: (action: string, payload: Record<string, unknown>) => {
      sent.push({ action, payload })

      return true
    },
    on: () => () => {},
  })

  return {
    context: {
      connection: connection as unknown as HilosTwoFactorContext['connection'],
      scopes,
      actions,
    },
    sent,
  }
}

const mounted: ReturnType<typeof mount>[] = []

afterEach(() => {
  for (const wrapper of mounted.splice(0)) {
    wrapper.unmount()
  }
})

async function mountPage(
  context: HilosTwoFactorContext,
): Promise<ReturnType<typeof mount>> {
  const wrapper = mount(HilosSecurityStepUpPage, {
    props: { context: markRaw(context) },
    attachTo: document.body,
    global: { provide: { [hilosRouterKey as symbol]: router(context.scopes) } },
  })
  mounted.push(wrapper)
  await nextTick()

  return wrapper
}

describe('HilosSecurityStepUpPage', () => {
  it('draws the operations of the window it opened on its own page', async () => {
    const { context } = seededContext()
    const wrapper = await mountPage(context)

    expect(wrapper.element.querySelectorAll('h1')).toHaveLength(1)
    expect(wrapper.element.querySelector('h1')?.textContent?.trim()).toBe(
      'Security Center',
    )
    const tabs = wrapper.element.querySelector(
      'nav[aria-label="Security Center pages"]',
    )
    expect(tabs?.querySelectorAll('a')).toHaveLength(6)
    expect(
      tabs?.querySelector('[aria-current="page"]')?.textContent?.trim(),
    ).toBe('Operations that ask for confirmation')
    expect(wrapper.element.textContent).toContain(
      'Asked right before an operation.',
    )
    expect(
      wrapper.element.querySelector('[data-id="hilos-admin-children"]'),
    ).toBeNull()
    const table = wrapper.element.querySelector('table')
    expect(table?.getAttribute('aria-labelledby')).toBe(
      wrapper.element.querySelector('h1')?.id,
    )

    expect(
      wrapper.find('table [data-id="hilos-step-up-row-change_name"]').text(),
    ).toBe('Change name')
  })

  it('sends the one-operation switch with its next state', async () => {
    const { context, sent } = seededContext()
    const wrapper = await mountPage(context)

    await wrapper
      .find('table input[data-id="hilos-step-up-switch-change_name"]')
      .trigger('click')

    expect(sent).toEqual([
      {
        action: 'security_step_up_operation_set',
        payload: expect.objectContaining({
          operationKey: 'change_name',
          enabled: true,
        }),
      },
    ])
  })

  it('leaves the table untitled: the page heading names it', async () => {
    const { context } = seededContext()
    const wrapper = await mountPage(context)

    expect(wrapper.find('[data-id="hilos-table-title"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Asked right before the operation')
  })
})

describe('HilosSecurityStepUpPage in the admin view mode', () => {
  const releases: (() => void)[] = []

  afterEach(() => {
    for (const release of releases.splice(0)) release()
  })

  function bindSession(scopes: ScopeManager) {
    const listeners: ((signal: ProjectSignal) => void)[] = []
    const connection = {
      on(event: string, listener: (payload: never) => void): () => void {
        if (event === 'projectSignal') {
          listeners.push(listener as (signal: ProjectSignal) => void)
        }

        return () => {}
      },
    } as unknown as HilosConnection
    bindSessionScope(connection, scopes)
    releases.push(bindAdminAccess(scopes))

    return {
      handshake(
        user: { id: number; admin: boolean } | null,
        viewMode: boolean,
      ): void {
        const signal = {
          kind: 'project',
          type: 'handshake_response',
          data: {
            entities: {
              currentUser: user === null ? null : { ...user, name: 'Olena' },
            },
            data: { adminViewMode: viewMode },
          },
          envelope: {},
        } as unknown as ProjectSignal
        for (const listener of listeners) {
          listener(signal)
        }
      },
    }
  }

  it('a viewer sees hidden marks instead of switches and sends nothing', async () => {
    const { context, sent } = seededContext({ _hidden: true })
    bindSession(context.scopes).handshake(null, true)
    const wrapper = await mountPage(context)

    expect(
      wrapper
        .find('table input[data-id="hilos-step-up-switch-change_name"]')
        .exists(),
    ).toBe(false)
    expect(wrapper.find('[data-id="hilos-hidden"]').exists()).toBe(true)
    expect(sent).toEqual([])
  })

  it('an admin on a node in the mode dispatches an operation switch', async () => {
    const { context, sent } = seededContext()
    bindSession(context.scopes).handshake({ id: 1, admin: true }, true)
    const wrapper = await mountPage(context)

    const switchEl = wrapper.find<HTMLInputElement>(
      'table input[data-id="hilos-step-up-switch-change_name"]',
    )
    expect(switchEl.element.disabled).toBe(false)
    expect(switchEl.element.getAttribute('aria-describedby')).toBeNull()

    await switchEl.trigger('click')
    expect(sent).toEqual([
      {
        action: 'security_step_up_operation_set',
        payload: expect.objectContaining({
          operationKey: 'change_name',
          enabled: true,
        }),
      },
    ])
  })
})
