// The Sessions tab of a person's card (HIL-1662), mounted whole: the shared
// head, the profile's session row and the two windows over the real scopes,
// action lifecycle and confirmation step. The fixture plays the server: it
// answers the confirmation step by `stepUp`, holds an ending until a test answers
// it, and changes the list only when a test says the server did. The real
// server's answer to an ending and its update of the list reach the tab in
// either order, the answer usually first, so the tests play both.
import { flushPromises, mount } from '@vue/test-utils'
import { markRaw, nextTick } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  ActionLifecycle,
  bindAdminAccess,
  bindSessionScope,
  computedSignal,
  createAppPageRouter,
  createSignal,
  entityCollection,
  HIDDEN_VALUE,
  HILOS_STEP_UP_CONFIRM_ACTION,
  HILOS_STEP_UP_START_ACTION,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  hilosToasts,
  HilosPages,
  ingest,
  pageIdentity,
  resolvePageTitle,
  ScopeManager,
  USER_ENTITY_TYPE,
  userFromFields,
  type Hideable,
  type HilosConnection,
  type HilosRouter,
  type HilosStepUpOpening,
  type PageRouteMatch,
  type ProjectSignal,
  type RtStalenessStatus,
} from '@hilos/core/base'
import {
  HILOS_USER_MERGE_SECTION,
  HILOS_USER_STANDING_SECTION,
  SIGNAL_ACCOUNT_STANDING_STATE,
  type HilosAccountMergeProgress,
  type HilosUsersContext,
} from '@hilos/core/admin/users'

import { HilosUserSessionsPage } from './index.js'
import { hilosRouterKey } from '../../hilosRouterKey.js'
import { turnThePage } from '../../../../test-support/pageTurnFixtures.js'

/** What the server says when an operation's confirmation ran out under a window. */
const EXPIRED =
  'Your confirmation has expired. Close this window and start again.'

/** The moment the fixture's sessions were created. */
const CREATED_AT = 1789812000000

/** How the fixture answers the confirmation step. */
type StepUpAnswer = 'skip' | 'ask' | 'refused'

/** One session of the person as the list delivers it. */
interface SessionFixture {
  readonly id: number
  readonly lastSeenAt: number
  readonly deviceName?: Hideable<string>
  readonly tabs?: readonly string[]
  /** The administrator acting in it, and whether their person row came along. */
  readonly impersonator?: { readonly id: number; readonly delivered: boolean }
  /** The person acted as in an outgoing session, and whether their row came along. */
  readonly actingAs?: { readonly id: number; readonly delivered: boolean }
}

const mounted: ReturnType<typeof mount>[] = []
const releases: (() => void)[] = []

afterEach(() => {
  for (const wrapper of mounted.splice(0)) {
    wrapper.unmount()
  }
  for (const release of releases.splice(0)) {
    release()
  }
  hilosToasts.clear()
  document.body.innerHTML = ''
  document.body.classList.remove('modal-open')
})

/**
 * Navigation over the production page identity, on the Sessions tab.
 *
 * @param scopes The page scopes the shell reads.
 */
function router(scopes: ScopeManager): HilosRouter {
  const identity = pageIdentity(scopes)
  const routes = createAppPageRouter({})

  return {
    currentRoute: createSignal<PageRouteMatch>({
      page: HilosPages.USER_SESSIONS,
      params: { userId: '1' },
      admin: true,
    }),
    currentPath: createSignal('/hilos/user/1/sessions'),
    currentTitle: computedSignal(() =>
      resolvePageTitle(
        HilosPages.USER_SESSIONS,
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

/**
 * The card of person #1 (Alice) on its Sessions tab, as its page answered, and
 * the server the tab talks to.
 *
 * @param options How the step answers, who is signed in, and the person's standing.
 */
function sessionsWorld(
  options: {
    stepUp?: StepUpAnswer
    stepMethod?: 'password' | 'email_code' | 'passkey'
    holdStep?:
      typeof HILOS_STEP_UP_START_ACTION | typeof HILOS_STEP_UP_CONFIRM_ACTION
    scopes?: ScopeManager
    currentUserId?: number
    standing?: Record<string, unknown>
    accountMerge?: HilosAccountMergeProgress
    answered?: boolean
  } = {},
) {
  const scopes =
    options.scopes ??
    signIn({ id: options.currentUserId ?? 99, admin: true }, false)
  const page = scopes.openPage(HilosPages.USER_SESSIONS)
  page.data.set('pageLabel', 'Sessions')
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
    { page: HilosPages.USER_SESSIONS, label: 'Sessions' },
  ])
  page.entities.upsert(
    { type: 'user', id: 99 },
    { id: 99, name: 'Admin', lastActivity: null },
  )
  if (options.answered !== false) {
    page.data.set('userSessionsEnabled', true)
    page.data.set(HILOS_USER_STANDING_SECTION, options.standing ?? standing())
    page.data.set(HILOS_USER_MERGE_SECTION, options.accountMerge ?? null)
    page.entities.upsert(
      { type: 'user', id: 1 },
      { id: 1, name: 'Alice', lastActivity: null },
    )
    page.tables.upsert('userDetail', 1, {
      users: { type: 'user', id: 1 },
      connections: { presence: 'online', onlineSessionCount: 1 },
    })
  }

  const listeners = new Map<string, Set<(payload: unknown) => void>>()
  const emit = (event: string, payload: unknown): void => {
    for (const listener of listeners.get(event) ?? []) {
      listener(payload)
    }
  }
  const sent: Array<{
    action: string
    data: Record<string, unknown>
    requestId?: string
  }> = []
  // The server's word on the step, on the next microtask as a socket would.
  const answerStepUp = (
    action: string,
    requestId?: string,
    reply?: HilosStepUpOpening,
  ): void => {
    const stepUp = options.stepUp ?? 'skip'
    if (action === HILOS_STEP_UP_START_ACTION && stepUp === 'refused') {
      emit('actionError', {
        kind: 'actionError',
        action,
        requestId,
        reason:
          'Add a password, an email or a phone to your account to do this',
      })

      return
    }
    emit('actionSuccess', {
      kind: 'actionSuccess',
      action,
      requestId,
      reply:
        action === HILOS_STEP_UP_START_ACTION
          ? (reply ?? {
              required: stepUp === 'ask',
              purpose: 'end sessions',
              method: options.stepMethod ?? 'password',
              ...(options.stepMethod === 'email_code'
                ? {
                    destination: 'admin@example.test',
                    send: {
                      sent: true,
                      resendAt: 0,
                      expiresAt: null,
                    },
                  }
                : {}),
              ...(options.stepMethod === 'passkey'
                ? {
                    publicKeyOptions: { challenge: 'AA' },
                    signedChallenge: 'signed',
                  }
                : {}),
            })
          : undefined,
    })
  }
  const connection: {
    state: string
    rtStaleness: RtStalenessStatus
    sendAction(
      action: string,
      data: Record<string, unknown>,
      requestId?: string,
    ): boolean
    on(event: string, listener: (payload: never) => void): () => void
  } = {
    state: 'connected',
    rtStaleness: { stale: false, since: undefined },
    sendAction(
      action: string,
      data: Record<string, unknown>,
      requestId?: string,
    ): boolean {
      sent.push({ action, data, requestId })
      if (action.startsWith('hilos_step_up_') && action !== options.holdStep) {
        queueMicrotask(() => answerStepUp(action, requestId))
      }

      return true
    },
    on(event: string, listener: (payload: never) => void): () => void {
      const heard = listener as (payload: unknown) => void
      const set = listeners.get(event) ?? new Set()
      set.add(heard)
      listeners.set(event, set)

      return () => set.delete(heard)
    },
  }
  const context: HilosUsersContext = {
    scopes,
    connection: connection as unknown as HilosConnection,
    actions: new ActionLifecycle(connection as unknown as HilosConnection),
    users: entityCollection(scopes, USER_ENTITY_TYPE, userFromFields),
  }

  return {
    context,
    sent,
    projectListeners: () => listeners.get('projectSignal')?.size ?? 0,
    /** The endings sent, without the confirmation step's own requests. */
    endings: () =>
      sent.filter((entry) => !entry.action.startsWith('hilos_step_up_')),
    answerHeldStep(
      reply?: HilosStepUpOpening,
      request = sent
        .filter((entry) => entry.action === options.holdStep)
        .at(-1)!,
    ): void {
      answerStepUp(request.action, request.requestId, reply)
    },
    /** The server delivers one session of the person, or its update. */
    give(session: SessionFixture): void {
      const person = session.actingAs ?? session.impersonator
      ingest(
        page,
        {
          lists: {
            [session.actingAs ? 'userActingSessions' : 'userSessions']: {
              items: [
                {
                  itemKey: session.id,
                  slots: {
                    sessions: {
                      id: session.id,
                      userId: session.actingAs?.id ?? 1,
                      deviceName: session.deviceName ?? `Browser ${session.id}`,
                      browserTimeZone: 'Europe/Warsaw',
                      createdAt: CREATED_AT,
                      lastSeenAt: session.lastSeenAt,
                      expiresAt: null,
                      impersonatorUserId: session.actingAs
                        ? 1
                        : (session.impersonator?.id ?? null),
                    },
                    connections: (session.tabs ?? []).map(
                      (acceptKey, index) => ({
                        acceptKey,
                        sessionId: session.id,
                        connectedAt: CREATED_AT + index,
                      }),
                    ),
                    ...(person?.delivered ? { users: { id: person.id } } : {}),
                  },
                },
              ],
            },
          },
        },
        { entityTypes: { users: USER_ENTITY_TYPE, sessions: 'session' } },
      )
    },
    /** The server takes one session out of the person's list. */
    take(sessionId: number, list = 'userSessions'): void {
      ingest(page, { lists: { [list]: { deleted: [sessionId] } } })
    },
    /** The server renames a person. */
    rename(userId: number, name: Hideable<string>): void {
      page.entities.upsert({ type: 'user', id: userId }, { name })
    },
    /** The server answers the last ending sent: its success sentence, or a refusal. */
    answer(outcome: { message: string } | { reason: string }): void {
      const last = sent
        .filter((entry) => !entry.action.startsWith('hilos_step_up_'))
        .at(-1)!
      if ('message' in outcome) {
        emit('actionSuccess', {
          kind: 'actionSuccess',
          action: last.action,
          requestId: last.requestId,
          message: outcome.message,
        })

        return
      }
      emit('actionError', {
        kind: 'actionError',
        action: last.action,
        requestId: last.requestId,
        reason: outcome.reason,
      })
    },
    /** The connection moves, and says whether it serves a frozen copy. */
    connect(state: string, stale: boolean): void {
      connection.state = state
      emit('state', state)
      connection.rtStaleness = { stale, since: stale ? CREATED_AT : undefined }
      emit('rtStaleness', connection.rtStaleness)
    },
    /** The server says the person's standing changed. */
    stand(
      accountStanding: Record<string, unknown>,
      accountMerge: unknown = null,
    ): void {
      emit('projectSignal', {
        kind: 'project',
        type: SIGNAL_ACCOUNT_STANDING_STATE,
        data: { userId: 1, accountStanding, accountMerge },
      })
    },
  }
}

/**
 * Sign the tab in through a real handshake, so the admin access is the session's.
 *
 * @param user The signed-in person.
 * @param viewMode Whether the node shows its admin section to a viewer.
 */
function signIn(
  user: { id: number; admin: boolean },
  viewMode: boolean,
): ScopeManager {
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
  releases.push(bindAdminAccess(scopes))
  const signal = {
    kind: 'project',
    type: 'handshake_response',
    data: {
      entities: { currentUser: { ...user, name: 'Olena' } },
      data: { adminViewMode: viewMode },
    },
    envelope: {},
  } as unknown as ProjectSignal
  for (const listener of listeners) {
    listener(signal)
  }

  return scopes
}

/**
 * Mount the tab over a world.
 *
 * @param context The world's context.
 */
async function mountTab(context: HilosUsersContext) {
  const wrapper = mount(HilosUserSessionsPage, {
    props: { context: markRaw(context) },
    attachTo: document.body,
    global: {
      provide: { [hilosRouterKey as symbol]: router(context.scopes) },
    },
  })
  mounted.push(wrapper)
  await settle()

  return wrapper
}

async function settle(): Promise<void> {
  await flushPromises()
  await nextTick()
}

function el(id: string): HTMLElement | null {
  return document.querySelector(`[data-id="${id}"]`)
}

/** The open window, or null. */
function dialog(): HTMLElement | null {
  return el('modal')
}

/**
 * A button of the open window by its words.
 *
 * @param label The button's text.
 */
function windowButton(label: string): HTMLButtonElement | undefined {
  return Array.from(
    dialog()?.querySelectorAll<HTMLButtonElement>('button') ?? [],
  ).find((button) => button.textContent?.trim() === label)
}

/**
 * The End button of one session's row.
 *
 * @param sessionId The session.
 */
function endButton(sessionId: number): HTMLButtonElement {
  return document.querySelector<HTMLButtonElement>(
    `[data-id="user-session-row"][data-record="${sessionId}"] [data-id="user-session-end"]`,
  )!
}

async function click(button: HTMLElement | null | undefined): Promise<void> {
  button?.click()
  await settle()
}

async function passStep(): Promise<void> {
  const input = el('step-up-password') as HTMLInputElement
  input.value = 'secret'
  input.dispatchEvent(new Event('input', { bubbles: true }))
  await nextTick()
  input
    .closest('form')!
    .dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
  await settle()
}

function successToasts(): string[] {
  return hilosToasts.toasts
    .get()
    .filter((toast) => toast.severity === 'success')
    .map((toast) => toast.message)
}

/**
 * Watch the document for words from now on, the moment between two renders
 * included: whether they were ever on it, drawn or read out. The document as it
 * stands when asked shows only the last render, so every change is read from
 * its record: the text a node held before it changed, and the nodes put in or
 * taken out, which keep what they held.
 *
 * @param words The words to watch for.
 * @returns Whether they were seen since the watch began.
 */
function watchWords(words: string): () => boolean {
  const holds = (text: string | null | undefined): boolean =>
    text?.includes(words) === true
  let seen = holds(document.body.textContent)
  const read = (records: MutationRecord[]): void => {
    for (const record of records) {
      seen ||=
        holds(record.oldValue) ||
        holds(record.target.textContent) ||
        [...record.addedNodes, ...record.removedNodes].some((node) =>
          holds(node.textContent),
        )
    }
  }
  const observer = new MutationObserver(read)
  observer.observe(document.body, {
    subtree: true,
    childList: true,
    characterData: true,
    characterDataOldValue: true,
  })
  releases.push(() => observer.disconnect())

  return () => {
    read(observer.takeRecords())

    return seen
  }
}

/** What the open window reads out at once, trimmed. */
function windowAlert(): string | undefined {
  return dialog()
    ?.querySelector('.visually-hidden[role="alert"]')
    ?.textContent?.trim()
}

describe('HilosUserSessionsPage list', () => {
  it('shows a placeholder until the page answers', async () => {
    const world = sessionsWorld({ answered: false })
    const wrapper = await mountTab(world.context)

    expect(wrapper.find('[data-id="hilos-user-sessions-page"]').exists()).toBe(
      false,
    )
    expect(wrapper.text()).toContain('Loading sessions…')
    expect(wrapper.text()).not.toContain('No sessions')
  })

  it('draws the sessions newest first, opens one row of tabs, and names who acts in a session live', async () => {
    const world = sessionsWorld()
    world.give({ id: 11, lastSeenAt: CREATED_AT + 10, tabs: ['ak-a', 'ak-b'] })
    world.give({
      id: 12,
      lastSeenAt: CREATED_AT + 30,
      impersonator: { id: 99, delivered: true },
    })
    world.give({
      id: 13,
      lastSeenAt: CREATED_AT + 20,
      impersonator: { id: 77, delivered: false },
    })
    const wrapper = await mountTab(world.context)

    const rows = wrapper.findAll('[data-id="user-session-row"]')
    expect(rows.map((row) => row.attributes('data-record'))).toEqual([
      '12',
      '13',
      '11',
    ])
    expect(rows[0].get('h3').text()).toBe('Session #12 Acting as · Admin')
    expect(rows[1].get('h3').text()).toBe('Session #13 Acting as · #77')
    expect(rows[2].get('h3').text()).toBe('Session #11')

    const toggle = rows[2].get('[data-id="user-session-tabs"]')
    expect(toggle.attributes('aria-expanded')).toBe('false')
    await toggle.trigger('click')
    expect(toggle.attributes('aria-expanded')).toBe('true')
    expect(rows[2].findAll('[data-id="user-session-tab"]')).toHaveLength(2)
    expect(
      rows[0].get('[data-id="user-session-tabs"]').attributes('aria-expanded'),
    ).toBe('false')

    // A rename of the administrator reaches the mark; an update of the session
    // keeps its tabs open.
    world.rename(99, 'Olena')
    world.give({ id: 11, lastSeenAt: CREATED_AT + 10, tabs: ['ak-a'] })
    await nextTick()
    const after = wrapper.findAll('[data-id="user-session-row"]')
    expect(after[0].get('h3').text()).toBe('Session #12 Acting as · Olena')
    expect(after[2].findAll('[data-id="user-session-tab"]')).toHaveLength(1)
    expect(world.sent).toEqual([])
  })

  it('names the person acted as in an outgoing session, follows their rename and preserves hidden and missing names', async () => {
    const world = sessionsWorld()
    world.rename(22, 'Carol')
    world.give({
      id: 14,
      lastSeenAt: CREATED_AT + 1,
      actingAs: { id: 22, delivered: true },
    })
    world.give({
      id: 15,
      lastSeenAt: CREATED_AT,
      actingAs: { id: 23, delivered: false },
    })
    const wrapper = await mountTab(world.context)
    const badges = () => wrapper.findAll('[data-id="user-session-acting-as"]')

    expect(badges().map((badge) => badge.text())).toEqual([
      'Acting on behalf of · Carol',
      'Acting on behalf of · #23',
    ])
    expect(wrapper.text()).not.toContain('Acting as ·')

    world.rename(22, 'Dana')
    await nextTick()
    expect(badges()[0].text()).toBe('Acting on behalf of · Dana')

    world.rename(22, HIDDEN_VALUE)
    await nextTick()
    expect(badges()[0].get('[data-id="hilos-hidden"]').text()).toBe('Hidden')
    expect(badges()[0].text()).toBe('Acting on behalf of · Hidden')
    expect(wrapper.text()).not.toContain('Dana')
    expect(world.sent).toEqual([])
  })

  it('says there are no sessions and offers no ending of them all', async () => {
    const world = sessionsWorld()
    const wrapper = await mountTab(world.context)

    expect(wrapper.text()).toContain('No sessions.')
    expect(wrapper.find('[data-id="user-session-row"]').exists()).toBe(false)
    expect((el('user-sessions-end-all') as HTMLButtonElement).disabled).toBe(
      true,
    )
    await click(el('user-sessions-end-all'))
    expect(dialog()).toBeNull()
    expect(world.sent).toEqual([])
  })

  it('says over the list that the tabs may lag only while a connected socket serves a frozen copy', async () => {
    const world = sessionsWorld()
    world.give({ id: 11, lastSeenAt: CREATED_AT, tabs: ['ak-a'] })
    const wrapper = await mountTab(world.context)
    const strip = (): string =>
      wrapper.get('[data-id="hilos-user-sessions-page"] [role="status"]').text()

    expect(strip()).not.toContain('may lag')
    world.connect('connected', true)
    await nextTick()
    expect(strip()).toContain('The tab lists may lag behind right now')
    // The list and its endings stay as they were.
    expect(wrapper.findAll('[data-id="user-session-row"]')).toHaveLength(1)
    expect(endButton(11).disabled).toBe(false)

    // One line at any width: the whole of it opens behind the button beside it,
    // and goes with the strip.
    await click(el('user-sessions-lag-details'))
    expect(dialog()?.querySelector('.modal-title')?.textContent).toBe('Details')
    expect(el('user-sessions-lag-full')?.textContent?.trim()).toBe(
      'The tab lists may lag behind right now; the sessions themselves are current.',
    )

    world.connect('reconnecting', true)
    await settle()
    expect(dialog()).toBeNull()
    expect(strip()).not.toContain('may lag')
    world.connect('connected', false)
    await nextTick()
    expect(strip()).not.toContain('may lag')
  })
})

describe('HilosUserSessionsPage ending one session', () => {
  it('opens on the row it was pressed on and sends nothing until Confirm; Cancel, Escape, the close button and Enter change nothing', async () => {
    const world = sessionsWorld()
    world.give({ id: 11, lastSeenAt: CREATED_AT, tabs: ['ak-a'] })
    world.give({ id: 12, lastSeenAt: CREATED_AT + 1 })
    await mountTab(world.context)

    await click(endButton(11))
    expect(world.sent).toEqual([
      expect.objectContaining({
        action: 'hilos_step_up_start',
        data: { operation: 'end_user_sessions' },
      }),
    ])
    expect(dialog()?.querySelector('.modal-title')?.textContent).toBe(
      'End session #11',
    )
    expect(dialog()?.textContent).toContain(
      'Tabs of this session lose the account at once',
    )
    expect(dialog()?.textContent).toContain(
      "The person's other sessions are not touched",
    )
    expect(dialog()?.textContent).not.toContain('This is your own account')

    dialog()!.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }),
    )
    await settle()
    await click(windowButton('Cancel'))
    expect(dialog()).toBeNull()

    await click(endButton(11))
    dialog()!.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
    )
    await settle()
    expect(dialog()).toBeNull()

    await click(endButton(12))
    expect(dialog()?.querySelector('.modal-title')?.textContent).toBe(
      'End session #12',
    )
    await click(el('modal-close'))
    expect(dialog()).toBeNull()
    expect(world.endings()).toEqual([])
  })

  it('holds the window while the ending is in flight, keeps a refusal in it, and closes on the server word without taking the row', async () => {
    const world = sessionsWorld()
    world.give({ id: 11, lastSeenAt: CREATED_AT, tabs: ['ak-a'] })
    const wrapper = await mountTab(world.context)

    await click(endButton(11))
    const confirm = el('user-session-end-confirm') as HTMLButtonElement
    await click(confirm)
    expect(world.endings()).toEqual([
      expect.objectContaining({
        action: 'hilos_user_session_end',
        data: { userId: 1, sessionId: 11 },
      }),
    ])
    expect(confirm.getAttribute('aria-busy')).toBe('true')
    expect(windowButton('Cancel')?.disabled).toBe(true)
    await click(confirm)
    dialog()!.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
    )
    await settle()
    expect(dialog()).not.toBeNull()
    expect(world.endings()).toHaveLength(1)

    world.answer({ reason: 'The sessions library is not answering' })
    await settle()
    expect(dialog()).not.toBeNull()
    expect(el('user-session-end-error')?.textContent).toContain(
      'The sessions library is not answering',
    )
    expect(confirm.disabled).toBe(false)

    await click(confirm)
    expect(world.endings()).toHaveLength(2)
    world.answer({ message: 'Session #11 ended' })
    await settle()
    expect(dialog()).toBeNull()
    expect(successToasts()).toEqual(['Session #11 ended'])
    // The row stays until the server takes it out of the list.
    expect(wrapper.findAll('[data-id="user-session-row"]')).toHaveLength(1)
    world.take(11)
    await nextTick()
    expect(wrapper.findAll('[data-id="user-session-row"]')).toHaveLength(0)
  })

  it('closes on a page turn with its ending in flight, and opens again only after the reply', async () => {
    const world = sessionsWorld()
    world.give({ id: 11, lastSeenAt: CREATED_AT, tabs: ['ak-a'] })
    await mountTab(world.context)

    await click(endButton(11))
    await click(el('user-session-end-confirm'))
    expect(world.endings()).toHaveLength(1)
    turnThePage()
    await settle()
    expect(dialog()).toBeNull()
    await click(endButton(11))
    expect(dialog()).toBeNull()

    world.answer({ reason: 'Refused late.' })
    await settle()
    expect(dialog()).toBeNull()
    expect(
      hilosToasts.toasts
        .get()
        .filter((toast) => toast.severity === 'error')
        .map((toast) => toast.message),
    ).toEqual(['Refused late.'])
    await click(endButton(11))
    expect(dialog()).not.toBeNull()
    expect(dialog()?.textContent).not.toContain('Refused late.')
    expect(world.endings()).toHaveLength(1)
  })

  it('says nothing of a session gone while its own ending waits, closes on the answer and gives the focus to End all', async () => {
    const world = sessionsWorld()
    world.give({
      id: 11,
      lastSeenAt: CREATED_AT,
      impersonator: { id: 99, delivered: true },
    })
    world.give({ id: 12, lastSeenAt: CREATED_AT + 1 })
    await mountTab(world.context)

    endButton(11).focus()
    await click(endButton(11))
    expect(dialog()?.textContent).toContain('In this session Admin is acting')
    const confirm = el('user-session-end-confirm') as HTMLButtonElement
    await click(confirm)
    const gone = watchWords('This session has already ended')
    // The server ends the session first and answers after: its row leaves the
    // list, and its End with it, before the word comes.
    world.take(11)
    await settle()
    expect(dialog()).not.toBeNull()
    expect(el('user-session-end-error')).toBeNull()
    expect(windowAlert()).toBe('')
    expect(confirm.getAttribute('aria-busy')).toBe('true')
    expect(dialog()?.textContent).toContain('In this session Admin is acting')

    world.rename(99, HIDDEN_VALUE)
    await settle()
    expect(dialog()?.textContent).toContain('In this session Hidden is acting')
    expect(dialog()?.textContent).not.toContain('Admin is acting')
    expect(confirm.getAttribute('aria-busy')).toBe('true')

    world.answer({ message: 'Session #11 ended' })
    await settle()
    expect(dialog()).toBeNull()
    expect(successToasts()).toEqual(['Session #11 ended'])
    expect(gone()).toBe(false)
    expect(document.activeElement).toBe(el('user-sessions-end-all'))
  })

  it('gives the focus to End all when the answer comes before the row leaves', async () => {
    const world = sessionsWorld()
    world.give({ id: 11, lastSeenAt: CREATED_AT })
    world.give({ id: 12, lastSeenAt: CREATED_AT + 1 })
    await mountTab(world.context)

    endButton(11).focus()
    await click(endButton(11))
    await click(el('user-session-end-confirm'))
    const gone = watchWords('This session has already ended')
    // The usual order: the server answers, and its update takes the row after.
    world.answer({ message: 'Session #11 ended' })
    await settle()
    expect(dialog()).toBeNull()
    expect(successToasts()).toEqual(['Session #11 ended'])
    // The window gives the focus back to the End it was opened from, still drawn.
    expect(document.activeElement).toBe(endButton(11))

    world.take(11)
    await settle()
    expect(document.activeElement).toBe(el('user-sessions-end-all'))
    expect(gone()).toBe(false)
  })

  it('gives the focus to the tab when the last session leaves after the answer', async () => {
    const world = sessionsWorld()
    world.give({ id: 11, lastSeenAt: CREATED_AT })
    await mountTab(world.context)

    endButton(11).focus()
    await click(endButton(11))
    await click(el('user-session-end-confirm'))
    world.answer({ message: 'Session #11 ended' })
    await settle()
    expect(document.activeElement).toBe(endButton(11))

    world.take(11)
    await settle()
    // End all sessions is off over an empty list; the tab takes the focus.
    expect((el('user-sessions-end-all') as HTMLButtonElement).disabled).toBe(
      true,
    )
    expect(document.activeElement).toBe(el('hilos-user-sessions-page'))
  })

  it('leaves the focus where it stands when another row leaves', async () => {
    const world = sessionsWorld()
    world.give({ id: 11, lastSeenAt: CREATED_AT })
    world.give({ id: 12, lastSeenAt: CREATED_AT + 1 })
    await mountTab(world.context)

    endButton(12).focus()
    world.take(11)
    await settle()
    expect(document.activeElement).toBe(endButton(12))
  })

  it('says the session is gone once a refusal ends the wait its row left in', async () => {
    const world = sessionsWorld()
    world.give({
      id: 11,
      lastSeenAt: CREATED_AT,
      impersonator: { id: 99, delivered: true },
    })
    await mountTab(world.context)

    await click(endButton(11))
    expect(dialog()?.textContent).toContain('In this session Admin is acting')
    await click(el('user-session-end-confirm'))
    world.rename(99, HIDDEN_VALUE)
    await settle()
    expect(dialog()?.textContent).toContain('In this session Hidden is acting')
    world.take(11)
    await settle()
    expect(dialog()?.textContent).toContain('In this session Hidden is acting')
    expect(dialog()?.textContent).not.toContain('Admin is acting')
    expect(el('user-session-end-error')).toBeNull()
    world.answer({ reason: 'The sessions library is not answering' })
    await settle()
    expect(dialog()).not.toBeNull()
    expect(el('user-session-end-notice')?.textContent).toContain(
      'This session has already ended',
    )
    expect(el('user-session-end-error')?.textContent).toContain(
      'The sessions library is not answering',
    )
    expect(dialog()?.querySelector('[role="alert"]')?.textContent?.trim()).toBe(
      'The sessions library is not answering',
    )
    expect((el('user-session-end-confirm') as HTMLButtonElement).disabled).toBe(
      true,
    )
    expect(world.endings()).toHaveLength(1)
  })

  it('keeps the window on a session that left the list, says it has already ended and sends nothing', async () => {
    const world = sessionsWorld()
    world.give({ id: 11, lastSeenAt: CREATED_AT })
    world.give({ id: 12, lastSeenAt: CREATED_AT + 1 })
    await mountTab(world.context)

    await click(endButton(11))
    expect(el('user-session-end-error')).toBeNull()
    // Ended elsewhere, or bound to another person: either way it leaves this list.
    world.take(11)
    await settle()
    expect(dialog()).not.toBeNull()
    expect(el('user-session-end-notice')?.textContent).toContain(
      'This session has already ended',
    )
    expect(el('user-session-end-notice-slot')?.getAttribute('role')).toBe(
      'status',
    )
    expect(el('user-session-end-notice-slot')?.getAttribute('aria-live')).toBe(
      'polite',
    )
    expect(el('user-session-end-error')).toBeNull()
    const confirm = el('user-session-end-confirm') as HTMLButtonElement
    expect(confirm.disabled).toBe(true)
    world.give({ id: 11, lastSeenAt: CREATED_AT })
    await settle()
    expect(confirm.disabled).toBe(true)
    await click(confirm)
    expect(world.endings()).toEqual([])
  })

  it('keeps the named role when it changes and reports the later loss of that session', async () => {
    const world = sessionsWorld()
    world.rename(22, 'Carol')
    world.give({
      id: 11,
      lastSeenAt: CREATED_AT,
      actingAs: { id: 22, delivered: true },
    })
    await mountTab(world.context)

    await click(endButton(11))
    expect(dialog()?.textContent).toContain('Carol')
    world.rename(22, 'Caroline')
    world.give({ id: 11, lastSeenAt: CREATED_AT + 1 })
    world.take(11, 'userActingSessions')
    await settle()
    expect(dialog()?.textContent).toContain('acting as Carol.')
    expect(el('user-session-end-notice')?.textContent?.trim()).toBe(
      'This session changed. Close this window and confirm again.',
    )
    expect(windowButton('End')?.disabled).toBe(true)
    world.take(11)
    await settle()
    expect(el('user-session-end-notice')?.textContent?.trim()).toBe(
      'This session has already ended',
    )
  })

  it.each(['role', 'participant'] as const)(
    'keeps the original name hidden after a change of %s',
    async (change) => {
      const world = sessionsWorld()
      world.rename(22, 'Carol')
      world.give({
        id: 11,
        lastSeenAt: CREATED_AT,
        actingAs: { id: 22, delivered: true },
      })
      await mountTab(world.context)

      await click(endButton(11))
      expect(dialog()?.textContent).toContain('acting as Carol.')
      world.rename(22, HIDDEN_VALUE)
      await settle()
      expect(dialog()?.textContent).toContain('acting as Hidden.')
      expect(el('user-session-end-notice')).toBeNull()

      if (change === 'role') {
        world.give({ id: 11, lastSeenAt: CREATED_AT + 1 })
        world.take(11, 'userActingSessions')
      } else {
        world.rename(23, 'Carol')
        world.give({
          id: 11,
          lastSeenAt: CREATED_AT + 1,
          actingAs: { id: 23, delivered: true },
        })
      }
      await settle()
      expect(dialog()?.textContent).toContain('acting as Hidden.')
      expect(dialog()?.textContent).not.toContain('Carol')
      expect(el('user-session-end-notice')?.textContent?.trim()).toBe(
        'This session changed. Close this window and confirm again.',
      )
      expect(windowButton('End')?.disabled).toBe(true)
      expect(world.endings()).toEqual([])
    },
  )

  it('masks names that become hidden while either confirmation is open', async () => {
    const world = sessionsWorld()
    world.rename(22, 'Carol')
    world.give({
      id: 11,
      lastSeenAt: CREATED_AT,
      actingAs: { id: 22, delivered: true },
    })
    await mountTab(world.context)

    await click(endButton(11))
    expect(dialog()?.textContent).toContain('Carol')
    world.rename(22, HIDDEN_VALUE)
    await settle()
    expect(dialog()?.textContent).toContain('Hidden')
    expect(dialog()?.textContent).not.toContain('Carol')
    expect(el('user-session-end-notice')).toBeNull()
    await click(windowButton('Cancel'))

    await click(el('user-sessions-end-all'))
    const title = dialog()?.querySelector('.modal-title')
    expect(title?.textContent).toBe('End all sessions · Alice')
    world.rename(1, HIDDEN_VALUE)
    await settle()
    expect(title?.textContent).toBe('End all sessions · Hidden')
    expect(el('user-sessions-end-all-notice')).toBeNull()
    world.rename(1, 'Alicia')
    await settle()
    expect(title?.textContent).toBe('End all sessions · Alice')
    expect(el('user-sessions-end-all-notice')?.textContent?.trim()).toBe(
      'This account changed. Close this window and confirm again.',
    )
  })

  it('tells an administrator acting in a session that their browser goes back to them, and warns on their own card', async () => {
    const world = sessionsWorld({ currentUserId: 1 })
    world.give({
      id: 12,
      lastSeenAt: CREATED_AT,
      impersonator: { id: 99, delivered: true },
    })
    await mountTab(world.context)

    await click(endButton(12))
    const text = dialog()?.textContent ?? ''
    expect(text).toContain('In this session Admin is acting as the person')
    expect(text).toContain('takes this browser back to that administrator')
    expect(text).toContain("The person's own sessions are not touched")
    expect(text).not.toContain('the sign-in form takes the place')
    expect(text).toContain(
      'This is your own account: if you are using this session now, this tab loses the account too.',
    )
  })

  it('explains the complete sign-out of an outgoing session and ends it on the card owner through the confirmation step', async () => {
    const world = sessionsWorld({ stepUp: 'ask' })
    world.rename(22, 'Carol')
    world.give({
      id: 14,
      lastSeenAt: CREATED_AT,
      actingAs: { id: 22, delivered: true },
    })
    const wrapper = await mountTab(world.context)

    await click(endButton(14))
    expect(el('step-up-password')).not.toBeNull()
    expect(world.sent).toEqual([
      expect.objectContaining({
        action: 'hilos_step_up_start',
        data: { operation: 'end_user_sessions' },
      }),
    ])
    expect(world.endings()).toEqual([])
    await passStep()
    expect(dialog()?.querySelector('p')?.textContent?.trim()).toBe(
      'In this session the person is acting as Carol. Ending it signs this browser out completely: it does not go back to the person.',
    )
    expect(dialog()?.textContent).toContain(
      "The person's other sessions are not touched: their other browsers keep working.",
    )
    expect(dialog()?.textContent).not.toContain('back to that administrator')

    world.rename(22, HIDDEN_VALUE)
    await nextTick()
    expect(dialog()?.querySelector('p')?.textContent?.trim()).toBe(
      'In this session the person is acting as Hidden. Ending it signs this browser out completely: it does not go back to the person.',
    )
    expect(dialog()?.querySelector('[data-id="hilos-hidden"]')).not.toBeNull()

    await click(el('user-session-end-confirm'))
    expect(world.endings()).toEqual([
      expect.objectContaining({
        action: 'hilos_user_session_end',
        data: { userId: 1, sessionId: 14 },
      }),
    ])
    world.answer({ message: 'Session #14 ended' })
    await settle()
    expect(dialog()).toBeNull()
    expect(successToasts()).toEqual(['Session #14 ended'])
    expect(wrapper.findAll('[data-id="user-session-row"]')).toHaveLength(1)
    world.take(14, 'userActingSessions')
    await nextTick()
    expect(wrapper.findAll('[data-id="user-session-row"]')).toHaveLength(0)
  })
})

describe('HilosUserSessionsPage ending all sessions', () => {
  it('reads its number from the live list and says the number the server ended', async () => {
    const world = sessionsWorld({ currentUserId: 1 })
    world.give({ id: 11, lastSeenAt: CREATED_AT, tabs: ['ak-a', 'ak-b'] })
    world.give({ id: 12, lastSeenAt: CREATED_AT + 1 })
    await mountTab(world.context)

    await click(el('user-sessions-end-all'))
    expect(world.sent).toEqual([
      expect.objectContaining({
        action: 'hilos_step_up_start',
        data: { operation: 'end_user_sessions' },
      }),
    ])
    expect(dialog()?.querySelector('.modal-title')?.textContent).toBe(
      'End all sessions · Alice',
    )
    const count = (): string | undefined =>
      dialog()?.querySelector('strong')?.textContent?.trim()
    expect(count()).toBe('2')
    expect(dialog()?.textContent).toContain(
      'This is your own account: your current session ends too',
    )
    expect(dialog()?.textContent).not.toContain('takes that browser back')
    expect(dialog()?.textContent).not.toContain(
      'does not go back to the person',
    )

    world.rename(22, 'Carol')
    world.give({
      id: 14,
      lastSeenAt: CREATED_AT + 3,
      actingAs: { id: 22, delivered: true },
    })
    await nextTick()
    expect(count()).toBe('3')
    expect(dialog()?.textContent).toContain(
      'A session in which the person is acting as someone else signs that browser out completely: it does not go back to the person.',
    )
    expect(dialog()?.textContent).not.toContain('takes that browser back')

    world.give({
      id: 13,
      lastSeenAt: CREATED_AT + 2,
      impersonator: { id: 99, delivered: true },
    })
    await nextTick()
    expect(count()).toBe('4')
    expect(dialog()?.textContent).toContain('takes that browser back')
    expect(dialog()?.textContent).toContain('does not go back to the person')

    world.take(14, 'userActingSessions')
    await nextTick()
    expect(count()).toBe('3')
    expect(dialog()?.textContent).toContain('takes that browser back')
    expect(dialog()?.textContent).not.toContain(
      'does not go back to the person',
    )

    world.take(13)
    await nextTick()
    expect(count()).toBe('2')
    expect(dialog()?.textContent).not.toContain('takes that browser back')
    expect(dialog()?.textContent).not.toContain(
      'does not go back to the person',
    )

    await click(el('user-sessions-end-all-confirm'))
    expect(world.endings()).toEqual([
      expect.objectContaining({
        action: 'hilos_user_sessions_end_all',
        data: { userId: 1 },
      }),
    ])
    world.answer({ message: 'Ended 4 sessions' })
    await settle()
    expect(dialog()).toBeNull()
    expect(successToasts()).toEqual(['Ended 4 sessions'])
  })

  it('says nothing of an emptied list while its own ending waits, closes on the answer and gives the focus to the tab', async () => {
    const world = sessionsWorld()
    world.give({ id: 11, lastSeenAt: CREATED_AT })
    world.give({ id: 12, lastSeenAt: CREATED_AT + 1 })
    await mountTab(world.context)

    const endAll = el('user-sessions-end-all') as HTMLButtonElement
    endAll.focus()
    await click(endAll)
    const confirm = el('user-sessions-end-all-confirm') as HTMLButtonElement
    await click(confirm)
    const gone = watchWords('All sessions have already ended')
    world.take(11)
    world.take(12)
    await settle()
    expect(dialog()).not.toBeNull()
    expect(el('user-sessions-end-all-error')).toBeNull()
    expect(windowAlert()).toBe('')
    expect(confirm.getAttribute('aria-busy')).toBe('true')

    world.answer({ message: 'Ended 2 sessions' })
    await settle()
    expect(dialog()).toBeNull()
    expect(successToasts()).toEqual(['Ended 2 sessions'])
    expect(gone()).toBe(false)
    // End all sessions is off over an empty list; the tab takes the focus.
    expect(endAll.disabled).toBe(true)
    expect(document.activeElement).toBe(el('hilos-user-sessions-page'))
  })

  it('gives the focus to the tab when the answer comes before the list empties', async () => {
    const world = sessionsWorld()
    world.give({ id: 11, lastSeenAt: CREATED_AT })
    world.give({ id: 12, lastSeenAt: CREATED_AT + 1 })
    await mountTab(world.context)

    const endAll = el('user-sessions-end-all') as HTMLButtonElement
    endAll.focus()
    await click(endAll)
    await click(el('user-sessions-end-all-confirm'))
    const gone = watchWords('All sessions have already ended')
    // The usual order: the server answers, and its update empties the list after.
    world.answer({ message: 'Ended 2 sessions' })
    await settle()
    expect(dialog()).toBeNull()
    expect(successToasts()).toEqual(['Ended 2 sessions'])
    expect(document.activeElement).toBe(endAll)

    // End all sessions keeps the focus while it can be pressed.
    world.take(11)
    await settle()
    expect(document.activeElement).toBe(endAll)
    world.take(12)
    await settle()
    expect(endAll.disabled).toBe(true)
    expect(document.activeElement).toBe(el('hilos-user-sessions-page'))
    expect(gone()).toBe(false)
  })

  it('holds Confirm with the list emptied under the window', async () => {
    const world = sessionsWorld()
    world.give({ id: 11, lastSeenAt: CREATED_AT })
    await mountTab(world.context)

    await click(el('user-sessions-end-all'))
    expect(el('user-sessions-end-all-error')).toBeNull()
    world.take(11)
    await settle()
    expect(dialog()).not.toBeNull()
    expect(el('user-sessions-end-all-notice')?.textContent).toContain(
      'All sessions have already ended',
    )
    expect(el('user-sessions-end-all-notice-slot')?.getAttribute('role')).toBe(
      'status',
    )
    expect(el('user-sessions-end-all-error')).toBeNull()
    const confirm = el('user-sessions-end-all-confirm') as HTMLButtonElement
    expect(confirm.disabled).toBe(true)
    await click(confirm)
    expect(world.endings()).toEqual([])
  })
})

describe('HilosUserSessionsPage confirmation step', () => {
  it('discards the step opening when its session leaves before the answer', async () => {
    const world = sessionsWorld({
      stepUp: 'ask',
      holdStep: HILOS_STEP_UP_START_ACTION,
    })
    world.give({ id: 11, lastSeenAt: CREATED_AT })
    await mountTab(world.context)

    await click(endButton(11))
    expect(world.sent).toHaveLength(1)
    world.take(11)
    world.answerHeldStep()
    await settle()
    expect(dialog()).toBeNull()
    expect(world.endings()).toEqual([])
  })

  it('keeps details and Cancel when the last session leaves during code entry', async () => {
    const world = sessionsWorld({ stepUp: 'ask', stepMethod: 'email_code' })
    world.give({ id: 11, lastSeenAt: CREATED_AT })
    await mountTab(world.context)

    await click(el('user-sessions-end-all'))
    const input = el('step-up-code') as HTMLInputElement
    input.value = '123456'
    input.dispatchEvent(new Event('input', { bubbles: true }))
    const again = el('step-up-send-again') as HTMLButtonElement
    expect(again.disabled).toBe(false)
    world.take(11)
    // The change can arrive while the controls from the last render are still on screen.
    again.click()
    input.form!.dispatchEvent(
      new Event('submit', { bubbles: true, cancelable: true }),
    )
    await settle()

    expect(world.sent.map(({ action }) => action)).toEqual([
      HILOS_STEP_UP_START_ACTION,
    ])
    expect(again.disabled).toBe(true)
    expect(input.disabled).toBe(true)
    expect(windowButton('Confirm')?.disabled).toBe(true)
    expect(dialog()?.contains(document.activeElement)).toBe(true)
    await click(el('user-sessions-end-all-notice-details'))
    expect(el('user-sessions-end-all-notice-full')?.textContent?.trim()).toBe(
      'All sessions have already ended',
    )
    await click(el('user-sessions-end-all-notice-close'))
    await click(windowButton('Cancel'))
    expect(dialog()).toBeNull()
  })

  it('keeps the device-key step open without submitting after its session leaves during the browser prompt', async () => {
    const world = sessionsWorld({ stepUp: 'ask', stepMethod: 'passkey' })
    world.give({ id: 11, lastSeenAt: CREATED_AT })
    let finishBrowserRequest!: () => void
    const browserRequest = new Promise<void>((resolve) => {
      finishBrowserRequest = resolve
    })
    const get = vi.fn(async () => {
      await browserRequest
      const bytes = Uint8Array.of(0).buffer
      return {
        rawId: bytes,
        response: {
          authenticatorData: bytes,
          clientDataJSON: bytes,
          signature: bytes,
          userHandle: null,
        },
      }
    })
    const previous = Object.getOwnPropertyDescriptor(navigator, 'credentials')
    Object.defineProperty(navigator, 'credentials', {
      configurable: true,
      value: { get },
    })
    releases.push(() => {
      if (previous === undefined) {
        Reflect.deleteProperty(navigator, 'credentials')
      } else {
        Object.defineProperty(navigator, 'credentials', previous)
      }
    })
    await mountTab(world.context)

    await click(endButton(11))
    await click(windowButton('Confirm'))
    expect(get).toHaveBeenCalledOnce()

    world.take(11)
    finishBrowserRequest()
    await settle()

    expect(world.sent.map(({ action }) => action)).toEqual([
      HILOS_STEP_UP_START_ACTION,
    ])
    expect(el('step-up-text')?.textContent).toContain(
      'confirm with your device key',
    )
    expect(windowButton('Confirm')?.disabled).toBe(true)
    await click(el('user-session-end-notice-details'))
    expect(el('user-session-end-notice-full')?.textContent?.trim()).toBe(
      'This session has already ended',
    )
    await click(el('user-session-end-notice-close'))
    await click(windowButton('Cancel'))
    expect(dialog()).toBeNull()
  })

  it.each(['ends', 'becomes unreadable'] as const)(
    'keeps the original code step when a resend finds confirmation after the last session %s',
    async (state) => {
      const world = sessionsWorld({
        stepUp: 'ask',
        stepMethod: 'email_code',
        holdStep: HILOS_STEP_UP_START_ACTION,
      })
      const session = { id: 11, lastSeenAt: CREATED_AT }
      world.give(session)
      await mountTab(world.context)

      await click(el('user-sessions-end-all'))
      world.answerHeldStep()
      await settle()
      await click(el('step-up-send-again'))
      expect(world.sent.map(({ action }) => action)).toEqual([
        HILOS_STEP_UP_START_ACTION,
        HILOS_STEP_UP_START_ACTION,
      ])

      if (state === 'ends') {
        world.take(11)
      } else {
        world.give({ ...session, deviceName: HIDDEN_VALUE })
      }
      world.answerHeldStep({ required: false, purpose: 'end sessions' })
      await settle()

      expect(el('step-up-text')?.textContent).toContain('admin@example.test')
      expect((el('step-up-code') as HTMLInputElement).disabled).toBe(true)
      expect((el('step-up-send-again') as HTMLButtonElement).disabled).toBe(
        true,
      )
      expect(windowButton('Confirm')?.disabled).toBe(true)
      expect(windowButton('Cancel')?.disabled).toBe(false)
      expect(world.endings()).toEqual([])

      if (state === 'ends') {
        expect(el('user-sessions-end-all-notice')?.textContent).toContain(
          'All sessions have already ended',
        )
        return
      }

      world.give(session)
      await settle()
      const input = el('step-up-code') as HTMLInputElement
      expect(input.disabled).toBe(false)
      expect((el('step-up-send-again') as HTMLButtonElement).disabled).toBe(
        false,
      )
      input.value = '123456'
      input.dispatchEvent(new Event('input', { bubbles: true }))
      await click(windowButton('Confirm'))
      expect(world.sent.at(-1)).toMatchObject({
        action: HILOS_STEP_UP_CONFIRM_ACTION,
        data: { operation: 'end_user_sessions', code: '123456' },
      })
      expect(el('user-sessions-end-all-confirm')).not.toBeNull()
      expect(world.endings()).toEqual([])
    },
  )

  it('keeps the new identity step when an earlier resend answers after a page turn', async () => {
    const world = sessionsWorld({
      stepUp: 'ask',
      stepMethod: 'email_code',
      holdStep: HILOS_STEP_UP_START_ACTION,
    })
    world.give({ id: 11, lastSeenAt: CREATED_AT })
    await mountTab(world.context)

    await click(endButton(11))
    world.answerHeldStep()
    await settle()
    await click(el('step-up-send-again'))
    expect(world.sent).toHaveLength(2)
    const resend = world.sent.at(-1)!
    turnThePage()
    await settle()
    expect(dialog()).toBeNull()

    await click(endButton(11))
    world.answerHeldStep({
      required: true,
      purpose: 'end sessions',
      method: 'password',
    })
    await settle()
    world.answerHeldStep({ required: false, purpose: 'end sessions' }, resend)
    await settle()

    expect(el('step-up-text')?.textContent).toContain('enter your password')
    expect(el('step-up-password')).not.toBeNull()
    expect(el('user-session-end-confirm')).toBeNull()
    await passStep()
    expect(el('user-session-end-confirm')).not.toBeNull()
    expect(world.endings()).toEqual([])
  })

  it('keeps the identity step blocked when a pending proof succeeds after the session left', async () => {
    const world = sessionsWorld({
      stepUp: 'ask',
      holdStep: HILOS_STEP_UP_CONFIRM_ACTION,
    })
    world.give({ id: 11, lastSeenAt: CREATED_AT })
    await mountTab(world.context)

    await click(endButton(11))
    await passStep()
    expect(world.sent.at(-1)?.action).toBe(HILOS_STEP_UP_CONFIRM_ACTION)
    world.take(11)
    world.answerHeldStep()
    await settle()

    expect(el('user-session-end-step-up')).not.toBeNull()
    expect(el('user-session-end-confirm')).toBeNull()
    expect(el('user-session-end-notice')?.textContent).toContain(
      'This session has already ended',
    )
    expect(windowButton('Cancel')?.disabled).toBe(false)
    expect(world.endings()).toEqual([])
  })

  it('asks the administrator first, and after an expired confirmation asks again on the next opening', async () => {
    const world = sessionsWorld({ stepUp: 'ask' })
    world.give({ id: 11, lastSeenAt: CREATED_AT })
    await mountTab(world.context)

    await click(endButton(11))
    expect(dialog()?.querySelector('.modal-title')?.textContent).toBe(
      "Confirm it's you",
    )
    expect(el('step-up-password')).not.toBeNull()
    expect(el('user-session-end-confirm')).toBeNull()

    await passStep()
    expect(
      world.sent.find((entry) => entry.action === 'hilos_step_up_confirm'),
    ).toMatchObject({
      data: { operation: 'end_user_sessions', password: 'secret' },
    })
    expect(dialog()?.querySelector('.modal-title')?.textContent).toBe(
      'End session #11',
    )
    await click(el('user-session-end-confirm'))
    world.answer({ reason: EXPIRED })
    await settle()
    expect(el('user-session-end-error')?.textContent).toContain(EXPIRED)

    await click(windowButton('Cancel'))
    await click(endButton(11))
    expect(
      world.sent.filter((entry) => entry.action === 'hilos_step_up_start'),
    ).toHaveLength(2)
    expect(el('step-up-password')).not.toBeNull()
    await passStep()
    // The window opens clean: the refusal belonged to the earlier opening.
    expect(el('user-session-end-error')).toBeNull()
    await click(el('user-session-end-confirm'))
    world.answer({ message: 'Session #11 ended' })
    await settle()
    expect(dialog()).toBeNull()
    expect(world.endings()).toHaveLength(2)
  })

  it('draws the step refusal with Cancel alone', async () => {
    const world = sessionsWorld({ stepUp: 'refused' })
    world.give({ id: 11, lastSeenAt: CREATED_AT })
    await mountTab(world.context)

    await click(el('user-sessions-end-all'))
    expect(el('step-up-error')?.textContent).toContain(
      'Add a password, an email or a phone',
    )
    expect(windowButton('Cancel')).toBeDefined()
    expect(windowButton('Confirm')).toBeUndefined()
    expect(el('user-sessions-end-all-confirm')).toBeNull()
    expect(world.endings()).toEqual([])
  })
})

describe('HilosUserSessionsPage view mode and merged card', () => {
  const progress: HilosAccountMergeProgress = {
    operationId: 40,
    survivorUserId: 1,
    loserUserId: 9,
    state: 'preparing',
    stage: 'preparing',
    outcome: null,
    given: false,
    received: false,
    choice: null,
    refusal: null,
    parts: [{ participant: 'give', owner: 'user', userId: 9, done: false }],
    waits: [{ participant: 'sessions', userId: 9 }],
  }

  it('observes snapshot and live merge details without actions and returns focus on close', async () => {
    const scopes = signIn({ id: 99, admin: true }, true)
    const world = sessionsWorld({ scopes, accountMerge: progress })
    await mountTab({ ...world.context, accountMerge: true })
    const live = el('hilos-user-merge-status-live')!
    const opener = el('hilos-user-merge-view')!
    const listenerCount = world.projectListeners()
    expect(live.textContent?.trim()).toBe('Preparing merge')
    expect(el('hilos-user-merge-status')?.textContent?.trim()).toBe(
      'Preparing merge',
    )
    expect(dialog()).toBeNull()

    await click(opener)
    const observed = dialog()!
    expect(observed.getAttribute('aria-label')).toBe('Account merge')
    expect(document.activeElement).toBe(observed)
    expect(observed.textContent).toContain('Transfer account data · #9')
    expect(observed.textContent).toContain('Close source sessions · #9')
    expect(el('hilos-user-merge-operation-cancel')).toBeNull()

    const reason = 'The source account is reserved by another merge.'
    world.stand(standing({ shown: 'erasing' }), {
      ...progress,
      state: 'refusal',
      refusal: { code: 'occupied', reason },
    })
    await settle()
    expect(el('hilos-user-merge-status-live')).toBe(live)
    expect(live.getAttribute('aria-live')).toBe('off')
    expect(live.textContent?.trim()).toBe('Merge refused')
    expect(el('hilos-user-erasing')?.textContent?.trim()).toBe(
      'This account is being deleted.',
    )
    expect(el('hilos-user-merge')?.textContent).not.toContain(reason)
    expect(observed.textContent).toContain(reason)
    expect(el('hilos-user-merge-operation-cancel')).toBeNull()
    await click(el('hilos-user-merge-close'))
    expect(dialog()).toBeNull()
    expect(document.activeElement).toBe(opener)
    expect(live.getAttribute('aria-live')).toBe('polite')

    await click(opener)
    expect(dialog()).not.toBeNull()
    scopes.page()!.tables.delete('userDetail', 1)
    await settle()
    expect(dialog()).toBeNull()
    expect(el('hilos-user-merge-view')).toBeNull()
    expect(live.textContent?.trim()).toBe('')
    expect(world.sent).toEqual([])
    expect(world.projectListeners()).toBe(listenerCount)
  })

  it('fills both existing regions with the viewer’s permitted live words', async () => {
    const scopes = signIn({ id: 5, admin: false }, true)
    const world = sessionsWorld({ scopes })
    await mountTab(world.context)
    const mergeLive = el('hilos-user-merge-status-live')!
    const accountLive = mergeLive.previousElementSibling!
    for (const live of [accountLive, mergeLive]) {
      expect(live.getAttribute('role')).toBe('status')
      expect(live.getAttribute('aria-live')).toBe('polite')
      expect(live.textContent?.trim()).toBe('')
    }

    world.stand(
      standing({
        shown: 'merged',
        mergedInto: 9,
        mergedIntoName: HIDDEN_VALUE,
      }),
      {
        ...progress,
        operationId: HIDDEN_VALUE,
        survivorUserId: HIDDEN_VALUE,
        loserUserId: HIDDEN_VALUE,
        stage: HIDDEN_VALUE,
        outcome: HIDDEN_VALUE,
        choice: HIDDEN_VALUE,
        refusal: HIDDEN_VALUE,
        parts: progress.parts.map((part) => ({
          ...part,
          userId: HIDDEN_VALUE,
        })),
        waits: progress.waits.map((wait) => ({
          ...wait,
          userId: HIDDEN_VALUE,
        })),
      },
    )
    await settle()
    expect(el('hilos-user-merge-status-live')).toBe(mergeLive)
    expect(mergeLive.previousElementSibling).toBe(accountLive)
    expect(accountLive.textContent?.trim()).toBe(
      'This account was merged into Hidden (#9).',
    )
    expect(el('hilos-user-merged-link')?.getAttribute('href')).toBe(
      '/hilos/user/9',
    )
    expect(mergeLive.textContent?.trim()).toBe('Preparing merge')
    expect(el('hilos-user-merge-status')?.textContent?.trim()).toBe(
      'Preparing merge',
    )
    expect(document.body.textContent).not.toContain('_hidden')
    expect(dialog()).toBeNull()

    await click(el('hilos-user-merge-view'))
    expect(dialog()?.textContent).toContain('Transfer account data')
    expect(dialog()?.textContent).toContain('Close source sessions')
    expect(dialog()?.textContent).not.toMatch(/#\d/)
    expect(el('hilos-user-merge-operation-cancel')).toBeNull()
    expect(world.sent).toEqual([])
  })

  it('shows a viewer the list hidden and the window for all without a code, its Confirm disabled by the mode', async () => {
    const scopes = signIn({ id: 5, admin: false }, true)
    const world = sessionsWorld({ scopes })
    world.give({ id: 11, lastSeenAt: CREATED_AT, tabs: ['ak-a'] })
    world.rename(22, 'Carol')
    world.give({
      id: 14,
      lastSeenAt: CREATED_AT + 1,
      actingAs: { id: 22, delivered: true },
    })
    const wrapper = await mountTab(world.context)

    const tab = wrapper.get('[data-id="hilos-user-sessions-page"]')
    expect(tab.find('[data-id="hilos-hidden"]').exists()).toBe(true)
    expect(tab.find('[data-id="user-session-row"]').exists()).toBe(false)
    expect(tab.text()).not.toContain('Browser 11')
    expect(tab.text()).not.toContain('No sessions')
    expect(tab.text()).not.toContain('Carol')
    expect(tab.find('[data-id="user-session-acting-as"]').exists()).toBe(false)

    await click(el('user-sessions-end-all'))
    expect(dialog()).not.toBeNull()
    expect(el('step-up')).toBeNull()
    expect(dialog()?.querySelector('strong')?.textContent?.trim()).toBe(
      'Hidden',
    )
    const confirm = el('user-sessions-end-all-confirm') as HTMLButtonElement
    expect(confirm.disabled).toBe(true)
    expect(confirm.getAttribute('aria-describedby')).toContain(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    await click(confirm)
    expect(world.sent).toEqual([])
  })

  it('keeps a merged card to read, with no ending at all', async () => {
    const world = sessionsWorld({
      standing: standing({
        shown: 'merged',
        blocked: true,
        mergedInto: 9,
        mergedIntoName: 'Bob',
      }),
    })
    world.give({ id: 11, lastSeenAt: CREATED_AT, tabs: ['ak-a'] })
    const wrapper = await mountTab(world.context)

    expect(wrapper.findAll('[data-id="hilos-user-merged"]')).toHaveLength(1)
    expect(wrapper.findAll('[data-id="user-session-row"]')).toHaveLength(1)
    expect(wrapper.find('[data-id="user-session-end"]').exists()).toBe(false)
    expect(wrapper.find('[data-id="user-sessions-end-all"]').exists()).toBe(
      false,
    )
    expect(world.sent).toEqual([])
  })

  it('closes an open window when the account is merged under it', async () => {
    const world = sessionsWorld()
    world.give({ id: 11, lastSeenAt: CREATED_AT })
    const wrapper = await mountTab(world.context)

    await click(el('user-sessions-end-all'))
    expect(dialog()).not.toBeNull()
    world.stand(
      standing({
        shown: 'merged',
        blocked: true,
        mergedInto: 9,
        mergedIntoName: 'Bob',
      }),
    )
    await settle()
    expect(dialog()).toBeNull()
    expect(wrapper.find('[data-id="user-session-end"]').exists()).toBe(false)
    expect(world.endings()).toEqual([])
  })

  it('gives the focus to the tab when a merge takes End all sessions away from under it', async () => {
    const world = sessionsWorld()
    world.give({ id: 11, lastSeenAt: CREATED_AT })
    await mountTab(world.context)

    el('user-sessions-end-all')!.focus()
    world.stand(
      standing({
        shown: 'merged',
        blocked: true,
        mergedInto: 9,
        mergedIntoName: 'Bob',
      }),
    )
    await settle()
    expect(el('user-sessions-end-all')).toBeNull()
    expect(document.activeElement).toBe(el('hilos-user-sessions-page'))
  })
})
