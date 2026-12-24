// The React peer of vue/src/admin/security/HilosSecurityOauthPage.test.ts:
// the return-address edit modal on the shared row-edit helper (HIL-1134): it
// holds the address row in focus, reloads a pristine modal when the address
// changes elsewhere and says so, shows the conflict chrome without Merge on a
// changed one and answers Keep mine / Take theirs, locks save as "Deleted" when
// the row goes, and asks before discarding a changed draft. The ↺ resets the
// address only through a confirm dialog (HIL-1147).
import { afterEach, describe, expect, it, vi } from 'vitest'
import { registerOauthRedirectResetCases } from '../../test-support/oauthResetConfirmationCases.js'
import { act, cleanup, fireEvent, render } from '@testing-library/react'
import {
  ActionLifecycle,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  HilosPages,
  ScopeManager,
  bindAdminAccess,
  bindSessionScope,
  createSignal,
  createAppPageRouter,
  resolveHilosPath,
} from '@hilos/core/base'
import type {
  HilosConnection,
  HilosRouter,
  PageRouteMatch,
  ProjectSignal,
} from '@hilos/core/base'
import type { HilosSecurityOauthContext } from '@hilos/core/admin/security'

import { HilosSecurityOauthPage } from '../src/admin/security/HilosSecurityOauthPage.js'
import { HilosRouterContext } from '../src/hilosRouterContext.js'
import { renderServiceKeysNeighbor } from './hilosServiceKeysNeighbor.js'

const REDIRECT_TABLE = 'hilosSecurityOauthRedirect'
const PROVIDERS_TABLE = 'hilosSecurityOauthProviders'
const ROW_KEY = 'oauth_redirect_uri'
const oauthPath = resolveHilosPath(HilosPages.SECURITY_OAUTH)

function router(): HilosRouter {
  const paths = createAppPageRouter({})
  return {
    currentRoute: createSignal<PageRouteMatch>({
      page: HilosPages.SECURITY_OAUTH,
      params: {},
      admin: true,
    }),
    currentPath: createSignal(''),
    currentTitle: createSignal(''),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: createSignal(undefined),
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

/** The return-address row's slot, with the given value and, unless named, its usual source. */
function redirectSlot(
  value: unknown,
  source?: string,
  defaults: Record<string, unknown> = {},
): Record<string, unknown> {
  return {
    value,
    source: source ?? (value === '' ? 'default' : 'db'),
    setState: value !== '',
    defaultValue: '',
    defaultSource: 'default',
    defaultSetState: false,
    ...defaults,
  }
}

function seededContext(
  initial: unknown,
  providerSecretStates: Record<string, boolean> = {},
): {
  context: HilosSecurityOauthContext
  pushUpdate: (
    value: string,
    source?: string,
    defaults?: Record<string, unknown>,
  ) => void
  pushRemove: () => void
  answer: (outcome: 'success' | 'fail', requestId?: string) => void
  sent: Array<{
    action: string
    payload: Record<string, unknown>
    requestId?: string
  }>
  focus: string[]
} {
  let rows = [redirectSlot(initial)]
  const focus: string[] = []
  const scopes = new ScopeManager()
  scopes.openPage(HilosPages.SECURITY_OAUTH)
  const windowListeners = new Set<(signal: { data: unknown }) => void>()
  const deltaListeners = new Set<(signal: { data: unknown }) => void>()
  const serveWindow = (tableKey: string): void => {
    if (tableKey === PROVIDERS_TABLE) {
      const data = {
        page: HilosPages.SECURITY_OAUTH,
        tableKey,
        rows: [
          { providerKey: 'oauth:github', label: 'GitHub' },
          { providerKey: 'oauth:google', label: 'Google' },
        ].map(({ providerKey, label }) => ({
          rowKey: providerKey,
          slots: {
            provider: {
              providerKey,
              label,
              builtIn: true,
              configured: true,
              missingFields: 0,
              secretSet: providerSecretStates[providerKey] ?? true,
              clientIdSource: 'db',
            },
          },
        })),
        totalCount: 2,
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

      return
    }
    const served = tableKey === REDIRECT_TABLE ? rows : []
    const data = {
      page: HilosPages.SECURITY_OAUTH,
      tableKey,
      rows: served.map((redirect) => ({
        rowKey: ROW_KEY,
        slots: { redirect },
      })),
      totalCount: served.length,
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
  const pushDelta = (data: Record<string, unknown>): void => {
    for (const listener of deltaListeners) {
      listener({
        data: {
          page: HilosPages.SECURITY_OAUTH,
          tableKey: REDIRECT_TABLE,
          ...data,
        },
      })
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
    sendTableRowFocus(
      _page: string,
      _tableKey: string,
      rowKey: string,
    ): boolean {
      focus.push(rowKey)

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
      if (event === 'tableViewportDelta') {
        deltaListeners.add(listener)

        return () => deltaListeners.delete(listener)
      }

      return () => {}
    },
  }
  const sent: Array<{
    action: string
    payload: Record<string, unknown>
    requestId?: string
  }> = []
  const replyListeners = new Map<
    string,
    Set<(signal: Record<string, unknown>) => void>
  >()
  const source = {
    sendAction: (
      action: string,
      payload: Record<string, unknown>,
      requestId?: string,
    ) => {
      sent.push({ action, payload, requestId })

      return true
    },
    on: (event: string, listener: (signal: never) => void) => {
      if (event === 'state') {
        drops.push(() => (listener as (state: string) => void)('disconnected'))

        return () => {}
      }
      const listeners = replyListeners.get(event) ?? new Set()
      const reply = listener as (signal: Record<string, unknown>) => void
      listeners.add(reply)
      replyListeners.set(event, listeners)

      return () => listeners.delete(reply)
    },
  }
  const actions = new ActionLifecycle(
    source as unknown as ConstructorParameters<typeof ActionLifecycle>[0],
  )

  return {
    context: {
      connection:
        connection as unknown as HilosSecurityOauthContext['connection'],
      scopes,
      actions,
    },
    pushUpdate(
      value: string,
      source?: string,
      defaults: Record<string, unknown> = {},
    ): void {
      rows = [redirectSlot(value, source, defaults)]
      pushDelta({
        kind: 'row_updated',
        rowKey: ROW_KEY,
        row: { rowKey: ROW_KEY, slots: { redirect: rows[0] } },
      })
    },
    pushRemove(): void {
      rows = []
      pushDelta({ kind: 'row_removed', rowKey: ROW_KEY, reason: 'deleted' })
    },
    // Answer the named action (or the latest), the way the server replies to it.
    answer(outcome: 'success' | 'fail', requestId?: string): void {
      const last = sent[sent.length - 1]
      const event = outcome === 'success' ? 'actionSuccess' : 'actionError'
      for (const listener of replyListeners.get(event) ?? []) {
        listener({
          kind: event,
          action: last?.action,
          requestId: requestId ?? last?.requestId,
          reason: 'The address refused the reset.',
        })
      }
    },
    sent,
    focus,
  }
}

// Drops every connection a case left an action in flight on, so the lifecycle
// fails the action and stops its deferred-loading timer before the page goes.
const drops: Array<() => void> = []

afterEach(() => {
  act(() => {
    for (const drop of drops.splice(0)) {
      drop()
    }
  })
  cleanup()
  document.body.classList.remove('modal-open')
})

function byId(id: string): HTMLElement | null {
  return document.querySelector(`[data-id="${id}"]`)
}

function valueInput(): HTMLInputElement {
  return byId('hilos-oauth-redirect-input') as HTMLInputElement
}

function saveButton(): HTMLButtonElement {
  return byId('hilos-oauth-redirect-save') as HTMLButtonElement
}

function notice(): HTMLElement | null {
  return byId('hilos-oauth-redirect-edit-notice')
}

function typeDraft(text: string): void {
  fireEvent.change(valueInput(), { target: { value: text } })
}

/** Mount the page and open the modal on the seeded address. */
function openModal(context: HilosSecurityOauthContext): void {
  render(
    <HilosRouterContext.Provider value={router()}>
      <HilosSecurityOauthPage context={context} />
    </HilosRouterContext.Provider>,
  )
  fireEvent.click(byId('hilos-oauth-redirect-edit') as Element)
}

describe('HilosSecurityOauthPage return-address modal', () => {
  it('opens on the live value with save locked and the message line empty', () => {
    const { context } = seededContext('https://a.example/cb')
    openModal(context)

    expect(valueInput().value).toBe('https://a.example/cb')
    expect(saveButton().disabled).toBe(true)
    expect(notice()).toBeNull()
    expect(byId('hilos-oauth-redirect-edit-notice-idle')).not.toBeNull()
  })

  it('sends nothing on Enter while a conflict stands', () => {
    const { context, pushUpdate, sent } = seededContext('https://a.example/cb')
    openModal(context)
    typeDraft('https://mine.example/cb')
    act(() => {
      pushUpdate('https://b.example/cb')
    })

    fireEvent.submit(valueInput().form as HTMLFormElement)

    expect(sent).toHaveLength(0)
    expect(byId('conflict-badge')).not.toBeNull()
  })

  it('reloads a pristine edit when the address changes elsewhere and says so', () => {
    const { context, pushUpdate } = seededContext('https://a.example/cb')
    openModal(context)

    act(() => {
      pushUpdate('https://b.example/cb')
    })

    expect(valueInput().value).toBe('https://b.example/cb')
    expect(byId('conflict-badge')).toBeNull()
    expect(notice()?.textContent).toContain('Updated just now')
    expect(saveButton().disabled).toBe(true)
  })

  it('surfaces a conflict on a changed edit, without Merge, and Keep mine sends mine', () => {
    const { context, pushUpdate, sent } = seededContext('https://a.example/cb')
    openModal(context)
    typeDraft('https://mine.example/cb')

    act(() => {
      pushUpdate('')
    })

    expect(byId('conflict-badge')).not.toBeNull()
    expect(notice()?.textContent).toContain('Changed elsewhere to "—"')
    expect(byId('conflict-merge')).toBeNull()
    expect(saveButton().disabled).toBe(true)

    fireEvent.click(byId('conflict-accept-mine') as Element)
    expect(byId('conflict-badge')).toBeNull()
    expect(saveButton().disabled).toBe(false)

    fireEvent.click(saveButton())
    expect(sent).toHaveLength(1)
    expect(sent[0]?.action).toBe('security_oauth_redirect_set')
    expect(sent[0]?.payload).toMatchObject({ value: 'https://mine.example/cb' })
  })

  it('Take theirs puts the live value in, says so, and locks save', () => {
    const { context, pushUpdate } = seededContext('https://a.example/cb')
    openModal(context)
    typeDraft('https://mine.example/cb')
    act(() => {
      pushUpdate('https://b.example/cb')
    })

    fireEvent.click(byId('conflict-accept-theirs') as Element)

    expect(valueInput().value).toBe('https://b.example/cb')
    expect(notice()?.textContent).toContain('Updated just now')
    expect(saveButton().disabled).toBe(true)
  })

  it('locks save as Deleted and keeps the draft when the row goes under the modal', () => {
    const { context, pushRemove } = seededContext('https://a.example/cb')
    openModal(context)
    typeDraft('https://mine.example/cb')
    act(() => {
      pushRemove()
    })

    expect(notice()?.textContent).toContain('Deleted elsewhere')
    expect(saveButton().disabled).toBe(true)
    expect(saveButton().textContent?.trim()).toBe('Deleted')
    expect(valueInput().value).toBe('https://mine.example/cb')
  })

  it('takes the row into focus on open, lets it go on close, and asks before discarding a changed draft', () => {
    const { context, focus } = seededContext('https://a.example/cb')
    openModal(context)
    expect(focus).toEqual([ROW_KEY])
    typeDraft('https://mine.example/cb')

    fireEvent.click(byId('modal-close') as Element)
    expect(byId('modal-confirm-discard')).not.toBeNull()

    fireEvent.click(byId('modal-confirm-discard') as Element)
    expect(byId('modal')).toBeNull()
    expect(focus).toEqual([ROW_KEY, ''])
  })

  it('sends the address trimmed of the spaces at its edges', () => {
    const { context, sent } = seededContext('https://a.example/cb')
    openModal(context)
    typeDraft('  https://mine.example/cb  ')
    fireEvent.click(saveButton())
    expect(sent).toHaveLength(1)
    expect(sent[0]?.payload).toMatchObject({ value: 'https://mine.example/cb' })
  })

  it('closes a pristine edit on Save without a request', () => {
    const { context, sent } = seededContext('https://a.example/cb')
    openModal(context)

    fireEvent.submit(valueInput().form as HTMLFormElement)

    expect(sent).toHaveLength(0)
    expect(byId('modal')).toBeNull()
  })

  it('locks the edit modal until the address save settles, then retries after refusal', async () => {
    const { context, sent, answer } = seededContext('https://a.example/cb')
    openModal(context)
    typeDraft('https://mine.example/cb')

    const input = valueInput()
    const form = input.form as HTMLFormElement
    const fieldset = document.querySelector(
      '[data-id="modal"] .modal-body > fieldset',
    ) as HTMLFieldSetElement
    const modal = byId('modal') as HTMLElement
    const close = byId('modal-close') as HTMLButtonElement
    const cancel = Array.from(
      modal.querySelectorAll<HTMLButtonElement>('button'),
    ).find(
      (button) => button.textContent?.trim() === 'Cancel',
    ) as HTMLButtonElement

    fireEvent.click(saveButton())
    expect(sent).toHaveLength(1)
    expect(fieldset.disabled).toBe(true)
    expect(input.matches(':disabled')).toBe(true)
    expect(cancel.matches(':disabled')).toBe(true)
    expect(close.disabled).toBe(true)

    fireEvent.click(saveButton())
    fireEvent.submit(form)
    fireEvent.click(cancel)
    fireEvent.click(close)
    fireEvent.keyDown(modal, { key: 'Escape' })
    fireEvent.click(modal)
    expect(sent).toHaveLength(1)
    expect(byId('modal')).toBe(modal)
    expect(valueInput()).toBe(input)
    expect(input.form).toBe(form)
    expect(input.value).toBe('https://mine.example/cb')

    await act(async () => {
      answer('fail')
      for (let tick = 0; tick < 4; tick += 1) await Promise.resolve()
    })
    expect(fieldset.disabled).toBe(false)
    expect(input.matches(':disabled')).toBe(false)
    expect(cancel.matches(':disabled')).toBe(false)
    expect(input.value).toBe('https://mine.example/cb')
    expect(byId('hilos-action-error')?.textContent).toContain(
      'The address refused the reset.',
    )

    fireEvent.submit(form)
    expect(sent).toHaveLength(2)
    expect(fieldset.disabled).toBe(true)
    await act(async () => {
      answer('success')
      for (let tick = 0; tick < 4; tick += 1) await Promise.resolve()
    })
    expect(byId('modal')).toBeNull()
  })
})

describe('HilosSecurityOauthPage return-address reset dialog', () => {
  function renderPage(context: HilosSecurityOauthContext): void {
    render(
      <HilosRouterContext.Provider value={router()}>
        <HilosSecurityOauthPage context={context} />
      </HilosRouterContext.Provider>,
    )
  }

  function resetButton(): HTMLButtonElement {
    return byId('hilos-oauth-redirect-reset') as HTMLButtonElement
  }

  function confirmButton(): HTMLButtonElement {
    return byId('hilos-oauth-redirect-reset-confirm') as HTMLButtonElement
  }

  function cancelButton(): HTMLButtonElement {
    return Array.from(
      document.querySelectorAll<HTMLButtonElement>('[data-id="modal"] button'),
    ).find(
      (button) => button.textContent?.trim() === 'Cancel',
    ) as HTMLButtonElement
  }

  function openReset(context: HilosSecurityOauthContext): void {
    renderPage(context)
    fireEvent.click(resetButton())
  }

  async function reply(
    answer: (outcome: 'success' | 'fail') => void,
    outcome: 'success' | 'fail',
  ): Promise<void> {
    await act(async () => {
      answer(outcome)
      await Promise.resolve()
    })
  }

  registerOauthRedirectResetCases({ expect, it, vi }, async (initial) => {
    const backend = seededContext(initial)
    const nav = router()
    const view = (context: HilosSecurityOauthContext) => (
      <HilosRouterContext.Provider value={nav}>
        <HilosSecurityOauthPage context={context} />
      </HilosRouterContext.Provider>
    )
    const wrapper = render(view(backend.context))
    return {
      root: document.body,
      async run(operation) {
        await act(async () => operation())
      },
      typeDraft,
      async replaceContext(value) {
        const next = seededContext(value)
        wrapper.rerender(view(next.context))
        return next.focus
      },
      focus: backend.focus,
      sent: backend.sent,
      pushUpdate: backend.pushUpdate,
      answer: (outcome, requestId) => backend.answer(outcome, requestId),
      leave: () => backend.context.scopes.openPage(HilosPages.SECURITY),
      revisit: () => backend.context.scopes.openPage(HilosPages.SECURITY_OAUTH),
    }
  })

  it('opens on ↺ with the row in focus and sends nothing', () => {
    const { context, sent, focus } = seededContext('https://a.example/cb')
    openReset(context)

    expect(byId('modal')?.textContent).toContain('Reset · Return address')
    expect(focus).toEqual([ROW_KEY])
    expect(sent).toEqual([])
  })

  it('shows the address now and where it goes back to', () => {
    const { context } = seededContext('https://a.example/cb')
    openReset(context)

    expect(byId('hilos-oauth-redirect-reset-now')?.textContent?.trim()).toBe(
      'https://a.example/cb',
    )
    expect(
      byId('hilos-oauth-redirect-reset-default')?.textContent?.trim(),
    ).toBe('— Default')
    const reset = byId('hilos-oauth-redirect-reset') as HTMLButtonElement
    expect(reset.title).toBe('Reset to default')
    expect(reset.getAttribute('aria-label')).toBe('Reset to default')
  })

  it.each([
    {
      value: 'https://env.example/cb',
      source: 'env',
      set: true,
      expected: 'https://env.example/cb From env',
    },
    { value: '', source: 'default', set: false, expected: '— Default' },
    { value: '', source: 'env', set: false, expected: '— From env' },
  ])(
    'shows fallback $value from $source',
    ({ value, source, set, expected }) => {
      const { context, pushUpdate } = seededContext('https://a.example/cb')
      openReset(context)
      act(() => {
        pushUpdate('https://a.example/cb', 'db', {
          defaultValue: value,
          defaultSource: source,
          defaultSetState: set,
        })
      })
      expect(
        byId('hilos-oauth-redirect-reset-default')?.textContent?.trim(),
      ).toBe(expected)
    },
  )

  it('updates fallback value and source in the open dialog', () => {
    const { context, pushUpdate } = seededContext('https://a.example/cb')
    openReset(context)
    act(() => {
      pushUpdate('https://b.example/cb', 'db', {
        defaultValue: 'https://env.example/cb',
        defaultSource: 'env',
        defaultSetState: true,
      })
    })
    expect(byId('hilos-oauth-redirect-reset-now')?.textContent?.trim()).toBe(
      'https://b.example/cb',
    )
    expect(
      byId('hilos-oauth-redirect-reset-default')?.textContent?.trim(),
    ).toBe('https://env.example/cb From env')
  })

  it.each([true, false])('keeps a hidden fallback hidden (%s)', (set) => {
    const { context, pushUpdate } = seededContext('https://a.example/cb')
    openReset(context)
    act(() => {
      pushUpdate('https://a.example/cb', 'db', {
        defaultValue: { _hidden: true },
        defaultSource: 'env',
        defaultSetState: set,
      })
    })
    const fallback = byId('hilos-oauth-redirect-reset-default')
    expect(fallback?.querySelector('[data-id="hilos-hidden"]')).not.toBeNull()
    expect(fallback?.textContent).not.toContain('[object Object]')
    expect(fallback?.textContent).not.toContain('Not set')
  })

  it('Reset sends the reset and closes on success, letting the row go', async () => {
    const { context, sent, focus, answer } = seededContext(
      'https://a.example/cb',
    )
    openReset(context)

    fireEvent.click(confirmButton())
    expect(sent.map(({ action, payload }) => ({ action, payload }))).toEqual([
      { action: 'security_oauth_redirect_reset', payload: {} },
    ])

    await reply(answer, 'success')
    expect(byId('modal')).toBeNull()
    expect(focus).toEqual([ROW_KEY, ''])
  })

  it('Cancel sends nothing and lets the row go', () => {
    const { context, sent, focus } = seededContext('https://a.example/cb')
    openReset(context)

    fireEvent.click(cancelButton())

    expect(byId('modal')).toBeNull()
    expect(sent).toEqual([])
    expect(focus).toEqual([ROW_KEY, ''])
  })

  it('keeps the dialog open with the refusal on a failed reset', async () => {
    const { context, answer } = seededContext('https://a.example/cb')
    openReset(context)

    fireEvent.click(confirmButton())
    await reply(answer, 'fail')

    expect(byId('modal')).not.toBeNull()
    expect(byId('hilos-action-error')?.textContent).toContain(
      'The address refused the reset.',
    )
  })

  it('says a reset elsewhere and locks Reset', () => {
    const { context, pushUpdate } = seededContext('https://a.example/cb')
    openReset(context)
    expect(byId('hilos-oauth-redirect-reset-gone')).toBeNull()

    act(() => {
      pushUpdate('https://env.example/cb', 'env')
    })

    expect(byId('hilos-oauth-redirect-reset-gone')?.textContent?.trim()).toBe(
      'Already reset elsewhere.',
    )
    expect(byId('hilos-oauth-redirect-reset-now')?.textContent?.trim()).toBe(
      'https://env.example/cb',
    )
    expect(confirmButton().disabled).toBe(true)
  })

  it('locks ↺ while the address is not set in admin', () => {
    const { context } = seededContext('')
    renderPage(context)

    expect(resetButton().disabled).toBe(true)
  })
})

describe('HilosSecurityOauthPage provider secret links', () => {
  afterEach(cleanup)

  it('shows both secret states with a normal Service keys link and sends no action', () => {
    const { context, sent } = seededContext('https://a.example/cb', {
      'oauth:google': false,
    })
    const view = renderServiceKeysNeighbor(
      oauthPath,
      () => <HilosSecurityOauthPage context={context} />,
      true,
    )
    const githubLink = view.container.querySelector(
      '[data-id="hilos-oauth-provider-integrations-oauth:github"]',
    ) as HTMLAnchorElement
    const googleLink = view.container.querySelector(
      '[data-id="hilos-oauth-provider-integrations-oauth:google"]',
    ) as HTMLAnchorElement

    expect(githubLink.getAttribute('href')).toBe('/hilos/integrations/secrets')
    expect(githubLink.textContent?.trim()).toBe('in Integrations')
    expect(googleLink.getAttribute('href')).toBe('/hilos/integrations/secrets')
    expect(googleLink.textContent?.trim()).toBe('in Integrations')
    expect(view.container.textContent).toContain('Set')
    expect(view.container.textContent).toContain('Not set')
    expect(
      view.container.querySelectorAll(
        '[data-id="hilos-oauth-provider-integrations-oauth:github"]',
      ),
    ).toHaveLength(2)

    fireEvent.click(githubLink)
    expect(view.router.currentPath.get()).toBe('/hilos/integrations/secrets')
    expect(sent).toEqual([])
  })

  it('keeps secret status when Service keys has a route but no project view', () => {
    const { context } = seededContext('https://a.example/cb')
    const view = renderServiceKeysNeighbor(
      oauthPath,
      () => <HilosSecurityOauthPage context={context} />,
      false,
    )

    expect(view.router.resolvePath(HilosPages.INTEGRATIONS_SECRETS)).toBe(
      '/hilos/integrations/secrets',
    )
    expect(view.container.textContent).toContain('Set')
    expect(
      view.container.querySelector(
        '[data-id="hilos-oauth-provider-integrations-oauth:github"]',
      ),
    ).toBeNull()
  })
})

describe('HilosSecurityOauthPage in the admin view mode', () => {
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

  function resetButton(): HTMLButtonElement {
    return byId('hilos-oauth-redirect-reset') as HTMLButtonElement
  }

  function confirmButton(): HTMLButtonElement {
    return byId('hilos-oauth-redirect-reset-confirm') as HTMLButtonElement
  }

  it('a viewer opens return address edit, sees the hidden mark instead of an input, and closes via Cancel', () => {
    const { context, sent } = seededContext({ _hidden: true })
    bindSession(context.scopes).handshake(null, true)
    openModal(context)

    expect(byId('hilos-oauth-redirect-input')).toBeNull()
    expect(byId('hilos-hidden')).not.toBeNull()
    expect(saveButton().disabled).toBe(true)

    fireEvent.click(saveButton())
    expect(sent).toEqual([])

    const cancel = Array.from(
      document.querySelectorAll<HTMLButtonElement>('[data-id="modal"] button'),
    ).find((button) => button.textContent?.trim() === 'Cancel')
    expect(cancel?.disabled).toBe(false)
    fireEvent.click(cancel as HTMLElement)

    expect(byId('modal')).toBeNull()
  })

  it('a viewer opens return address reset, finds confirm disabled, and closes via Cancel', () => {
    const { context, sent } = seededContext({ _hidden: true })
    bindSession(context.scopes).handshake(null, true)
    render(
      <HilosRouterContext.Provider value={router()}>
        <HilosSecurityOauthPage context={context} />
      </HilosRouterContext.Provider>,
    )

    expect(
      document.querySelector(
        'code[data-id="hilos-oauth-redirect-value"] [data-id="hilos-hidden"]',
      ),
    ).not.toBeNull()

    expect(resetButton().disabled).toBe(false)
    fireEvent.click(resetButton())

    expect(
      byId('hilos-oauth-redirect-reset-now')?.querySelector(
        '[data-id="hilos-hidden"]',
      ),
    ).not.toBeNull()
    expect(confirmButton().disabled).toBe(true)
    expect(confirmButton().getAttribute('aria-describedby')).toContain(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )

    fireEvent.click(confirmButton())
    expect(sent).toEqual([])

    const cancel = Array.from(
      document.querySelectorAll<HTMLButtonElement>('[data-id="modal"] button'),
    ).find((button) => button.textContent?.trim() === 'Cancel')
    expect(cancel?.disabled).toBe(false)
    fireEvent.click(cancel as HTMLElement)

    expect(byId('modal')).toBeNull()
  })

  it('a viewer sees the provider configure link in place', () => {
    const { context, sent } = seededContext('https://a.example/cb')
    bindSession(context.scopes).handshake(null, true)
    const view = renderServiceKeysNeighbor(
      oauthPath,
      () => <HilosSecurityOauthPage context={context} />,
      true,
    )

    expect(
      document
        .querySelector('[data-id="hilos-oauth-provider-open-oauth:github"]')
        ?.getAttribute('href'),
    ).toBe('/hilos/security/oauth/provider/github')
    expect(
      document
        .querySelector('[data-id="hilos-oauth-provider-open-oauth:google"]')
        ?.getAttribute('href'),
    ).toBe('/hilos/security/oauth/provider/google')
    const integrationsLink = document.querySelector(
      '[data-id="hilos-oauth-provider-integrations-oauth:github"]',
    ) as HTMLAnchorElement
    expect(integrationsLink.getAttribute('href')).toBe(
      '/hilos/integrations/secrets',
    )
    fireEvent.click(integrationsLink)
    expect(view.router.currentPath.get()).toBe('/hilos/integrations/secrets')
    expect(sent).toEqual([])
  })

  it('an admin on a node in the mode has Save and Reset active', () => {
    const { context } = seededContext('https://a.example/cb')
    bindSession(context.scopes).handshake({ id: 1, admin: true }, true)
    openModal(context)

    typeDraft('https://mine.example/cb')
    expect(saveButton().disabled).toBe(false)
    expect(saveButton().getAttribute('aria-describedby')).toBeNull()

    const cancel = Array.from(
      document.querySelectorAll<HTMLButtonElement>('[data-id="modal"] button'),
    ).find((button) => button.textContent?.trim() === 'Cancel')
    fireEvent.click(cancel as HTMLElement)

    fireEvent.click(byId('modal-confirm-discard') as HTMLElement)

    fireEvent.click(resetButton())

    expect(confirmButton().disabled).toBe(false)
    expect(confirmButton().getAttribute('aria-describedby')).toBeNull()
  })
})
