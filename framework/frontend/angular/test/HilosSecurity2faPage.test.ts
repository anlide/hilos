// The Angular peer of vue/src/admin/security/HilosSecurity2faPage.test.ts:
// the two-step verification setting's edit modal on the shared row-edit helper
// (HIL-1134): it holds the setting row in focus, reloads a pristine edit when
// the value changes elsewhere and says so, shows the conflict chrome without
// Merge on a changed one (the live value in words) and answers Keep mine / Take
// theirs, and locks save as "Deleted" when the row goes. In the admin view
// mode a viewer's modal shows the hidden mark in place of the input with Save
// disabled, and an admin on the node keeps Save. The two first rows are
// switches (HIL-1303): the first, while on, opens the window that turns the
// factor off instead of moving, and off it dims and locks the rows below it.
import { TestBed, type ComponentFixture } from '@angular/core/testing'
import {
  ActionLifecycle,
  HIDDEN_VALUE,
  HilosPages,
  ScopeManager,
  bindAdminAccess,
  bindSessionScope,
  createSignal,
} from '@hilos/core/base'
import { HilosSecondFactorSettingKey } from '@hilos/core/admin/security'
import type {
  Hideable,
  HilosConnection,
  HilosRouter,
  PageRouteMatch,
  ProjectSignal,
} from '@hilos/core/base'
import type { HilosTwoFactorContext } from '@hilos/core/admin/security'

import { afterEach, describe, expect, it } from 'vitest'

import { HilosSecurity2faPage } from '../src/admin/security/HilosSecurity2faPage.js'
import { HILOS_ROUTER } from '../src/hilosRouterToken.js'

const SETTINGS_TABLE = 'hilosSecurityTwoFactor'
const ENABLED = HilosSecondFactorSettingKey.enabled
const FORGET = HilosSecondFactorSettingKey.forgetTrustsOnDisable
const REQUIRED = HilosSecondFactorSettingKey.required
const TRUST_DAYS = HilosSecondFactorSettingKey.trustDays

function router(): HilosRouter {
  return {
    currentRoute: createSignal<PageRouteMatch>({
      page: HilosPages.SECURITY_2FA,
      params: {},
      admin: true,
    }),
    currentPath: createSignal(''),
    currentTitle: createSignal(''),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: createSignal(undefined),
    dashboardSections: createSignal(undefined),
    resolvePath: () => undefined,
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

/** What the server says on a row below the first while the factor is off. */
const LOCKED_WHILE_OFF = 'Turn on two-step verification to change this setting.'

/**
 * A setting row's slot, with the given value and, below the first row while
 * the factor is off, the server's reason why it is locked.
 */
function settingSlot(
  rowKey: string,
  value: string,
  factorOn = true,
): Record<string, unknown> {
  return {
    rowKey,
    value,
    defaultValue:
      rowKey === REQUIRED
        ? 'none'
        : rowKey === ENABLED || rowKey === FORGET
          ? 'true'
          : '30',
    editDisabledReason:
      rowKey === ENABLED || factorOn ? null : LOCKED_WHILE_OFF,
  }
}

/** A setting row's slot as a viewer of the admin view mode is sent it. */
function hiddenSlot(rowKey: string): Record<string, unknown> {
  return { rowKey, value: { _hidden: true }, defaultValue: { _hidden: true } }
}

function seededContext(
  hiddenValues = false,
  enabled = 'true',
): {
  context: HilosTwoFactorContext
  pushUpdate: (
    rowKey: string,
    value: string,
    editDisabledReason?: Hideable<string | null>,
  ) => void
  pushRemove: (rowKey: string) => void
  answer: (outcome: 'success' | 'fail', reply?: unknown) => void
  sent: Array<{ action: string; payload: Record<string, unknown> }>
  focus: string[]
} {
  let settings = new Map<string, Record<string, unknown>>([
    [
      ENABLED,
      hiddenValues ? hiddenSlot(ENABLED) : settingSlot(ENABLED, enabled),
    ],
    [
      FORGET,
      hiddenValues
        ? hiddenSlot(FORGET)
        : settingSlot(FORGET, 'true', enabled === 'true'),
    ],
    [
      REQUIRED,
      hiddenValues
        ? hiddenSlot(REQUIRED)
        : settingSlot(REQUIRED, 'admins', enabled === 'true'),
    ],
    [
      TRUST_DAYS,
      hiddenValues
        ? hiddenSlot(TRUST_DAYS)
        : settingSlot(TRUST_DAYS, '30', enabled === 'true'),
    ],
  ])
  const focus: string[] = []
  const scopes = new ScopeManager()
  scopes.openPage(HilosPages.SECURITY_2FA)
  const windowListeners = new Set<(signal: { data: unknown }) => void>()
  const deltaListeners = new Set<(signal: { data: unknown }) => void>()
  const serveWindow = (tableKey: string): void => {
    const rows =
      tableKey === SETTINGS_TABLE
        ? [...settings].map(([rowKey, setting]) => ({
            rowKey,
            slots: { setting },
          }))
        : []
    const data = {
      page: HilosPages.SECURITY_2FA,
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
  const pushDelta = (data: Record<string, unknown>): void => {
    for (const listener of deltaListeners) {
      listener({
        data: {
          page: HilosPages.SECURITY_2FA,
          tableKey: SETTINGS_TABLE,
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
  const actions = new ActionLifecycle({
    sendAction: (
      action: string,
      payload: Record<string, unknown>,
      requestId?: string,
    ) => {
      sent.push({ action, payload, requestId })

      return true
    },
    on: (
      event: string,
      listener: (signal: Record<string, unknown>) => void,
    ) => {
      const listeners = replyListeners.get(event) ?? new Set()
      listeners.add(listener)
      replyListeners.set(event, listeners)

      return () => listeners.delete(listener)
    },
  } as unknown as ConstructorParameters<typeof ActionLifecycle>[0])

  return {
    context: {
      connection: connection as unknown as HilosTwoFactorContext['connection'],
      scopes,
      actions,
    },
    pushUpdate(
      rowKey: string,
      value: string,
      editDisabledReason?: Hideable<string | null>,
    ): void {
      const factorOn =
        (rowKey === ENABLED ? value : settings.get(ENABLED)?.value) !== 'false'
      const setting = settingSlot(rowKey, value, factorOn)
      if (editDisabledReason !== undefined) {
        setting.editDisabledReason = editDisabledReason
      }
      settings = new Map(settings).set(rowKey, setting)
      pushDelta({
        kind: 'row_updated',
        rowKey,
        row: { rowKey, slots: { setting } },
      })
      if (rowKey !== ENABLED) return
      // As the server does: the switch redraws every row it locks or frees.
      for (const [key, slot] of settings) {
        if (key === ENABLED || typeof slot.value !== 'string') continue
        const redrawn = settingSlot(key, slot.value, factorOn)
        settings = new Map(settings).set(key, redrawn)
        pushDelta({
          kind: 'row_updated',
          rowKey: key,
          row: { rowKey: key, slots: { setting: redrawn } },
        })
      }
    },
    pushRemove(rowKey: string): void {
      settings = new Map(settings)
      settings.delete(rowKey)
      pushDelta({ kind: 'row_removed', rowKey, reason: 'deleted' })
    },
    answer(outcome: 'success' | 'fail', reply?: unknown): void {
      const last = sent[sent.length - 1]
      const event = outcome === 'success' ? 'actionSuccess' : 'actionError'
      for (const listener of replyListeners.get(event) ?? []) {
        listener({
          kind: event,
          action: last?.action,
          requestId: last?.requestId,
          reason: 'The setting refused the write.',
          ...(reply !== undefined ? { reply } : {}),
        })
      }
    },
    sent,
    focus,
  }
}

function el(
  fixture: ComponentFixture<unknown>,
  id: string,
): HTMLElement | null {
  return (fixture.nativeElement as HTMLElement).querySelector(
    `[data-id="${id}"]`,
  )
}

function valueInput(
  fixture: ComponentFixture<unknown>,
): HTMLInputElement | HTMLSelectElement {
  return el(fixture, 'hilos-2fa-input') as HTMLInputElement | HTMLSelectElement
}

function saveButton(fixture: ComponentFixture<unknown>): HTMLButtonElement {
  return el(fixture, 'hilos-2fa-save') as HTMLButtonElement
}

function notice(fixture: ComponentFixture<unknown>): HTMLElement | null {
  return el(fixture, 'hilos-2fa-edit-notice')
}

function typeDraft(fixture: ComponentFixture<unknown>, text: string): void {
  const input = valueInput(fixture)
  input.value = text
  input.dispatchEvent(
    new Event(input instanceof HTMLSelectElement ? 'change' : 'input', {
      bubbles: true,
    }),
  )
  fixture.detectChanges()
}

/**
 * Mount the page and open the modal of one setting. The row's controls stand
 * in the document twice — the table and the narrow-screen card — so the button
 * is looked up through the table.
 */
function openModal(
  context: HilosTwoFactorContext,
  rowKey: string,
): ComponentFixture<HilosSecurity2faPage> {
  TestBed.configureTestingModule({
    providers: [{ provide: HILOS_ROUTER, useValue: router() }],
  })
  const fixture = TestBed.createComponent(HilosSecurity2faPage)
  fixture.componentRef.setInput('context', context)
  fixture.detectChanges()
  ;(fixture.nativeElement as HTMLElement)
    .querySelector<HTMLElement>(`table [data-id="hilos-2fa-edit-${rowKey}"]`)
    ?.click()
  fixture.detectChanges()

  return fixture
}

describe('HilosSecurity2faPage setting modal', () => {
  it('renders a nondefault required choice, follows its live update and reopens on it', () => {
    const { context, pushUpdate } = seededContext()
    const fixture = openModal(context, REQUIRED)
    const select = () => valueInput(fixture) as HTMLSelectElement
    expect(select().value).toBe('admins')
    expect(select().selectedOptions[0]?.value).toBe('admins')
    pushUpdate(REQUIRED, 'everyone')
    fixture.detectChanges()
    expect(select().value).toBe('everyone')
    expect(select().selectedOptions[0]?.value).toBe('everyone')
    el(fixture, 'modal-close')?.click()
    fixture.detectChanges()
    expect(el(fixture, 'modal')).toBeNull()
    ;(fixture.nativeElement as HTMLElement)
      .querySelector<HTMLElement>(
        `table [data-id="hilos-2fa-edit-${REQUIRED}"]`,
      )
      ?.click()
    fixture.detectChanges()
    expect(select().value).toBe('everyone')
    expect(saveButton(fixture).disabled).toBe(true)
  })

  it('opens on the live value with save locked, the message line empty, and the row in focus', () => {
    const { context, focus } = seededContext()
    const fixture = openModal(context, TRUST_DAYS)

    expect(valueInput(fixture).value).toBe('30')
    expect(saveButton(fixture).disabled).toBe(true)
    expect(notice(fixture)).toBeNull()
    expect(focus).toEqual([TRUST_DAYS])
  })

  it('sends nothing on Enter while a conflict stands', () => {
    const { context, pushUpdate, sent } = seededContext()
    const fixture = openModal(context, REQUIRED)
    typeDraft(fixture, 'everyone')
    pushUpdate(REQUIRED, 'none')
    fixture.detectChanges()

    valueInput(fixture).form?.dispatchEvent(
      new Event('submit', { cancelable: true }),
    )
    fixture.detectChanges()

    expect(sent).toHaveLength(0)
    expect(el(fixture, 'conflict-badge')).not.toBeNull()
  })

  it('reloads a pristine edit when the value changes elsewhere and says so', () => {
    const { context, pushUpdate } = seededContext()
    const fixture = openModal(context, TRUST_DAYS)

    pushUpdate(TRUST_DAYS, '14')
    fixture.detectChanges()

    expect(valueInput(fixture).value).toBe('14')
    expect(notice(fixture)?.textContent).toContain('Updated just now')
    expect(saveButton(fixture).disabled).toBe(true)
  })

  it('surfaces a conflict in words, without Merge, and Keep mine sends mine', () => {
    const { context, pushUpdate, sent } = seededContext()
    const fixture = openModal(context, REQUIRED)
    typeDraft(fixture, 'everyone')
    expect(saveButton(fixture).disabled).toBe(false)

    pushUpdate(REQUIRED, 'none')
    fixture.detectChanges()

    expect(el(fixture, 'conflict-badge')).not.toBeNull()
    expect(notice(fixture)?.textContent).toContain(
      'Changed elsewhere to "Nobody"',
    )
    expect(el(fixture, 'conflict-merge')).toBeNull()
    expect(saveButton(fixture).disabled).toBe(true)

    el(fixture, 'conflict-accept-mine')?.click()
    fixture.detectChanges()
    saveButton(fixture).click()
    fixture.detectChanges()
    expect(sent).toHaveLength(1)
    expect(sent[0]?.action).toBe('security_2fa_setting_set')
    expect(sent[0]?.payload).toMatchObject({ key: REQUIRED, value: 'everyone' })
  })

  it('Take theirs puts the live value in, says so, and locks save', () => {
    const { context, pushUpdate } = seededContext()
    const fixture = openModal(context, REQUIRED)
    typeDraft(fixture, 'everyone')
    pushUpdate(REQUIRED, 'none')
    fixture.detectChanges()

    el(fixture, 'conflict-accept-theirs')?.click()
    fixture.detectChanges()

    expect(valueInput(fixture).value).toBe('none')
    expect(notice(fixture)?.textContent).toContain('Updated just now')
    expect(saveButton(fixture).disabled).toBe(true)
  })

  it('locks save as Deleted and keeps the draft when the row goes, and lets the row go on close', () => {
    const { context, pushRemove, focus, sent } = seededContext()
    const fixture = openModal(context, REQUIRED)
    typeDraft(fixture, 'everyone')
    pushRemove(REQUIRED)
    fixture.detectChanges()

    expect(notice(fixture)?.textContent).toContain('Deleted elsewhere')
    expect(saveButton(fixture).textContent?.trim()).toBe('Deleted')
    expect(saveButton(fixture).disabled).toBe(true)
    expect(valueInput(fixture).value).toBe('everyone')
    const field = valueInput(fixture)
    saveButton(fixture).click()
    field.form?.dispatchEvent(new Event('submit', { cancelable: true }))
    fixture.detectChanges()
    expect(sent).toHaveLength(0)

    el(fixture, 'modal-close')?.click()
    fixture.detectChanges()
    expect(el(fixture, 'modal-confirm')?.getAttribute('aria-label')).toBe(
      'Discard changes?',
    )
    expect(el(fixture, 'modal')).not.toBeNull()
    expect(valueInput(fixture)).toBe(field)
    expect(valueInput(fixture).value).toBe('everyone')
    expect(focus).toEqual([REQUIRED])
    el(fixture, 'modal-confirm-cancel')?.click()
    fixture.detectChanges()
    expect(el(fixture, 'modal-confirm')).toBeNull()
    expect(el(fixture, 'modal')).not.toBeNull()
    expect(valueInput(fixture)).toBe(field)
    expect(valueInput(fixture).value).toBe('everyone')
    expect(focus).toEqual([REQUIRED])

    el(fixture, 'modal-close')?.click()
    fixture.detectChanges()
    expect(el(fixture, 'modal-confirm-discard')).not.toBeNull()
    el(fixture, 'modal-confirm-discard')?.click()
    fixture.detectChanges()
    expect(el(fixture, 'modal')).toBeNull()
    expect(focus).toEqual([REQUIRED, ''])
    expect(sent).toHaveLength(0)
  })

  it('asks before discarding a changed draft, and closes a pristine one on Save without a request', () => {
    const { context, sent } = seededContext()
    const fixture = openModal(context, TRUST_DAYS)
    typeDraft(fixture, '7')

    el(fixture, 'modal-close')?.click()
    fixture.detectChanges()
    expect(el(fixture, 'modal-confirm-discard')).not.toBeNull()
    el(fixture, 'modal-confirm-discard')?.click()
    fixture.detectChanges()
    expect(el(fixture, 'modal')).toBeNull()
    ;(fixture.nativeElement as HTMLElement)
      .querySelector<HTMLElement>(
        `table [data-id="hilos-2fa-edit-${TRUST_DAYS}"]`,
      )
      ?.click()
    fixture.detectChanges()
    valueInput(fixture).form?.dispatchEvent(
      new Event('submit', { cancelable: true }),
    )
    fixture.detectChanges()
    expect(sent).toHaveLength(0)
    expect(el(fixture, 'modal')).toBeNull()
  })

  it('locks the setting modal through a refused save and closes after a successful retry', async () => {
    const world = seededContext()
    const fixture = openModal(world.context, TRUST_DAYS)
    typeDraft(fixture, '31')
    const field = valueInput(fixture)
    const modal = el(fixture, 'modal')!

    saveButton(fixture).click()
    fixture.detectChanges()

    const close = el(fixture, 'modal-close') as HTMLButtonElement
    const cancel = Array.from(
      modal.querySelectorAll<HTMLButtonElement>('button'),
    ).find((button) => button.textContent?.trim() === 'Cancel')!
    expect(world.sent).toHaveLength(1)
    expect(field.matches(':disabled')).toBe(true)
    expect(valueInput(fixture)).toBe(field)
    expect(field.value).toBe('31')
    expect(close.disabled).toBe(true)
    expect(cancel.disabled).toBe(true)

    close.click()
    cancel.click()
    modal.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    modal.click()
    fixture.detectChanges()
    expect(el(fixture, 'modal')).toBe(modal)
    expect(el(fixture, 'modal-confirm')).toBeNull()

    world.answer('fail')
    await new Promise((resolve) => setTimeout(resolve, 0))
    fixture.detectChanges()
    expect(el(fixture, 'modal')).toBe(modal)
    expect(valueInput(fixture)).toBe(field)
    expect(field.value).toBe('31')
    expect(field.matches(':disabled')).toBe(false)
    expect(close.disabled).toBe(false)
    expect(cancel.disabled).toBe(false)
    expect(el(fixture, 'modal-confirm')).toBeNull()

    saveButton(fixture).click()
    fixture.detectChanges()
    expect(world.sent).toHaveLength(2)
    world.answer('success')
    await new Promise((resolve) => setTimeout(resolve, 0))
    fixture.detectChanges()
    expect(el(fixture, 'modal')).toBeNull()
  })
})

describe('HilosSecurity2faPage', () => {
  it('no longer carries the operations that ask for confirmation (HIL-1204)', () => {
    const { context } = seededContext()
    TestBed.configureTestingModule({
      providers: [{ provide: HILOS_ROUTER, useValue: router() }],
    })
    const fixture = TestBed.createComponent(HilosSecurity2faPage)
    fixture.componentRef.setInput('context', context)
    fixture.detectChanges()

    expect(el(fixture, 'hilos-step-up-table')).toBeNull()
  })
})

/** Mount the page over a context. */
function mountPage(
  context: HilosTwoFactorContext,
): ComponentFixture<HilosSecurity2faPage> {
  TestBed.configureTestingModule({
    providers: [{ provide: HILOS_ROUTER, useValue: router() }],
  })
  const fixture = TestBed.createComponent(HilosSecurity2faPage)
  fixture.componentRef.setInput('context', context)
  fixture.detectChanges()

  return fixture
}

/** A row's control as the table draws it (the card draws it once more). */
function inTable<T extends HTMLElement>(
  fixture: ComponentFixture<unknown>,
  id: string,
): T {
  return (fixture.nativeElement as HTMLElement).querySelector(
    `table [data-id="${id}"]`,
  ) as T
}

/** Let a reply reach the window and the page. */
async function settle(fixture: ComponentFixture<unknown>): Promise<void> {
  await new Promise((resolve) => setTimeout(resolve, 0))
  fixture.detectChanges()
}

/** Click the first switch and answer the opening of its step. */
async function openDisable(
  fixture: ComponentFixture<unknown>,
  world: ReturnType<typeof seededContext>,
  required: boolean,
): Promise<void> {
  inTable(fixture, `hilos-2fa-switch-${ENABLED}`).click()
  fixture.detectChanges()
  world.answer('success', {
    required,
    purpose: 'turn the second factor off',
    method: 'password',
  })
  await settle(fixture)
}

describe('HilosSecurity2faPage switches', () => {
  it('draws the two first rows as switches without a pencil, the rest with one', () => {
    const fixture = mountPage(seededContext().context)

    const first = inTable<HTMLInputElement>(
      fixture,
      `hilos-2fa-switch-${ENABLED}`,
    )
    expect(first.checked).toBe(true)
    expect(first.getAttribute('aria-label')).toBe('Two-factor enabled')
    expect(
      inTable<HTMLInputElement>(fixture, `hilos-2fa-switch-${FORGET}`).checked,
    ).toBe(true)
    expect(inTable(fixture, `hilos-2fa-edit-${ENABLED}`)).toBeNull()
    expect(inTable(fixture, `hilos-2fa-edit-${FORGET}`)).toBeNull()
    expect(inTable(fixture, `hilos-2fa-value-${ENABLED}`)).toBeNull()
    expect(inTable(fixture, `hilos-2fa-edit-${REQUIRED}`)).not.toBeNull()
  })

  it('sets the second switch by one write and moves it only with the row', async () => {
    const world = seededContext()
    const fixture = mountPage(world.context)

    inTable(fixture, `hilos-2fa-switch-${FORGET}`).click()
    fixture.detectChanges()
    expect(world.sent).toEqual([
      expect.objectContaining({
        action: 'security_2fa_switch_set',
        payload: { key: FORGET, enabled: false },
      }),
    ])
    expect(
      inTable<HTMLInputElement>(fixture, `hilos-2fa-switch-${FORGET}`).checked,
    ).toBe(true)

    world.answer('success')
    await settle(fixture)
    world.pushUpdate(FORGET, 'false')
    fixture.detectChanges()
    expect(
      inTable<HTMLInputElement>(fixture, `hilos-2fa-switch-${FORGET}`).checked,
    ).toBe(false)
  })

  it('turns the factor back on by one write, with no window', () => {
    const world = seededContext(false, 'false')
    const fixture = mountPage(world.context)

    inTable(fixture, `hilos-2fa-switch-${ENABLED}`).click()
    fixture.detectChanges()

    expect(world.sent).toEqual([
      expect.objectContaining({
        action: 'security_2fa_switch_set',
        payload: { key: ENABLED, enabled: true },
      }),
    ])
    expect(el(fixture, 'hilos-2fa-disable-window')).toBeNull()
  })

  it('dims the rows below the first and locks their pencils and the second switch while off', () => {
    const world = seededContext(false, 'false')
    const fixture = mountPage(world.context)

    expect(
      inTable<HTMLInputElement>(fixture, `hilos-2fa-switch-${ENABLED}`)
        .disabled,
    ).toBe(false)
    expect(
      inTable<HTMLInputElement>(fixture, `hilos-2fa-switch-${FORGET}`).disabled,
    ).toBe(true)
    expect(
      inTable<HTMLButtonElement>(fixture, `hilos-2fa-edit-${REQUIRED}`)
        .disabled,
    ).toBe(true)
    expect(
      inTable(fixture, `hilos-2fa-value-${TRUST_DAYS}`).classList.contains(
        'opacity-50',
      ),
    ).toBe(true)

    world.pushUpdate(ENABLED, 'true')
    fixture.detectChanges()
    expect(
      inTable<HTMLInputElement>(fixture, `hilos-2fa-switch-${FORGET}`).disabled,
    ).toBe(false)
    expect(
      inTable<HTMLButtonElement>(fixture, `hilos-2fa-edit-${REQUIRED}`)
        .disabled,
    ).toBe(false)
    expect(
      inTable(fixture, `hilos-2fa-value-${TRUST_DAYS}`).classList.contains(
        'opacity-50',
      ),
    ).toBe(false)
  })
})

describe('HilosSecurity2faPage locked pencil reason', () => {
  /** Find the controls in one of the table's two projections. */
  function pencil(
    fixture: ComponentFixture<unknown>,
    projection: 'table' | 'card',
    rowKey = REQUIRED,
  ): HTMLButtonElement {
    const root = fixture.nativeElement as HTMLElement
    const selector =
      projection === 'table' ? 'table' : '[data-id="hilos-table-cards"]'
    return root.querySelector<HTMLButtonElement>(
      `${selector} [data-id="hilos-2fa-edit-${rowKey}"]`,
    )!
  }

  /** The explanation lives outside both the page and the native opener. */
  function explanation(id: string): HTMLElement | null {
    return document.querySelector(`[data-id="${id}"]`)
  }

  it.each(['table', 'card'] as const)(
    'explains the locked pencil in the %s without opening an edit or sending a write',
    (projection) => {
      const world = seededContext(false, 'false')
      const fixture = mountPage(world.context)
      document.body.append(fixture.nativeElement as HTMLElement)
      const edit = pencil(fixture, projection)
      const why = edit.parentElement!.querySelector<HTMLButtonElement>(
        '[data-id="hilos-action-reason"]',
      )!

      expect(edit.disabled).toBe(true)
      edit.click()
      fixture.detectChanges()
      expect(el(fixture, 'hilos-2fa-input')).toBeNull()
      expect(why.hidden).toBe(false)
      expect(why.type).toBe('button')
      expect(why.disabled).toBe(false)
      expect(why.getAttribute('aria-label')).toBe(
        'Why this action is unavailable',
      )
      why.focus()
      why.click()
      fixture.detectChanges()

      const dialog = explanation('modal')!
      expect(dialog.getAttribute('role')).toBe('dialog')
      expect(dialog.getAttribute('aria-label')).toBe('Action unavailable')
      expect(document.activeElement).toBe(dialog)
      expect(explanation('hilos-action-reason-body')?.textContent?.trim()).toBe(
        LOCKED_WHILE_OFF,
      )
      expect(el(fixture, 'hilos-2fa-input')).toBeNull()
      expect(world.sent).toEqual([])
      expect(world.focus).toEqual([])

      dialog.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }),
      )
      const close = explanation('hilos-action-reason-close')!
      close.focus()
      close.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Tab', bubbles: true }),
      )
      expect(dialog.contains(document.activeElement)).toBe(true)
      dialog.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
      )
      fixture.detectChanges()
      expect(explanation('modal')).toBeNull()
      expect(document.activeElement).toBe(why)
      expect(world.sent).toEqual([])
      fixture.destroy()
    },
  )

  it('follows the live server lock and preserves an open explanation when editing becomes available', () => {
    const world = seededContext(false, 'false')
    const fixture = mountPage(world.context)
    const why = pencil(
      fixture,
      'table',
    ).parentElement!.querySelector<HTMLButtonElement>(
      '[data-id="hilos-action-reason"]',
    )!
    why.click()
    fixture.detectChanges()
    const dialog = explanation('modal')

    world.pushUpdate(ENABLED, 'true')
    fixture.detectChanges()
    for (const projection of ['table', 'card'] as const) {
      const edit = pencil(fixture, projection)
      expect(edit.disabled).toBe(false)
      const opener = edit.parentElement!.querySelector<HTMLButtonElement>(
        '[data-id="hilos-action-reason"]',
      )!
      expect(opener.hidden).toBe(true)
      expect(opener.hasAttribute('title')).toBe(false)
    }
    expect(explanation('modal')).toBe(dialog)
    expect(explanation('hilos-action-reason-body')?.textContent?.trim()).toBe(
      LOCKED_WHILE_OFF,
    )
    explanation('hilos-action-reason-close')!.click()
    fixture.detectChanges()

    const nextReason = 'The administrator has paused changes to this setting.'
    world.pushUpdate(REQUIRED, 'admins', nextReason)
    fixture.detectChanges()
    expect(pencil(fixture, 'table').disabled).toBe(true)
    expect(why.hidden).toBe(false)
    why.click()
    fixture.detectChanges()
    expect(explanation('hilos-action-reason-body')?.textContent?.trim()).toBe(
      nextReason,
    )
    expect(world.sent).toEqual([])
    fixture.destroy()
  })

  it('offers no explanation on a switch or for a hidden reason that does not lock its pencil', () => {
    const world = seededContext()
    const fixture = mountPage(world.context)
    world.pushUpdate(REQUIRED, 'admins', HIDDEN_VALUE)
    fixture.detectChanges()
    for (const projection of ['table', 'card'] as const) {
      const edit = pencil(fixture, projection)
      const why = edit.parentElement!.querySelector<HTMLButtonElement>(
        '[data-id="hilos-action-reason"]',
      )!
      expect(edit.disabled).toBe(false)
      expect(why.hidden).toBe(true)
      expect(why.hasAttribute('title')).toBe(false)
      why.click()
    }
    for (const key of [ENABLED, FORGET]) {
      expect(
        inTable(fixture, `hilos-2fa-switch-${key}`)
          .closest('tr')
          ?.querySelector('[data-id="hilos-action-reason"]'),
      ).toBeNull()
    }
    fixture.detectChanges()
    expect(explanation('modal')).toBeNull()
    expect((fixture.nativeElement as HTMLElement).innerHTML).not.toContain(
      '_hidden',
    )
    expect((fixture.nativeElement as HTMLElement).innerHTML).not.toContain(
      '[object Object]',
    )
    expect(world.sent).toEqual([])
    fixture.destroy()
  })
})

describe('HilosSecurity2faPage turning the factor off', () => {
  it('holds the step-up form and close paths until a refusal lets it retry', async () => {
    const world = seededContext()
    const fixture = mountPage(world.context)
    await openDisable(fixture, world, true)

    const modal = el(fixture, 'modal')!
    const password = el(fixture, 'step-up-password') as HTMLInputElement
    password.value = 'secret'
    password.dispatchEvent(new Event('input'))
    const confirm = el(
      fixture,
      'hilos-2fa-disable-step-up-confirm',
    ) as HTMLButtonElement
    confirm.click()
    fixture.detectChanges()

    const close = el(fixture, 'modal-close') as HTMLButtonElement
    const cancel = el(fixture, 'hilos-2fa-disable-cancel') as HTMLButtonElement
    expect(world.sent).toHaveLength(2)
    expect(world.sent[1]).toMatchObject({
      action: 'hilos_step_up_confirm',
      payload: { operation: 'disable_second_factor', password: 'secret' },
    })
    expect(password.matches(':disabled')).toBe(true)
    expect(el(fixture, 'step-up-password')).toBe(password)
    expect(password.value).toBe('secret')
    expect(confirm.disabled).toBe(false)
    expect(confirm.matches(':disabled')).toBe(false)
    expect(confirm.getAttribute('aria-busy')).toBe('true')
    expect(close.disabled).toBe(true)
    expect(cancel.disabled).toBe(true)

    close.dispatchEvent(new MouseEvent('click', { bubbles: true }))
    cancel.dispatchEvent(new MouseEvent('click', { bubbles: true }))
    modal.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
    )
    modal.dispatchEvent(new MouseEvent('click', { bubbles: true }))
    confirm.click()
    password.form?.dispatchEvent(
      new Event('submit', { bubbles: true, cancelable: true }),
    )
    fixture.detectChanges()

    expect(world.sent).toHaveLength(2)
    expect(el(fixture, 'modal')).toBe(modal)
    expect(el(fixture, 'modal-confirm')).toBeNull()

    world.answer('fail')
    await settle(fixture)

    expect(el(fixture, 'modal')).toBe(modal)
    expect(el(fixture, 'modal-confirm')).toBeNull()
    expect(el(fixture, 'step-up-password')).toBe(password)
    expect(password.value).toBe('secret')
    expect(password.matches(':disabled')).toBe(false)
    expect(confirm.getAttribute('aria-busy')).toBeNull()
    expect(el(fixture, 'step-up-error')?.textContent).toContain(
      'The setting refused the write.',
    )

    confirm.click()
    fixture.detectChanges()
    expect(world.sent).toHaveLength(3)
    expect(world.sent[2]?.action).toBe('hilos_step_up_confirm')
    world.answer('success')
    await settle(fixture)

    expect(el(fixture, 'modal')).toBe(modal)
    expect(el(fixture, 'modal')?.textContent).toContain('Turn two-factor off')
    expect(el(fixture, 'hilos-2fa-disable-consequences')).not.toBeNull()
    expect(cancel.disabled).toBe(false)
    cancel.click()
    fixture.detectChanges()
    expect(el(fixture, 'hilos-2fa-disable-window')).toBeNull()
  })

  it('holds the consequences and close paths while disabling, then unlocks a refused retry', async () => {
    const world = seededContext()
    const fixture = mountPage(world.context)
    await openDisable(fixture, world, false)

    const modal = el(fixture, 'modal')!
    const consequences = el(fixture, 'hilos-2fa-disable-consequences')!
    const consequencesText = consequences.textContent
    const close = el(fixture, 'modal-close') as HTMLButtonElement
    const cancel = el(fixture, 'hilos-2fa-disable-cancel') as HTMLButtonElement
    const confirm = el(
      fixture,
      'hilos-2fa-disable-confirm',
    ) as HTMLButtonElement
    confirm.click()
    fixture.detectChanges()

    expect(world.sent).toHaveLength(2)
    expect(world.sent[1]).toMatchObject({
      action: 'security_2fa_switch_set',
      payload: { key: ENABLED, enabled: false },
    })
    expect(el(fixture, 'hilos-2fa-disable-consequences')).toBe(consequences)
    expect(consequences.textContent).toBe(consequencesText)
    expect(confirm.disabled).toBe(false)
    expect(confirm.matches(':disabled')).toBe(false)
    expect(confirm.getAttribute('aria-busy')).toBe('true')
    expect(close.disabled).toBe(true)
    expect(cancel.disabled).toBe(true)

    close.dispatchEvent(new MouseEvent('click', { bubbles: true }))
    cancel.dispatchEvent(new MouseEvent('click', { bubbles: true }))
    modal.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
    )
    modal.dispatchEvent(new MouseEvent('click', { bubbles: true }))
    confirm.click()
    fixture.detectChanges()

    expect(world.sent).toHaveLength(2)
    expect(el(fixture, 'modal')).toBe(modal)
    expect(el(fixture, 'hilos-2fa-disable-consequences')).toBe(consequences)
    expect(el(fixture, 'modal-confirm')).toBeNull()

    world.answer('fail')
    await settle(fixture)

    expect(el(fixture, 'modal')).toBe(modal)
    expect(el(fixture, 'hilos-2fa-disable-consequences')).toBe(consequences)
    expect(consequences.textContent).toBe(consequencesText)
    expect(el(fixture, 'hilos-2fa-disable-refusal')?.textContent).toContain(
      'The setting refused the write.',
    )
    expect(close.disabled).toBe(false)
    expect(cancel.disabled).toBe(false)
    expect(confirm.getAttribute('aria-busy')).toBeNull()

    confirm.click()
    fixture.detectChanges()
    expect(world.sent).toHaveLength(3)
    expect(world.sent[2]).toMatchObject({
      action: 'security_2fa_switch_set',
      payload: { key: ENABLED, enabled: false },
    })
    world.answer('success')
    await settle(fixture)
    expect(el(fixture, 'hilos-2fa-disable-window')).toBeNull()
  })

  it("opens the window instead of moving the switch: Confirm it's you, then what it does and Turn off", async () => {
    const world = seededContext()
    const fixture = mountPage(world.context)
    await openDisable(fixture, world, true)

    expect(world.sent[0]).toMatchObject({
      action: 'hilos_step_up_start',
      payload: { operation: 'disable_second_factor' },
    })
    expect(
      inTable<HTMLInputElement>(fixture, `hilos-2fa-switch-${ENABLED}`).checked,
    ).toBe(true)
    expect(el(fixture, 'modal')?.textContent).toContain("Confirm it's you")
    const password = el(fixture, 'step-up-password') as HTMLInputElement
    password.value = 'secret'
    password.dispatchEvent(new Event('input'))
    el(fixture, 'hilos-2fa-disable-step-up-confirm')?.click()
    fixture.detectChanges()
    expect(world.sent[1]).toMatchObject({
      action: 'hilos_step_up_confirm',
      payload: { operation: 'disable_second_factor', password: 'secret' },
    })

    world.answer('success')
    await settle(fixture)
    expect(el(fixture, 'modal')?.textContent).toContain('Turn two-factor off')
    const lines = Array.from(
      (fixture.nativeElement as HTMLElement).querySelectorAll(
        '[data-id="hilos-2fa-disable-consequences"] li',
      ),
    ).map((item) => item.textContent?.trim())
    expect(lines).toHaveLength(6)
    expect(lines[2]).toBe(
      'Trusted browsers are forgotten: once it is back on, they ask for the code again.',
    )

    el(fixture, 'hilos-2fa-disable-confirm')?.click()
    fixture.detectChanges()
    expect(world.sent[2]).toMatchObject({
      action: 'security_2fa_switch_set',
      payload: { key: ENABLED, enabled: false },
    })
    world.answer('success')
    await settle(fixture)
    expect(el(fixture, 'hilos-2fa-disable-window')).toBeNull()
  })

  it('keeps the window open with the refusal above the buttons', async () => {
    const world = seededContext()
    const fixture = mountPage(world.context)
    await openDisable(fixture, world, false)

    expect(el(fixture, 'hilos-2fa-disable-refusal')).toBeNull()
    el(fixture, 'hilos-2fa-disable-confirm')?.click()
    fixture.detectChanges()
    world.answer('fail')
    await settle(fixture)

    expect(el(fixture, 'hilos-2fa-disable-refusal')?.textContent).toContain(
      'The setting refused the write.',
    )
    expect(el(fixture, 'hilos-2fa-disable-confirm')).not.toBeNull()
  })

  it('says why the step could not open, with Cancel alone', async () => {
    const world = seededContext()
    const fixture = mountPage(world.context)
    inTable(fixture, `hilos-2fa-switch-${ENABLED}`).click()
    fixture.detectChanges()
    world.answer('fail')
    await settle(fixture)

    expect(el(fixture, 'hilos-2fa-disable-refusal')?.textContent).toContain(
      'The setting refused the write.',
    )
    expect(el(fixture, 'hilos-2fa-disable-confirm')).toBeNull()
    expect(el(fixture, 'hilos-2fa-disable-step-up-confirm')).toBeNull()
    el(fixture, 'hilos-2fa-disable-cancel')?.click()
    fixture.detectChanges()
    expect(el(fixture, 'hilos-2fa-disable-window')).toBeNull()
  })

  it('closes by itself once the first row says off, whoever wrote it', async () => {
    const world = seededContext()
    const fixture = mountPage(world.context)
    await openDisable(fixture, world, false)
    expect(el(fixture, 'hilos-2fa-disable-window')).not.toBeNull()

    world.pushUpdate(ENABLED, 'false')
    fixture.detectChanges()

    expect(el(fixture, 'hilos-2fa-disable-window')).toBeNull()
  })
})

describe('HilosSecurity2faPage in the admin view mode', () => {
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

  it('a viewer opens a setting edit, sees the hidden mark instead of an input, and closes via Cancel', () => {
    const { context, sent } = seededContext(true)
    bindSession(context.scopes).handshake(null, true)
    const fixture = openModal(context, REQUIRED)

    expect(el(fixture, 'hilos-2fa-input')).toBeNull()
    expect(
      el(fixture, 'modal')?.querySelector('[data-id="hilos-hidden"]'),
    ).not.toBeNull()
    expect(saveButton(fixture).disabled).toBe(true)
    saveButton(fixture).click()
    fixture.detectChanges()
    expect(sent).toEqual([])

    const cancel = Array.from(
      (
        fixture.nativeElement as HTMLElement
      ).querySelectorAll<HTMLButtonElement>('[data-id="modal"] button'),
    ).find((button) => button.textContent?.trim() === 'Cancel')
    expect(cancel?.disabled).toBe(false)
    cancel?.click()
    fixture.detectChanges()

    expect(el(fixture, 'modal-confirm-discard')).toBeNull()
    expect(el(fixture, 'modal')).toBeNull()
  })

  it('a viewer finds both switches locked, and the window does not open', () => {
    const { context, sent } = seededContext()
    bindSession(context.scopes).handshake(null, true)
    const fixture = mountPage(context)

    const first = inTable<HTMLInputElement>(
      fixture,
      `hilos-2fa-switch-${ENABLED}`,
    )
    expect(first.disabled).toBe(true)
    expect(
      inTable<HTMLInputElement>(fixture, `hilos-2fa-switch-${FORGET}`).disabled,
    ).toBe(true)
    first.click()
    fixture.detectChanges()
    expect(sent).toEqual([])
    expect(el(fixture, 'hilos-2fa-disable-window')).toBeNull()
  })

  it('an admin on a node in the mode has Save active after typing a draft', () => {
    const { context } = seededContext()
    bindSession(context.scopes).handshake({ id: 1, admin: true }, true)
    const fixture = openModal(context, REQUIRED)

    typeDraft(fixture, 'everyone')
    expect(saveButton(fixture).disabled).toBe(false)
    expect(saveButton(fixture).getAttribute('aria-describedby')).toBeNull()
  })
})
