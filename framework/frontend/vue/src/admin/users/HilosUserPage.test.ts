// The rename modal on the shared row-edit helper (HIL-1050): a live rename
// reloads a pristine modal and says so, a typed one conflicts and answers Keep
// mine / Take theirs without Merge, a card whose row went locks save as
// "Deleted", and the modal asks before discarding a changed draft. The account
// merge cases below cover the separate live two-step modal. A window that takes
// something away opens on the server's word about the administrator's
// confirmation (HIL-1275); the fixture answers it by `stepUp`. The takeover
// lives on the card since HIL-1170: its section follows the installation's
// settings the page's first answer carries (`impersonation`).
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h, markRaw, nextTick } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  type TableViewportController,
  ActionLifecycle,
  ActionError,
  type ActionHandle,
  type ActionResult,
  applyServerTime,
  bindAdminAccess,
  bindSessionScope,
  createAppPageRouter,
  createHilosRouter,
  formatCalendarDate,
  formatMoment,
  HIDDEN_VALUE,
  hilosToasts,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  HilosPages,
  PageSubscription,
  type Hideable,
  type PageSubscriptionError,
  type ProjectSignal,
  type TableViewportDescriptor,
  resolveHilosPath,
  ScopeManager,
  createSignal,
  computedSignal,
  pageIdentity,
  resolvePageTitle,
  entityCollection,
  USER_ENTITY_TYPE,
  userFromFields,
} from '@hilos/core/base'
import { readTextWithoutAriaHidden } from '../../../../test/breadcrumb.js'
import { readerTimeZone } from '../../../test/helpers/readerTimeZone.js'
import type {
  HilosConnection,
  HilosRouter,
  PageRouteMatch,
} from '@hilos/core/base'
import {
  createHilosUserDetail,
  HILOS_USER_ERASURE_SECTION,
  HILOS_USER_MERGE_AVAILABILITY_SECTION,
  HILOS_USER_MERGE_SECTION,
  type HilosAccountMergeProgress,
  type HilosUserDetailRow,
  type HilosUsersContext,
  USER_CONNECTIONS_SLOT,
  USER_ONLINE_SESSION_COUNT_FIELD,
  USER_OPEN_SESSION_COUNT_FIELD,
  USER_PRESENCE_FIELD,
} from '@hilos/core/admin/users'

import HilosUserPage from './HilosUserPage.vue'
import ErrorPage from '../../ErrorPage.vue'
import HilosView from '../../HilosView.vue'
import HilosHideable from '../../HilosHideable.vue'
import LoadingButton from '../../LoadingButton.vue'
import { hilosRouterKey } from '../../hilosRouterKey.js'
import { turnThePage } from '../../../../test-support/pageTurnFixtures.js'
import { registerUserLifecycleProofCases } from '../../../../test-support/userLifecycleProofCases.js'

/**
 * Navigation uses the production page identity and live instance-name binding.
 * The future user tabs have no built views and therefore resolve no address;
 * Sessions is built in Vue (HIL-1662) and resolves its own.
 *
 * @param scopes The same permitted page scopes the production shell reads.
 * @param overrides The members a test needs live.
 */
function router(
  scopes: ScopeManager,
  overrides: Partial<HilosRouter> = {},
): HilosRouter {
  const identity = pageIdentity(scopes)
  const routes = createAppPageRouter({})

  return {
    currentRoute: createSignal<PageRouteMatch>({
      page: HilosPages.USER,
      params: { userId: '1' },
      admin: true,
    }),
    currentPath: createSignal(''),
    currentTitle: computedSignal(() =>
      resolvePageTitle(
        HilosPages.USER,
        {},
        'Test app',
        identity.get()?.label,
        true,
        identity.get()?.pageHeadOwner?.label,
      ),
    ),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: identity,
    dashboardSections: createSignal(undefined),
    resolvePath: (page, params) =>
      page === HilosPages.USER_ROLES || page === HilosPages.USER_ACCESS
        ? undefined
        : routes.path(page, params),
    clearPageError: () => {},
    denyCurrentPage: () => {},
    awaitPageAnswer: () => {},
    onLeave: () => () => {},
    navigate: () => {},
    replacePath: () => {},
    start: () => {},
    stop: () => {},
    ...overrides,
  }
}

const inFlightActions = new Map<ActionHandle, string>()

/**
 * The single-user detail arrives as the one row of the `userDetail` table, its
 * name through the `user` entity — so a rename elsewhere is an entity upsert and
 * a deleted user is the row leaving the table.
 */
function userContext(
  accountMerge = false,
  options: {
    detailHasPassword?: boolean
    detailHasSecondFactor?: boolean
    candidateHasSecondFactor?: boolean
    otherCandidateHasSecondFactor?: boolean
    detailUnverifiedPasswordAddress?: string | null
    candidateHasPassword?: boolean
    otherCandidateHasPassword?: boolean
    candidateUnverifiedPasswordAddress?: string | null
    candidateNameHidden?: boolean
    candidateIdentitiesHidden?: boolean
    stepUp?: 'skip' | 'ask' | 'ask-email' | 'refused'
    scopes?: ScopeManager
    currentUserId?: number
    graceDays?: Hideable<number>
    impersonation?: Record<string, unknown>
  } = {},
): {
  context: HilosUsersContext
  renameElsewhere: (name: string) => void
  removeRow: () => void
  updateCandidate: (merge: Record<string, unknown>) => void
  removeCandidate: (own?: boolean) => void
  answerMerge: (reason?: string, reply?: unknown) => void
  answerMergeCancel: (reason?: string, requestId?: string) => void
  listenerCount: (event: string) => number
  disconnect: () => void
  answerImpersonate: (reason?: string) => void
  failRename: () => void
  standingFrame: (data: Record<string, unknown>) => void
  candidateViewports: TableViewportDescriptor[]
  sent: Array<{ action: string; data: unknown; requestId?: string }>
} {
  const scopes = options.scopes ?? new ScopeManager()
  const page = scopes.page() ?? scopes.openPage(HilosPages.USER)
  page.data.set('pageLabel', 'User')
  page.data.set('pageLead', 'The user Overview.')
  page.data.set('pageHeadOwner', {
    page: HilosPages.USER,
    label: 'User',
    lead: 'A single user: profile, presence, and account actions.',
    icon: null,
  })
  page.data.set('pageBreadcrumb', [
    { page: HilosPages.DASHBOARD, label: 'Hilos' },
    { page: HilosPages.USERS, label: 'Users' },
    { page: HilosPages.USER, label: 'User' },
  ])
  page.data.set('pageTabs', [
    { page: HilosPages.USER, label: 'Overview' },
    { page: HilosPages.USER_ROLES, label: 'Roles' },
    { page: HilosPages.USER_ACCESS, label: 'Access' },
    { page: HilosPages.USER_SESSIONS, label: 'Sessions' },
  ])
  page.entities.upsert(
    { type: 'user', id: 1 },
    { id: 1, name: 'Alice', lastActivity: null },
  )
  page.data.set(HILOS_USER_MERGE_AVAILABILITY_SECTION, {
    reserved: false,
    available: true,
  })
  page.tables.upsert('userDetail', 1, {
    users: { type: 'user', id: 1 },
    merge: { accountMergeAvailability: { reserved: false, available: true } },
    connections: { presence: 'online', onlineSessionCount: 1 },
    secondFactors: { hasSecondFactor: options.detailHasSecondFactor ?? false },
    identities: {
      hasPassword: options.detailHasPassword ?? false,
      unverifiedPasswordAddress:
        options.detailUnverifiedPasswordAddress ?? null,
    },
  })
  if (options.graceDays !== undefined) {
    page.data.set('accountDeletionGraceDays', options.graceDays)
  }
  if (options.impersonation !== undefined) {
    page.data.set('impersonation', options.impersonation)
  }
  if (options.currentUserId !== undefined) {
    scopes.session.data.set('currentUser', {
      type: 'user',
      id: options.currentUserId,
    })
  } else if (!options.scopes) {
    scopes.session.data.set('currentUser', { type: 'user', id: 99 })
  }
  page.entities.upsert(
    { type: 'user', id: 2 },
    {
      id: 2,
      name: options.candidateNameHidden ? { _hidden: true } : 'Bob',
      lastActivity: null,
    },
  )
  page.entities.upsert(
    { type: 'user', id: 99 },
    { id: 99, name: 'Admin', lastActivity: null },
  )
  const users = entityCollection(scopes, USER_ENTITY_TYPE, userFromFields)
  const listeners = new Map<string, Set<(payload: unknown) => void>>()
  const sent: Array<{
    action: string
    data: unknown
    requestId?: string
  }> = []
  const emit = (event: string, payload: unknown): void => {
    for (const listener of listeners.get(event) ?? []) {
      listener(payload)
    }
  }
  const candidateViewports: TableViewportDescriptor[] = []
  const candidateMerge: Record<string, unknown> = {
    accountMergeAvailability: { reserved: false, available: true },
    identities: options.candidateIdentitiesHidden
      ? HIDDEN_VALUE
      : [
          {
            type: 'email',
            identifier: 'bob@example.test',
            provider: null,
            verified: true,
          },
        ],
    hasPassword: options.candidateHasPassword ?? false,
    hasSecondFactor: options.candidateHasSecondFactor ?? false,
    unverifiedPasswordAddress:
      options.candidateUnverifiedPasswordAddress ?? null,
  }
  const candidateRows = () => [
    {
      rowKey: 2,
      slots: {
        users: { type: 'user', id: 2 },
        merge: { ...candidateMerge },
      },
    },
    {
      rowKey: 99,
      slots: {
        users: { type: 'user', id: 99 },
        merge: {
          accountMergeAvailability: { reserved: false, available: true },
          identities: [],
          hasPassword: options.otherCandidateHasPassword ?? false,
          hasSecondFactor: options.otherCandidateHasSecondFactor ?? false,
        },
      },
    },
  ]
  const serveCandidates = (requestId?: string): void => {
    emit('tableWindow', {
      data: {
        page: HilosPages.USER,
        tableKey: 'mergeCandidates',
        requestId,
        rows: candidateRows(),
        totalCount: 2,
        totalExact: true,
        firstAnchor: null,
        lastAnchor: null,
        offset: 0,
        limit: 10,
        hasRowsBefore: false,
        hasRowsAfter: false,
        sort: [],
      },
    })
  }
  const resendAt = Date.now()
  // The server's word on the step, answered on the next microtask as a socket would.
  const answerStepUp = (action: string, requestId?: string): void => {
    const stepUp = options.stepUp ?? 'skip'
    if (action === 'hilos_step_up_start' && stepUp === 'refused') {
      emit('actionError', {
        kind: 'actionError',
        action,
        requestId,
        reason: STEP_UP_REFUSAL,
      })

      return
    }
    emit('actionSuccess', {
      kind: 'actionSuccess',
      action,
      requestId,
      reply:
        action === 'hilos_step_up_start'
          ? {
              required: stepUp === 'ask' || stepUp === 'ask-email',
              purpose: 'grant admin rights',
              method: stepUp === 'ask-email' ? 'email_code' : 'password',
              ...(stepUp === 'ask-email'
                ? {
                    destination: 'admin@example.test',
                    send: { sent: true, resendAt, expiresAt: null },
                  }
                : {}),
            }
          : undefined,
    })
  }
  const connection = {
    sendAction(action: string, data: unknown, requestId?: string): boolean {
      sent.push({ action, data, requestId })
      if (action.startsWith('hilos_step_up_')) {
        queueMicrotask(() => answerStepUp(action, requestId))
      }

      return true
    },
    registerTableWindow(
      tableKey: string,
      controller: TableViewportController<unknown>,
    ): void {
      if (tableKey === 'mergeCandidates') {
        controller.ingestSubscriptionWindow(
          [],
          0,
          true,
          null,
          null,
          10,
          undefined,
          {},
          [],
        )
      }
    },
    unregisterTableWindow(): void {},
    tableWindowDescriptors: () => ({}),
    sendTableViewport(
      _page: string,
      _tableKey: string,
      descriptor: TableViewportDescriptor,
    ): boolean {
      candidateViewports.push(descriptor)
      serveCandidates(descriptor.requestId)

      return true
    },
    sendTableRendered(): boolean {
      return true
    },
    on(event: string, listener: (payload: unknown) => void): () => void {
      const eventListeners = listeners.get(event) ?? new Set()
      eventListeners.add(listener)
      listeners.set(event, eventListeners)

      return () => eventListeners.delete(listener)
    },
  } as unknown as HilosConnection

  const actions = new ActionLifecycle(connection)
  const dispatch = actions.dispatch.bind(actions)
  actions.dispatch = ((action, data, dispatchOptions) => {
    const handle = dispatch(action, data, dispatchOptions)
    if (handle.sent !== false) {
      inFlightActions.set(handle, `${action}#${handle.requestId}`)
      const release = () => {
        inFlightActions.delete(handle)
      }
      void handle.done.then(release, release)
    }
    return handle
  }) as ActionLifecycle['dispatch']

  return {
    context: {
      scopes,
      connection,
      actions,
      users,
      accountMerge,
    },
    renameElsewhere(name: string): void {
      page.entities.upsert({ type: 'user', id: 1 }, { name })
    },
    removeRow(): void {
      page.tables.delete('userDetail', 1)
    },
    updateCandidate(merge: Record<string, unknown>): void {
      Object.assign(candidateMerge, merge)
      emit('tableViewportDelta', {
        data: {
          page: HilosPages.USER,
          tableKey: 'mergeCandidates',
          kind: 'row_updated',
          rowKey: '2',
          row: candidateRows()[0],
        },
      })
    },
    removeCandidate(own = false): void {
      emit('tableViewportDelta', {
        data: {
          page: HilosPages.USER,
          tableKey: 'mergeCandidates',
          kind: 'row_removed',
          rowKey: '2',
          reason: 'deleted',
          own,
        },
      })
    },
    answerMerge(reason?: string, reply?: unknown): void {
      const requestId = sent.at(-1)?.requestId
      if (reason === undefined) {
        emit('actionSuccess', {
          kind: 'actionSuccess',
          action: 'hilos_user_merge',
          requestId,
          ...(reply === undefined ? { message: 'Merged.' } : { reply }),
        })

        return
      }
      emit('actionError', {
        kind: 'actionError',
        action: 'hilos_user_merge',
        requestId,
        reason,
      })
    },
    listenerCount: (event) => listeners.get(event)?.size ?? 0,
    answerMergeCancel(
      reason?: string,
      requestId = sent
        .filter((entry) => entry.action === 'hilos_user_merge_cancel')
        .at(-1)?.requestId,
    ): void {
      if (reason === undefined) {
        emit('actionSuccess', {
          kind: 'actionSuccess',
          action: 'hilos_user_merge_cancel',
          requestId,
        })

        return
      }
      emit('actionError', {
        kind: 'actionError',
        action: 'hilos_user_merge_cancel',
        requestId,
        reason,
      })
    },
    disconnect(): void {
      emit('state', 'disconnected')
    },
    answerImpersonate(reason?: string): void {
      const requestId = sent
        .filter((entry) => entry.action === 'hilos_impersonate_start')
        .at(-1)?.requestId
      if (reason === undefined) {
        emit('actionSuccess', {
          kind: 'actionSuccess',
          action: 'hilos_impersonate_start',
          requestId,
        })

        return
      }
      emit('actionError', {
        kind: 'actionError',
        action: 'hilos_impersonate_start',
        requestId,
        reason,
      })
    },
    failRename(): void {
      emit('unknownSignal', { type: 'hilos_user_update_fail' })
    },
    standingFrame(data: Record<string, unknown>): void {
      emit('projectSignal', {
        kind: 'project',
        type: 'hilos_account_standing_state',
        data,
      })
    },
    candidateViewports,
    sent,
  }
}

/**
 * A standing as the wire carries it.
 *
 * @param facts The facts that differ from a plain account.
 */
function standing(
  facts: Record<string, unknown> = {},
): Record<string, unknown> {
  return {
    shown: 'none',
    blocked: false,
    frozen: false,
    deletionEffectiveAt: null,
    deletionGraceDays: null,
    lapsed: [],
    window: [],
    mergedInto: null,
    mergedIntoName: null,
    ...facts,
  }
}

/** One session of the card's person with the keys of its open tabs. */
interface SessionItem {
  readonly id: number
  readonly tabs: readonly string[]
}

/**
 * A session of the card's person with the keys of its open tabs.
 *
 * @param id The session id.
 * @param tabs The accept keys of its open tabs.
 */
function sessionItem(id: number, tabs: readonly string[] = []): SessionItem {
  return { id, tabs }
}

/**
 * Give the card the sessions list its page reads (HIL-1662): the page says it
 * reads the list, and each session arrives as an entity with its tabs.
 *
 * @param scopes The card's scopes.
 * @param items The person's sessions.
 */
function giveSessions(
  scopes: ScopeManager,
  items: readonly SessionItem[],
): void {
  const page = scopes.page()!
  page.data.set('userSessionsEnabled', true)
  for (const item of items) {
    page.entities.upsert(
      { type: 'session', id: item.id },
      {
        id: item.id,
        userId: 1,
        deviceName: 'Firefox on Linux',
        browserTimeZone: null,
        createdAt: 1789812000000,
        lastSeenAt: 1789812000000,
        expiresAt: null,
        impersonatorUserId: null,
      },
    )
    page.lists.upsert('userSessions', item.id, {
      sessions: { type: 'session', id: item.id },
      connections: item.tabs.map((acceptKey) => ({
        acceptKey,
        sessionId: item.id,
        connectedAt: 1789812000000,
      })),
    })
  }
}

/** The refusal a window meets when its administrator has nothing to confirm with. */
const STEP_UP_REFUSAL =
  'Add a password, an email or a phone to your account to do this'

const mounted: ReturnType<typeof mount>[] = []
const adminAccessReleases: (() => void)[] = []

afterEach(async () => {
  for (const wrapper of mounted.splice(0)) {
    wrapper.unmount()
  }
  for (const release of adminAccessReleases.splice(0)) release()
  document.body.innerHTML = ''
  document.body.classList.remove('modal-open')
  await Promise.resolve()
  try {
    expect(
      [...inFlightActions.values()],
      'test left an action unanswered',
    ).toEqual([])
  } finally {
    inFlightActions.clear()
  }
})

function modalEl(id: string): HTMLElement | null {
  return document.querySelector(`[data-id="${id}"]`)
}

function nameInput(): HTMLInputElement {
  return modalEl('hilos-user-name-input') as HTMLInputElement
}

function saveButton(): HTMLButtonElement {
  return modalEl('hilos-user-save') as HTMLButtonElement
}

// The fieldset the modal stands its body in; a save in flight disables it.
function bodyLock(): HTMLFieldSetElement | null {
  return document.querySelector('[data-id="modal"] .modal-body > fieldset')
}

// Every way a person closes the dialog: the ×, Cancel, Escape and the backdrop.
function tryClosing(): void {
  modalEl('modal-close')?.click()
  modalEl('hilos-user-cancel')?.click()
  modalEl('modal')?.dispatchEvent(
    new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
  )
  modalEl('modal')?.click()
}

async function typeDraft(text: string): Promise<void> {
  const input = nameInput()
  input.value = text
  input.dispatchEvent(new Event('input', { bubbles: true }))
  await nextTick()
}

/** Mount the page and open the rename modal. */
async function openModal(context: HilosUsersContext): Promise<void> {
  const wrapper = mount(HilosUserPage, {
    props: { context: markRaw(context) },
    attachTo: document.body,
    global: { provide: { [hilosRouterKey as symbol]: router(context.scopes) } },
  })
  mounted.push(wrapper)
  await nextTick()
  modalEl('hilos-user-edit')?.click()
  await nextTick()
}

describe('HilosUserPage Overview', () => {
  it('adopts the real shared head and live identity, with one h1 and three crumbs', async () => {
    const { context, renameElsewhere, removeRow } = userContext()
    const navigation = router(context.scopes)
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(context) },
      global: { provide: { [hilosRouterKey as symbol]: navigation } },
    })
    mounted.push(wrapper)
    await nextTick()

    expect(wrapper.findAll('h1')).toHaveLength(1)
    expect(wrapper.get('h1').text()).toBe('Alice')
    expect(
      wrapper
        .findAll('[data-id="hilos-breadcrumb"] li')
        .map((crumb) => readTextWithoutAriaHidden(crumb.element)),
    ).toEqual(['Hilos', 'Users', 'Alice'])
    expect(
      wrapper.get('[data-id="hilos-breadcrumb"] a').attributes('href'),
    ).toBe('/hilos')
    // Of the tabs the server sent, Vue builds Overview and Sessions (HIL-1662).
    expect(
      wrapper
        .findAll('[data-id="hilos-page-tabs"] [data-id^="hilos-page-tab-"]')
        .map((tab) => [tab.text(), tab.attributes('href')]),
    ).toEqual([
      ['Overview', '/hilos/user/1'],
      ['Sessions', '/hilos/user/1/sessions'],
    ])
    expect(
      wrapper.find('[data-id="hilos-page-head-block"] button').exists(),
    ).toBe(false)
    expect(navigation.currentTitle.get()).toBe('Alice · Test app')

    renameElsewhere('Alicia')
    await nextTick()
    expect(wrapper.get('h1').text()).toBe('Alicia')
    expect(
      wrapper
        .get('[data-id="hilos-user-detail"]')
        .findAll('section')
        .find((section) => section.text().includes('Display name'))!
        .text(),
    ).toContain('Alicia')
    expect(navigation.currentTitle.get()).toBe('Alicia · Test app')

    context.scopes
      .page()!
      .entities.upsert({ type: 'user', id: 1 }, { name: HIDDEN_VALUE })
    await nextTick()
    expect(wrapper.get('h1').text()).toBe('Hidden')
    expect(navigation.currentTitle.get()).toBe('Hidden · Test app')
    expect(wrapper.text()).not.toContain('Alicia')
    expect(wrapper.find('[data-id="hilos-user-name"]').exists()).toBe(false)

    removeRow()
    await nextTick()
    expect(wrapper.get('h1').text()).toBe('User')
    expect(navigation.currentTitle.get()).toBe('User · Test app')
    expect(wrapper.find('[data-id="hilos-user-detail"]').exists()).toBe(false)
  })

  it('orders the Overview sections around the optional project content and opens rename from Profile', async () => {
    const { context, sent } = userContext(true, {
      impersonation: impersonationSettings(),
    })
    context.scopes
      .page()!
      .entities.upsert(
        { type: 'user', id: 1 },
        { timeZone: 'Pacific/Honolulu' },
      )
    context.scopes.page()!.data.set('accountStanding', standing())
    // One session with three open tabs is one session on the tile (HIL-1662).
    giveSessions(context.scopes, [sessionItem(41, ['ak-a', 'ak-b', 'ak-c'])])
    const slot = vi.fn(({ detail }: { detail: HilosUserDetailRow }) =>
      h('section', { 'data-id': 'project-user-overview' }, [
        h('h2', 'Chat participant'),
        h('a', { href: `/user/${detail.id}` }, 'Open participant card'),
      ]),
    )
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(context) },
      slots: { 'project-overview': slot },
      attachTo: document.body,
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    await nextTick()
    const overview = wrapper.get('[data-id="hilos-user-detail"]')
    const tabs = wrapper.get('nav[aria-label="User pages"]').element
    const strip = wrapper.get('[data-id="hilos-user-merge"]').element
    expect(tabs.compareDocumentPosition(strip)).toBe(
      Node.DOCUMENT_POSITION_FOLLOWING,
    )
    expect(strip.compareDocumentPosition(overview.element)).toBe(
      Node.DOCUMENT_POSITION_FOLLOWING,
    )
    expect(overview.findAll('h2').map((heading) => heading.text())).toEqual([
      'Profile',
      'Rights',
      'Access to the product',
      'Acting as another person',
      'Chat participant',
      'Danger zone',
    ])
    expect(overview.findAll('h3').map((heading) => heading.text())).toEqual([
      'Account state',
      'Impersonation',
      'Merge another account into this one',
    ])
    const profile = overview
      .findAll('section')
      .find((section) =>
        section.find('[data-id="hilos-user-time-zone"]').exists(),
      )!
    const timeZone = profile.get('[data-id="hilos-user-time-zone"]')
    expect(timeZone.findAll('p').map((paragraph) => paragraph.text())).toEqual([
      'Time zone',
      'Pacific/Honolulu',
    ])
    expect(profile.text().indexOf('Display name')).toBeLessThan(
      profile.text().indexOf('Time zone'),
    )
    expect(timeZone.findAll('button, a, input, select, textarea')).toHaveLength(
      0,
    )
    expect(
      overview
        .findAll('section')
        .map((section) => section.attributes('data-id')),
    ).toEqual([
      undefined,
      'hilos-user-rights',
      'hilos-user-access',
      undefined,
      'project-user-overview',
      'hilos-user-merge-zone',
    ])
    const tile = overview.get('[data-id="hilos-user-sessions"]')
    expect(tile.text()).toBe('1')
    expect(tile.element.previousElementSibling?.textContent?.trim()).toBe(
      'Sessions',
    )
    expect(tile.get('a').attributes('href')).toBe('/hilos/user/1/sessions')
    expect(overview.find('dl').exists()).toBe(false)
    expect(overview.text()).not.toMatch(
      /User ID|Online sessions|Last activity|Superadmin|Delegations/,
    )
    expect(overview.findAll('.badge').map((badge) => badge.text())).toEqual([])
    expect(
      overview
        .findAll('[data-id$="-state"] > p:first-child')
        .map((row) => row.text()),
    ).toEqual([
      'Not an administrator',
      'Not blocked',
      'Not frozen',
      'No deletion is scheduled',
    ])
    expect(slot.mock.lastCall?.[0].detail).toEqual(
      createHilosUserDetail(context).get(),
    )
    expect(sent).toEqual([])
    const opener = profile.get('[data-id="hilos-user-edit"]')
    expect(opener.text()).toBe('Change name')
    await opener.trigger('click')
    expect(nameInput().value).toBe('Alice')
    expect(saveButton().disabled).toBe(true)
  })

  it('shows the open-session summary live without changing the saved total or its link', async () => {
    const { context, sent } = userContext()
    giveSessions(context.scopes, [
      sessionItem(41, ['ak-a', 'ak-b']),
      sessionItem(42, ['ak-c']),
      sessionItem(43),
    ])
    const connections = (openSessionCount: number): void => {
      context.scopes.page()!.tables.upsert('userDetail', 1, {
        users: { type: USER_ENTITY_TYPE, id: 1 },
        [USER_CONNECTIONS_SLOT]: {
          [USER_PRESENCE_FIELD]: 'online',
          [USER_ONLINE_SESSION_COUNT_FIELD]: 3,
          [USER_OPEN_SESSION_COUNT_FIELD]: openSessionCount,
        },
      })
    }
    connections(2)
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(context) },
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    await nextTick()
    const total = wrapper.get('[data-id="hilos-user-sessions"]')
    const overview = wrapper.get('[data-id="hilos-user-detail"]')
    expect(total.text()).toBe('3')
    expect(total.get('a').attributes('href')).toBe('/hilos/user/1/sessions')
    expect(
      overview
        .findAll('p')
        .find((text) => text.text() === '2 open now')
        ?.isVisible(),
    ).toBe(true)

    connections(0)
    await nextTick()
    expect(
      overview
        .findAll('p')
        .find((text) => text.text() === '0 open now')
        ?.isVisible(),
    ).toBe(true)
    expect(overview.text()).not.toContain('2 open now')
    expect(total.text()).toBe('3')
    expect(total.get('a').attributes('href')).toBe('/hilos/user/1/sessions')
    expect(sent).toEqual([])
  })

  it('counts sessions on the first tile only where the page reads them, and never draws a hidden count as zero', async () => {
    /**
     * Mount the card and return its first tile and the caption above it.
     *
     * @param context The card's context.
     */
    async function firstTile(context: HilosUsersContext) {
      const wrapper = mount(HilosUserPage, {
        props: { context: markRaw(context) },
        global: {
          provide: { [hilosRouterKey as symbol]: router(context.scopes) },
        },
      })
      mounted.push(wrapper)
      await nextTick()
      const tile = wrapper.get('[data-id="hilos-user-sessions"]')

      return {
        tile,
        caption: tile.element.previousElementSibling?.textContent?.trim(),
        overview: wrapper.get('[data-id="hilos-user-detail"]'),
      }
    }

    // A page that reads no list keeps the open connections it always showed.
    const plain = userContext()
    plain.context.scopes.page()!.tables.upsert('userDetail', 1, {
      users: { type: USER_ENTITY_TYPE, id: 1 },
      [USER_CONNECTIONS_SLOT]: {
        [USER_PRESENCE_FIELD]: 'online',
        [USER_ONLINE_SESSION_COUNT_FIELD]: 1,
        [USER_OPEN_SESSION_COUNT_FIELD]: 1,
      },
    })
    const fallback = await firstTile(plain.context)
    expect(fallback.caption).toBe('Open connections')
    expect(fallback.tile.text()).toBe('1')
    expect(fallback.tile.find('a').exists()).toBe(false)
    expect(fallback.overview.text()).not.toMatch(/\d+ open now/)

    // A read list with no session is a zero, and still the way to the tab.
    const empty = userContext()
    giveSessions(empty.context.scopes, [])
    const none = await firstTile(empty.context)
    expect(none.caption).toBe('Sessions')
    expect(none.tile.text()).toBe('0')
    expect(none.tile.get('a').attributes('href')).toBe('/hilos/user/1/sessions')
    expect(none.overview.text()).not.toMatch(/\d+ open now/)

    const unknown = userContext()
    giveSessions(unknown.context.scopes, [sessionItem(41)])
    unknown.context.scopes.page()!.tables.upsert('userDetail', 1, {
      users: { type: USER_ENTITY_TYPE, id: 1 },
      [USER_CONNECTIONS_SLOT]: {
        [USER_PRESENCE_FIELD]: 'online',
        [USER_ONLINE_SESSION_COUNT_FIELD]: 1,
        [USER_OPEN_SESSION_COUNT_FIELD]: null,
      },
    })
    const missing = await firstTile(unknown.context)
    expect(missing.tile.text()).toBe('1')
    expect(missing.overview.text()).not.toMatch(/\d+ open now/)

    // A viewer of the admin view mode is shown the mark, not a number.
    const hidden = userContext()
    giveSessions(hidden.context.scopes, [
      sessionItem(41, ['ak-a', 'ak-b']),
      sessionItem(42, ['ak-c']),
      sessionItem(43),
    ])
    hidden.context.scopes.page()!.tables.upsert('userDetail', 1, {
      users: { type: USER_ENTITY_TYPE, id: 1 },
      [USER_CONNECTIONS_SLOT]: {
        [USER_PRESENCE_FIELD]: 'online',
        [USER_ONLINE_SESSION_COUNT_FIELD]: 3,
        [USER_OPEN_SESSION_COUNT_FIELD]: 2,
      },
    })
    hidden.context.scopes.session.data.set('adminViewMode', true)
    const release = bindAdminAccess(hidden.context.scopes)
    try {
      const viewer = await firstTile(hidden.context)
      expect(viewer.caption).toBe('Sessions')
      expect(viewer.tile.find('[data-id="hilos-hidden"]').exists()).toBe(true)
      expect(viewer.tile.text()).not.toMatch(/\d/)
      expect(viewer.tile.find('a').exists()).toBe(false)
      expect(
        viewer.overview
          .findAll('p')
          .find((text) => text.text() === '2 open now')
          ?.isVisible(),
      ).toBe(true)
    } finally {
      release()
    }
    expect([
      ...plain.sent,
      ...empty.sent,
      ...unknown.sent,
      ...hidden.sent,
    ]).toEqual([])
  })

  it('renders the read-only time zone through live visible and hidden entity updates', async () => {
    const { context } = userContext()
    const page = context.scopes.page()!
    const userRef = { type: 'user', id: 1 }
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(context) },
      attachTo: document.body,
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    await nextTick()

    const row = wrapper.get('[data-id="hilos-user-time-zone"]')
    const selectedTimeZone = 'Pacific/Honolulu'
    const automaticTimeZone = 'Automatic — follows the browser'
    const attributeValues = (): string =>
      [row.element, ...Array.from(row.element.querySelectorAll('*'))]
        .flatMap((element) =>
          Array.from(element.attributes, (attribute) => attribute.value),
        )
        .join(' ')
    const updateTimeZone = async (
      timeZone: Hideable<string | null>,
    ): Promise<void> => {
      page.entities.upsert(userRef, { timeZone })
      await nextTick()
    }
    const expectHidden = (): void => {
      expect(row.get('[data-id="hilos-hidden"]').text()).toBe('Hidden')
      expect(row.findAll('p').map((paragraph) => paragraph.text())).toEqual([
        'Time zone',
      ])
      expect(row.element.outerHTML).not.toContain(selectedTimeZone)
      expect(row.element.outerHTML).not.toContain(automaticTimeZone)
      expect(attributeValues()).not.toContain(selectedTimeZone)
      expect(attributeValues()).not.toContain(automaticTimeZone)
    }

    expect(row.findAll('p').map((paragraph) => paragraph.text())).toEqual([
      'Time zone',
      automaticTimeZone,
    ])
    expect(row.findAll('button, a, input, select, textarea')).toHaveLength(0)

    await updateTimeZone(HIDDEN_VALUE)
    expectHidden()

    await updateTimeZone(selectedTimeZone)
    expect(row.findAll('p').map((paragraph) => paragraph.text())).toEqual([
      'Time zone',
      selectedTimeZone,
    ])
    expect(attributeValues()).not.toContain(selectedTimeZone)

    await updateTimeZone(HIDDEN_VALUE)
    expectHidden()

    await updateTimeZone(selectedTimeZone)
    expect(row.findAll('p').map((paragraph) => paragraph.text())).toEqual([
      'Time zone',
      selectedTimeZone,
    ])
    await updateTimeZone(null)
    expect(row.findAll('p').map((paragraph) => paragraph.text())).toEqual([
      'Time zone',
      automaticTimeZone,
    ])
    await updateTimeZone(HIDDEN_VALUE)
    expectHidden()

    await updateTimeZone(selectedTimeZone)
    expect(row.findAll('p').map((paragraph) => paragraph.text())).toEqual([
      'Time zone',
      selectedTimeZone,
    ])
  })

  it('uses affirmative state sentences without Yes/No badges and keeps deletion details', async () => {
    const { context } = userContext()
    const effectiveAt = Date.now() + 5 * 86_400_000
    context.scopes
      .page()!
      .entities.upsert({ type: 'user', id: 1 }, { admin: true })
    context.scopes.page()!.data.set(
      'accountStanding',
      standing({
        shown: 'blocked',
        blocked: true,
        frozen: true,
        deletionEffectiveAt: effectiveAt,
        lapsed: [{ document: 'terms', deadline: '2026-09-01' }],
      }),
    )
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(context) },
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    await nextTick()
    const overview = wrapper.get('[data-id="hilos-user-detail"]')
    expect(
      overview
        .findAll('[data-id$="-state"] > p:first-child')
        .map((row) => row.text()),
    ).toEqual(['Administrator', 'Blocked', 'Frozen', 'Deletion scheduled'])
    expect(
      overview.get('[data-id="hilos-user-deletion-state"]').text(),
    ).toContain('5 days left')
    expect(overview.get('[data-id="hilos-user-frozen-lapsed"]').text()).toBe(
      'Terms of use — deadline passed 01.09.2026',
    )
    expect(overview.findAll('.badge')).toHaveLength(0)
  })

  it('omits the project section when no slot is supplied and never invokes it without detail', async () => {
    const { context, removeRow } = userContext()
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(context) },
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    await nextTick()
    expect(
      wrapper.findAll('[data-id="hilos-user-detail"] section'),
    ).toHaveLength(3)
    expect(wrapper.findAll('h2').map((heading) => heading.text())).toEqual([
      'Profile',
      'Rights',
      'Access to the product',
    ])
    removeRow()
    await nextTick()
    wrapper.unmount()
    const slot = vi.fn(() => h('section', 'Chat participant'))
    const pending = mount(HilosUserPage, {
      props: { context: markRaw(context) },
      slots: { 'project-overview': slot },
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(pending)
    expect(slot).not.toHaveBeenCalled()
    expect(pending.get('[data-id="hilos-user-empty"]').text()).toBe(
      'Loading user…',
    )
    expect(pending.text()).not.toContain('Chat participant')
  })

  it('passes the permitted readonly detail to project content inside the view-mode providers', async () => {
    const { context, renameElsewhere, removeRow } = userContext()
    context.scopes.session.data.set('adminViewMode', true)
    context.scopes
      .page()!
      .entities.upsert({ type: 'user', id: 1 }, { name: HIDDEN_VALUE })
    const release = bindAdminAccess(context.scopes)
    const slot = vi.fn(({ detail }: { detail: HilosUserDetailRow }) =>
      h('section', [
        h(HilosHideable, { value: detail.name }),
        h(LoadingButton, { 'data-id': 'project-confirm' }, () => 'Confirm'),
      ]),
    )
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(context) },
      slots: { 'project-overview': slot },
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    try {
      await nextTick()
      expect(slot.mock.lastCall?.[0].detail.name).toEqual(HIDDEN_VALUE)
      expect(slot.mock.lastCall?.[0].detail.id).toBe(1)
      expect(wrapper.text()).not.toContain('Alice')
      expect(
        wrapper.get('[data-id="project-confirm"]').attributes('disabled'),
      ).toBeDefined()
      expect(
        wrapper
          .get('[data-id="project-confirm"]')
          .attributes('aria-describedby'),
      ).toBe(HILOS_VIEW_MODE_STRIP_TEXT_ID)
      renameElsewhere('Allowed by the next answer')
      await nextTick()
      expect(slot.mock.lastCall?.[0].detail.name).toBe(
        'Allowed by the next answer',
      )
      removeRow()
      await nextTick()
      expect(wrapper.find('[data-id="project-confirm"]').exists()).toBe(false)
    } finally {
      release()
    }
  })

  it('keeps one merged notice and project navigation while removing every body mutation', async () => {
    const { context, standingFrame, sent } = userContext(true, {
      impersonation: impersonationSettings(),
    })
    const slot = vi.fn(({ detail }: { detail: HilosUserDetailRow }) =>
      h('section', [
        h('h2', 'Chat participant'),
        h('a', { href: `/user/${detail.id}` }, 'Open participant card'),
      ]),
    )
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(context) },
      slots: { 'project-overview': slot },
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    standingFrame({
      userId: 1,
      accountStanding: standing({
        shown: 'merged',
        blocked: true,
        mergedInto: 9,
        mergedIntoName: 'Bob',
      }),
    })
    await nextTick()
    const overview = wrapper.get('[data-id="hilos-user-detail"]')
    expect(wrapper.findAll('[data-id="hilos-user-merged"]')).toHaveLength(1)
    expect(overview.findAll('button')).toHaveLength(0)
    expect(overview.findAll('h2').map((heading) => heading.text())).toEqual([
      'Profile',
      'Chat participant',
    ])
    expect(overview.get('a').attributes('href')).toBe('/user/1')
    expect(slot.mock.lastCall?.[0].detail.id).toBe(1)
    expect(sent).toEqual([])
  })
})

describe('HilosUserPage rename modal', () => {
  it('reformats activity in an already open candidate picker and keeps null or invalid values empty', async () => {
    const zone = readerTimeZone()
    try {
      const world = userContext(true)
      const page = world.context.scopes.page()!
      page.entities.upsert({ type: 'user', id: 2 }, { lastActivity: 0 })
      const wrapper = mount(HilosUserPage, {
        props: { context: markRaw(world.context) },
        attachTo: document.body,
        global: {
          provide: { [hilosRouterKey as symbol]: router(world.context.scopes) },
        },
      })
      mounted.push(wrapper)
      await nextTick()
      modalEl('hilos-user-merge-open')?.click()
      await flushPromises()
      await nextTick()
      const automatic = formatMoment(0)
      expect(modalEl('modal')?.textContent).toContain(automatic)
      zone.choose('Pacific/Kiritimati')
      await nextTick()
      expect(formatMoment(0)).not.toBe(automatic)
      expect(modalEl('modal')?.textContent).toContain(formatMoment(0))
      expect(modalEl('modal')?.textContent).not.toContain(automatic)
      zone.choose(null)
      await nextTick()
      expect(modalEl('modal')?.textContent).toContain(automatic)
      for (const lastActivity of [null, NaN]) {
        page.entities.upsert({ type: 'user', id: 2 }, { lastActivity })
        await nextTick()
        expect(modalEl('modal')?.textContent).not.toContain(automatic)
        expect(modalEl('modal')?.textContent).toContain('—')
      }
      expect(
        world.context.users.signal({ type: 'user', id: 2 }).get()?.lastActivity,
      ).toBeNaN()
    } finally {
      zone.release()
    }
  })

  it('shows the merge zone only when enabled and locks Next without a candidate', async () => {
    const disabled = userContext()
    const disabledWrapper = mount(HilosUserPage, {
      props: { context: markRaw(disabled.context) },
      global: {
        provide: {
          [hilosRouterKey as symbol]: router(disabled.context.scopes),
        },
      },
    })
    mounted.push(disabledWrapper)
    await nextTick()
    expect(
      disabledWrapper.find('[data-id="hilos-user-merge-zone"]').exists(),
    ).toBe(false)

    const enabled = userContext(true)
    const enabledWrapper = mount(HilosUserPage, {
      props: { context: markRaw(enabled.context) },
      attachTo: document.body,
      global: {
        provide: { [hilosRouterKey as symbol]: router(enabled.context.scopes) },
      },
    })
    mounted.push(enabledWrapper)
    await nextTick()
    expect(
      enabledWrapper.find('[data-id="hilos-user-merge-zone"]').exists(),
    ).toBe(true)
    modalEl('hilos-user-merge-open')?.click()
    await flushPromises()
    await nextTick()
    expect(document.activeElement).toBe(modalEl('hilos-table-search'))
    expect(
      document.body.querySelectorAll('[data-id="hilos-user-merge-row-2"]'),
    ).toHaveLength(2)
    expect(
      modalEl('modal')
        ?.querySelector('.modal-dialog')
        ?.classList.contains('modal-lg'),
    ).toBe(true)
    expect(
      (modalEl('hilos-user-merge-next') as HTMLButtonElement).disabled,
    ).toBe(true)
  })

  it('requires an independent protection choice and clears it when the live summary changes', async () => {
    const scopes = new ScopeManager()
    const world = userContext(true, {
      scopes,
      detailHasPassword: true,
      candidateHasPassword: true,
      detailHasSecondFactor: true,
      candidateHasSecondFactor: true,
    })
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(world.context) },
      attachTo: document.body,
      global: {
        provide: { [hilosRouterKey as symbol]: router(world.context.scopes) },
      },
    })
    mounted.push(wrapper)
    await nextTick()
    modalEl('hilos-user-merge-open')?.click()
    await flushPromises()
    modalEl('hilos-user-merge-row-2')?.click()
    await nextTick()
    modalEl('hilos-user-merge-next')?.click()
    await nextTick()
    modalEl('hilos-user-merge-fate-survivor')?.click()
    await nextTick()
    const submit = () =>
      modalEl('hilos-user-merge-confirm') as HTMLButtonElement
    expect(submit().disabled).toBe(true)
    modalEl('hilos-user-merge-second-factor-both')?.click()
    await nextTick()
    expect(submit().disabled).toBe(false)
    scopes.page()?.tables.upsert('userDetail', 1, {
      secondFactors: { hasSecondFactor: false },
    })
    await nextTick()
    expect(submit().disabled).toBe(true)
    expect(modalEl('hilos-user-merge-second-factor-survivor')).toBeNull()
    expect(document.body.textContent).toContain('current sessions will end')
    modalEl('hilos-user-merge-second-factor-both')?.click()
    await nextTick()
    submit().click()
    expect(world.sent.at(-1)).toMatchObject({
      action: 'hilos_user_merge',
      data: {
        secondFactorFate: 'both',
        expectedSurvivorHasSecondFactor: false,
        expectedLoserHasSecondFactor: true,
      },
    })
    world.answerMerge('Protection changed')
    await flushPromises()
    expect(modalEl('modal')).not.toBeNull()
    expect(
      (modalEl('hilos-user-merge-second-factor-both') as HTMLInputElement)
        .checked,
    ).toBe(true)
  })

  it('drives password choice, tracked outcomes, and a candidate leaving live', async () => {
    const passwordWorld = userContext(true, {
      detailHasPassword: true,
      candidateHasPassword: true,
    })
    const passwordWrapper = mount(HilosUserPage, {
      props: { context: markRaw(passwordWorld.context) },
      attachTo: document.body,
      global: {
        provide: {
          [hilosRouterKey as symbol]: router(passwordWorld.context.scopes),
        },
      },
    })
    mounted.push(passwordWrapper)
    await nextTick()
    modalEl('hilos-user-merge-open')?.click()
    await flushPromises()
    await nextTick()

    expect(
      (modalEl('hilos-user-merge-row-99') as HTMLInputElement).disabled,
    ).toBe(true)
    modalEl('hilos-user-merge-row-2')?.click()
    await nextTick()
    expect(
      Array.from(
        document.body.querySelectorAll<HTMLInputElement>(
          '[data-id="hilos-user-merge-row-2"]',
        ),
      ).every((choice) => choice.checked),
    ).toBe(true)
    modalEl('hilos-user-merge-next')?.click()
    await nextTick()
    expect(modalEl('hilos-user-merge-fate-survivor')).not.toBeNull()
    expect(
      (modalEl('hilos-user-merge-confirm') as HTMLButtonElement).disabled,
    ).toBe(true)

    modalEl('hilos-user-merge-fate-loser')?.click()
    await nextTick()
    modalEl('hilos-user-merge-confirm')?.click()
    expect(passwordWorld.sent.at(-1)).toMatchObject({
      action: 'hilos_user_merge',
      data: {
        survivorUserId: 1,
        loserUserId: 2,
        passwordFate: 'loser',
        expectedSurvivorHasSecondFactor: false,
        expectedLoserHasSecondFactor: false,
      },
    })
    passwordWorld.answerMerge('Merge refused')
    await nextTick()
    await nextTick()
    expect(modalEl('modal')).not.toBeNull()
    expect(document.body.textContent).toContain('Merge refused')

    passwordWorld.removeCandidate()
    await nextTick()
    expect(modalEl('hilos-user-merge-gone')?.textContent).toContain(
      'No longer available',
    )
    expect(
      (modalEl('hilos-user-merge-confirm') as HTMLButtonElement).disabled,
    ).toBe(true)

    passwordWrapper.unmount()
    mounted.splice(mounted.indexOf(passwordWrapper), 1)
    const plainScopes = new ScopeManager()
    plainScopes.session.data.set('currentUser', {
      type: USER_ENTITY_TYPE,
      id: 99,
    })
    plainScopes.session.entities.upsert(
      { type: USER_ENTITY_TYPE, id: 99 },
      { id: 99, admin: true },
    )
    adminAccessReleases.push(bindAdminAccess(plainScopes))
    const plainWorld = userContext(true, {
      scopes: plainScopes,
      detailHasPassword: true,
      candidateHasPassword: false,
    })
    const plainWrapper = mount(HilosUserPage, {
      props: { context: markRaw(plainWorld.context) },
      attachTo: document.body,
      global: {
        provide: {
          [hilosRouterKey as symbol]: router(plainWorld.context.scopes),
        },
      },
    })
    mounted.push(plainWrapper)
    await nextTick()
    modalEl('hilos-user-merge-open')?.click()
    await flushPromises()
    await nextTick()
    modalEl('hilos-user-merge-row-2')?.click()
    await nextTick()
    modalEl('hilos-user-merge-next')?.click()
    await nextTick()
    expect(modalEl('hilos-user-merge-fate-survivor')).toBeNull()
    const toastsBeforeAccepted = [...hilosToasts.toasts.get()]
    modalEl('hilos-user-merge-confirm')?.click()
    expect(plainWorld.sent.at(-1)).toMatchObject({
      action: 'hilos_user_merge',
      data: {
        survivorUserId: 1,
        loserUserId: 2,
        expectedSurvivorHasSecondFactor: false,
        expectedLoserHasSecondFactor: false,
      },
    })
    plainWorld.answerMerge(undefined, { operationId: 42 })
    await flushPromises()
    await nextTick()
    expect(modalEl('modal')).not.toBeNull()
    expect(modalEl('hilos-user-merge-confirm')).toBeNull()
    expect(modalEl('hilos-user-merge-close')).not.toBeNull()
    expect(document.body.textContent).toContain('Preparing merge')
    expect(hilosToasts.toasts.get()).toEqual(toastsBeforeAccepted)
  })

  it('shows removal notices for unconfirmed password addresses in the merge window (HIL-1276)', async () => {
    // 1. Password on both accounts, candidate unconfirmed
    const loserUnverifiedWorld = userContext(true, {
      detailHasPassword: true,
      candidateHasPassword: true,
      candidateUnverifiedPasswordAddress: 'bob@example.test',
    })
    const w1 = mount(HilosUserPage, {
      props: { context: markRaw(loserUnverifiedWorld.context) },
      attachTo: document.body,
      global: {
        provide: {
          [hilosRouterKey as symbol]: router(
            loserUnverifiedWorld.context.scopes,
          ),
        },
      },
    })
    mounted.push(w1)
    await nextTick()
    modalEl('hilos-user-merge-open')?.click()
    await flushPromises()
    await nextTick()
    modalEl('hilos-user-merge-row-2')?.click()
    await nextTick()
    modalEl('hilos-user-merge-next')?.click()
    await nextTick()

    const survivorRemoves = modalEl('hilos-user-merge-fate-survivor-removes')
    expect(survivorRemoves?.textContent).toContain(
      'bob@example.test is not confirmed and will be removed, not moved.',
    )
    const noneRemoves = modalEl('hilos-user-merge-fate-none-removes')
    expect(noneRemoves?.textContent).toContain(
      'bob@example.test is not confirmed and will be removed, not moved.',
    )
    expect(modalEl('hilos-user-merge-fate-loser-removes')).toBeNull()
    const survivorRadio = document.getElementById(
      'hilos-user-merge-fate-survivor-field',
    )
    expect(survivorRadio?.getAttribute('aria-describedby')).toBe(
      'hilos-user-merge-fate-survivor-removes',
    )
    w1.unmount()
    mounted.splice(mounted.indexOf(w1), 1)

    // 2. Password on both accounts, survivor unconfirmed
    const survivorUnverifiedWorld = userContext(true, {
      detailHasPassword: true,
      detailUnverifiedPasswordAddress: 'alice@example.test',
      candidateHasPassword: true,
    })
    const w2 = mount(HilosUserPage, {
      props: { context: markRaw(survivorUnverifiedWorld.context) },
      attachTo: document.body,
      global: {
        provide: {
          [hilosRouterKey as symbol]: router(
            survivorUnverifiedWorld.context.scopes,
          ),
        },
      },
    })
    mounted.push(w2)
    await nextTick()
    modalEl('hilos-user-merge-open')?.click()
    await flushPromises()
    await nextTick()
    modalEl('hilos-user-merge-row-2')?.click()
    await nextTick()
    modalEl('hilos-user-merge-next')?.click()
    await nextTick()

    expect(modalEl('hilos-user-merge-fate-survivor-removes')).toBeNull()
    const loserRemoves = modalEl('hilos-user-merge-fate-loser-removes')
    expect(loserRemoves?.textContent).toContain(
      'alice@example.test is not confirmed and will be removed.',
    )
    w2.unmount()
    mounted.splice(mounted.indexOf(w2), 1)

    // 3. Both passwords confirmed
    const confirmedWorld = userContext(true, {
      detailHasPassword: true,
      candidateHasPassword: true,
    })
    const w3 = mount(HilosUserPage, {
      props: { context: markRaw(confirmedWorld.context) },
      attachTo: document.body,
      global: {
        provide: {
          [hilosRouterKey as symbol]: router(confirmedWorld.context.scopes),
        },
      },
    })
    mounted.push(w3)
    await nextTick()
    modalEl('hilos-user-merge-open')?.click()
    await flushPromises()
    await nextTick()
    modalEl('hilos-user-merge-row-2')?.click()
    await nextTick()
    modalEl('hilos-user-merge-next')?.click()
    await nextTick()

    expect(modalEl('hilos-user-merge-fate-survivor-removes')).toBeNull()
    expect(modalEl('hilos-user-merge-fate-loser-removes')).toBeNull()
    expect(modalEl('hilos-user-merge-fate-none-removes')).toBeNull()
    w3.unmount()
    mounted.splice(mounted.indexOf(w3), 1)

    // 4. Password only on one account
    const singlePasswordWorld = userContext(true, {
      detailHasPassword: true,
      candidateHasPassword: false,
    })
    const w4 = mount(HilosUserPage, {
      props: { context: markRaw(singlePasswordWorld.context) },
      attachTo: document.body,
      global: {
        provide: {
          [hilosRouterKey as symbol]: router(
            singlePasswordWorld.context.scopes,
          ),
        },
      },
    })
    mounted.push(w4)
    await nextTick()
    modalEl('hilos-user-merge-open')?.click()
    await flushPromises()
    await nextTick()
    modalEl('hilos-user-merge-row-2')?.click()
    await nextTick()
    modalEl('hilos-user-merge-next')?.click()
    await nextTick()

    expect(modalEl('hilos-user-merge-fate-survivor')).toBeNull()
    expect(modalEl('hilos-user-merge-fate-survivor-removes')).toBeNull()
    w4.unmount()
    mounted.splice(mounted.indexOf(w4), 1)
  })

  it('opens on the committed name with save locked and the message line empty', async () => {
    const { context } = userContext()
    await openModal(context)

    expect(nameInput().value).toBe('Alice')
    expect(saveButton().disabled).toBe(true)
    expect(modalEl('hilos-user-edit-notice')).toBeNull()
    expect(modalEl('hilos-user-edit-notice-idle')).not.toBeNull()
  })

  it('reloads a pristine edit when the name changes elsewhere and says so', async () => {
    const { context, renameElsewhere } = userContext()
    await openModal(context)

    renameElsewhere('Alicia')
    await nextTick()
    await nextTick()

    expect(nameInput().value).toBe('Alicia')
    expect(modalEl('conflict-badge')).toBeNull()
    expect(modalEl('hilos-user-edit-notice')?.textContent).toContain(
      'Updated just now',
    )
    expect(saveButton().disabled).toBe(true)

    // The person types over the taken name: the note about it goes out.
    await typeDraft('Alicia B')
    expect(modalEl('hilos-user-edit-notice')).toBeNull()
    expect(saveButton().disabled).toBe(false)
  })

  it('sends nothing on Enter while a conflict stands', async () => {
    const { context, renameElsewhere, sent } = userContext()
    await openModal(context)
    await typeDraft('Mine')
    renameElsewhere('Theirs')
    await nextTick()
    await nextTick()

    nameInput().form?.dispatchEvent(new Event('submit', { cancelable: true }))
    await nextTick()

    expect(sent).toHaveLength(0)
    expect(modalEl('conflict-badge')).not.toBeNull()
  })

  it('surfaces a conflict on a dirty edit, hides merge, and Keep mine sends mine', async () => {
    const { context, renameElsewhere, sent } = userContext()
    await openModal(context)
    await typeDraft('Mine')

    renameElsewhere('Theirs')
    await nextTick()
    await nextTick()

    expect(modalEl('conflict-badge')).not.toBeNull()
    expect(modalEl('hilos-user-edit-notice')?.textContent).toContain(
      'Changed elsewhere to "Theirs"',
    )
    expect(modalEl('conflict-merge')).toBeNull()
    expect(saveButton().disabled).toBe(true)
    expect(nameInput().value).toBe('Mine')

    modalEl('conflict-accept-mine')?.click()
    await nextTick()
    expect(modalEl('conflict-badge')).toBeNull()
    expect(modalEl('hilos-user-edit-notice')).toBeNull()
    expect(saveButton().disabled).toBe(false)

    saveButton().click()
    await nextTick()
    expect(sent).toHaveLength(1)
    expect(sent[0]?.action).toBe('hilos_user_update')
    expect(sent[0]?.data).toEqual({ id: 1, name: 'Mine' })
  })

  it('Take theirs sets the name to the live value, says so, and locks save', async () => {
    const { context, renameElsewhere } = userContext()
    await openModal(context)
    await typeDraft('Mine')
    renameElsewhere('Theirs')
    await nextTick()
    await nextTick()

    modalEl('conflict-accept-theirs')?.click()
    await nextTick()

    expect(nameInput().value).toBe('Theirs')
    expect(modalEl('conflict-badge')).toBeNull()
    expect(modalEl('hilos-user-edit-notice')?.textContent).toContain(
      'Updated just now',
    )
    expect(saveButton().disabled).toBe(true)
  })

  it('locks save as Deleted and keeps the draft when the row goes under the modal', async () => {
    const { context, removeRow } = userContext()
    await openModal(context)
    await typeDraft('Mine')
    removeRow()
    await nextTick()
    await nextTick()

    expect(modalEl('hilos-user-edit-notice')?.textContent).toContain(
      'Deleted elsewhere',
    )
    expect(saveButton().disabled).toBe(true)
    expect(saveButton().textContent?.trim()).toBe('Deleted')
    expect(nameInput().value).toBe('Mine')
    expect(modalEl('modal')).not.toBeNull()
  })

  it('waits for the name it sent: Take theirs in flight keeps the modal open until that name lands', async () => {
    const { context, renameElsewhere, sent } = userContext()
    await openModal(context)
    await typeDraft('Mine')
    saveButton().click()
    await nextTick()
    expect(sent.at(-1)?.data).toEqual({ id: 1, name: 'Mine' })

    renameElsewhere('Theirs')
    await nextTick()
    await nextTick()
    modalEl('conflict-accept-theirs')?.click()
    await nextTick()
    expect(nameInput().value).toBe('Theirs')
    expect(modalEl('modal')).not.toBeNull()

    // A third name lands in the untouched form: the draft matches the live name
    // again, but that is not the name this rename sent.
    renameElsewhere('Other')
    await nextTick()
    await nextTick()
    expect(nameInput().value).toBe('Other')
    expect(modalEl('modal')).not.toBeNull()

    renameElsewhere('Mine')
    await nextTick()
    await nextTick()
    expect(modalEl('modal')).toBeNull()
  })

  it('forgets the name it sent once the rename is refused', async () => {
    const { context, renameElsewhere, failRename } = userContext()
    await openModal(context)
    await typeDraft('Mine')
    saveButton().click()
    await nextTick()

    failRename()
    await nextTick()
    expect(saveButton().disabled).toBe(false)

    renameElsewhere('Mine')
    await nextTick()
    await nextTick()
    expect(modalEl('modal')).not.toBeNull()
  })

  it('holds the dialog and locks its body while the rename is in flight, and frees the same field after a refusal', async () => {
    const { context, renameElsewhere, failRename, sent } = userContext()
    await openModal(context)
    await typeDraft('Mine')
    const field = nameInput()
    const body = bodyLock()
    const cancel = modalEl('hilos-user-cancel') as HTMLButtonElement
    const close = modalEl('modal-close') as HTMLButtonElement
    expect(body?.contains(field)).toBe(true)
    expect(body?.disabled).toBe(false)

    saveButton().click()
    await nextTick()
    expect(sent.map((entry) => entry.action)).toEqual(['hilos_user_update'])
    expect(body?.disabled).toBe(true)
    expect(cancel.disabled).toBe(true)
    expect(close.disabled).toBe(true)
    tryClosing()
    field.form?.dispatchEvent(new Event('submit', { cancelable: true }))
    await nextTick()
    expect(modalEl('modal')).not.toBeNull()
    expect(modalEl('modal-confirm')).toBeNull()
    expect(sent).toHaveLength(1)

    failRename()
    await nextTick()
    expect(modalEl('modal')).not.toBeNull()
    expect(bodyLock()).toBe(body)
    expect(nameInput()).toBe(field)
    expect(field.value).toBe('Mine')
    expect(body?.disabled).toBe(false)
    expect(cancel.disabled).toBe(false)
    expect(close.disabled).toBe(false)

    await typeDraft('Mine again')
    saveButton().click()
    await nextTick()
    expect(sent.at(-1)?.data).toEqual({ id: 1, name: 'Mine again' })
    renameElsewhere('Mine again')
    await nextTick()
    await nextTick()
    expect(modalEl('modal')).toBeNull()
  })

  it('asks before discarding a changed draft', async () => {
    const { context } = userContext()
    await openModal(context)
    await typeDraft('Mine')

    modalEl('modal-close')?.click()
    await nextTick()
    // The discard question is the modal's own confirm step: the dialog stays.
    expect(modalEl('modal')).not.toBeNull()
    expect(modalEl('modal-confirm-discard')).not.toBeNull()

    modalEl('modal-confirm-discard')?.click()
    await nextTick()
    expect(modalEl('modal')).toBeNull()
  })
})

describe('HilosUserPage merge draft', () => {
  const releases: (() => void)[] = []
  afterEach(() => {
    for (const release of releases.splice(0)) release()
    hilosToasts.clear()
  })

  async function openDraft(options: Parameters<typeof userContext>[1] = {}) {
    const world = userContext(true, options)
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(world.context) },
      attachTo: document.body,
      global: {
        provide: { [hilosRouterKey as symbol]: router(world.context.scopes) },
      },
    })
    mounted.push(wrapper)
    await nextTick()
    modalEl('hilos-user-merge-open')!.click()
    await flushPromises()
    return world
  }

  async function showSummary() {
    modalEl('hilos-user-merge-row-2')!.click()
    await nextTick()
    modalEl('hilos-user-merge-next')!.click()
    await nextTick()
  }

  function updateDetail(
    world: ReturnType<typeof userContext>,
    slots: Record<string, unknown>,
  ) {
    const tables = world.context.scopes.page()!.tables
    tables.upsert('userDetail', 1, {
      ...tables.signal('userDetail').get()[0]!.slots,
      ...slots,
    })
  }

  function radio(id: string) {
    return modalEl(id) as HTMLInputElement
  }

  function button(id: string) {
    return modalEl(id) as HTMLButtonElement
  }

  async function chooseFates() {
    radio('hilos-user-merge-fate-loser').click()
    radio('hilos-user-merge-second-factor-both').click()
    await nextTick()
    expect(button('hilos-user-merge-confirm').disabled).toBe(false)
  }

  function adminScopes() {
    const scopes = new ScopeManager()
    scopes.session.data.set('currentUser', { type: USER_ENTITY_TYPE, id: 99 })
    scopes.session.entities.upsert(
      { type: USER_ENTITY_TYPE, id: 99 },
      { id: 99, admin: true },
    )
    releases.push(bindAdminAccess(scopes))
    return scopes
  }

  it('observes an accepted operation in the same modal until durable completion, without a toast', async () => {
    const world = await openDraft({ scopes: adminScopes() })
    await showSummary()
    const dialog = document.querySelector('[role="dialog"]')!
    const status = dialog.querySelector('[role="status"]')!
    const toastsBefore = [...hilosToasts.toasts.get()]
    button('hilos-user-merge-confirm').click()
    await nextTick()
    expect(button('hilos-user-merge-confirm').getAttribute('aria-busy')).toBe(
      'true',
    )
    expect(button('hilos-user-merge-cancel').disabled).toBe(true)
    expect(
      world.sent.filter(({ action }) => action === 'hilos_user_merge'),
    ).toHaveLength(1)

    world.answerMerge(undefined, { operationId: 41 })
    await flushPromises()
    expect(document.querySelector('[role="dialog"]')).toBe(dialog)
    expect(dialog.getAttribute('aria-label')).toBe('Account merge')
    expect(dialog.querySelector('[role="status"]')).toBe(status)
    expect(status.textContent?.trim()).toBe('Preparing merge')
    expect(modalEl('hilos-user-merge-confirm')).toBeNull()
    expect(modalEl('hilos-user-merge-summary')).toBeNull()
    expect(modalEl('hilos-user-merge-close')).not.toBeNull()
    expect(hilosToasts.toasts.get()).toEqual(toastsBefore)

    world.standingFrame({
      userId: 1,
      accountStanding: standing(),
      accountMerge: mergeProgress({
        operationId: 42,
        state: 'end',
        outcome: 'completed',
      }),
    })
    await nextTick()
    expect(status.textContent?.trim()).toBe('Preparing merge')
    world.standingFrame({
      userId: 1,
      accountStanding: standing(),
      accountMerge: mergeProgress({
        state: 'wait',
        stage: 'go',
        outcome: 'completed',
      }),
    })
    await nextTick()
    expect(status.textContent?.trim()).toBe('Merge in progress')
    world.standingFrame({
      userId: 1,
      accountStanding: standing({ shown: 'merged', mergedInto: 9 }),
      accountMerge: mergeProgress({ state: 'end', outcome: 'completed' }),
    })
    await nextTick()
    expect(document.querySelector('[role="dialog"]')).toBe(dialog)
    expect(status.textContent?.trim()).toBe('Merge completed')
    expect(hilosToasts.toasts.get()).toEqual(toastsBefore)
  })

  it('keeps keyboard observation after canceling the first live progress of an accepted start', async () => {
    const world = await openDraft({ scopes: adminScopes() })
    await showSummary()
    const dialog = document.querySelector('[role="dialog"]')!
    button('hilos-user-merge-confirm').click()
    world.answerMerge(undefined, { operationId: 41 })
    await flushPromises()
    world.standingFrame({
      userId: 1,
      accountStanding: standing(),
      accountMerge: mergeProgress(),
    })
    await flushPromises()
    const cancel = button('hilos-user-merge-operation-cancel')
    cancel.focus()
    cancel.click()
    await nextTick()
    expect(document.activeElement).toBe(cancel)
    expect(cancel.disabled).toBe(false)
    expect(cancel.getAttribute('aria-busy')).toBe('true')
    expect(cancel.getAttribute('aria-disabled')).toBe('true')
    cancel.click()
    expect(
      world.sent.filter(({ action }) => action === 'hilos_user_merge_cancel'),
    ).toHaveLength(1)
    world.answerMergeCancel()
    await flushPromises()
    expect(document.querySelector('[role="dialog"]')).toBe(dialog)
    expect(modalEl('hilos-user-merge-cancel')).toBeNull()
    expect(dialog.contains(document.activeElement)).toBe(true)
    document.activeElement!.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
    )
    await flushPromises()
    expect(modalEl('modal')).toBeNull()
    expect(modalEl('modal-confirm-discard')).toBeNull()
  })

  it.each([
    ['accepted', 'row loss'],
    ['accepted', 'person change'],
    ['live adoption', 'row loss'],
    ['live adoption', 'person change'],
  ] as const)(
    'closes %s observation after %s without reopening the draft when the row returns',
    async (start, change) => {
      const world = await openDraft({ scopes: adminScopes() })
      await showSummary()
      const tables = world.context.scopes.page()!.tables
      const slots = tables.signal('userDetail').get()[0]!.slots
      button('hilos-user-merge-confirm').click()
      if (start === 'accepted') {
        world.answerMerge(undefined, { operationId: 41 })
      } else {
        world.answerMerge(undefined, { operationId: 0 })
        await flushPromises()
        expect(modalEl('hilos-user-merge-summary')).not.toBeNull()
        world.standingFrame({
          userId: 1,
          accountStanding: standing(),
          accountMerge: mergeProgress({
            choice: {
              passwordFate: null,
              secondFactorFate: null,
              expectedSurvivorHasSecondFactor: false,
              expectedLoserHasSecondFactor: false,
            },
          }),
        })
      }
      await flushPromises()
      expect(modalEl('hilos-user-merge-summary')).toBeNull()
      expect(modalEl('hilos-user-merge-close')).not.toBeNull()

      if (change === 'row loss') {
        world.removeRow()
      } else {
        updateDetail(world, { users: { type: USER_ENTITY_TYPE, id: 2 } })
      }
      await flushPromises()
      expect(modalEl('modal')).toBeNull()
      tables.upsert('userDetail', 1, slots)
      await flushPromises()
      expect(modalEl('modal')).toBeNull()
    },
  )

  it.each(['row loss', 'person change'] as const)(
    'closes late observation after %s before render without reopening the draft when the row returns',
    async (change) => {
      const world = await openDraft({ scopes: adminScopes() })
      await showSummary()
      const dialog = document.querySelector('[role="dialog"]')!
      const tables = world.context.scopes.page()!.tables
      const slots = tables.signal('userDetail').get()[0]!.slots
      button('hilos-user-merge-confirm').click()
      world.answerMerge(undefined, { operationId: 0 })
      await flushPromises()
      expect(modalEl('hilos-user-merge-summary')).not.toBeNull()
      expect(dialog.querySelector('[role="status"]')?.textContent?.trim()).toBe(
        'The merge request got no answer. If the merge started, it appears here.',
      )

      world.standingFrame({
        userId: 1,
        accountStanding: standing(),
        accountMerge: mergeProgress({
          choice: {
            passwordFate: null,
            secondFactorFate: null,
            expectedSurvivorHasSecondFactor: false,
            expectedLoserHasSecondFactor: false,
          },
        }),
      })
      if (change === 'row loss') {
        world.removeRow()
      } else {
        updateDetail(world, { users: { type: USER_ENTITY_TYPE, id: 2 } })
      }
      await flushPromises()
      expect(modalEl('modal')).toBeNull()
      tables.upsert('userDetail', 1, slots)
      await flushPromises()
      expect(modalEl('modal')).toBeNull()
    },
  )

  it('keeps the second step and its chosen fates with the server refusal', async () => {
    const world = await openDraft({
      scopes: adminScopes(),
      detailHasPassword: true,
      candidateHasPassword: true,
      detailHasSecondFactor: true,
      candidateHasSecondFactor: true,
    })
    await showSummary()
    await chooseFates()
    button('hilos-user-merge-confirm').click()
    world.answerMerge('The other account is reserved elsewhere.')
    await flushPromises()
    expect(modalEl('hilos-user-merge-summary')).not.toBeNull()
    expect(radio('hilos-user-merge-fate-loser').checked).toBe(true)
    expect(radio('hilos-user-merge-second-factor-both').checked).toBe(true)
    expect(button('hilos-user-merge-confirm').disabled).toBe(false)
    expect(modalEl('hilos-action-error')?.textContent).toContain(
      'The other account is reserved elsewhere.',
    )
    expect(hilosToasts.toasts.get().at(-1)).toMatchObject({
      message: 'The other account is reserved elsewhere.',
      severity: 'error',
    })
  })

  it.each(['disconnected', 'timeout', 'invalid-reply'] as const)(
    'keeps the draft after %s and follows only the exact new operation',
    async (outcome) => {
      const world = await openDraft({
        scopes: adminScopes(),
        detailHasPassword: true,
        candidateHasPassword: true,
        detailHasSecondFactor: true,
        candidateHasSecondFactor: true,
      })
      await showSummary()
      await chooseFates()
      const dialog = document.querySelector('[role="dialog"]')!
      const status = dialog.querySelector('[role="status"]')!
      expect(status.getAttribute('aria-live')).toBe('polite')
      expect(status.textContent?.trim()).toBe('')
      try {
        if (outcome === 'timeout') {
          vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
        }
        button('hilos-user-merge-confirm').click()
        if (outcome === 'timeout') {
          vi.runAllTimers()
        } else if (outcome === 'disconnected') {
          world.disconnect()
        } else {
          world.answerMerge(undefined, { operationId: 0 })
        }
        await flushPromises()
      } finally {
        vi.useRealTimers()
      }
      expect(document.querySelector('[role="dialog"]')).toBe(dialog)
      expect(dialog.querySelector('[role="status"]')).toBe(status)
      expect(status.textContent?.trim()).toBe(
        'The merge request got no answer. If the merge started, it appears here.',
      )
      expect(dialog.querySelector('[role="alert"]')?.textContent?.trim()).toBe(
        '',
      )
      expect(modalEl('hilos-action-error')).toBeNull()
      expect(modalEl('hilos-user-merge-summary')).not.toBeNull()
      expect(radio('hilos-user-merge-fate-loser').checked).toBe(true)
      expect(radio('hilos-user-merge-second-factor-both').checked).toBe(true)
      expect(button('hilos-user-merge-confirm').disabled).toBe(false)

      const choice = {
        passwordFate: 'loser' as const,
        secondFactorFate: 'both' as const,
        expectedSurvivorHasSecondFactor: true,
        expectedLoserHasSecondFactor: true,
      }
      world.standingFrame({
        userId: 1,
        accountStanding: standing(),
        accountMerge: mergeProgress({
          choice: { ...choice, passwordFate: 'survivor' },
        }),
      })
      await nextTick()
      expect(modalEl('hilos-user-merge-summary')).not.toBeNull()
      const control =
        outcome === 'disconnected'
          ? radio('hilos-user-merge-fate-loser')
          : button('hilos-user-merge-back')
      control.focus()
      expect(document.activeElement).toBe(control)
      world.standingFrame({
        userId: 1,
        accountStanding: standing(),
        accountMerge: mergeProgress({ operationId: 42, choice }),
      })
      await flushPromises()
      expect(document.querySelector('[role="dialog"]')).toBe(dialog)
      expect(dialog.querySelector('[role="status"]')).toBe(status)
      expect(status.textContent?.trim()).toBe('Preparing merge')
      expect(modalEl('hilos-user-merge-summary')).toBeNull()
      expect(modalEl('hilos-user-merge-close')).not.toBeNull()
      expect(dialog.contains(document.activeElement)).toBe(true)
      const close = button('hilos-user-merge-close')
      close.focus()
      world.standingFrame({
        userId: 1,
        accountStanding: standing(),
        accountMerge: mergeProgress({ operationId: 43, choice }),
      })
      await nextTick()
      expect(status.textContent?.trim()).toBe(
        'The merge operation has changed. Close this window and open it again.',
      )
      expect(document.activeElement).toBe(close)
      close.dispatchEvent(
        new KeyboardEvent('keydown', {
          key: 'Tab',
          bubbles: true,
          cancelable: true,
        }),
      )
      expect(document.activeElement).toBe(modalEl('modal-close'))
      document.activeElement!.dispatchEvent(
        new KeyboardEvent('keydown', {
          key: 'Tab',
          shiftKey: true,
          bubbles: true,
          cancelable: true,
        }),
      )
      expect(document.activeElement).toBe(close)
      document.activeElement!.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
      )
      await flushPromises()
      expect(modalEl('modal-confirm-discard')).toBeNull()
      expect(modalEl('modal')).toBeNull()
    },
  )

  it.each(['modal control', 'external control'])(
    'keeps focus on a surviving %s when adopting a late operation',
    async (target) => {
      const world = await openDraft({ scopes: adminScopes() })
      await showSummary()
      button('hilos-user-merge-confirm').click()
      world.answerMerge(undefined, { operationId: 0 })
      await flushPromises()
      const dialog = document.querySelector<HTMLElement>('[role="dialog"]')!
      const close = button('modal-close')
      close.focus()
      expect(document.activeElement).toBe(close)
      world.standingFrame({
        userId: 1,
        accountStanding: standing(),
        accountMerge: mergeProgress({
          choice: {
            passwordFate: null,
            secondFactorFate: null,
            expectedSurvivorHasSecondFactor: false,
            expectedLoserHasSecondFactor: false,
          },
        }),
      })
      const selected =
        target === 'external control'
          ? document.body.appendChild(document.createElement('button'))
          : close
      if (target === 'external control') {
        selected.textContent = 'Another action'
        expect(dialog.contains(selected)).toBe(false)
        expect(selected.isConnected).toBe(true)
        selected.focus()
      }
      expect(document.activeElement).toBe(selected)
      const focus = vi.spyOn(dialog, 'focus')
      await flushPromises()
      expect(modalEl('hilos-user-merge-summary')).toBeNull()
      expect(modalEl('hilos-user-merge-close')).not.toBeNull()
      expect(document.activeElement).toBe(selected)
      expect(focus).not.toHaveBeenCalled()
    },
  )

  it.each([
    { reserved: true, available: false },
    { reserved: false, available: false },
    null,
    HIDDEN_VALUE,
  ])(
    'blocks an unreadable or unavailable candidate before Apply: %j',
    async (availability) => {
      const world = await openDraft()
      const candidate = radio('hilos-user-merge-row-2')
      const next = button('hilos-user-merge-next')
      candidate.click()
      await nextTick()
      expect(next.disabled).toBe(false)
      world.updateCandidate({ accountMergeAvailability: availability })
      // Both handlers see the new verdict even before Vue paints disabled.
      candidate.dispatchEvent(new Event('change', { bubbles: true }))
      next.click()
      await nextTick()
      expect(radio('hilos-user-merge-row-2').disabled).toBe(true)
      expect(radio('hilos-user-merge-row-2').checked).toBe(false)
      expect(next.disabled).toBe(true)
      expect(modalEl('hilos-user-merge-summary')).toBeNull()
      expect(
        document.querySelector('[role="radiogroup"]')?.textContent,
      ).toContain('Bob')
      world.updateCandidate({
        accountMergeAvailability: { reserved: false, available: true },
      })
      await nextTick()
      expect(radio('hilos-user-merge-row-2').disabled).toBe(false)
      expect(next.disabled).toBe(true)
      expect(world.sent.map((entry) => entry.action)).toEqual([
        'hilos_step_up_start',
      ])
    },
  )

  it.each([false, true])(
    'rejects a departed candidate before and after Apply (own: %s)',
    async (own) => {
      const world = await openDraft()
      const candidate = radio('hilos-user-merge-row-2')
      const next = button('hilos-user-merge-next')
      candidate.click()
      await nextTick()
      world.removeCandidate(own)
      candidate.dispatchEvent(new Event('change', { bubbles: true }))
      next.click()
      await nextTick()
      expect(next.disabled).toBe(true)
      expect(modalEl('hilos-user-merge-summary')).toBeNull()
      if (!own) {
        expect(radio('hilos-user-merge-row-2').disabled).toBe(true)
        const apply = Array.from(document.querySelectorAll('button')).find(
          (entry) => entry.textContent?.trim().startsWith('Apply'),
        )!
        expect(apply).toBeDefined()
        apply.click()
        await flushPromises()
      }
      expect(modalEl('hilos-user-merge-row-2')).toBeNull()
      world.updateCandidate({
        accountMergeAvailability: { reserved: false, available: true },
      })
      await nextTick()
      expect(modalEl('hilos-user-merge-row-2')).toBeNull()
      expect(next.disabled).toBe(true)
      expect(
        world.sent.some((entry) => entry.action === 'hilos_user_merge'),
      ).toBe(false)
    },
  )

  it.each(['reserved', 'unknown', 'removed', 'placeholder'])(
    'keeps the permitted summary but refuses Merge when the candidate becomes %s',
    async (change) => {
      const world = await openDraft()
      await showSummary()
      const confirm = button('hilos-user-merge-confirm')
      expect(confirm.disabled).toBe(false)
      if (change === 'removed' || change === 'placeholder') {
        world.removeCandidate(change === 'placeholder')
      } else {
        world.updateCandidate({
          accountMergeAvailability:
            change === 'reserved' ? { reserved: true, available: false } : null,
        })
      }
      confirm.click()
      await nextTick()
      expect(confirm.disabled).toBe(true)
      expect(modalEl('hilos-user-merge-summary')?.textContent).toContain(
        'Bob (#2)',
      )
      expect(modalEl('hilos-user-merge-gone')?.textContent?.trim()).toBe(
        'No longer available',
      )
      expect(
        world.sent.some((entry) => entry.action === 'hilos_user_merge'),
      ).toBe(false)
      button('hilos-user-merge-back').click()
      await nextTick()
      expect(button('hilos-user-merge-next').disabled).toBe(true)
    },
  )

  it('rechecks the current actor in candidate, Next and Merge handlers', async () => {
    const world = await openDraft()
    await showSummary()
    const confirm = button('hilos-user-merge-confirm')
    world.context.scopes.session.data.set('currentUser', {
      type: USER_ENTITY_TYPE,
      id: 2,
    })
    confirm.click()
    await nextTick()
    expect(confirm.disabled).toBe(true)
    button('hilos-user-merge-back').click()
    await nextTick()
    expect(radio('hilos-user-merge-row-2').disabled).toBe(true)
    radio('hilos-user-merge-row-2').dispatchEvent(
      new Event('change', { bubbles: true }),
    )
    button('hilos-user-merge-next').click()
    await nextTick()
    expect(modalEl('hilos-user-merge-summary')).toBeNull()
    expect(
      world.sent.some((entry) => entry.action === 'hilos_user_merge'),
    ).toBe(false)
  })

  it('invalidates only the choice whose displayed password or protection summary changed', async () => {
    const world = await openDraft({
      detailHasPassword: true,
      candidateHasPassword: true,
      detailHasSecondFactor: true,
      candidateHasSecondFactor: true,
    })
    const page = world.context.scopes.page()!
    await showSummary()
    await chooseFates()
    world.renameElsewhere('Alice renamed')
    page.entities.upsert(
      { type: USER_ENTITY_TYPE, id: 2 },
      { name: 'Bob renamed', lastActivity: 1789812000000 },
    )
    updateDetail(world, {
      connections: { presence: 'away', onlineSessionCount: 0 },
    })
    await nextTick()
    expect(radio('hilos-user-merge-fate-loser').checked).toBe(true)
    expect(radio('hilos-user-merge-second-factor-both').checked).toBe(true)
    expect(button('hilos-user-merge-confirm').disabled).toBe(false)

    for (const account of ['survivor', 'loser']) {
      if (account === 'survivor') {
        updateDetail(world, {
          identities: {
            hasPassword: true,
            unverifiedPasswordAddress: 'alice-new@example.test',
          },
        })
      } else {
        world.updateCandidate({
          unverifiedPasswordAddress: 'bob-new@example.test',
        })
      }
      await nextTick()
      expect(radio('hilos-user-merge-fate-loser').checked).toBe(false)
      expect(radio('hilos-user-merge-second-factor-both').checked).toBe(true)
      expect(button('hilos-user-merge-confirm').disabled).toBe(true)
      radio('hilos-user-merge-fate-loser').click()
      await nextTick()
    }
    expect(document.querySelector('[role="dialog"]')?.textContent).toContain(
      'bob-new@example.test is not confirmed',
    )

    for (const account of ['survivor', 'loser']) {
      if (account === 'survivor') {
        updateDetail(world, {
          identities: { hasPassword: false },
        })
      } else {
        world.updateCandidate({ hasPassword: false })
      }
      await nextTick()
      expect(modalEl('hilos-user-merge-fate-loser')).toBeNull()
      expect(radio('hilos-user-merge-second-factor-both').checked).toBe(true)
      if (account === 'survivor') {
        updateDetail(world, {
          identities: { hasPassword: true },
        })
      } else {
        world.updateCandidate({ hasPassword: true })
      }
      await nextTick()
      expect(radio('hilos-user-merge-fate-loser').checked).toBe(false)
      expect(button('hilos-user-merge-confirm').disabled).toBe(true)
      radio('hilos-user-merge-fate-loser').click()
      await nextTick()
    }

    updateDetail(world, {
      secondFactors: { hasSecondFactor: false },
    })
    await nextTick()
    expect(radio('hilos-user-merge-fate-loser').checked).toBe(true)
    expect(radio('hilos-user-merge-second-factor-both').checked).toBe(false)
    radio('hilos-user-merge-second-factor-both').click()
    await nextTick()
    world.updateCandidate({ hasSecondFactor: false })
    await nextTick()
    expect(modalEl('hilos-user-merge-second-factor-both')).toBeNull()
    expect(radio('hilos-user-merge-fate-loser').checked).toBe(true)
    world.updateCandidate({ hasSecondFactor: true })
    await nextTick()
    expect(radio('hilos-user-merge-second-factor-both').checked).toBe(false)
    expect(button('hilos-user-merge-confirm').disabled).toBe(true)
    radio('hilos-user-merge-second-factor-both').click()
    await nextTick()
    button('hilos-user-merge-confirm').click()
    expect(world.sent.at(-1)).toMatchObject({
      action: 'hilos_user_merge',
      data: {
        passwordFate: 'loser',
        secondFactorFate: 'both',
        expectedSurvivorHasSecondFactor: false,
        expectedLoserHasSecondFactor: true,
      },
    })
    world.answerMerge('Merge refused')
    await flushPromises()
  })

  it('preserves both choices on the same candidate and resets both on another candidate', async () => {
    await openDraft({
      currentUserId: 7,
      detailHasPassword: true,
      candidateHasPassword: true,
      otherCandidateHasPassword: true,
      detailHasSecondFactor: true,
      candidateHasSecondFactor: true,
      otherCandidateHasSecondFactor: true,
    })
    await showSummary()
    await chooseFates()
    button('hilos-user-merge-back').click()
    await nextTick()
    radio('hilos-user-merge-row-2').dispatchEvent(
      new Event('change', { bubbles: true }),
    )
    button('hilos-user-merge-next').click()
    await nextTick()
    expect(radio('hilos-user-merge-fate-loser').checked).toBe(true)
    expect(radio('hilos-user-merge-second-factor-both').checked).toBe(true)
    button('hilos-user-merge-back').click()
    await nextTick()
    radio('hilos-user-merge-row-99').click()
    await nextTick()
    radio('hilos-user-merge-row-2').click()
    await nextTick()
    button('hilos-user-merge-next').click()
    await nextTick()
    expect(radio('hilos-user-merge-fate-loser').checked).toBe(false)
    expect(radio('hilos-user-merge-second-factor-both').checked).toBe(false)
    expect(button('hilos-user-merge-confirm').disabled).toBe(true)
  })

  it('retains the fresh hidden summary when its candidate leaves before the next render', async () => {
    const world = await openDraft({
      detailHasPassword: true,
      candidateHasPassword: true,
      detailHasSecondFactor: true,
      candidateHasSecondFactor: true,
      candidateUnverifiedPasswordAddress: 'private@example.test',
    })
    await showSummary()
    await chooseFates()
    world.context.scopes
      .page()!
      .entities.upsert(
        { type: USER_ENTITY_TYPE, id: 2 },
        { name: HIDDEN_VALUE },
      )
    world.updateCandidate({
      identities: HIDDEN_VALUE,
      hasSecondFactor: HIDDEN_VALUE,
      unverifiedPasswordAddress: null,
    })
    world.removeCandidate()
    await nextTick()
    const summary = modalEl('hilos-user-merge-summary')!
    expect(summary.textContent).toContain('Hidden')
    expect(summary.textContent).not.toContain('Bob')
    expect(
      document.querySelector('[role="dialog"]')?.textContent,
    ).not.toContain('private@example.test')
    expect(radio('hilos-user-merge-fate-loser').checked).toBe(false)
    expect(modalEl('hilos-user-merge-second-factor-both')).toBeNull()
    expect(modalEl('hilos-user-merge-gone')?.textContent).toContain(
      'No longer available',
    )
    expect(button('hilos-user-merge-confirm').disabled).toBe(true)
  })

  it.each(['reserved', 'unknown', 'pending removal', 'combined replacement'])(
    'replaces private summaries when an unavailable candidate receives hidden fields: %s',
    async (change) => {
      const world = await openDraft({
        detailHasPassword: true,
        candidateHasPassword: true,
        detailHasSecondFactor: true,
        candidateHasSecondFactor: true,
        candidateUnverifiedPasswordAddress: 'private@example.test',
      })
      await showSummary()
      await chooseFates()
      const confirm = button('hilos-user-merge-confirm')
      const availability =
        change === 'unknown' ? null : { reserved: true, available: false }
      const hiddenFields = {
        identities: HIDDEN_VALUE,
        hasSecondFactor: HIDDEN_VALUE,
        unverifiedPasswordAddress: null,
      }
      if (change === 'pending removal') {
        world.updateCandidate(hiddenFields)
        world.removeCandidate()
      } else if (change !== 'combined replacement') {
        world.updateCandidate({ accountMergeAvailability: availability })
      }
      if (change !== 'combined replacement') {
        await nextTick()
        expect(confirm.disabled).toBe(true)
        expect(modalEl('hilos-user-merge-summary')?.textContent).toContain(
          'Bob (#2)',
        )
      }
      if (change !== 'pending removal') {
        world.updateCandidate({
          ...hiddenFields,
          ...(change === 'combined replacement'
            ? { accountMergeAvailability: availability }
            : {}),
        })
      }
      world.context.scopes
        .page()!
        .entities.upsert(
          { type: USER_ENTITY_TYPE, id: 2 },
          { name: HIDDEN_VALUE },
        )
      // The handler must refuse even before Vue paints the hidden summary.
      confirm.click()
      await nextTick()
      const dialog = document.querySelector('[role="dialog"]')!
      expect(modalEl('hilos-user-merge-summary')?.textContent).toContain(
        'Hidden',
      )
      expect(dialog.textContent).not.toContain('Bob')
      expect(dialog.textContent).not.toContain('private@example.test')
      expect(
        modalEl('hilos-user-merge-second-factor-summary')?.textContent,
      ).toContain('Other account has a confirmed authenticator: Hidden')
      expect(radio('hilos-user-merge-fate-loser').checked).toBe(false)
      expect(modalEl('hilos-user-merge-second-factor-both')).toBeNull()
      expect(modalEl('hilos-user-merge-gone')?.textContent).toContain(
        'No longer available',
      )
      expect(confirm.disabled).toBe(true)
      expect(
        world.sent.some((entry) => entry.action === 'hilos_user_merge'),
      ).toBe(false)
      world.removeCandidate(true)
      await nextTick()
      expect(dialog.textContent).not.toContain('Bob')
      expect(dialog.textContent).not.toContain('private@example.test')
      expect(modalEl('hilos-user-merge-summary')?.textContent).toContain(
        'Hidden',
      )
      expect(confirm.disabled).toBe(true)
    },
  )

  it('forgets the private snapshot and choices on downgrade and never restores them from a previous draft', async () => {
    const scopes = new ScopeManager()
    scopes.session.data.set('adminViewMode', true)
    scopes.session.data.set('currentUser', { type: USER_ENTITY_TYPE, id: 99 })
    scopes.session.entities.upsert(
      { type: USER_ENTITY_TYPE, id: 99 },
      { id: 99, admin: true },
    )
    releases.push(bindAdminAccess(scopes))
    const world = await openDraft({
      scopes,
      detailHasPassword: true,
      candidateHasPassword: true,
      detailHasSecondFactor: true,
      candidateHasSecondFactor: true,
      candidateUnverifiedPasswordAddress: 'private@example.test',
    })
    await showSummary()
    await chooseFates()
    world.removeCandidate()
    await nextTick()
    expect(modalEl('hilos-user-merge-summary')?.textContent).toContain('Bob')
    scopes.session.entities.upsert(
      { type: USER_ENTITY_TYPE, id: 99 },
      { admin: false },
    )
    await nextTick()
    expect(modalEl('modal')).toBeNull()
    expect(document.body.textContent).not.toContain('private@example.test')
    expect(document.body.textContent).not.toContain('Bob')
    scopes
      .page()!
      .entities.upsert(
        { type: USER_ENTITY_TYPE, id: 2 },
        { name: HIDDEN_VALUE },
      )
    world.updateCandidate({
      identities: HIDDEN_VALUE,
      hasSecondFactor: HIDDEN_VALUE,
      unverifiedPasswordAddress: null,
    })
    button('hilos-user-merge-open').click()
    await flushPromises()
    expect(radio('hilos-user-merge-row-2').checked).toBe(false)
    expect(button('hilos-user-merge-next').disabled).toBe(true)
    await showSummary()
    expect(modalEl('hilos-user-merge-summary')?.textContent).toContain('Hidden')
    expect(
      document.querySelector('[role="dialog"]')?.textContent,
    ).not.toContain('Bob')
    expect(
      document.querySelector('[role="dialog"]')?.textContent,
    ).not.toContain('private@example.test')
    expect(radio('hilos-user-merge-fate-loser').checked).toBe(false)
    expect(modalEl('hilos-user-merge-second-factor-both')).toBeNull()
    scopes.session.entities.upsert(
      { type: USER_ENTITY_TYPE, id: 99 },
      { admin: true },
    )
    await nextTick()
    expect(modalEl('hilos-user-merge-summary')?.textContent).toContain('Hidden')
    expect(radio('hilos-user-merge-fate-loser').checked).toBe(false)
    expect(button('hilos-user-merge-confirm').disabled).toBe(true)
    expect(
      world.sent.filter((entry) => entry.action === 'hilos_step_up_start'),
    ).toHaveLength(1)
    expect(
      world.sent.some((entry) => entry.action === 'hilos_user_merge'),
    ).toBe(false)
  })
})

describe('HilosUserPage name hidden from a viewer of the admin view mode (HIL-1260)', () => {
  it('draws the mark and the person icon, and a rename window with the mark in place of the field', async () => {
    const { context } = userContext()
    context.scopes
      .page()!
      .entities.upsert({ type: 'user', id: 1 }, { name: { _hidden: true } })
    await openModal(context)

    expect(modalEl('hilos-page-head-title')?.textContent?.trim()).toBe('Hidden')
    expect(modalEl('hilos-avatar')?.querySelector('.bi-person')).not.toBeNull()
    expect(modalEl('modal')?.querySelector('.modal-title')?.textContent).toBe(
      'Rename · Hidden',
    )
    expect(nameInput()).toBeNull()
    expect(
      modalEl('modal')?.querySelector('[data-id="hilos-hidden"]'),
    ).not.toBeNull()
    expect(saveButton().disabled).toBe(true)

    modalEl('hilos-user-cancel')?.click()
    await nextTick()
    expect(modalEl('modal-confirm-discard')).toBeNull()
    expect(modalEl('modal')).toBeNull()
  })
})

describe('HilosUserPage lifecycle', () => {
  it('keeps own-account controls disabled with reasons and follows live rights', async () => {
    const { context } = userContext()
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(context) },
      attachTo: document.body,
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    const find = modalEl
    const settle = async () => {
      await nextTick()
      await flushPromises()
    }
    const change = async (fn: () => void) => {
      fn()
      await settle()
    }

    await change(() => {
      context.scopes.session.data.set('currentUser', { type: 'user', id: 1 })
      context.scopes.page()?.data.set('accountDeletionGraceDays', 30)
      context.scopes
        .page()
        ?.entities.upsert({ type: 'user', id: 1 }, { admin: true })
    })
    expect(find('hilos-user-rights')).not.toBeNull()
    expect(find('hilos-user-access')).not.toBeNull()
    expect((find('hilos-user-admin-open') as HTMLButtonElement).disabled).toBe(
      true,
    )
    expect(find('hilos-user-admin-reason')?.textContent).toContain(
      'You cannot remove your own rights',
    )
    expect((find('hilos-user-block-open') as HTMLButtonElement).disabled).toBe(
      true,
    )
    expect(find('hilos-user-block-reason')?.textContent).toContain(
      'You cannot block yourself',
    )
    expect(
      (find('hilos-user-deletion-open') as HTMLButtonElement).disabled,
    ).toBe(true)
    expect(find('hilos-user-deletion-reason')?.textContent).toContain(
      'Delete your own account from your profile',
    )
    await change(() => {
      context.scopes.session.data.set('currentUser', { type: 'user', id: 99 })
    })
    expect((find('hilos-user-admin-open') as HTMLButtonElement).disabled).toBe(
      false,
    )
    expect(find('hilos-user-deletion-reason')?.textContent).toContain(
      'Remove the admin rights first',
    )
    await change(() => {
      context.scopes
        .page()
        ?.entities.upsert({ type: 'user', id: 1 }, { admin: false })
    })
    expect(
      (find('hilos-user-deletion-open') as HTMLButtonElement).disabled,
    ).toBe(false)
  })

  it('names the deletion grace period and follows its live date and cancellation', async () => {
    const { context } = userContext()
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(context) },
      attachTo: document.body,
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    const find = modalEl
    const settle = async () => {
      await nextTick()
      await flushPromises()
    }
    const change = async (fn: () => void) => {
      fn()
      await settle()
    }
    const click = async (id: string) => {
      find(id)?.click()
      await settle()
    }
    expect(
      (find('hilos-user-deletion-open') as HTMLButtonElement).disabled,
    ).toBe(true)
    expect(find('hilos-user-deletion-reason')?.textContent?.trim()).toBe('')
    await change(() => {
      context.scopes.page()?.data.set('accountDeletionGraceDays', 30)
    })
    await click('hilos-user-deletion-open')
    expect(find('modal')?.textContent).toContain('After 30 days')
    await click('hilos-user-lifecycle-cancel')
    const effectiveAt = Date.now() + 30 * 86_400_000
    await change(() => {
      context.scopes.page()?.tables.upsert('userDetail', 1, {
        users: { type: 'user', id: 1 },
        accountDeletions: { deletionEffectiveAt: effectiveAt },
      })
    })
    expect(find('hilos-user-deletion-state')?.textContent).toContain(
      formatCalendarDate(effectiveAt),
    )
    expect(find('hilos-user-deletion-state')?.textContent).toContain(
      '30 days left',
    )
    expect(find('hilos-user-deletion-open')?.textContent).toContain(
      'Cancel deletion',
    )
    await change(() => {
      context.scopes.page()?.tables.upsert('userDetail', 1, {
        users: { type: 'user', id: 1 },
        accountDeletions: { deletionEffectiveAt: null },
      })
    })
    expect(find('hilos-user-deletion-open')?.textContent).toContain(
      'Delete account',
    )
  })

  it('waits for the tracked block reply, keeps a refusal in the modal and closes on success', async () => {
    const { context } = userContext()
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(context) },
      attachTo: document.body,
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    const find = modalEl
    const settle = async () => {
      await nextTick()
      await flushPromises()
    }
    const change = async (fn: () => void) => {
      fn()
      await settle()
    }
    const click = async (id: string) => {
      find(id)?.click()
      await settle()
    }
    let resolve!: (value: ActionResult) => void
    let reject!: (reason: unknown) => void
    await click('hilos-user-block-open')
    expect(find('modal')?.textContent).toContain('No reason is stored')
    const dispatch = vi
      .spyOn(context.actions, 'dispatch')
      .mockImplementation(() => ({
        requestId: 'lifecycle-test',
        loading: createSignal(false),
        done: new Promise<ActionResult>((yes, no) => {
          resolve = yes
          reject = no
        }),
      }))
    await click('hilos-user-lifecycle-confirm')
    expect(dispatch).toHaveBeenLastCalledWith('hilos_user_block_set', {
      userId: 1,
      block: true,
    })
    expect(
      find('hilos-user-lifecycle-confirm')?.getAttribute('aria-disabled'),
    ).toBe('true')
    expect(
      (find('hilos-user-lifecycle-cancel') as HTMLButtonElement).disabled,
    ).toBe(true)
    await change(() => {
      find('modal')?.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
      )
    })
    expect(find('modal')).not.toBeNull()
    await change(() => {
      reject(
        new ActionError(
          'hilos_user_block_set',
          'fail',
          'No longer an administrator',
        ),
      )
    })
    expect(find('hilos-user-lifecycle-error')?.textContent).toContain(
      'No longer an administrator',
    )
    expect(find('modal')).not.toBeNull()
    await click('hilos-user-lifecycle-confirm')
    await change(() => {
      resolve({ message: 'Account blocked. Sessions ended: 1' })
    })
    expect(find('hilos-user-lifecycle-confirm')).toBeNull()
  })

  it('keeps all six idle confirmations open until Cancel when the choice is withdrawn', async () => {
    const { context, standingFrame, renameElsewhere } = userContext()
    context.scopes.session.data.set('currentUser', { type: 'user', id: 99 })
    context.scopes.page()?.data.set('accountDeletionGraceDays', 30)
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(context) },
      attachTo: document.body,
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    const find = modalEl
    const settle = async () => {
      await nextTick()
      await flushPromises()
    }
    const change = async (fn: () => void) => {
      fn()
      await settle()
    }
    const click = async (id: string) => {
      find(id)?.click()
      await settle()
    }
    const initialDispatchCount = vi.spyOn(context.actions, 'dispatch')
    const expectStale = (message: string) => {
      expect(find('modal')).not.toBeNull()
      expect(find('hilos-user-lifecycle-notice')?.textContent).toContain(
        message,
      )
      expect(
        find('hilos-user-lifecycle-confirm')?.hasAttribute('disabled'),
      ).toBe(true)
      expect(
        find('hilos-user-lifecycle-cancel')?.hasAttribute('disabled'),
      ).toBe(false)
    }
    const cancelStale = async () => {
      expectStale('This action is no longer available.')
      await click('hilos-user-lifecycle-cancel')
      expect(find('modal')).toBeNull()
    }

    // 1. Admin pair: grant -> admin becomes true
    let dispatches: number
    await click('hilos-user-admin-open')
    expect(find('modal')).not.toBeNull()
    dispatches = initialDispatchCount.mock.calls.length
    await change(() => {
      context.scopes
        .page()
        ?.entities.upsert({ type: 'user', id: 1 }, { admin: true })
    })
    await cancelStale()
    expect(initialDispatchCount.mock.calls.length).toBe(dispatches)
    expect(initialDispatchCount).not.toHaveBeenCalledWith(
      'hilos_user_admin_set',
      expect.anything(),
    )

    // 1b. Admin pair: revoke -> admin becomes false
    await click('hilos-user-admin-open')
    expect(find('modal')).not.toBeNull()
    dispatches = initialDispatchCount.mock.calls.length
    await change(() => {
      context.scopes
        .page()
        ?.entities.upsert({ type: 'user', id: 1 }, { admin: false })
    })
    await cancelStale()
    expect(initialDispatchCount.mock.calls.length).toBe(dispatches)
    expect(initialDispatchCount).not.toHaveBeenCalledWith(
      'hilos_user_admin_set',
      expect.anything(),
    )

    // 2. Block pair: block -> standing becomes blocked
    await click('hilos-user-block-open')
    expect(find('modal')).not.toBeNull()
    dispatches = initialDispatchCount.mock.calls.length
    await change(() => {
      standingFrame({
        userId: 1,
        accountStanding: standing({ shown: 'blocked', blocked: true }),
      })
    })
    await cancelStale()
    expect(initialDispatchCount.mock.calls.length).toBe(dispatches)
    expect(initialDispatchCount).not.toHaveBeenCalledWith(
      'hilos_user_block_set',
      expect.anything(),
    )

    // 2b. Block pair: unblock -> standing becomes unblocked
    await click('hilos-user-block-open')
    expect(find('modal')).not.toBeNull()
    dispatches = initialDispatchCount.mock.calls.length
    await change(() => {
      standingFrame({
        userId: 1,
        accountStanding: standing({ shown: 'none', blocked: false }),
      })
    })
    await cancelStale()
    expect(initialDispatchCount.mock.calls.length).toBe(dispatches)
    expect(initialDispatchCount).not.toHaveBeenCalledWith(
      'hilos_user_block_set',
      expect.anything(),
    )

    // 3. Deletion pair: delete -> deletion scheduled
    await click('hilos-user-deletion-open')
    expect(find('modal')).not.toBeNull()
    dispatches = initialDispatchCount.mock.calls.length
    await change(() => {
      standingFrame({
        userId: 1,
        accountStanding: standing({
          shown: 'deletion_scheduled',
          deletionEffectiveAt: 100_000_000,
        }),
      })
    })
    await cancelStale()
    expect(initialDispatchCount.mock.calls.length).toBe(dispatches)
    expect(initialDispatchCount).not.toHaveBeenCalledWith(
      'hilos_user_deletion_set',
      expect.anything(),
    )

    // 3b. Deletion pair: cancelDeletion -> deletion cleared
    await click('hilos-user-deletion-open')
    expect(find('modal')).not.toBeNull()
    dispatches = initialDispatchCount.mock.calls.length
    await change(() => {
      standingFrame({
        userId: 1,
        accountStanding: standing({
          shown: 'none',
          deletionEffectiveAt: null,
        }),
      })
    })
    await cancelStale()
    expect(initialDispatchCount.mock.calls.length).toBe(dispatches)
    expect(initialDispatchCount).not.toHaveBeenCalledWith(
      'hilos_user_deletion_set',
      expect.anything(),
    )

    // A name change leaves the original confirmation visible and disabled.
    await click('hilos-user-block-open')
    expect(find('modal')).not.toBeNull()
    await change(() => {
      renameElsewhere('Bob')
    })
    expectStale('This account changed. Close this window and confirm again.')
    await click('hilos-user-lifecycle-cancel')
    expect(find('modal')).toBeNull()

    await click('hilos-user-deletion-open')
    expect(find('modal')?.textContent).toContain('30 days')
    await change(() => {
      context.scopes.page()?.data.set('accountDeletionGraceDays', 45)
    })
    expectStale('This account changed. Close this window and confirm again.')
    expect(find('modal')?.textContent).toContain('30 days')
    await change(() => {
      context.scopes.page()?.data.set('accountDeletionGraceDays', 30)
    })
    expectStale('This account changed. Close this window and confirm again.')
    await click('hilos-user-lifecycle-cancel')
    expect(find('modal')).toBeNull()
  })

  registerUserLifecycleProofCases({ it, expect, vi }, () => {
    const { context, standingFrame, sent } = userContext(false, {
      stepUp: 'ask-email',
    })
    context.scopes.session.data.set('currentUser', { type: 'user', id: 99 })
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(context) },
      attachTo: document.body,
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    return {
      find: modalEl,
      async change(update) {
        update()
        await nextTick()
        await flushPromises()
      },
      withdrawBlock: () =>
        standingFrame({
          userId: 1,
          accountStanding: standing({ shown: 'blocked', blocked: true }),
        }),
      sent,
    }
  })

  it('keeps the confirmation open with a notice when the user row disappears', async () => {
    const { context, removeRow } = userContext()
    context.scopes.session.data.set('currentUser', { type: 'user', id: 99 })
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(context) },
      attachTo: document.body,
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    const find = modalEl
    const settle = async () => {
      await nextTick()
      await flushPromises()
    }
    const change = async (fn: () => void) => {
      fn()
      await settle()
    }
    const click = async (id: string) => {
      find(id)?.click()
      await settle()
    }

    await click('hilos-user-block-open')
    expect(find('modal')).not.toBeNull()

    await change(() => {
      removeRow()
    })
    expect(find('modal')).not.toBeNull()
    expect(find('hilos-user-lifecycle-notice')?.textContent).toContain(
      'This action is no longer available.',
    )
    expect(find('hilos-user-lifecycle-confirm')?.hasAttribute('disabled')).toBe(
      true,
    )
    await click('hilos-user-lifecycle-cancel')
    expect(find('modal')).toBeNull()
  })

  it('does not dispatch an invalidated action if clicked between render and submit', async () => {
    const { context, standingFrame } = userContext()
    context.scopes.session.data.set('currentUser', { type: 'user', id: 99 })
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(context) },
      attachTo: document.body,
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    const find = modalEl
    const settle = async () => {
      await nextTick()
      await flushPromises()
    }
    const click = async (id: string) => {
      find(id)?.click()
      await settle()
    }

    await click('hilos-user-block-open')
    expect(find('modal')).not.toBeNull()

    const dispatch = vi.spyOn(context.actions, 'dispatch')
    // Simulate invalidation without awaiting watcher settlement
    standingFrame({
      userId: 1,
      accountStanding: standing({ shown: 'blocked', blocked: true }),
    })
    await click('hilos-user-lifecycle-confirm')
    expect(dispatch).not.toHaveBeenCalled()
  })

  it('keeps modal open when standing changes while action is in flight, preserving readable refusal with disabled confirm', async () => {
    const { context, standingFrame, renameElsewhere } = userContext()
    context.scopes.session.data.set('currentUser', { type: 'user', id: 99 })
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(context) },
      attachTo: document.body,
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    const find = modalEl
    const settle = async () => {
      await nextTick()
      await flushPromises()
    }
    const change = async (fn: () => void) => {
      fn()
      await settle()
    }
    const click = async (id: string) => {
      find(id)?.click()
      await settle()
    }
    let reject!: (reason: unknown) => void

    await click('hilos-user-block-open')
    expect(find('modal')).not.toBeNull()

    vi.spyOn(context.actions, 'dispatch').mockImplementation(() => ({
      requestId: 'test-req',
      loading: createSignal(false),
      done: new Promise<ActionResult>((_, no) => {
        reject = no
      }),
    }))

    await click('hilos-user-lifecycle-confirm')
    // Standing changes while in flight
    await change(() => {
      standingFrame({
        userId: 1,
        accountStanding: standing({ shown: 'blocked', blocked: true }),
      })
    })
    // Busy=true kept the modal open
    expect(find('modal')).not.toBeNull()
    expect(find('hilos-user-lifecycle-notice')).toBeNull()

    // Reject with refusal
    await change(() => {
      reject(
        new ActionError(
          'hilos_user_block_set',
          'fail',
          'Operation refused by server',
        ),
      )
    })

    // Modal stays open, showing refusal
    expect(find('modal')).not.toBeNull()
    expect(find('hilos-user-lifecycle-notice')?.textContent).toContain(
      'This action is no longer available.',
    )
    expect(find('hilos-user-lifecycle-error')?.textContent).toContain(
      'Operation refused by server',
    )
    expect(
      (find('hilos-user-lifecycle-confirm') as HTMLButtonElement).disabled,
    ).toBe(true)

    // Extra tick/render does not dismiss the refusal
    await change(() => {
      renameElsewhere('Bob')
    })
    expect(find('modal')).not.toBeNull()
    expect(find('hilos-user-lifecycle-error')?.textContent).toContain(
      'Operation refused by server',
    )
    expect(
      (find('hilos-user-lifecycle-confirm') as HTMLButtonElement).disabled,
    ).toBe(true)

    // Cancel closes the refusal modal
    await click('hilos-user-lifecycle-cancel')
    expect(find('modal')).toBeNull()
  })
})

describe('HilosUserPage confirmation step (HIL-1275)', () => {
  /** Mount the card with the fixture's step-up answer. */
  function mountCard(
    stepUp: 'skip' | 'ask' | 'refused',
    accountMerge = false,
  ): ReturnType<typeof userContext> {
    const world = userContext(accountMerge, { stepUp })
    mounted.push(
      mount(HilosUserPage, {
        props: { context: markRaw(world.context) },
        attachTo: document.body,
        global: {
          provide: { [hilosRouterKey as symbol]: router(world.context.scopes) },
        },
      }),
    )

    return world
  }

  async function click(id: string): Promise<void> {
    modalEl(id)?.click()
    await flushPromises()
    await nextTick()
  }

  async function typePassword(text: string): Promise<void> {
    const input = modalEl('step-up-password') as HTMLInputElement
    input.value = text
    input.dispatchEvent(new Event('input', { bubbles: true }))
    await nextTick()
  }

  it('asks by the merge operation and shows no other account before the step is passed', async () => {
    const world = mountCard('ask', true)
    await nextTick()
    await click('hilos-user-merge-open')

    expect(world.sent[0]).toMatchObject({
      action: 'hilos_step_up_start',
      data: { operation: 'merge_accounts' },
    })
    expect(modalEl('modal')?.textContent).toContain("Confirm it's you")
    expect(modalEl('step-up-password')).not.toBeNull()
    expect(modalEl('hilos-user-merge-row-2')).toBeNull()
    expect(modalEl('hilos-user-merge-next')).toBeNull()

    await typePassword('secret')
    await click('hilos-user-merge-step-up-confirm')

    expect(
      world.sent.find((entry) => entry.action === 'hilos_step_up_confirm'),
    ).toMatchObject({
      data: { operation: 'merge_accounts', password: 'secret' },
    })
    expect(modalEl('step-up-password')).toBeNull()
    expect(modalEl('hilos-user-merge-row-2')).not.toBeNull()
    expect(modalEl('hilos-user-merge-next')).not.toBeNull()
  })

  it('opens the merge on its first step when no confirmation is needed', async () => {
    const world = mountCard('skip', true)
    await nextTick()
    await click('hilos-user-merge-open')

    expect(world.sent[0]?.action).toBe('hilos_step_up_start')
    expect(modalEl('step-up')).toBeNull()
    expect(modalEl('hilos-user-merge-row-2')).not.toBeNull()
    // A candidate's name and id stay apart in its row: "Bob #2", not "Bob#2".
    expect(
      modalEl('hilos-user-merge-row-2')?.closest('tr')?.textContent,
    ).toContain('Bob #2')
  })

  it('draws a refusal with Cancel alone', async () => {
    mountCard('refused', true)
    await nextTick()
    await click('hilos-user-merge-open')

    expect(modalEl('step-up-error')?.textContent).toContain(STEP_UP_REFUSAL)
    expect(modalEl('hilos-user-merge-cancel')).not.toBeNull()
    expect(modalEl('hilos-user-merge-step-up-confirm')).toBeNull()
    expect(modalEl('hilos-user-merge-next')).toBeNull()
    expect(modalEl('hilos-user-merge-row-2')).toBeNull()
  })

  it('asks before granting rights, then shows the confirmation text; Enter in the field confirms', async () => {
    const world = mountCard('ask')
    await nextTick()
    await click('hilos-user-admin-open')

    expect(world.sent[0]).toMatchObject({
      action: 'hilos_step_up_start',
      data: { operation: 'grant_admin' },
    })
    expect(modalEl('hilos-user-lifecycle-step-up-confirm')).not.toBeNull()
    expect(modalEl('hilos-user-lifecycle-confirm')).toBeNull()

    await typePassword('secret')
    modalEl('hilos-user-lifecycle-step-up')?.dispatchEvent(
      new Event('submit', { bubbles: true, cancelable: true }),
    )
    await flushPromises()
    await nextTick()

    expect(
      world.sent.find((entry) => entry.action === 'hilos_step_up_confirm'),
    ).toMatchObject({ data: { operation: 'grant_admin' } })
    expect(modalEl('step-up')).toBeNull()
    expect(modalEl('hilos-user-lifecycle-confirm')).not.toBeNull()
    expect(modalEl('modal')?.textContent).not.toContain("Confirm it's you")
  })

  it('discards the step-up opening reply after its page turns', async () => {
    const { context } = mountCard('ask')
    const find = modalEl
    let answer!: (result: ActionResult) => void
    const dispatch = vi
      .spyOn(context.actions, 'dispatch')
      .mockImplementationOnce(() => ({
        requestId: 'step-up-opening',
        loading: createSignal(false),
        done: new Promise<ActionResult>((resolve) => {
          answer = resolve
        }),
      }))

    await click('hilos-user-block-open')
    expect(dispatch).toHaveBeenCalledWith(
      'hilos_step_up_start',
      { operation: 'block_account' },
      expect.anything(),
    )
    expect(find('modal')).toBeNull()

    turnThePage()
    answer({ reply: { required: true, method: 'password' } })
    await flushPromises()
    await nextTick()
    expect(find('modal')).toBeNull()
  })

  it('ignores a successful proof after Cancel and verifies the replacement opening separately', async () => {
    const { context } = mountCard('ask')
    const find = modalEl
    await click('hilos-user-block-open')
    await typePassword('secret')
    let answer!: (result: ActionResult) => void
    const dispatch = vi
      .spyOn(context.actions, 'dispatch')
      .mockImplementationOnce(() => ({
        requestId: 'step-up-proof',
        loading: createSignal(false),
        done: new Promise<ActionResult>((resolve) => {
          answer = resolve
        }),
      }))
    await click('hilos-user-lifecycle-step-up-confirm')
    expect(dispatch).toHaveBeenCalledWith(
      'hilos_step_up_confirm',
      expect.objectContaining({ operation: 'block_account' }),
    )

    await click('hilos-user-lifecycle-cancel')
    expect(find('modal')).toBeNull()
    await click('hilos-user-admin-open')
    expect(find('hilos-user-lifecycle-step-up-confirm')).not.toBeNull()

    answer({})
    await flushPromises()
    await nextTick()
    expect(find('hilos-user-lifecycle-step-up-confirm')).not.toBeNull()
    expect(find('hilos-user-lifecycle-confirm')).toBeNull()
    await typePassword('secret')
    await click('hilos-user-lifecycle-step-up-confirm')
    expect(find('hilos-user-lifecycle-confirm')?.textContent).toContain(
      'Grant rights',
    )

    dispatch.mockImplementationOnce(() => ({
      requestId: 'lifecycle-refusal',
      loading: createSignal(false),
      done: Promise.reject(
        new ActionError('hilos_user_admin_set', 'fail', 'Grant refused.'),
      ),
    }))
    await click('hilos-user-lifecycle-confirm')
    expect(find('hilos-user-lifecycle-error')?.textContent).toContain(
      'Grant refused.',
    )
    expect(find('hilos-user-lifecycle-confirm')?.hasAttribute('disabled')).toBe(
      false,
    )

    dispatch.mockImplementationOnce(() => ({
      requestId: 'lifecycle-retry',
      loading: createSignal(false),
      done: Promise.resolve({}),
    }))
    await click('hilos-user-lifecycle-confirm')
    expect(find('modal')).toBeNull()
  })

  it('shows the step-up refusal in the same scope even when the row disappears', async () => {
    const { context, removeRow } = mountCard('refused')
    const find = modalEl
    let refuse!: (reason: unknown) => void
    vi.spyOn(context.actions, 'dispatch').mockImplementationOnce(() => ({
      requestId: 'refused-step-up-opening',
      loading: createSignal(false),
      done: new Promise<ActionResult>((_, reject) => {
        refuse = reject
      }),
    }))
    await click('hilos-user-block-open')
    expect(find('modal')).toBeNull()
    removeRow()
    refuse(new ActionError('hilos_step_up_start', 'fail', STEP_UP_REFUSAL))
    await flushPromises()
    await nextTick()
    expect(find('step-up-error')?.textContent).toContain(STEP_UP_REFUSAL)
    const details = find('step-up-error-details') as HTMLButtonElement
    expect(details.disabled).toBe(false)
    expect(details.closest('fieldset[disabled]')).toBeNull()
    await click('step-up-error-details')
    expect(find('step-up-error-full')?.textContent?.trim()).toBe(
      STEP_UP_REFUSAL,
    )
    await click('step-up-error-close')
    expect(find('step-up-error-full')).toBeNull()
    expect(find('hilos-user-lifecycle-confirm')).toBeNull()
    expect(find('hilos-user-lifecycle-step-up-confirm')).toBeNull()
    await click('hilos-user-lifecycle-cancel')
    expect(find('modal')).toBeNull()
  })

  it('opens Lift the block without asking the server', async () => {
    const world = mountCard('ask')
    await nextTick()
    world.context.scopes
      .page()
      ?.entities.upsert({ type: 'user', id: 1 }, { block: true })
    await flushPromises()
    await nextTick()
    await click('hilos-user-block-open')

    expect(world.sent).toEqual([])
    expect(modalEl('step-up')).toBeNull()
    expect(modalEl('hilos-user-lifecycle-confirm')).not.toBeNull()
  })
})

/** The installation's impersonation settings as the card's first answer carries them. */
function impersonationSettings(
  overrides: Record<string, unknown> = {},
): Record<string, unknown> {
  return {
    allowed: true,
    scope: 'act',
    carryAdmin: false,
    blocked: true,
    frozen: true,
    equal: true,
    ...overrides,
  }
}

describe('HilosUserPage impersonation (HIL-1170)', () => {
  /** Mount the card with the fixture's settings and step-up answer. */
  function mountCard(
    options: Parameters<typeof userContext>[1] = {},
  ): ReturnType<typeof userContext> {
    const world = userContext(false, options)
    mounted.push(
      mount(HilosUserPage, {
        props: { context: markRaw(world.context) },
        attachTo: document.body,
        global: {
          provide: { [hilosRouterKey as symbol]: router(world.context.scopes) },
        },
      }),
    )

    return world
  }

  async function settle(): Promise<void> {
    await flushPromises()
    await nextTick()
  }

  async function click(id: string): Promise<void> {
    modalEl(id)?.click()
    await settle()
  }

  afterEach(() => {
    hilosToasts.clear()
  })

  it('draws no section while the card carries no settings or impersonation is off', async () => {
    mountCard()
    await settle()
    expect(modalEl('hilos-user-impersonate-open')).toBeNull()

    for (const wrapper of mounted.splice(0)) wrapper.unmount()
    mountCard({ impersonation: impersonationSettings({ allowed: false }) })
    await settle()
    expect(modalEl('hilos-user-impersonate-open')).toBeNull()
  })

  it('says what the takeover will be by the settings', async () => {
    mountCard({ impersonation: impersonationSettings() })
    await settle()
    const open = modalEl('hilos-user-impersonate-open') as HTMLButtonElement
    const section = open.closest('section')

    expect(section?.querySelector('h2')?.textContent).toBe(
      'Acting as another person',
    )
    expect(section?.querySelector('h3')?.textContent).toBe('Impersonation')
    expect(section?.textContent).toContain('Act as Alice')
    expect(section?.textContent).toContain(
      'You will see the product through their eyes, without your admin rights',
    )
    expect(open.textContent?.trim()).toBe('Impersonate')
    expect(open.disabled).toBe(false)
    expect(modalEl('hilos-user-impersonate-reason')?.textContent).toBe('')

    for (const wrapper of mounted.splice(0)) wrapper.unmount()
    mountCard({ impersonation: impersonationSettings({ scope: 'view' }) })
    await settle()
    expect(
      modalEl('hilos-user-impersonate-open')?.closest('section')?.textContent,
    ).toContain('You will only look: nothing can be changed')
  })

  it('switches the button off with its reason on the own card and on an excluded administrator', async () => {
    const world = mountCard({
      impersonation: impersonationSettings({ equal: false }),
      currentUserId: 1,
    })
    await settle()
    const open = () =>
      modalEl('hilos-user-impersonate-open') as HTMLButtonElement

    expect(open().disabled).toBe(true)
    expect(open().getAttribute('aria-describedby')).toBe(
      'hilos-user-impersonate-reason',
    )
    expect(modalEl('hilos-user-impersonate-reason')?.textContent).toBe(
      'You cannot impersonate yourself',
    )

    world.context.scopes.session.data.set('currentUser', {
      type: 'user',
      id: 99,
    })
    world.context.scopes
      .page()
      ?.entities.upsert({ type: 'user', id: 1 }, { admin: true })
    await settle()

    expect(open().disabled).toBe(true)
    expect(modalEl('hilos-user-impersonate-reason')?.textContent).toBe(
      'Impersonating another administrator is switched off',
    )
  })

  it('opens the window after the server says no step is needed, and closes it on the takeover', async () => {
    const world = mountCard({ impersonation: impersonationSettings() })
    await settle()
    await click('hilos-user-impersonate-open')

    expect(world.sent[0]).toMatchObject({
      action: 'hilos_step_up_start',
      data: { operation: 'impersonate' },
    })
    const modal = modalEl('modal')
    expect(modal?.textContent).toContain('Impersonate · Alice')
    expect(modal?.textContent).toContain(
      'You will see the product through their eyes, without your admin rights.',
    )
    expect(modal?.textContent).toContain(
      'Everything you do in their name is written to the journal as done by you.',
    )

    await click('hilos-user-impersonate-confirm')
    expect(
      world.sent.find((entry) => entry.action === 'hilos_impersonate_start'),
    ).toMatchObject({ data: { targetUserId: 1 } })
    expect(
      modalEl('hilos-user-impersonate-confirm')?.getAttribute('aria-disabled'),
    ).toBe('true')

    world.answerImpersonate()
    await settle()

    expect(modalEl('modal')).toBeNull()
    expect(hilosToasts.toasts.get()).toEqual([])
  })

  it('keeps a refusal in the window and toasts it', async () => {
    const world = mountCard({ impersonation: impersonationSettings() })
    await settle()
    await click('hilos-user-impersonate-open')
    await click('hilos-user-impersonate-confirm')

    world.answerImpersonate('Impersonating a blocked person is switched off')
    await settle()

    expect(modalEl('modal')).not.toBeNull()
    expect(modalEl('hilos-user-impersonate-error')?.textContent).toContain(
      'Impersonating a blocked person is switched off',
    )
    expect(
      hilosToasts.toasts.get().map((toast) => [toast.severity, toast.message]),
    ).toEqual([['error', 'Impersonating a blocked person is switched off']])

    await click('hilos-user-impersonate-cancel')
    expect(modalEl('modal')).toBeNull()
  })

  it('asks for the confirmation step first when the operation is on', async () => {
    const world = mountCard({
      impersonation: impersonationSettings(),
      stepUp: 'ask',
    })
    await settle()
    await click('hilos-user-impersonate-open')

    expect(modalEl('hilos-user-impersonate-step-up')).not.toBeNull()
    expect(modalEl('hilos-user-impersonate-confirm')).toBeNull()

    const input = modalEl('step-up-password') as HTMLInputElement
    input.value = 'secret'
    input.dispatchEvent(new Event('input', { bubbles: true }))
    await nextTick()
    await click('hilos-user-impersonate-step-up-confirm')

    expect(
      world.sent.find((entry) => entry.action === 'hilos_step_up_confirm'),
    ).toMatchObject({ data: { operation: 'impersonate', password: 'secret' } })
    expect(modalEl('hilos-user-impersonate-step-up')).toBeNull()
    expect(modalEl('hilos-user-impersonate-confirm')).not.toBeNull()
  })

  it('updates an open confirmation and closes it when impersonation becomes unavailable', async () => {
    const world = mountCard({ impersonation: impersonationSettings() })
    await settle()
    await click('hilos-user-impersonate-open')
    expect(modalEl('modal')).not.toBeNull()

    // Changing allowed to false via live session policy closes the window and hides the section.
    world.context.scopes.session.data.set('impersonationPolicy', {
      viewOnly: false,
      carryAdmin: false,
      allowed: false,
      accountAccess: false,
      blocked: true,
      frozen: true,
      equal: true,
    })
    await settle()

    expect(modalEl('modal')).toBeNull()
    expect(modalEl('hilos-user-impersonate-open')).toBeNull()

    // Bringing allowed back to true restores the section.
    world.context.scopes.session.data.set('impersonationPolicy', {
      viewOnly: false,
      carryAdmin: false,
      allowed: true,
      accountAccess: false,
      blocked: true,
      frozen: true,
      equal: true,
    })
    await settle()
    expect(modalEl('hilos-user-impersonate-open')).not.toBeNull()

    // Open the window again; updating the policy to equal=false when target user is an admin closes the window.
    await click('hilos-user-impersonate-open')
    expect(modalEl('modal')).not.toBeNull()

    world.context.scopes.session.data.set('impersonationPolicy', {
      viewOnly: true,
      carryAdmin: false,
      allowed: true,
      accountAccess: false,
      blocked: true,
      frozen: true,
      equal: true,
    })
    await settle()
    expect(modalEl('modal')?.textContent).toContain(
      'You will only look: nothing can be changed',
    )

    world.context.scopes
      .page()
      ?.entities.upsert({ type: 'user', id: 1 }, { admin: true })
    world.context.scopes.session.data.set('impersonationPolicy', {
      viewOnly: false,
      carryAdmin: false,
      allowed: true,
      accountAccess: false,
      blocked: true,
      frozen: true,
      equal: false,
    })
    await settle()

    expect(modalEl('modal')).toBeNull()
    const open = modalEl('hilos-user-impersonate-open') as HTMLButtonElement
    expect(open.disabled).toBe(true)
  })
})

describe('HilosUserPage standing (HIL-945)', () => {
  it('shows one badge for the standing shown and the freeze as a row without a control', async () => {
    const { context, standingFrame } = userContext()
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(context) },
      attachTo: document.body,
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    const settle = async () => {
      await nextTick()
      await flushPromises()
    }
    const badge = () => modalEl('user-standing-badge')

    // No verdict yet: no badge and no freeze row.
    await settle()
    expect(badge()).toBeNull()
    expect(modalEl('hilos-user-frozen-state')).toBeNull()

    context.scopes.page()?.data.set(
      'accountStanding',
      standing({
        shown: 'frozen',
        frozen: true,
        lapsed: [{ document: 'terms', deadline: '2026-09-01' }],
      }),
    )
    await settle()
    expect(badge()?.textContent?.trim()).toBe('Frozen')
    expect(badge()?.classList.contains('text-bg-info')).toBe(true)
    expect(badge()?.querySelector('.bi-snow')).not.toBeNull()
    expect(
      modalEl('hilos-user-frozen-state')
        ?.querySelector('p')
        ?.textContent?.trim(),
    ).toBe('Frozen')
    expect(modalEl('hilos-user-frozen-lapsed')?.textContent).toContain(
      'Terms of use — deadline passed 01.09.2026',
    )
    expect(modalEl('hilos-user-frozen-open')).toBeNull()
    const states = Array.from(
      document.querySelectorAll(
        '[data-id="hilos-user-access"] [data-id$="-state"]',
      ),
    ).map((node) => node.getAttribute('data-id'))
    expect(states).toEqual([
      'hilos-user-block-state',
      'hilos-user-frozen-state',
      'hilos-user-deletion-state',
    ])

    // A live frame about the person moves the badge and the rows together.
    standingFrame({
      userId: 1,
      accountStanding: standing({ shown: 'blocked', blocked: true }),
    })
    await settle()
    expect(badge()?.textContent?.trim()).toBe('Blocked')
    expect(badge()?.classList.contains('text-bg-danger')).toBe(true)
    expect(
      modalEl('hilos-user-block-state')
        ?.querySelector('p')
        ?.textContent?.trim(),
    ).toBe('Blocked')
    expect(modalEl('hilos-user-block-open')?.textContent).toContain(
      'Lift the block',
    )
    expect(modalEl('hilos-user-frozen-state')?.textContent).toContain(
      'Not frozen',
    )

    standingFrame({
      userId: 1,
      accountStanding: standing({
        lapsed: [{ document: 'privacy', deadline: '2026-09-15' }],
      }),
    })
    await settle()
    expect(badge()).toBeNull()
    expect(modalEl('hilos-user-frozen-state')?.textContent).toContain(
      'Past deadline — reminders only',
    )
    expect(modalEl('hilos-user-frozen-lapsed')?.textContent).toContain(
      'Privacy policy — deadline passed 15.09.2026',
    )

    // Hidden from a viewer of the admin view mode: no standing to show.
    standingFrame({
      userId: { _hidden: true },
      accountStanding: { _hidden: true },
    })
    await settle()
    expect(badge()).toBeNull()
    expect(modalEl('hilos-user-frozen-state')).not.toBeNull()
    standingFrame({ userId: 1, accountStanding: { _hidden: true } })
    await settle()
    expect(modalEl('hilos-user-frozen-state')).toBeNull()
  })

  it('reads a scheduled deletion from the verdict', async () => {
    const { context } = userContext()
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(context) },
      attachTo: document.body,
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    const effectiveAt = Date.now() + 5 * 86_400_000

    context.scopes.page()?.data.set(
      'accountStanding',
      standing({
        shown: 'deletion_scheduled',
        deletionEffectiveAt: effectiveAt,
      }),
    )
    await nextTick()
    await flushPromises()

    expect(modalEl('user-standing-badge')?.textContent?.trim()).toBe(
      'Deletion scheduled',
    )
    expect(
      modalEl('user-standing-badge')?.classList.contains('text-bg-warning'),
    ).toBe(true)
    expect(modalEl('hilos-user-deletion-state')?.textContent).toContain(
      '5 days left',
    )
    expect(modalEl('hilos-user-deletion-open')?.textContent).toContain(
      'Cancel deletion',
    )
  })
})

describe('HilosUserPage in the admin view mode', () => {
  const sessionReleases: (() => void)[] = []

  afterEach(() => {
    for (const release of sessionReleases.splice(0)) {
      release()
    }
  })

  function bindSession() {
    const listeners: ((signal: ProjectSignal) => void)[] = []
    const connection = {
      on(event: string, listener: (payload: never) => void): () => void {
        if (event === 'projectSignal') {
          listeners.push(listener as (signal: ProjectSignal) => void)
        }

        return () => {}
      },
    } as unknown as HilosConnection
    const scopes = new ScopeManager()
    bindSessionScope(connection, scopes)
    sessionReleases.push(bindAdminAccess(scopes))

    return {
      scopes,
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

  async function mountViewModePage(context: HilosUsersContext) {
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(context) },
      attachTo: document.body,
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    await nextTick()
    await flushPromises()

    return wrapper
  }

  it.each([false, true])(
    'bounds the live deletion countdown from fallback and standing (viewer=%s)',
    async (viewer) => {
      vi.useFakeTimers({ toFake: ['Date', 'setInterval', 'clearInterval'] })
      const requestedAt = 1_800_000_000_000
      const day = 86_400_000
      const effectiveAt = requestedAt + 30 * day
      vi.setSystemTime(requestedAt)
      applyServerTime(requestedAt - 300)
      const { scopes, handshake } = bindSession()
      handshake(viewer ? null : { id: 99, admin: true }, true)
      const world = userContext(false, {
        scopes,
        graceDays: viewer ? HIDDEN_VALUE : 7,
      })
      const page = scopes.page()!
      page.tables.upsert('userDetail', 1, {
        accountDeletions: {
          deletionEffectiveAt: effectiveAt,
          deletionGraceDays: 30,
        },
      })
      const wrapper = await mountViewModePage(world.context)
      const text = () => modalEl('hilos-user-deletion-state')?.textContent
      try {
        expect(text()).toContain(formatCalendarDate(effectiveAt))
        expect(text()).toContain('30 days left')

        page.data.set(
          'accountStanding',
          standing({
            shown: 'deletion_scheduled',
            deletionEffectiveAt: effectiveAt,
            deletionGraceDays: 30,
          }),
        )
        await nextTick()
        expect(text()).toContain('30 days left')

        vi.setSystemTime(requestedAt + day)
        await vi.advanceTimersByTimeAsync(60_000)
        expect(text()).toContain('29 days left')

        const rescheduledAt = Date.now() + 5 * day
        world.standingFrame({
          userId: 1,
          accountStanding: standing({
            shown: 'deletion_scheduled',
            deletionEffectiveAt: rescheduledAt,
            deletionGraceDays: 5,
          }),
        })
        await nextTick()
        expect(text()).toContain(formatCalendarDate(rescheduledAt))
        expect(text()).toContain('5 days left')

        if (viewer) {
          expect(scopes.pageDataSignal('accountDeletionGraceDays').get()).toBe(
            HIDDEN_VALUE,
          )
          modalEl('hilos-user-deletion-open')?.click()
          await flushPromises()
          const confirm = modalEl(
            'hilos-user-lifecycle-confirm',
          ) as HTMLButtonElement
          expect(confirm.disabled).toBe(true)
          expect(confirm.getAttribute('aria-describedby')).toContain(
            HILOS_VIEW_MODE_STRIP_TEXT_ID,
          )
          confirm.click()
          await flushPromises()
        }
        expect(world.sent).toEqual([])
      } finally {
        wrapper.unmount()
        applyServerTime(Date.now())
        vi.useRealTimers()
      }
    },
  )

  it('a guest opens admin, block and deletion lifecycle dialogs directly and has nothing to send', async () => {
    const { scopes, handshake } = bindSession()
    handshake(null, true)
    const world = userContext(false, { scopes, graceDays: HIDDEN_VALUE })
    await mountViewModePage(world.context)

    for (const key of ['admin', 'block', 'deletion'] as const) {
      const openBtn = modalEl(`hilos-user-${key}-open`) as HTMLButtonElement
      expect(openBtn).not.toBeNull()
      expect(openBtn.disabled).toBe(false)

      openBtn.click()
      await flushPromises()
      await nextTick()

      expect(modalEl('hilos-user-lifecycle-step-up')).toBeNull()
      const confirmBtn = modalEl(
        'hilos-user-lifecycle-confirm',
      ) as HTMLButtonElement
      expect(confirmBtn).not.toBeNull()
      expect(confirmBtn.disabled).toBe(true)
      expect(confirmBtn.getAttribute('aria-describedby')).toContain(
        HILOS_VIEW_MODE_STRIP_TEXT_ID,
      )

      confirmBtn.click()
      await flushPromises()
      expect(world.sent).toHaveLength(0)

      modalEl('hilos-user-lifecycle-cancel')?.click()
      await flushPromises()
      await nextTick()
    }
  })

  it('a guest opens the merge dialog directly, chooses a candidate with hidden fields, and confirm is disabled', async () => {
    const { scopes, handshake } = bindSession()
    handshake(null, true)
    const world = userContext(true, {
      scopes,
      candidateNameHidden: true,
      candidateIdentitiesHidden: true,
    })
    await mountViewModePage(world.context)

    const openBtn = modalEl('hilos-user-merge-open') as HTMLButtonElement
    expect(openBtn).not.toBeNull()
    expect(openBtn.disabled).toBe(false)

    openBtn.click()
    await flushPromises()
    await nextTick()

    expect(modalEl('hilos-user-merge-step-up')).toBeNull()
    expect(world.sent).toHaveLength(0)

    const rowRadio = modalEl('hilos-user-merge-row-2') as HTMLInputElement
    expect(rowRadio).not.toBeNull()
    expect(rowRadio.getAttribute('aria-label')).toBe('Merge #2')
    const row2 = rowRadio.closest('tr')
    expect(row2?.querySelectorAll('[data-id="hilos-hidden"]')).toHaveLength(2)

    rowRadio.click()
    await nextTick()

    const nextBtn = modalEl('hilos-user-merge-next') as HTMLButtonElement
    expect(nextBtn).not.toBeNull()
    nextBtn.click()
    await nextTick()

    const summary = modalEl('hilos-user-merge-summary')
    expect(summary?.textContent).toContain('Hidden')

    const confirmBtn = modalEl('hilos-user-merge-confirm') as HTMLButtonElement
    expect(confirmBtn).not.toBeNull()
    expect(confirmBtn.disabled).toBe(true)
    expect(confirmBtn.getAttribute('aria-describedby')).toContain(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )

    confirmBtn.click()
    await flushPromises()
    expect(world.sent).toHaveLength(0)

    modalEl('hilos-user-merge-cancel')?.click()
    await nextTick()
    expect(modalEl('modal-confirm-discard')).not.toBeNull()
  })

  it('a guest opens the takeover window directly and its confirm is disabled by the mode (HIL-1170)', async () => {
    const { scopes, handshake } = bindSession()
    handshake(null, true)
    const world = userContext(false, {
      scopes,
      impersonation: impersonationSettings(),
    })
    await mountViewModePage(world.context)

    const openBtn = modalEl('hilos-user-impersonate-open') as HTMLButtonElement
    expect(openBtn.disabled).toBe(false)
    openBtn.click()
    await flushPromises()
    await nextTick()

    expect(modalEl('hilos-user-impersonate-step-up')).toBeNull()
    const confirmBtn = modalEl(
      'hilos-user-impersonate-confirm',
    ) as HTMLButtonElement
    expect(confirmBtn.disabled).toBe(true)
    expect(confirmBtn.getAttribute('aria-describedby')).toContain(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    confirmBtn.click()
    await flushPromises()
    expect(world.sent).toHaveLength(0)
  })

  it('a logged-in non-admin on their own card sees block disabled by ownBlockReason without strip text id', async () => {
    const { scopes, handshake } = bindSession()
    handshake({ id: 1, admin: false }, true)
    const world = userContext(false, { scopes, currentUserId: 1 })
    await mountViewModePage(world.context)

    const blockBtn = modalEl('hilos-user-block-open') as HTMLButtonElement
    expect(blockBtn).not.toBeNull()
    expect(blockBtn.disabled).toBe(true)
    expect(blockBtn.getAttribute('aria-describedby')).toBe(
      'hilos-user-block-reason',
    )
    expect(blockBtn.getAttribute('aria-describedby')).not.toContain(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
  })

  it('an admin on a node in view mode retains full access and sends step-up start', async () => {
    const { scopes, handshake } = bindSession()
    handshake({ id: 99, admin: true }, true)
    const world = userContext(false, { scopes, stepUp: 'skip' })
    await mountViewModePage(world.context)

    const adminBtn = modalEl('hilos-user-admin-open') as HTMLButtonElement
    expect(adminBtn).not.toBeNull()
    expect(adminBtn.disabled).toBe(false)

    adminBtn.click()
    await flushPromises()
    await nextTick()

    expect(world.sent[0]?.action).toBe('hilos_step_up_start')
  })
})

describe('HilosUserPage merged account (HIL-1292)', () => {
  /**
   * The standing of an account folded into another one, as the wire carries it.
   *
   * @param facts The facts that differ from a merge into Bob (#9).
   */
  function merged(
    facts: Record<string, unknown> = {},
  ): Record<string, unknown> {
    return {
      shown: 'merged',
      blocked: true,
      frozen: false,
      deletionEffectiveAt: null,
      lapsed: [],
      window: [],
      mergedInto: 9,
      mergedIntoName: 'Bob',
      ...facts,
    }
  }

  async function settle(): Promise<void> {
    await flushPromises()
    await nextTick()
  }

  it('says where the account went and offers nothing to press', async () => {
    const { context, standingFrame } = userContext(true, {
      impersonation: impersonationSettings(),
    })
    mounted.push(
      mount(HilosUserPage, {
        props: { context: markRaw(context) },
        attachTo: document.body,
        global: {
          provide: { [hilosRouterKey as symbol]: router(context.scopes) },
        },
      }),
    )
    await settle()
    expect(modalEl('hilos-user-edit')).not.toBeNull()
    expect(modalEl('hilos-user-access')).not.toBeNull()
    expect(modalEl('hilos-user-merge-zone')).not.toBeNull()
    expect(modalEl('hilos-user-impersonate-open')).not.toBeNull()

    // The merge lands under the open card: the badge turns, the notice names the
    // survivor, and every control goes - the server refuses them all.
    standingFrame({ userId: 1, accountStanding: merged() })
    await settle()
    const badge = modalEl('user-standing-badge')
    expect(badge?.textContent?.trim()).toBe('Merged')
    expect(badge?.classList.contains('text-bg-secondary')).toBe(true)
    expect(badge?.querySelector('.bi-sign-merge-left')).not.toBeNull()
    const notice = modalEl('hilos-user-merged')
    expect(notice?.textContent).toContain('This account was merged into')
    expect(notice?.textContent).toContain('Bob')
    expect(notice?.textContent).toContain('(#9)')
    const link = modalEl('hilos-user-merged-link')
    expect(link?.getAttribute('href')).toBe('/hilos/user/9')
    expect(link?.textContent).toBe('Open card')
    expect(modalEl('hilos-user-edit')).toBeNull()
    expect(modalEl('hilos-user-rights')).toBeNull()
    expect(modalEl('hilos-user-access')).toBeNull()
    expect(modalEl('hilos-user-merge-zone')).toBeNull()
    expect(modalEl('hilos-user-impersonate-open')).toBeNull()
    expect(modalEl('hilos-user-sessions')).not.toBeNull()

    // A viewer of the admin view mode keeps the number and the way, not the name.
    standingFrame({
      userId: 1,
      accountStanding: merged({ mergedIntoName: { _hidden: true } }),
    })
    await settle()
    expect(
      modalEl('hilos-user-merged')?.querySelector('[data-id="hilos-hidden"]'),
    ).not.toBeNull()
    expect(modalEl('hilos-user-merged')?.textContent).toContain('(#9)')
    expect(modalEl('hilos-user-merged-link')).not.toBeNull()

    // A chain that leads nowhere: merged, with nobody to point at.
    standingFrame({
      userId: 1,
      accountStanding: merged({ mergedInto: null, mergedIntoName: null }),
    })
    await settle()
    expect(modalEl('hilos-user-merged')?.textContent?.trim()).toBe(
      'This account was merged into another one.',
    )
    expect(modalEl('hilos-user-merged-link')).toBeNull()
  })

  it('closes an open window when the merge lands', async () => {
    const { context, standingFrame } = userContext(true)
    await openModal(context)
    expect(modalEl('modal')).not.toBeNull()

    standingFrame({ userId: 1, accountStanding: merged() })
    await settle()

    expect(modalEl('modal')).toBeNull()
    expect(modalEl('hilos-user-merged')).not.toBeNull()
  })
})

describe('HilosUserPage erasing account (HIL-1957)', () => {
  const startedAt = Date.parse('2026-01-01T00:30:05Z')
  const erasing = standing({ shown: 'erasing' })

  /**
   * The progress of a begun erasure as the wire carries it: the card's own
   * part and that of an account merged into it (#7), one owner awaited.
   *
   * @param facts The facts that differ from that progress.
   */
  function erasure(
    facts: Record<string, unknown> = {},
  ): Record<string, unknown> {
    return {
      startedAt,
      parts: [
        { participant: 'sessions', owner: 'auth', userId: 1, done: true },
        { participant: 'messages', owner: 'chat', userId: 7, done: false },
      ],
      waits: [{ participant: 'messages', userId: 7 }],
      refusals: [],
      ...facts,
    }
  }

  async function settle(): Promise<void> {
    await flushPromises()
    await nextTick()
  }

  async function mountCard(context: HilosUsersContext): Promise<void> {
    mounted.push(
      mount(HilosUserPage, {
        props: { context: markRaw(context) },
        attachTo: document.body,
        global: {
          provide: { [hilosRouterKey as symbol]: router(context.scopes) },
        },
      }),
    )
    await settle()
  }

  function lines(id: string): string[] {
    return Array.from(document.querySelectorAll(`[data-id="${id}"]`)).map(
      (line) => (line.textContent ?? '').replace(/\s+/g, ' ').trim(),
    )
  }

  it('shows the erasure in progress and offers nothing to press', async () => {
    const { context, standingFrame } = userContext(true, {
      impersonation: impersonationSettings(),
    })
    await mountCard(context)
    expect(modalEl('hilos-user-edit')).not.toBeNull()
    expect(modalEl('hilos-user-erasure')).toBeNull()

    standingFrame({
      userId: 1,
      accountStanding: erasing,
      accountErasure: erasure(),
    })
    await settle()

    expect(modalEl('user-standing-badge')?.textContent?.trim()).toBe(
      'Being deleted',
    )
    expect(modalEl('hilos-user-erasing')?.textContent?.trim()).toBe(
      'This account is being deleted.',
    )
    expect(modalEl('hilos-user-edit')).toBeNull()
    expect(modalEl('hilos-user-rights')).toBeNull()
    expect(modalEl('hilos-user-access')).toBeNull()
    expect(modalEl('hilos-user-merge-zone')).toBeNull()
    expect(modalEl('hilos-user-impersonate-open')).toBeNull()
    const section = modalEl('hilos-user-erasure')!
    expect(section.querySelector('h2')?.textContent).toBe('Account erasure')
    expect(section.textContent).toContain('Erasure in progress')
    expect(
      Array.from(section.querySelectorAll('h3')).map((h) => h.textContent),
    ).toEqual(['Parts', 'Waiting for an owner'])
    expect(modalEl('hilos-user-erasure-started')?.textContent?.trim()).toBe(
      `Started ${String(formatMoment(startedAt, { kind: 'dateTime' }))} — it cannot be canceled`,
    )
    expect(lines('hilos-user-erasure-part')).toEqual([
      'sessions — Done',
      'messages · #7 — Expected',
    ])
    expect(lines('hilos-user-erasure-wait')).toEqual(['messages · #7'])
    expect(lines('hilos-user-erasure-refusal')).toEqual([])
    expect(section.querySelectorAll('button')).toHaveLength(0)
  })

  it('says which table refused the final, and whose', async () => {
    const { context, standingFrame } = userContext()
    await mountCard(context)

    standingFrame({
      userId: 1,
      accountStanding: erasing,
      accountErasure: erasure({
        waits: [],
        refusals: [
          { userId: 1, table: 'chat_message' },
          { userId: 7, table: null },
        ],
      }),
    })
    await settle()

    expect(
      Array.from(modalEl('hilos-user-erasure')!.querySelectorAll('h3')).map(
        (h) => h.textContent,
      ),
    ).toEqual(['Parts', 'Refused'])
    expect(lines('hilos-user-erasure-refusal')).toEqual([
      'Table chat_message still references the account',
      '#7 · Another table still references the account',
    ])
    expect(lines('hilos-user-erasure-part')).toContain(
      'messages · #7 — Expected',
    )
  })

  it('marks an idle confirmation unavailable when erasure begins and preserves an in-flight refusal', async () => {
    const opened = userContext()
    await mountCard(opened.context)
    modalEl('hilos-user-block-open')?.click()
    await settle()
    expect(modalEl('modal')).not.toBeNull()

    opened.standingFrame({ userId: 1, accountStanding: erasing })
    await settle()
    expect(modalEl('modal')).not.toBeNull()
    expect(modalEl('hilos-user-lifecycle-notice')?.textContent).toContain(
      'This action is no longer available.',
    )
    expect(
      modalEl('hilos-user-lifecycle-confirm')?.hasAttribute('disabled'),
    ).toBe(true)
    expect(modalEl('hilos-user-erasing')).not.toBeNull()

    for (const wrapper of mounted.splice(0)) wrapper.unmount()
    const flying = userContext()
    await mountCard(flying.context)
    modalEl('hilos-user-block-open')?.click()
    await settle()
    let reject!: (reason: unknown) => void
    vi.spyOn(flying.context.actions, 'dispatch').mockImplementation(() => ({
      requestId: 'erasing-req',
      loading: createSignal(false),
      done: new Promise<ActionResult>((_, no) => {
        reject = no
      }),
    }))
    modalEl('hilos-user-lifecycle-confirm')?.click()
    await settle()

    flying.standingFrame({ userId: 1, accountStanding: erasing })
    await settle()
    expect(modalEl('modal')).not.toBeNull()

    reject(
      new ActionError(
        'hilos_user_block_set',
        'fail',
        'This account is being deleted.',
      ),
    )
    await settle()
    expect(modalEl('modal')).not.toBeNull()
    expect(modalEl('hilos-user-lifecycle-error')?.textContent).toContain(
      'This account is being deleted.',
    )
  })

  it('keeps a late refusal out of the confirmation reopened after a page turn', async () => {
    const flying = userContext()
    await mountCard(flying.context)
    modalEl('hilos-user-block-open')?.click()
    await settle()
    let reject!: (reason: unknown) => void
    const dispatchAction = flying.context.actions.dispatch.bind(
      flying.context.actions,
    )
    const dispatch = vi
      .spyOn(flying.context.actions, 'dispatch')
      .mockImplementation((action, data) =>
        action === 'hilos_user_block_set'
          ? {
              requestId: 'turn-req',
              loading: createSignal(false),
              done: new Promise<ActionResult>((_, no) => {
                reject = no
              }),
            }
          : dispatchAction(action, data),
      )
    modalEl('hilos-user-lifecycle-confirm')?.click()
    await settle()
    hilosToasts.clear()

    turnThePage()
    await settle()
    expect(modalEl('modal')).toBeNull()
    modalEl('hilos-user-block-open')?.click()
    await settle()
    expect(modalEl('modal')).not.toBeNull()

    reject(new ActionError('hilos_user_block_set', 'fail', 'Refused late.'))
    await settle()
    dispatch.mockRestore()
    expect(modalEl('modal')).not.toBeNull()
    expect(hilosToasts.toasts.get()).toMatchObject([
      { message: 'Refused late.', severity: 'error' },
    ])
    expect(modalEl('hilos-user-lifecycle-error')?.textContent).not.toContain(
      'Refused late.',
    )
  })

  it('says the refusal in the cancel-deletion window opened before the erasure began and keeps it open when the erasure arrives (HIL-1959)', async () => {
    const { context, standingFrame } = userContext()
    await mountCard(context)
    standingFrame({
      userId: 1,
      accountStanding: standing({
        shown: 'deletion_scheduled',
        deletionEffectiveAt: 100_000_000,
      }),
    })
    await settle()
    expect(modalEl('hilos-user-deletion-open')?.textContent).toContain(
      'Cancel deletion',
    )

    modalEl('hilos-user-deletion-open')?.click()
    await settle()
    expect(modalEl('modal')).not.toBeNull()
    expect(modalEl('hilos-user-lifecycle-step-up')).toBeNull()

    vi.spyOn(context.actions, 'dispatch').mockImplementation(() => ({
      requestId: 'cancel-deletion-req',
      loading: createSignal(false),
      done: Promise.reject<ActionResult>(
        new ActionError(
          'hilos_user_deletion_set',
          'fail',
          'This account is being deleted.',
        ),
      ),
    }))
    modalEl('hilos-user-lifecycle-confirm')?.click()
    await settle()
    expect(modalEl('modal')).not.toBeNull()
    expect(modalEl('hilos-user-lifecycle-error')?.textContent).toContain(
      'This account is being deleted.',
    )
    expect(
      modalEl('hilos-user-lifecycle-confirm')?.hasAttribute('disabled'),
    ).toBe(false)
    expect(modalEl('hilos-user-deletion-state')?.textContent).not.toContain(
      'No deletion is scheduled',
    )

    standingFrame({ userId: 1, accountStanding: erasing })
    await settle()
    expect(modalEl('modal')).not.toBeNull()
    expect(modalEl('hilos-user-lifecycle-notice')?.textContent).toContain(
      'This action is no longer available.',
    )
    expect(
      modalEl('hilos-user-lifecycle-confirm')?.hasAttribute('disabled'),
    ).toBe(true)
    expect(modalEl('hilos-user-lifecycle-error')?.textContent).toContain(
      'This account is being deleted.',
    )
    expect(modalEl('hilos-user-erasing')).not.toBeNull()
    expect(modalEl('hilos-user-deletion-open')).toBeNull()
  })

  it('shows a viewer of the admin view mode the same section, with nothing hidden', async () => {
    const listeners: ((signal: ProjectSignal) => void)[] = []
    const sessionConnection = {
      on(event: string, listener: (payload: never) => void): () => void {
        if (event === 'projectSignal') {
          listeners.push(listener as (signal: ProjectSignal) => void)
        }

        return () => {}
      },
    } as unknown as HilosConnection
    const scopes = new ScopeManager()
    bindSessionScope(sessionConnection, scopes)
    const unbindAccess = bindAdminAccess(scopes)
    try {
      for (const listener of listeners) {
        listener({
          kind: 'project',
          type: 'handshake_response',
          data: {
            entities: { currentUser: null },
            data: { adminViewMode: true },
          },
          envelope: {},
        } as unknown as ProjectSignal)
      }
      const world = userContext(false, { scopes })
      scopes.page()!.data.set('accountStanding', erasing)
      scopes.page()!.data.set('accountErasure', erasure())
      await mountCard(world.context)

      const section = modalEl('hilos-user-erasure')!
      expect(section.querySelector('[data-id="hilos-hidden"]')).toBeNull()
      expect(lines('hilos-user-erasure-part')).toEqual([
        'sessions — Done',
        'messages · #7 — Expected',
      ])
      expect(lines('hilos-user-erasure-wait')).toEqual(['messages · #7'])
      expect(modalEl('hilos-user-edit')).toBeNull()
      expect(world.sent).toEqual([])
    } finally {
      unbindAccess()
    }
  })

  it('ends in the one 404 when the erasure ends under the open card', async () => {
    const scopes = new ScopeManager()
    scopes.session.data.set('adminViewMode', false)
    const releaseAccess = bindAdminAccess(scopes)
    const subscription = new PageSubscription(
      {
        state: 'connected',
        reconnectDragging: false,
        send: () => true,
        on: () => () => {},
        forgetPageFrames: () => {},
        tableWindowDescriptors: () => ({}),
      },
      scopes,
    )
    let path = '/hilos/user/1'
    const navigation = createHilosRouter(
      createAppPageRouter({}),
      subscription,
      {
        pathname: () => path,
        pushState: (next) => {
          path = next
        },
        replaceState: (next) => {
          path = next
        },
        onPopState: () => () => {},
      },
    )
    navigation.start()
    try {
      const world = userContext(false, { scopes })
      const view = mount(HilosView, {
        props: {
          pages: {
            [HilosPages.USER]: markRaw(
              defineComponent(
                () => () =>
                  h(HilosUserPage, { context: markRaw(world.context) }),
              ),
            ),
          },
        },
        attachTo: document.body,
        global: { provide: { [hilosRouterKey as symbol]: navigation } },
      })
      mounted.push(view)
      subscription.ingestPageResponse(HilosPages.USER, {
        data: { accountStanding: erasing, accountErasure: erasure() },
      })
      await settle()
      expect(view.find('[data-id="hilos-user-erasure"]').exists()).toBe(true)
      expect(view.find('[data-id="hilos-user-erasing"]').exists()).toBe(true)

      const deletedElsewhere: PageSubscriptionError = {
        page: HilosPages.USER,
        httpCode: 404,
        errorCode: 'not_found',
        title: 'Page Not Found',
        message: 'The page you are looking for does not exist.',
        transitionMessage: 'It was deleted just now.',
        pageBreadcrumb: [
          { page: HilosPages.DASHBOARD, label: 'Hilos' },
          { page: HilosPages.USERS, label: 'Users' },
          { page: HilosPages.USER, label: 'User' },
        ],
      }
      subscription.handleSubscriptionError(deletedElsewhere)
      await settle()

      expect(view.findAllComponents(ErrorPage)).toHaveLength(1)
      expect(view.get('[data-id="page-error-transition-message"]').text()).toBe(
        'It was deleted just now.',
      )
      const trail = view.get(
        '[data-id="page-error"] nav[aria-label="breadcrumb"]',
      )
      expect(
        trail
          .findAll('a')
          .map((link) => [link.text(), link.attributes('href')]),
      ).toEqual([
        ['Hilos', '/hilos'],
        ['Users', '/hilos/users'],
      ])
      const place = trail.get('li[aria-current="page"]')
      expect(place.find('a').exists()).toBe(false)
      expect(place.text().replace('/', '').trim()).toBe('User')
      for (const gone of [
        'user-standing-badge',
        'hilos-user-erasing',
        'hilos-user-erasure',
      ]) {
        expect(view.find(`[data-id="${gone}"]`).exists()).toBe(false)
      }
      expect(world.sent).toEqual([])
    } finally {
      navigation.stop()
      releaseAccess()
    }
  })
})

describe('HilosUserPage link to the person in Analytics (HIL-1420)', () => {
  async function settle(): Promise<void> {
    await flushPromises()
    await nextTick()
  }

  /**
   * Mount the card over a router that knows the framework addresses.
   *
   * @param context The card's project context.
   * @param overrides Router members the test replaces.
   */
  function mountCard(
    context: HilosUsersContext,
    overrides: Partial<HilosRouter> = {},
  ): void {
    mounted.push(
      mount(HilosUserPage, {
        props: { context: markRaw(context) },
        attachTo: document.body,
        global: {
          provide: {
            [hilosRouterKey as symbol]: router(context.scopes, {
              resolvePath: resolveHilosPath,
              ...overrides,
            }),
          },
        },
      }),
    )
  }

  it('draws no link before the card says Analytics is served or while it is off', async () => {
    const { context } = userContext()
    mountCard(context)
    await settle()
    expect(modalEl('hilos-user-detail')).not.toBeNull()
    expect(modalEl('hilos-page-head-action')).toBeNull()

    context.scopes.page()?.data.set('analyticsEnabled', false)
    await settle()
    expect(modalEl('hilos-page-head-action')).toBeNull()
  })

  it('opens the person in Analytics from the shared head', async () => {
    const { context } = userContext()
    context.scopes.page()?.data.set('analyticsEnabled', true)
    const navigate = vi.fn()
    mountCard(context, { navigate })
    await settle()

    const link = modalEl('hilos-page-head-action')
    expect(link?.tagName).toBe('A')
    expect(link?.textContent?.trim()).toBe('Actions in Analytics')
    expect(link?.getAttribute('href')).toBe('/hilos/analytics/person/1')
    expect(link?.closest('[data-id="hilos-page-head-block"]')).not.toBeNull()
    link?.click()
    expect(navigate).toHaveBeenCalledWith('/hilos/analytics/person/1')
    expect(modalEl('modal')).toBeNull()

    context.scopes.page()?.data.set('analyticsEnabled', false)
    await settle()
    expect(modalEl('hilos-page-head-action')).toBeNull()
  })

  it('draws no link when the application has no address for the page', async () => {
    const { context } = userContext()
    context.scopes.page()?.data.set('analyticsEnabled', true)
    mountCard(context, { resolvePath: () => undefined })
    await settle()
    expect(modalEl('hilos-user-detail')).not.toBeNull()
    expect(modalEl('hilos-page-head-action')).toBeNull()
  })

  it('keeps the link on a merged card that offers nothing to press', async () => {
    const { context, standingFrame } = userContext(true, {
      impersonation: impersonationSettings(),
    })
    context.scopes.page()?.data.set('analyticsEnabled', true)
    mountCard(context)
    await settle()
    standingFrame({
      userId: 1,
      accountStanding: {
        shown: 'merged',
        blocked: true,
        frozen: false,
        deletionEffectiveAt: null,
        lapsed: [],
        window: [],
        mergedInto: 9,
        mergedIntoName: 'Bob',
      },
    })
    await settle()

    expect(modalEl('hilos-user-merged')).not.toBeNull()
    expect(modalEl('hilos-user-edit')).toBeNull()
    expect(modalEl('hilos-user-access')).toBeNull()
    expect(modalEl('hilos-user-merge-zone')).toBeNull()
    expect(modalEl('hilos-user-impersonate-open')).toBeNull()
    expect(modalEl('hilos-page-head-action')?.getAttribute('href')).toBe(
      '/hilos/analytics/person/1',
    )
  })
})

describe('HilosUserPage presence (HIL-1566)', () => {
  /**
   * The header's presence: the room the twin holds, and the badge drawn over it.
   */
  function presence(): {
    room: HTMLElement | null
    twin: HTMLElement | null
    badge: HTMLElement | null
  } {
    const room = document.querySelector<HTMLElement>(
      '[data-id="hilos-page-head-block"] .hilos-stack.d-inline-grid',
    )

    return {
      room,
      twin: room?.querySelector<HTMLElement>('.badge.invisible') ?? null,
      badge: room?.querySelector<HTMLElement>('.badge:not(.invisible)') ?? null,
    }
  }

  it('says the list word in the header from the first answer through every live change', async () => {
    const { context, standingFrame } = userContext()
    mounted.push(
      mount(HilosUserPage, {
        props: { context: markRaw(context) },
        attachTo: document.body,
        global: {
          provide: { [hilosRouterKey as symbol]: router(context.scopes) },
        },
      }),
    )
    const settle = async (): Promise<void> => {
      await nextTick()
      await flushPromises()
    }
    const connections = (presence: string, onlineSessionCount: number) => {
      context.scopes.page()?.tables.upsert('userDetail', 1, {
        users: { type: 'user', id: 1 },
        connections: { presence, onlineSessionCount },
      })
    }
    const sessions = () => modalEl('hilos-user-sessions')?.textContent?.trim()
    await settle()

    expect(presence().badge?.textContent?.trim()).toBe('online')
    expect(presence().badge?.classList.contains('text-bg-success')).toBe(true)
    expect(presence().twin?.textContent?.trim()).toBe('probably offline')
    expect(presence().twin?.getAttribute('aria-hidden')).toBe('true')
    // The twin is the only other badge in the card, and it is not seen.
    expect(
      Array.from(
        document.querySelectorAll('[data-id="hilos-page-head-block"] .badge'),
      ).filter((badge) => !badge.classList.contains('invisible')),
    ).toEqual([presence().badge])

    connections('probably_offline', 17)
    await settle()
    expect(presence().badge?.textContent?.trim()).toBe('probably offline')
    expect(presence().badge?.classList.contains('text-bg-warning')).toBe(true)
    expect(presence().badge?.classList.contains('text-bg-secondary')).toBe(
      false,
    )
    expect(sessions()).toBe('17')
    expect(document.body.textContent).not.toContain('probably_offline')

    // The standing badge stands beside it and does not change it.
    context.scopes
      .page()
      ?.data.set(
        'accountStanding',
        standing({ shown: 'blocked', blocked: true }),
      )
    await settle()
    expect(modalEl('user-standing-badge')?.textContent?.trim()).toBe('Blocked')
    expect(presence().badge?.textContent?.trim()).toBe('probably offline')
    standingFrame({ userId: 1, accountStanding: standing({}) })
    await settle()

    connections('online', 2)
    await settle()
    expect(presence().badge?.textContent?.trim()).toBe('online')
    expect(presence().badge?.classList.contains('text-bg-success')).toBe(true)
    expect(sessions()).toBe('2')

    connections('offline', 0)
    await settle()
    expect(presence().badge?.textContent?.trim()).toBe('offline')
    expect(presence().badge?.classList.contains('text-bg-secondary')).toBe(true)
    expect(presence().twin?.textContent?.trim()).toBe('probably offline')
    expect(sessions()).toBe('0')
  })
})

describe('HilosUserPage account merge section (HIL-2006)', () => {
  const reservedReason = 'The source account is reserved'
  let releaseAccess: () => void
  beforeEach(() => {
    const scopes = new ScopeManager()
    scopes.session.data.set('currentUser', { type: USER_ENTITY_TYPE, id: 99 })
    scopes.session.entities.upsert(
      { type: USER_ENTITY_TYPE, id: 99 },
      { id: 99, admin: true },
    )
    releaseAccess = bindAdminAccess(scopes)
  })
  afterEach(() => releaseAccess())

  /**
   * Merge progress as the wire carries it. A case names only what it varies.
   * Participant names stay the server's keys.
   *
   * @param facts The facts that differ from a merge preparing one unfinished duty.
   */
  function mergeWire(
    facts: Record<string, unknown> = {},
  ): Record<string, unknown> {
    return {
      operationId: 40,
      survivorUserId: 5,
      loserUserId: 9,
      state: 'preparing',
      stage: null,
      outcome: null,
      given: false,
      received: false,
      choice: null,
      refusal: null,
      parts: [
        {
          participant: 'prepare_survivor',
          owner: 'auth',
          userId: 9,
          done: false,
        },
      ],
      waits: [{ participant: 'prepare_loser', userId: 9 }],
      ...facts,
    }
  }

  async function settle(): Promise<void> {
    await flushPromises()
    await nextTick()
  }

  async function mountCard(context: HilosUsersContext): Promise<void> {
    mounted.push(
      mount(HilosUserPage, {
        props: { context: markRaw(context) },
        attachTo: document.body,
        global: {
          provide: { [hilosRouterKey as symbol]: router(context.scopes) },
        },
      }),
    )
    await settle()
  }

  function lines(id: string): string[] {
    return Array.from(document.querySelectorAll(`[data-id="${id}"]`)).map(
      (line) => (line.textContent ?? '').replace(/\s+/g, ' ').trim(),
    )
  }

  function statusText(): string {
    return (modalEl('hilos-user-merge-status')?.textContent ?? '').trim()
  }

  async function openMerge(): Promise<void> {
    modalEl('hilos-user-merge-view')!.click()
    await settle()
  }

  it('shows the first snapshot beside the summary, the profile slot and the erasure', async () => {
    const { context } = userContext()
    const page = context.scopes.page()!
    page.data.set(HILOS_USER_MERGE_SECTION, mergeWire())
    page.data.set(HILOS_USER_ERASURE_SECTION, {
      startedAt: Date.parse('2026-01-01T00:30:05Z'),
      parts: [
        { participant: 'messages', owner: 'chat', userId: 7, done: false },
      ],
      waits: [{ participant: 'messages', userId: 7 }],
      refusals: [],
    })
    const slot = vi.fn(({ detail }: { detail: HilosUserDetailRow }) =>
      h('section', { 'data-id': 'project-user-overview' }, [
        h('a', { href: `/user/${detail.id}` }, 'Open participant card'),
      ]),
    )
    mounted.push(
      mount(HilosUserPage, {
        props: { context: markRaw(context) },
        slots: { 'project-overview': slot },
        attachTo: document.body,
        global: {
          provide: { [hilosRouterKey as symbol]: router(context.scopes) },
        },
      }),
    )
    await settle()

    expect(statusText()).toBe('Preparing merge')
    expect(lines('hilos-user-merge-part')).toEqual([])
    expect(lines('hilos-user-merge-wait')).toEqual([])
    expect(modalEl('modal')).toBeNull()
    await openMerge()
    expect(lines('hilos-user-merge-part')).toEqual([
      'Prepare receiving account · #9',
    ])
    expect(lines('hilos-user-merge-wait')).toEqual([
      'Prepare source account · #9',
    ])
    expect(modalEl('hilos-user-sessions')).not.toBeNull()
    expect(modalEl('hilos-user-time-zone')).not.toBeNull()
    expect(modalEl('project-user-overview')).not.toBeNull()
    expect(slot).toHaveBeenCalled()
    expect(lines('hilos-user-erasure-part')).toEqual([
      'messages · #7 — Expected',
    ])
    expect(lines('hilos-user-erasure-wait')).toEqual(['messages · #7'])
    expect(modalEl('hilos-user-erasure')?.textContent).not.toContain(
      'Prepare receiving account',
    )
    expect(modalEl('hilos-user-merge')?.textContent).not.toContain(
      'messages · #7',
    )
  })

  it('follows preparing, wait, refusal and end on the same card', async () => {
    const { context, standingFrame } = userContext()
    await mountCard(context)
    const live = modalEl('hilos-user-merge-status-live')!
    expect(live.getAttribute('role')).toBe('status')
    expect(live.getAttribute('aria-live')).toBe('polite')
    expect(live.textContent?.trim()).toBe('')
    expect(modalEl('hilos-user-merge-view')).toBeNull()

    standingFrame({ userId: 1, accountMerge: mergeWire() })
    await settle()
    expect(statusText()).toBe('Preparing merge')
    expect(live.textContent?.trim()).toBe('Preparing merge')

    standingFrame({
      userId: 1,
      accountMerge: mergeWire({ state: 'wait', stage: null }),
    })
    await settle()
    expect(statusText()).toBe('Merge in progress')

    standingFrame({
      userId: 1,
      accountMerge: mergeWire({ state: 'wait', stage: 'cancelling' }),
    })
    await settle()
    expect(statusText()).toBe('Releasing merge reservations')

    standingFrame({
      userId: 1,
      accountMerge: mergeWire({
        state: 'refusal',
        refusal: { code: 'occupied', reason: reservedReason },
      }),
    })
    await settle()
    expect(statusText()).toBe('Merge refused')
    expect(modalEl('hilos-user-merge-status-live')).toBe(live)
    expect(live.textContent?.trim()).toBe('Merge refused')
    expect(document.body.textContent).not.toContain(reservedReason)
    await openMerge()
    expect(live.getAttribute('aria-live')).toBe('off')
    expect(
      modalEl('hilos-user-merge-operation-refusal')?.textContent,
    ).toContain(reservedReason)
    modalEl('hilos-user-merge-close')!.click()
    await settle()
    expect(live.getAttribute('aria-live')).toBe('polite')

    standingFrame({
      userId: 1,
      accountMerge: mergeWire({
        state: 'end',
        outcome: 'completed',
        parts: [],
        waits: [],
      }),
    })
    await settle()
    expect(statusText()).toBe('Merge completed')

    standingFrame({
      userId: 1,
      accountMerge: mergeWire({
        state: 'end',
        outcome: 'not_started',
        parts: [],
        waits: [],
      }),
    })
    await settle()
    expect(statusText()).toBe('Merge not started')

    standingFrame({
      userId: 1,
      accountMerge: mergeWire({
        state: 'end',
        outcome: null,
        parts: [],
        waits: [],
      }),
    })
    await settle()
    expect(statusText()).toBe('Merge finished')
    expect(live.textContent?.trim()).toBe('Merge finished')

    standingFrame({ userId: 1, accountMerge: null })
    await settle()
    expect(modalEl('hilos-user-merge-status')).toBeNull()
    expect(modalEl('hilos-user-merge-view')).toBeNull()
    expect(live.textContent?.trim()).toBe('')
  })

  it('shows the progress already in the new scopes, not the card just left', async () => {
    const stale = userContext()
    stale.context.scopes.page()!.data.set(HILOS_USER_MERGE_SECTION, mergeWire())
    await mountCard(stale.context)
    expect(statusText()).toBe('Preparing merge')
    await openMerge()
    expect(lines('hilos-user-merge-part')).toEqual([
      'Prepare receiving account · #9',
    ])
    for (const wrapper of mounted.splice(0)) {
      wrapper.unmount()
    }

    const current = userContext()
    current.context.scopes.page()!.data.set(
      HILOS_USER_MERGE_SECTION,
      mergeWire({
        state: 'wait',
        stage: 'go',
        parts: [],
        waits: [{ participant: 'give', userId: 8 }],
      }),
    )
    await mountCard(current.context)

    expect(statusText()).toBe('Merge in progress')
    expect(modalEl('modal')).toBeNull()
    await openMerge()
    expect(lines('hilos-user-merge-wait')).toEqual([
      'Transfer account data · #8',
    ])
    expect(lines('hilos-user-merge-part')).toEqual([])
    expect(statusText()).not.toBe('Preparing merge')
  })

  it('keeps the status when ids and the reason are hidden and sends no merge', async () => {
    const { context, standingFrame, sent } = userContext()
    context.scopes.page()!.data.set(
      HILOS_USER_MERGE_SECTION,
      mergeWire({
        state: 'refusal',
        refusal: { code: 'occupied', reason: reservedReason },
      }),
    )
    await mountCard(context)
    expect(document.body.textContent).not.toContain(reservedReason)
    await openMerge()
    expect(
      modalEl('hilos-user-merge-operation-refusal')?.textContent,
    ).toContain(reservedReason)
    expect(lines('hilos-user-merge-part')).toEqual([
      'Prepare receiving account · #9',
    ])
    modalEl('hilos-user-merge-close')!.click()
    await settle()

    standingFrame({
      userId: 1,
      accountMerge: mergeWire({
        operationId: HIDDEN_VALUE,
        survivorUserId: HIDDEN_VALUE,
        loserUserId: HIDDEN_VALUE,
        state: 'refusal',
        stage: HIDDEN_VALUE,
        outcome: HIDDEN_VALUE,
        choice: HIDDEN_VALUE,
        refusal: HIDDEN_VALUE,
        parts: [
          {
            participant: 'prepare_survivor',
            owner: 'auth',
            userId: HIDDEN_VALUE,
            done: false,
          },
        ],
        waits: [{ participant: 'prepare_loser', userId: HIDDEN_VALUE }],
      }),
    })
    await settle()

    expect(statusText()).toBe('Merge refused')
    expect(modalEl('hilos-user-merge-status-live')?.textContent?.trim()).toBe(
      'Merge refused',
    )
    const section = modalEl('hilos-user-merge')?.textContent ?? ''
    expect(section).not.toContain(reservedReason)
    expect(section).not.toMatch(/#\d/)
    expect(section).not.toContain('_hidden')
    await openMerge()
    expect(lines('hilos-user-merge-part')).toEqual([
      'Prepare receiving account',
    ])
    expect(lines('hilos-user-merge-wait')).toEqual(['Prepare source account'])
    expect(modalEl('modal')?.textContent).not.toContain(reservedReason)
    expect(modalEl('modal')?.textContent).not.toMatch(/#\d/)
    expect(sent.map((entry) => entry.action)).not.toContain('hilos_user_merge')
  })

  it('shows a waiting merge on a merged account without taking the operation survivor as the link', async () => {
    const progress = mergeWire({
      state: 'wait',
      stage: null,
      survivorUserId: 5,
      parts: [],
      waits: [{ participant: 'prepare_loser', userId: 8 }],
    })
    const { context, standingFrame } = userContext()
    await mountCard(context)

    standingFrame({
      userId: 1,
      accountStanding: standing({
        shown: 'merged',
        blocked: true,
        mergedInto: 9,
        mergedIntoName: 'Bob',
      }),
      accountMerge: progress,
    })
    await settle()
    expect(statusText()).toBe('Merge in progress')
    const mergeLive = modalEl('hilos-user-merge-status-live')!
    expect(mergeLive.previousElementSibling?.textContent?.trim()).toBe(
      'This account was merged into Bob (#9).',
    )
    await openMerge()
    expect(lines('hilos-user-merge-wait')).toEqual([
      'Prepare source account · #8',
    ])
    expect(modalEl('hilos-user-merged')?.textContent).toContain('Bob')
    expect(modalEl('hilos-user-merged')?.textContent).toContain('(#9)')
    expect(modalEl('hilos-user-merged-link')?.getAttribute('href')).toBe(
      '/hilos/user/9',
    )

    standingFrame({
      userId: 1,
      accountStanding: standing({
        shown: 'merged',
        blocked: true,
        mergedInto: 12,
        mergedIntoName: 'Cara',
      }),
      accountMerge: progress,
    })
    await settle()
    expect(modalEl('hilos-user-merged')?.textContent).toContain('Cara')
    expect(modalEl('hilos-user-merged')?.textContent).toContain('(#12)')
    expect(modalEl('hilos-user-merged-link')?.getAttribute('href')).toBe(
      '/hilos/user/12',
    )
    expect(modalEl('hilos-user-merged-link')?.getAttribute('href')).not.toBe(
      '/hilos/user/5',
    )
    expect(lines('hilos-user-merge-wait')).toEqual([
      'Prepare source account · #8',
    ])

    standingFrame({
      userId: 1,
      accountStanding: standing({
        shown: 'merged',
        blocked: true,
        mergedInto: null,
        mergedIntoName: null,
      }),
      accountMerge: progress,
    })
    await settle()
    expect(modalEl('hilos-user-merged')?.textContent?.trim()).toBe(
      'This account was merged into another one.',
    )
    expect(modalEl('hilos-user-merged-link')).toBeNull()
    expect(lines('hilos-user-merge-wait')).toEqual([
      'Prepare source account · #8',
    ])
  })
})

/** The operation the server carries; choices are its recorded facts. */
function mergeProgress(
  overrides: Partial<HilosAccountMergeProgress> = {},
): HilosAccountMergeProgress {
  return {
    operationId: 41,
    survivorUserId: 1,
    loserUserId: 2,
    state: 'preparing',
    stage: 'preparing',
    outcome: null,
    given: false,
    received: false,
    choice: {
      passwordFate: 'loser',
      secondFactorFate: 'both',
      expectedSurvivorHasSecondFactor: false,
      expectedLoserHasSecondFactor: true,
    },
    refusal: null,
    parts: [{ participant: 'give', owner: 'user', userId: 2, done: false }],
    waits: [{ participant: 'sessions', userId: 2 }],
    ...overrides,
  }
}

/** Private fields withheld by the server, not manufactured by the view. */
function hiddenMergeProgress() {
  return {
    ...mergeProgress({ state: 'end' }),
    operationId: HIDDEN_VALUE,
    survivorUserId: HIDDEN_VALUE,
    loserUserId: HIDDEN_VALUE,
    stage: HIDDEN_VALUE,
    outcome: HIDDEN_VALUE,
    choice: HIDDEN_VALUE,
    refusal: HIDDEN_VALUE,
    parts: [
      { participant: 'give', owner: 'user', userId: HIDDEN_VALUE, done: false },
    ],
    waits: [{ participant: 'sessions', userId: HIDDEN_VALUE }],
  }
}

describe('HilosUserPage merge observation', () => {
  const releases: (() => void)[] = []
  afterEach(() => {
    for (const release of releases.splice(0)) release()
    hilosToasts.clear()
    vi.useRealTimers()
  })

  function setup(
    accountMerge = false,
    snapshot: unknown = mergeProgress(),
    stepUp: 'skip' | 'ask' = 'ask',
    availability: unknown = { reserved: false, available: true },
  ) {
    const scopes = new ScopeManager()
    scopes.session.data.set('adminViewMode', true)
    scopes.session.data.set('currentUser', { type: USER_ENTITY_TYPE, id: 99 })
    scopes.session.entities.upsert(
      { type: USER_ENTITY_TYPE, id: 99 },
      { id: 99, admin: true },
    )
    releases.push(bindAdminAccess(scopes))
    const world = userContext(accountMerge, { scopes, stepUp })
    scopes.page()!.data.set(HILOS_USER_MERGE_SECTION, snapshot)
    scopes.page()!.data.set(HILOS_USER_MERGE_AVAILABILITY_SECTION, availability)
    return {
      ...world,
      scopes,
      access(admin: boolean) {
        scopes.session.entities.upsert(
          { type: USER_ENTITY_TYPE, id: 99 },
          { admin },
        )
      },
      update(
        accountMerge: unknown,
        userId = 1,
        accountStanding = standing(),
        accountMergeAvailability: unknown = {
          reserved: false,
          available: true,
        },
      ) {
        world.standingFrame({
          userId,
          accountStanding,
          accountMerge,
          accountMergeAvailability,
        })
      },
    }
  }

  async function mountPage(context: HilosUsersContext) {
    const wrapper = mount(HilosUserPage, {
      props: { context: markRaw(context) },
      attachTo: document.body,
      global: {
        provide: { [hilosRouterKey as symbol]: router(context.scopes) },
      },
    })
    mounted.push(wrapper)
    await nextTick()
    return wrapper
  }

  async function openObservation() {
    const opener = modalEl('hilos-user-merge-view')!
    opener.focus()
    opener.click()
    await flushPromises()
    return document.querySelector<HTMLElement>('[role="dialog"]')!
  }

  it.each([
    { name: 'preparing', snapshot: mergeProgress(), offered: true },
    {
      name: 'waiting before give',
      snapshot: mergeProgress({ state: 'wait', stage: 'go' }),
      offered: true,
    },
    {
      name: 'viewer',
      viewer: true,
      snapshot: { ...hiddenMergeProgress(), state: 'preparing' },
      offered: false,
    },
    {
      name: 'disabled project',
      disabled: true,
      snapshot: mergeProgress(),
      offered: false,
    },
    {
      name: 'cancelling',
      snapshot: mergeProgress({ state: 'wait', stage: 'cancelling' }),
      offered: false,
    },
    { name: 'given', snapshot: mergeProgress({ given: true }), offered: false },
    {
      name: 'end',
      snapshot: mergeProgress({ state: 'end', outcome: 'not_started' }),
      offered: false,
    },
    {
      name: 'withheld fields',
      snapshot: hiddenMergeProgress(),
      offered: false,
    },
  ])('offers cancellation only when allowed: $name', async (scenario) => {
    const world = setup(!scenario.disabled, scenario.snapshot)
    if (scenario.viewer) world.access(false)
    await mountPage(world.context)
    await openObservation()
    const button = modalEl(
      'hilos-user-merge-operation-cancel',
    ) as HTMLButtonElement | null
    expect(button !== null).toBe(scenario.offered)
    if (scenario.offered) {
      expect(button?.textContent?.trim()).toBe('Cancel merge')
      expect(button?.disabled).toBe(false)
    }
    expect(world.sent).toEqual([])
  })

  it('tracks one cancellation request and closes with success only at the live not-started end', async () => {
    hilosToasts.clear()
    const world = setup(true)
    await mountPage(world.context)
    const dialog = await openObservation()
    const button = modalEl(
      'hilos-user-merge-operation-cancel',
    ) as HTMLButtonElement
    button.focus()
    expect(document.activeElement).toBe(button)
    button.click()
    await nextTick()
    expect(world.sent).toEqual([
      {
        action: 'hilos_user_merge_cancel',
        data: { operationId: 41 },
        requestId: expect.any(String),
      },
    ])
    expect(button.disabled).toBe(false)
    expect(button.getAttribute('aria-busy')).toBe('true')
    expect(button.getAttribute('aria-disabled')).toBe('true')
    expect(document.activeElement).toBe(button)
    button.click()
    expect(world.sent).toHaveLength(1)
    expect(dialog.textContent).toContain('Preparing merge')
    expect(
      (modalEl('hilos-user-merge-close') as HTMLButtonElement).disabled,
    ).toBe(false)
    world.answerMergeCancel()
    await flushPromises()
    expect(modalEl('modal')).not.toBeNull()
    expect(modalEl('hilos-user-merge-operation-cancel')).toBeNull()
    expect(dialog.contains(document.activeElement)).toBe(true)
    expect(hilosToasts.toasts.get()).toEqual([])
    world.update(mergeProgress({ state: 'wait', stage: 'go' }))
    await nextTick()
    expect(modalEl('hilos-user-merge-operation-cancel')).toBeNull()
    world.update(mergeProgress({ state: 'wait', stage: 'cancelling' }))
    await nextTick()
    expect(dialog.textContent).toContain('Releasing merge reservations')
    expect(modalEl('hilos-user-merge-operation-cancel')).toBeNull()
    expect(hilosToasts.toasts.get()).toEqual([])
    world.update(
      mergeProgress({
        state: 'end',
        stage: 'cancelling',
        outcome: 'not_started',
      }),
    )
    await flushPromises()
    expect(modalEl('modal')).toBeNull()
    expect(hilosToasts.toasts.get()).toMatchObject([
      { severity: 'success', message: 'Merge canceled', repeats: 1 },
    ])
    world.update(mergeProgress({ state: 'end', outcome: 'not_started' }))
    await nextTick()
    expect(hilosToasts.toasts.get()).toHaveLength(1)
  })

  it.each([
    'The merge can no longer be canceled',
    'This merge no longer exists',
    'Administrator access is required',
  ])(
    'keeps the request refusal verbatim beside progress: %s',
    async (reason) => {
      hilosToasts.clear()
      const world = setup(true)
      await mountPage(world.context)
      const dialog = await openObservation()
      const voice = dialog.querySelector('[role="alert"]')!
      expect(modalEl('hilos-user-merge-cancel-refusal-idle')).not.toBeNull()
      const button = modalEl('hilos-user-merge-operation-cancel')!
      button.focus()
      button.click()
      world.answerMergeCancel(reason)
      await flushPromises()
      expect(modalEl('modal')).not.toBeNull()
      expect(modalEl('hilos-user-merge-cancel-refusal')?.textContent).toBe(
        reason,
      )
      expect(voice.textContent?.trim()).toBe(reason)
      expect(dialog.querySelector('[role="alert"]')).toBe(voice)
      expect(dialog.textContent).toContain('Preparing merge')
      expect(modalEl('hilos-user-merge-operation-refusal')).toBeNull()
      expect(modalEl('hilos-user-merge-operation-cancel')).toBeNull()
      expect(dialog.contains(document.activeElement)).toBe(true)
      world.update(mergeProgress({ state: 'end', outcome: 'not_started' }))
      await nextTick()
      expect(modalEl('modal')).not.toBeNull()
      expect(hilosToasts.toasts.get()).toEqual([])
    },
  )

  it.each(
    [
      'accepted',
      'refused',
      'cancelling',
      'given',
      'changed',
      'unavailable',
      'hidden',
      'view',
    ].flatMap((transition) =>
      [
        'hilos-user-merge-operation-cancel',
        'hilos-user-merge-close',
        'modal-close',
      ].map((control) => ({ transition, control })),
    ),
  )(
    'keeps keyboard observation after $transition removes Cancel with focus on $control',
    async ({ transition, control }) => {
      const world = setup(true)
      await mountPage(world.context)
      const dialog = await openObservation()
      const cancel = modalEl('hilos-user-merge-operation-cancel')!
      if (transition === 'accepted' || transition === 'refused') {
        cancel.focus()
        cancel.click()
        await nextTick()
        expect(document.activeElement).toBe(cancel)
      }
      const selected = modalEl(control)!
      selected.focus()
      expect(document.activeElement).toBe(selected)
      if (transition === 'accepted') world.answerMergeCancel()
      else if (transition === 'refused')
        world.answerMergeCancel('The merge can no longer be canceled')
      else if (transition === 'cancelling')
        world.update(mergeProgress({ state: 'wait', stage: 'cancelling' }))
      else if (transition === 'given')
        world.update(mergeProgress({ given: true }))
      else if (transition === 'changed')
        world.update(mergeProgress({ operationId: 42 }))
      else if (transition === 'unavailable') world.update(null)
      else if (transition === 'hidden') world.update(hiddenMergeProgress())
      else world.access(false)
      await flushPromises()
      expect(document.querySelector('[role="dialog"]')).toBe(dialog)
      expect(modalEl('hilos-user-merge-operation-cancel')).toBeNull()
      expect(dialog.contains(document.activeElement)).toBe(true)
      if (control !== 'hilos-user-merge-operation-cancel')
        expect(document.activeElement).toBe(selected)
      const close = modalEl('hilos-user-merge-close')!
      if (document.activeElement !== close) {
        document.activeElement!.dispatchEvent(
          new KeyboardEvent('keydown', {
            key: 'Tab',
            shiftKey: true,
            bubbles: true,
            cancelable: true,
          }),
        )
      }
      expect(document.activeElement).toBe(close)
      close.dispatchEvent(
        new KeyboardEvent('keydown', {
          key: 'Tab',
          bubbles: true,
          cancelable: true,
        }),
      )
      expect(document.activeElement).toBe(modalEl('modal-close'))
      document.activeElement!.dispatchEvent(
        new KeyboardEvent('keydown', {
          key: 'Tab',
          shiftKey: true,
          bubbles: true,
          cancelable: true,
        }),
      )
      expect(document.activeElement).toBe(close)
      close.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
      )
      await flushPromises()
      expect(modalEl('modal')).toBeNull()
      expect(modalEl('modal-confirm-discard')).toBeNull()
      expect(document.activeElement).toBe(
        modalEl('hilos-user-merge-view') ?? document.body,
      )
      expect(hilosToasts.toasts.get()).toEqual([])
    },
  )

  it.each([
    'close',
    'person',
    'unmount',
    'access loss',
    'focus',
    'external focus',
  ])('respects %s before the post-render focus recovery', async (boundary) => {
    const world = setup(true)
    const wrapper = await mountPage(world.context)
    const dialog = await openObservation()
    modalEl('hilos-user-merge-operation-cancel')!.focus()
    world.update(mergeProgress({ given: true }))
    await nextTick()
    expect(dialog.contains(document.activeElement)).toBe(false)
    const selected =
      boundary === 'external focus'
        ? document.body.appendChild(document.createElement('button'))
        : modalEl('hilos-user-merge-close')!
    if (boundary === 'external focus') {
      selected.textContent = 'Another action'
      expect(dialog.contains(selected)).toBe(false)
      expect(selected.isConnected).toBe(true)
    }
    if (boundary === 'close') selected.click()
    else if (boundary === 'person') {
      world.scopes.page()!.tables.upsert('userDetail', 1, {
        users: { type: USER_ENTITY_TYPE, id: 2 },
      })
    } else if (boundary === 'unmount') {
      wrapper.unmount()
      mounted.splice(mounted.indexOf(wrapper), 1)
    } else if (boundary === 'access loss') {
      world.scopes.session.data.set('adminViewMode', false)
      world.access(false)
    } else selected.focus()
    const focus = vi.spyOn(dialog, 'focus')
    await flushPromises()
    expect(focus).not.toHaveBeenCalled()
    if (boundary === 'focus' || boundary === 'external focus')
      expect(document.activeElement).toBe(selected)
    else expect(modalEl('modal')).toBeNull()
  })

  it('keeps a business refusal in observation after cancellation was accepted', async () => {
    hilosToasts.clear()
    const world = setup(true)
    await mountPage(world.context)
    await openObservation()
    modalEl('hilos-user-merge-operation-cancel')!.click()
    world.answerMergeCancel()
    await flushPromises()
    world.update(
      mergeProgress({
        state: 'end',
        outcome: 'not_started',
        refusal: {
          code: 'occupied',
          reason: 'The other account is reserved elsewhere.',
        },
      }),
    )
    await nextTick()
    expect(modalEl('modal')).not.toBeNull()
    expect(modalEl('hilos-user-merge-operation-refusal')?.textContent).toBe(
      'The other account is reserved elsewhere.',
    )
    expect(modalEl('hilos-user-merge-cancel-refusal')).toBeNull()
    expect(hilosToasts.toasts.get()).toEqual([])
  })

  it('shows disconnection in the window, allows retry and clears the previous error', async () => {
    hilosToasts.clear()
    const world = setup(true)
    await mountPage(world.context)
    const dialog = await openObservation()
    modalEl('hilos-user-merge-operation-cancel')!.click()
    world.disconnect()
    await flushPromises()
    expect(modalEl('hilos-user-merge-cancel-refusal')?.textContent).toBe(
      'The connection dropped before the action completed. Please try again.',
    )
    expect(dialog.textContent).toContain('Preparing merge')
    expect(
      (modalEl('hilos-user-merge-operation-cancel') as HTMLButtonElement)
        .disabled,
    ).toBe(false)
    expect(hilosToasts.toasts.get()).toEqual([])
    modalEl('hilos-user-merge-operation-cancel')!.click()
    await nextTick()
    expect(modalEl('hilos-user-merge-cancel-refusal')).toBeNull()
    expect(modalEl('hilos-user-merge-cancel-refusal-idle')).not.toBeNull()
    expect(world.sent).toHaveLength(2)
    world.answerMergeCancel()
    await flushPromises()
    world.update(mergeProgress({ state: 'end', outcome: 'not_started' }))
    await flushPromises()
    expect(modalEl('modal')).toBeNull()
    expect(hilosToasts.toasts.get()).toMatchObject([
      { message: 'Merge canceled' },
    ])
  })

  it.each(['hilos-user-merge-close', 'modal-close', 'Escape', 'unmount'])(
    'allows %s while the request is pending and ignores its late success',
    async (close) => {
      hilosToasts.clear()
      const world = setup(true)
      const wrapper = await mountPage(world.context)
      const dialog = await openObservation()
      modalEl('hilos-user-merge-operation-cancel')!.click()
      await nextTick()
      if (close === 'unmount') {
        wrapper.unmount()
        mounted.splice(mounted.indexOf(wrapper), 1)
      } else if (close === 'Escape') {
        dialog.dispatchEvent(
          new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
        )
      } else modalEl(close)!.click()
      await flushPromises()
      expect(modalEl('modal')).toBeNull()
      expect(modalEl('modal-confirm-discard')).toBeNull()
      world.answerMergeCancel()
      await flushPromises()
      world.update(mergeProgress({ state: 'end', outcome: 'not_started' }))
      await flushPromises()
      expect(modalEl('modal')).toBeNull()
      expect(world.sent).toHaveLength(1)
      expect(hilosToasts.toasts.get()).toEqual([])
    },
  )

  it.each([
    { close: 'hilos-user-merge-close', early: false, reply: 'fail' },
    { close: 'Escape', early: false, reply: 'timeout' },
    { close: 'hilos-user-merge-close', early: false, reply: 'disconnected' },
    { close: 'Escape', early: true, reply: 'fail' },
    { close: 'hilos-user-merge-close', early: true, reply: 'success' },
  ])(
    'isolates a reopened request after $close from the old $reply (old first: $early)',
    async ({ close, early, reply }) => {
      const world = setup(true)
      await mountPage(world.context)
      const firstDialog = await openObservation()
      vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
      modalEl('hilos-user-merge-operation-cancel')!.click()
      const firstId = world.sent.at(-1)!.requestId!
      if (close === 'Escape') {
        firstDialog.dispatchEvent(
          new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
        )
      } else modalEl(close)!.click()
      await flushPromises()
      expect(modalEl('modal')).toBeNull()
      expect(world.sent).toHaveLength(1)
      const dialog = await openObservation()
      modalEl('hilos-user-merge-operation-cancel')!.click()
      const secondId = world.sent.at(-1)!.requestId!
      expect(secondId).not.toBe(firstId)
      expect(world.sent).toHaveLength(2)
      await nextTick()
      expect(
        modalEl('hilos-user-merge-operation-cancel')?.getAttribute('aria-busy'),
      ).toBe('true')
      if (early) {
        world.answerMergeCancel(
          reply === 'fail' ? 'Old request refused.' : undefined,
          firstId,
        )
        await flushPromises()
        expect(modalEl('hilos-user-merge-cancel-refusal')).toBeNull()
        expect(
          modalEl('hilos-user-merge-operation-cancel')?.getAttribute(
            'aria-busy',
          ),
        ).toBe('true')
      }
      const reason = 'The merge can no longer be canceled'
      world.answerMergeCancel(reason, secondId)
      await flushPromises()
      expect(modalEl('hilos-user-merge-cancel-refusal')?.textContent).toBe(
        reason,
      )
      expect(dialog.querySelector('[role="alert"]')?.textContent?.trim()).toBe(
        reason,
      )
      if (!early) {
        if (reply === 'timeout') await vi.runOnlyPendingTimersAsync()
        else if (reply === 'disconnected') world.disconnect()
        else world.answerMergeCancel('Old request refused.', firstId)
        await flushPromises()
      }
      expect(modalEl('hilos-user-merge-cancel-refusal')?.textContent).toBe(
        reason,
      )
      expect(dialog.querySelector('[role="alert"]')?.textContent?.trim()).toBe(
        reason,
      )
      expect(dialog.textContent).not.toContain('Old request refused.')
      expect(modalEl('hilos-user-merge-operation-cancel')).toBeNull()
      // The closed observation's failure still reaches the person (HIL-2657).
      const late = {
        fail: 'Old request refused.',
        timeout: 'The action timed out. Please try again.',
        disconnected:
          'The connection dropped before the action completed. Please try again.',
        success: null,
      }[reply]
      expect(
        hilosToasts.toasts
          .get()
          .map(({ message, severity }) => ({ message, severity })),
      ).toEqual(late === null ? [] : [{ message: late, severity: 'error' }])
      expect(vi.getTimerCount()).toBe(0)
    },
  )

  it('forgets a known refusal on close and tracks the next observation', async () => {
    const world = setup(true)
    await mountPage(world.context)
    await openObservation()
    modalEl('hilos-user-merge-operation-cancel')!.click()
    world.answerMergeCancel('Old request refused.')
    await flushPromises()
    expect(modalEl('hilos-user-merge-cancel-refusal')?.textContent).toBe(
      'Old request refused.',
    )
    modalEl('hilos-user-merge-close')!.click()
    await flushPromises()
    const dialog = await openObservation()
    expect(modalEl('hilos-user-merge-cancel-refusal')).toBeNull()
    expect(dialog.querySelector('[role="alert"]')?.textContent?.trim()).toBe('')
    modalEl('hilos-user-merge-operation-cancel')!.click()
    world.answerMergeCancel('This merge no longer exists')
    await flushPromises()
    expect(modalEl('hilos-user-merge-cancel-refusal')?.textContent).toBe(
      'This merge no longer exists',
    )
    expect(world.sent).toHaveLength(2)
    expect(hilosToasts.toasts.get()).toEqual([])
  })

  it.each(['fail', 'disconnected'])(
    'keeps a new observation isolated from a late %s after the live cancellation end',
    async (reply) => {
      const world = setup(true)
      await mountPage(world.context)
      await openObservation()
      modalEl('hilos-user-merge-operation-cancel')!.click()
      const firstId = world.sent.at(-1)!.requestId!
      world.update(mergeProgress({ state: 'end', outcome: 'not_started' }))
      await flushPromises()
      expect(modalEl('modal')).toBeNull()
      expect(hilosToasts.toasts.get()).toMatchObject([
        { message: 'Merge canceled', repeats: 1 },
      ])
      world.update(mergeProgress({ operationId: 42 }))
      await nextTick()
      const dialog = await openObservation()
      modalEl('hilos-user-merge-operation-cancel')!.click()
      world.answerMergeCancel('This merge no longer exists')
      await flushPromises()
      expect(modalEl('hilos-user-merge-cancel-refusal')?.textContent).toBe(
        'This merge no longer exists',
      )
      if (reply === 'fail')
        world.answerMergeCancel('Old request refused.', firstId)
      else world.disconnect()
      await flushPromises()
      expect(modalEl('hilos-user-merge-cancel-refusal')?.textContent).toBe(
        'This merge no longer exists',
      )
      expect(dialog.textContent).not.toContain('Old request refused.')
      // The closed observation's failure still reaches the person (HIL-2657).
      expect(hilosToasts.toasts.get()).toMatchObject([
        { message: 'Merge canceled', repeats: 1 },
        {
          message:
            reply === 'fail'
              ? 'Old request refused.'
              : 'The connection dropped before the action completed. Please try again.',
          severity: 'error',
        },
      ])
    },
  )

  it.each(['changed', 'unavailable', 'hidden id', 'view', 'none', 'unmount'])(
    'detaches the old request on %s and releases observation subscriptions',
    async (boundary) => {
      const world = setup(true)
      const listenersBefore = world.listenerCount('projectSignal')
      let wrapper = await mountPage(world.context)
      await openObservation()
      modalEl('hilos-user-merge-operation-cancel')!.click()
      const firstId = world.sent.at(-1)!.requestId!
      if (boundary === 'changed')
        world.update(mergeProgress({ operationId: 42 }))
      else if (boundary === 'unavailable') world.update(null)
      else if (boundary === 'hidden id')
        world.update(mergeProgress({ operationId: null }))
      else if (boundary === 'view') world.access(false)
      else if (boundary === 'none') {
        world.scopes.session.data.set('adminViewMode', false)
        world.access(false)
      } else {
        wrapper.unmount()
        mounted.splice(mounted.indexOf(wrapper), 1)
        expect(world.listenerCount('projectSignal')).toBe(listenersBefore)
      }
      await flushPromises()
      expect(modalEl('hilos-user-merge-operation-cancel')).toBeNull()
      world.answerMergeCancel('Old request refused.', firstId)
      await flushPromises()
      expect(modalEl('hilos-user-merge-cancel-refusal')).toBeNull()
      expect(
        document
          .querySelector('[role="dialog"] [role="alert"]')
          ?.textContent?.trim() ?? '',
      ).toBe('')
      if (boundary === 'changed') modalEl('hilos-user-merge-close')!.click()
      world.access(true)
      world.scopes.session.data.set('adminViewMode', true)
      world.update(
        mergeProgress({ operationId: boundary === 'changed' ? 42 : 41 }),
      )
      await flushPromises()
      if (boundary === 'unmount') wrapper = await mountPage(world.context)
      const dialog = await openObservation()
      expect(modalEl('hilos-user-merge-cancel-refusal')).toBeNull()
      modalEl('hilos-user-merge-operation-cancel')!.click()
      const secondId = world.sent.at(-1)!.requestId!
      expect(world.sent).toHaveLength(2)
      await nextTick()
      expect(modalEl('hilos-user-merge-cancel-refusal')).toBeNull()
      expect(dialog.querySelector('[role="alert"]')?.textContent?.trim()).toBe(
        '',
      )
      expect(
        modalEl('hilos-user-merge-operation-cancel')?.getAttribute('aria-busy'),
      ).toBe('true')
      world.answerMergeCancel('This merge no longer exists', secondId)
      await flushPromises()
      expect(modalEl('hilos-user-merge-cancel-refusal')?.textContent).toBe(
        'This merge no longer exists',
      )
      // The detached observation's refusal still reaches the person (HIL-2657).
      expect(
        hilosToasts.toasts
          .get()
          .map(({ message, severity }) => ({ message, severity })),
      ).toEqual([{ message: 'Old request refused.', severity: 'error' }])
      wrapper.unmount()
      mounted.splice(mounted.indexOf(wrapper), 1)
      expect(world.listenerCount('projectSignal')).toBe(listenersBefore)
    },
  )

  it('opens the first snapshot without launch UI, proof, actions or a candidate viewport', async () => {
    const world = setup()
    await mountPage(world.context)
    expect(modalEl('modal')).toBeNull()
    expect(modalEl('hilos-user-merge-zone')).toBeNull()
    expect(modalEl('hilos-user-merge-view')?.textContent?.trim()).toBe(
      'View merge',
    )
    const dialog = await openObservation()
    expect(dialog.getAttribute('aria-modal')).toBe('true')
    expect(dialog.getAttribute('aria-label')).toBe('Account merge')
    expect(document.activeElement).toBe(dialog)
    expect(dialog.textContent).toContain('Preparing merge')
    expect(dialog.textContent).toContain('Transfer account data · #2')
    expect(dialog.textContent).toContain('Close source sessions · #2')
    expect(modalEl('hilos-user-merge-step-up')).toBeNull()
    expect(modalEl('hilos-table-search')).toBeNull()
    expect(modalEl('hilos-user-merge-next')).toBeNull()
    expect(modalEl('hilos-user-merge-confirm')).toBeNull()
    expect(modalEl('hilos-user-merge-operation-cancel')).toBeNull()
    expect(modalEl('hilos-user-merge-close')?.textContent?.trim()).toBe('Close')
    dialog.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }),
    )
    await flushPromises()
    expect(modalEl('modal')).not.toBeNull()
    expect(world.sent).toEqual([])
    expect(world.candidateViewports).toEqual([])
  })

  it('keeps permanent regions and focus through waits, refusal and completion without toasts', async () => {
    const world = setup()
    await mountPage(world.context)
    const dialog = await openObservation()
    const status = dialog.querySelector('[role="status"]')!
    const refusal = dialog.querySelector('[role="alert"]')!
    expect(status.getAttribute('aria-live')).toBe('polite')
    expect(refusal.getAttribute('aria-live')).toBe('assertive')
    expect(refusal.textContent?.trim()).toBe('')
    const toastsBefore = [...hilosToasts.toasts.get()]
    modalEl('hilos-user-merge-close')!.focus()
    world.update(mergeProgress({ state: 'wait', stage: 'go' }))
    await nextTick()
    expect(status.textContent?.trim()).toBe('Merge in progress')
    world.update(
      mergeProgress({
        state: 'refusal',
        refusal: {
          code: 'occupied',
          reason: 'The other account is reserved elsewhere.',
        },
      }),
    )
    await nextTick()
    expect(refusal.textContent?.trim()).toBe(
      'The other account is reserved elsewhere.',
    )
    world.update(
      mergeProgress({
        state: 'end',
        outcome: 'completed',
        parts: [],
        waits: [],
      }),
    )
    await nextTick()
    expect(status.textContent?.trim()).toBe('Merge completed')
    expect(refusal.textContent?.trim()).toBe('')
    expect(dialog.querySelector('[role="status"]')).toBe(status)
    expect(dialog.querySelector('[role="alert"]')).toBe(refusal)
    expect(document.activeElement).toBe(modalEl('hilos-user-merge-close'))
    expect(dialog.textContent).not.toContain('Unfinished parts')
    expect(dialog.textContent).not.toContain('Waiting for participants')
    expect(hilosToasts.toasts.get()).toEqual(toastsBefore)
    expect(world.sent).toEqual([])
  })

  it('shows the whole verbatim reason in real details and clears them on replacement or removal', async () => {
    const world = setup()
    await mountPage(world.context)
    const dialog = await openObservation()
    const reason =
      'A participant refused <transfer> & kept its reservation. '.repeat(40)
    world.update(
      mergeProgress({
        state: 'end',
        outcome: 'not_started',
        refusal: { code: 'occupied', reason },
      }),
    )
    await nextTick()
    expect(dialog.querySelector('[role="status"]')?.textContent?.trim()).toBe(
      'Merge not started',
    )
    expect(modalEl('hilos-user-merge-operation-refusal')?.textContent).toBe(
      reason,
    )
    expect(dialog.querySelector('transfer')).toBeNull()
    expect(dialog.textContent).not.toContain('Unfinished parts')
    modalEl('hilos-user-merge-operation-refusal-details')!.click()
    await flushPromises()
    expect(
      modalEl('hilos-user-merge-operation-refusal-full')?.textContent,
    ).toBe(reason)
    expect(document.body.textContent).toContain("Couldn't merge the accounts")
    world.update(
      mergeProgress({
        state: 'refusal',
        refusal: { code: 'occupied', reason: 'A different refusal.' },
      }),
    )
    await flushPromises()
    expect(modalEl('hilos-user-merge-operation-refusal-full')).toBeNull()
    expect(modalEl('hilos-user-merge-operation-refusal')?.textContent).toBe(
      'A different refusal.',
    )
    modalEl('hilos-user-merge-operation-refusal-details')!.click()
    await flushPromises()
    world.update(mergeProgress())
    await flushPromises()
    expect(modalEl('hilos-user-merge-operation-refusal-full')).toBeNull()
    expect(modalEl('hilos-user-merge-operation-refusal')).toBeNull()
    expect(modalEl('hilos-user-merge-operation-refusal-idle')).not.toBeNull()
  })

  it.each(['hilos-user-merge-close', 'modal-close', 'Escape'])(
    'closes by %s and reopens from fresh data without cancellation or discard',
    async (close) => {
      const world = setup(true)
      const wrapper = await mountPage(world.context)
      await openObservation()
      if (close === 'Escape') {
        document
          .querySelector('[role="dialog"]')!
          .dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
          )
      } else modalEl(close)!.click()
      await flushPromises()
      expect(modalEl('modal-confirm-discard')).toBeNull()
      expect(modalEl('modal')).toBeNull()
      expect(document.activeElement).toBe(modalEl('hilos-user-merge-view'))
      world.update(mergeProgress({ state: 'wait' }))
      await nextTick()
      expect(modalEl('modal')).toBeNull()
      expect((await openObservation()).textContent).toContain(
        'Merge in progress',
      )
      wrapper.unmount()
      await mountPage(world.context)
      expect(modalEl('modal')).toBeNull()
      expect(modalEl('hilos-user-merge-view')).not.toBeNull()
      expect(world.sent).toEqual([])
      expect(world.candidateViewports).toEqual([])
    },
  )

  it('survives the merged tombstone while ordinary content remains and mutation windows disappear', async () => {
    const world = setup(true)
    await mountPage(world.context)
    expect(
      (modalEl('hilos-user-merge-open') as HTMLButtonElement).disabled,
    ).toBe(true)
    const dialog = await openObservation()
    world.update(
      mergeProgress({ state: 'end', outcome: 'completed' }),
      1,
      standing({ shown: 'merged', mergedInto: 9, mergedIntoName: 'Survivor' }),
    )
    await nextTick()
    expect(modalEl('hilos-user-merged')).not.toBeNull()
    expect(modalEl('hilos-user-sessions')).not.toBeNull()
    expect(modalEl('hilos-user-merge-zone')).toBeNull()
    expect(modalEl('hilos-user-edit')).toBeNull()
    expect(document.querySelector('[role="dialog"]')).toBe(dialog)
    expect(dialog.textContent).toContain('Merge completed')
    expect(world.sent).toEqual([])
  })

  it('reads only the recorded pair and choices through live account changes and a privacy downgrade', async () => {
    const world = setup(true)
    await mountPage(world.context)
    const dialog = await openObservation()
    expect(
      Array.from(dialog.querySelectorAll('dd'), (account) =>
        account.textContent?.trim(),
      ),
    ).toEqual(['#1', '#2'])
    expect(dialog.textContent).toContain('The other account password')
    expect(dialog.textContent).toContain(
      'Transfer the other account’s protection',
    )
    world.renameElsewhere('A changed current name')
    world.scopes.page()!.tables.upsert('userDetail', 1, {
      users: { type: USER_ENTITY_TYPE, id: 1 },
      secondFactors: { hasSecondFactor: true },
    })
    await nextTick()
    expect(dialog.textContent).not.toContain('A changed current name')
    expect(dialog.textContent).toContain(
      'Transfer the other account’s protection',
    )
    world.access(false)
    await nextTick()
    expect(modalEl('hilos-user-merge')?.textContent).not.toContain('#2')
    expect(modalEl('hilos-user-merge-part')).toBeNull()
    expect(modalEl('hilos-user-merge-wait')).toBeNull()
    expect(dialog.textContent).toContain('Merge progress is unavailable.')
    expect(dialog.textContent).not.toContain('#2')
    expect(dialog.textContent).not.toContain('password')
    world.update(hiddenMergeProgress())
    await nextTick()
    expect(dialog.textContent).toContain('Merge finished')
    expect(dialog.textContent).not.toContain('Merge completed')
    expect(
      dialog.querySelectorAll('[data-id="hilos-hidden"]').length,
    ).toBeGreaterThanOrEqual(2)
    expect(dialog.textContent).not.toContain('#2')
    expect(dialog.textContent).not.toContain('Neither password')
    expect(dialog.textContent).not.toContain('No.')
    world.access(true)
    await nextTick()
    expect(modalEl('hilos-user-merge-status')).toBeNull()
    expect(dialog.textContent).toContain('Merge progress is unavailable.')
    world.update(mergeProgress())
    await nextTick()
    expect(dialog.textContent).toContain('Transfer account data · #2')
    expect(dialog.textContent).toContain('The other account password')
    world.update(
      mergeProgress({
        choice: {
          passwordFate: null,
          secondFactorFate: 'survivor',
          expectedSurvivorHasSecondFactor: true,
          expectedLoserHasSecondFactor: true,
        },
      }),
    )
    await nextTick()
    expect(dialog.textContent).toContain('Keep only the survivor’s protection')
    expect(dialog.textContent).not.toContain('Neither password')
  })

  it.each([
    ['session first', false],
    ['page first', false],
    ['session first', true],
    ['page first', true],
  ] as const)(
    'keeps the card status-only and clears open refusal details with %s and observation %s',
    async (order, observe) => {
      const reason =
        'The source account is reserved by another private operation.'
      const privateProgress = mergeProgress({
        state: 'refusal',
        refusal: { code: 'occupied', reason },
      })
      const world = setup(true, privateProgress)
      await mountPage(world.context)
      const dialog = observe ? await openObservation() : null
      const strip = modalEl('hilos-user-merge')!
      const live = modalEl('hilos-user-merge-status-live')!
      const refusalId = 'hilos-user-merge-operation-refusal'
      expect(strip.textContent).not.toContain('Transfer account data')
      expect(strip.textContent).not.toContain('Close source sessions')
      expect(strip.textContent).not.toContain(reason)
      expect(live.textContent?.trim()).toBe('Merge refused')
      if (dialog !== null) {
        expect(dialog.textContent).toContain('Transfer account data · #2')
        expect(dialog.textContent).toContain('Close source sessions · #2')
        modalEl(`${refusalId}-details`)!.click()
        await flushPromises()
        expect(modalEl(`${refusalId}-full`)?.textContent).toBe(reason)
      }
      if (order === 'page first') {
        world.update(hiddenMergeProgress())
        await flushPromises()
      }
      world.access(false)
      await flushPromises()
      expect(strip.textContent).not.toContain('#2')
      expect(document.body.textContent).not.toContain(reason)
      expect(modalEl('hilos-user-merge-operation-refusal-details')).toBeNull()
      expect(modalEl('hilos-user-merge-operation-refusal-full')).toBeNull()
      expect(document.querySelectorAll('[role="dialog"]')).toHaveLength(
        observe ? 1 : 0,
      )
      if (order === 'session first') {
        expect(modalEl('hilos-user-merge-status')).toBeNull()
        expect(dialog?.textContent ?? '').not.toContain('#2')
        world.update(hiddenMergeProgress())
        await flushPromises()
      }
      expect(modalEl('hilos-user-merge-status')?.textContent?.trim()).toBe(
        'Merge finished',
      )
      expect(live.textContent?.trim()).toBe('Merge finished')
      if (dialog !== null) {
        expect(modalEl('hilos-user-merge-part')?.textContent?.trim()).toBe(
          'Transfer account data',
        )
        expect(modalEl('hilos-user-merge-wait')?.textContent?.trim()).toBe(
          'Close source sessions',
        )
      }
      world.access(true)
      await flushPromises()
      expect(modalEl('hilos-user-merge-status')).toBeNull()
      expect(live.textContent?.trim()).toBe('')
      expect(document.body.textContent).not.toContain(reason)
      world.update(privateProgress)
      await flushPromises()
      expect(live.textContent?.trim()).toBe('Merge refused')
      expect(strip.textContent).not.toContain(reason)
      if (dialog !== null) {
        expect(dialog.textContent).toContain(reason)
        expect(dialog.textContent).toContain('Transfer account data · #2')
      }
      expect(modalEl(`${refusalId}-full`)).toBeNull()
      world.scopes.session.data.set('adminViewMode', false)
      world.access(false)
      await flushPromises()
      expect(modalEl('hilos-user-merge-status')).toBeNull()
      expect(document.body.textContent).not.toContain(reason)
      expect(document.querySelector('[role="dialog"]')).toBeNull()
      world.update(privateProgress)
      world.access(true)
      await flushPromises()
      expect(modalEl('hilos-user-merge-status')).toBeNull()
      world.update(privateProgress)
      await flushPromises()
      expect(live.textContent?.trim()).toBe('Merge refused')
      expect(document.body.textContent).not.toContain(reason)
    },
  )

  it('never falls back to a previous candidate snapshot or draft choices', async () => {
    const world = setup(true, null, 'skip')
    await mountPage(world.context)
    modalEl('hilos-user-merge-open')!.click()
    await flushPromises()
    modalEl('hilos-user-merge-row-2')!.click()
    await nextTick()
    modalEl('hilos-user-merge-next')!.click()
    await nextTick()
    expect(modalEl('hilos-user-merge-summary')?.textContent).toContain('Bob')
    modalEl('hilos-user-merge-cancel')!.click()
    await nextTick()
    modalEl('modal-confirm-discard')!.click()
    await flushPromises()
    world.update(
      mergeProgress({ survivorUserId: 7, loserUserId: 8, choice: null }),
    )
    await nextTick()
    const actionsBefore = [...world.sent]
    const viewportsBefore = [...world.candidateViewports]
    const dialog = await openObservation()
    expect(
      Array.from(dialog.querySelectorAll('dd'), (account) =>
        account.textContent?.trim(),
      ),
    ).toEqual(['#7', '#8'])
    expect(dialog.textContent).not.toContain('Bob')
    expect(dialog.textContent).not.toContain('Alice')
    expect(dialog.textContent).not.toContain('Neither password')
    expect(dialog.textContent).not.toContain('No.')
    expect(world.sent).toEqual(actionsBefore)
    expect(world.candidateViewports).toEqual(viewportsBefore)
  })

  it('does not open an active operation or unknown availability as a new draft', async () => {
    const world = setup(true)
    await mountPage(world.context)
    const open = modalEl('hilos-user-merge-open') as HTMLButtonElement
    expect(open.disabled).toBe(true)
    open.click()
    await flushPromises()
    expect(modalEl('modal')).toBeNull()
    world.update(mergeProgress({ state: 'end', outcome: 'not_started' }))
    await nextTick()
    expect(open.disabled).toBe(false)
    for (const availability of [
      null,
      HIDDEN_VALUE,
      { reserved: true, available: false },
    ]) {
      world.scopes
        .page()!
        .data.set(HILOS_USER_MERGE_AVAILABILITY_SECTION, availability)
      await nextTick()
      expect(open.disabled).toBe(true)
      open.click()
      await flushPromises()
      expect(modalEl('modal')).toBeNull()
    }
    expect(world.sent).toEqual([])
    expect(world.candidateViewports).toEqual([])
  })

  it.each(['initial', 'live'])(
    'opens a separate draft after an explicit terminal refusal from %s data',
    async (delivery) => {
      const availability = { reserved: false, available: true }
      const terminal = mergeProgress({
        state: 'refusal',
        stage: 'cancelling',
        outcome: 'not_started',
        refusal: { code: 'occupied', reason: 'Preparation was refused.' },
        parts: [],
        waits: [],
      })
      const world = setup(
        true,
        delivery === 'initial' ? terminal : mergeProgress(),
        'skip',
        delivery === 'initial'
          ? availability
          : { reserved: true, available: false },
      )
      await mountPage(world.context)
      expect(modalEl('modal')).toBeNull()
      const dialog = await openObservation()
      if (delivery === 'live') {
        world.update(terminal, 1, standing(), availability)
        await nextTick()
        expect(document.querySelector('[role="dialog"]')).toBe(dialog)
      }
      expect(dialog.querySelector('[role="status"]')?.textContent?.trim()).toBe(
        'Merge not started',
      )
      expect(world.sent).toEqual([])
      expect(world.candidateViewports).toEqual([])
      modalEl('hilos-user-merge-close')!.click()
      await flushPromises()
      const open = modalEl('hilos-user-merge-open') as HTMLButtonElement
      expect(open.disabled).toBe(false)
      open.click()
      await flushPromises()
      expect(modalEl('hilos-user-merge-row-2')).not.toBeNull()
      expect(modalEl('hilos-user-merge-next')).not.toBeNull()
      expect(modalEl('hilos-user-merge-close')).toBeNull()
      expect(world.sent.map((request) => request.action)).toEqual([
        'hilos_step_up_start',
      ])
      expect(world.candidateViewports).toHaveLength(1)
      modalEl('hilos-user-merge-cancel')!.click()
      await flushPromises()
      expect(modalEl('modal')).toBeNull()
      expect((await openObservation()).textContent).toContain(
        'Merge not started',
      )
      expect(world.sent.map((request) => request.action)).toEqual([
        'hilos_step_up_start',
      ])
    },
  )

  it.each([
    { delivery: 'initial', outcome: null },
    { delivery: 'live', outcome: null },
    { delivery: 'initial', outcome: HIDDEN_VALUE },
    { delivery: 'live', outcome: HIDDEN_VALUE },
  ])(
    'blocks a refusal with an unreadable or unfinished outcome despite free availability: %j',
    async ({ delivery, outcome }) => {
      const availability = { reserved: false, available: true }
      const snapshot = {
        ...mergeProgress({ state: 'refusal', stage: 'cancelling' }),
        outcome,
      }
      const world = setup(
        true,
        delivery === 'initial' ? snapshot : null,
        'skip',
        availability,
      )
      await mountPage(world.context)
      if (delivery === 'live') {
        world.update(snapshot, 1, standing(), availability)
      }
      const open = modalEl('hilos-user-merge-open') as HTMLButtonElement
      open.dispatchEvent(new MouseEvent('click', { bubbles: true }))
      await flushPromises()
      expect(open.disabled).toBe(true)
      expect(modalEl('modal')).toBeNull()
      expect(world.sent).toEqual([])
      expect(world.candidateViewports).toEqual([])
    },
  )

  it('binds one operation, waits through null, ignores other people and releases on navigation, removal and unmount', async () => {
    const world = setup()
    const wrapper = await mountPage(world.context)
    const dialog = await openObservation()
    world.update(
      mergeProgress({ operationId: 42, state: 'end', outcome: 'completed' }),
      2,
    )
    await nextTick()
    expect(dialog.textContent).toContain('Preparing merge')
    world.update(null)
    await nextTick()
    expect(dialog.textContent).toContain('Merge progress is unavailable.')
    world.update(mergeProgress({ state: 'wait' }))
    await nextTick()
    expect(dialog.textContent).toContain('Merge in progress')
    world.update(mergeProgress({ operationId: 42 }))
    await nextTick()
    expect(dialog.textContent).toContain(
      'The merge operation has changed. Close this window and open it again.',
    )
    expect(dialog.textContent).not.toContain('Transfer account data')
    modalEl('hilos-user-merge-close')!.click()
    await flushPromises()
    await openObservation()
    world.removeRow()
    await flushPromises()
    expect(modalEl('modal')).toBeNull()
    expect(modalEl('hilos-user-merge-view')).toBeNull()
    world.scopes.page()!.tables.upsert('userDetail', 1, {
      users: { type: USER_ENTITY_TYPE, id: 1 },
    })
    await nextTick()
    expect(modalEl('modal')).toBeNull()
    await openObservation()
    world.scopes.openPage(HilosPages.USERS)
    await flushPromises()
    expect(modalEl('modal')).toBeNull()
    wrapper.unmount()
    world.update(mergeProgress())
    await nextTick()
    expect(modalEl('modal')).toBeNull()
    expect(world.sent).toEqual([])
  })

  it('closes on loss of admin-section access and keeps a terminal result separate from a new merge draft', async () => {
    const world = setup(
      true,
      mergeProgress({ state: 'end', outcome: 'not_started' }),
    )
    await mountPage(world.context)
    expect(
      (modalEl('hilos-user-merge-open') as HTMLButtonElement).disabled,
    ).toBe(false)
    await openObservation()
    world.scopes.session.data.set('adminViewMode', false)
    world.access(false)
    await flushPromises()
    expect(modalEl('modal')).toBeNull()
    world.access(true)
    world.update(mergeProgress({ state: 'end', outcome: 'not_started' }))
    await nextTick()
    modalEl('hilos-user-merge-open')!.click()
    await flushPromises()
    expect(modalEl('hilos-user-merge-step-up')).not.toBeNull()
    expect(modalEl('hilos-user-merge-close')).toBeNull()
    expect(world.sent.map((request) => request.action)).toEqual([
      'hilos_step_up_start',
    ])
  })
})
