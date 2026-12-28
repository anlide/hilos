import { type HilosServiceKeyRow } from '@hilos/core/admin/integrations'
import {
  createPageViewState,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  HilosPages,
  hilosToasts,
  resolveHilosPath,
} from '@hilos/core/base'
import {
  fireEvent,
  getAllByRole,
  getByLabelText,
  getByRole,
  queryByRole,
} from '@testing-library/dom'
import type * as Vitest from 'vitest'

import {
  coverageKey,
  envPreview,
  otherKey,
  outsideKey,
  providerKey,
  resetAction,
  resetInfoAction,
  serviceKeysBackend,
  serviceKeysPage,
  setAction,
} from './integrationsServiceKeysFixtures.js'
import { turnThePage } from './pageTurnFixtures.js'

type Runner = Pick<
  typeof Vitest,
  'afterEach' | 'describe' | 'expect' | 'it' | 'vi'
>

/** The real SDK component, with its own render and update lifecycle. */
export interface ServiceKeysView {
  readonly root: HTMLElement
  run(operation: () => void): Promise<void>
  unmount(): void
}

type Backend = ReturnType<typeof serviceKeysBackend>
type MountServiceKeys = (backend: Backend) => Promise<ServiceKeysView>

const envKey = { ...providerKey, source: 'env' } satisfies HilosServiceKeyRow
const unsetKey = { ...providerKey, source: 'none' } satisfies HilosServiceKeyRow
const warning = 'Signing in with Google will become unavailable.'
const warnedPreview = { ...envPreview, afterSource: 'none', warning } as const
const reason = 'Remove the value from the environment.'

const text = (node: Element | null) =>
  node?.textContent?.replace(/\s+/g, ' ').trim()

const part = <T extends HTMLElement = HTMLElement>(
  root: ParentNode,
  id: string,
) => root.querySelector<T>(`[data-id="integrations-service-key-${id}"]`)

const row = (root: ParentNode, key = providerKey.code) =>
  root.querySelector<HTMLElement>(
    `[data-id="hilos-table-row-${key}"]:has([data-id="integrations-service-key-code"])`,
  )
const dialog = () => getByRole(document.body, 'dialog')
const findDialog = () => queryByRole(document.body, 'dialog')
const button = (root: HTMLElement, name: string | RegExp) =>
  getByRole<HTMLButtonElement>(root, 'button', { name })
const confirmReset = () => button(dialog(), 'Reset')
const closeReset = () =>
  part<HTMLButtonElement>(dialog(), 'reset-close')!.click()
const openReset = (
  root: ParentNode,
  label = providerKey.label,
  code = providerKey.code,
) => button(row(root, code)!, `Reset ${label} to default`)
const why = (root: ParentNode) =>
  button(row(root)!, `Why reset is unavailable for ${providerKey.label}`)
const search = (root: ParentNode, value: string) =>
  fireEvent.input(
    root.querySelector<HTMLInputElement>('[data-id="hilos-table-search"]')!,
    {
      target: { value },
    },
  )
const source = (root: ParentNode, key = providerKey.code) =>
  text(part(row(root, key)!, 'source'))
const toasts = () =>
  hilosToasts.toasts.get().filter(({ severity }) => severity === 'success')

/**
 * Run one Service keys contract against each SDK's rendered view.
 *
 * @param sdk The SDK whose component is mounted.
 * @param runner That SDK's Vitest instance.
 * @param mount The native component lifecycle.
 * @param options Whether this view associates the warning with its Reset button.
 */
export function registerIntegrationsServiceKeysCases(
  sdk: string,
  runner: Runner,
  mount: MountServiceKeys,
  options: { describesResetWarning?: boolean } = {},
): void {
  const { afterEach, describe, expect, it, vi } = runner

  describe(`HilosIntegrationsSecretsPage on ${sdk}`, () => {
    const releases: (() => void)[] = []
    afterEach(() => {
      for (const release of releases.splice(0).reverse()) release()
      hilosToasts.clear()
    })

    async function open(
      rows: readonly HilosServiceKeyRow[],
      {
        viewer = false,
        sectionMounted = true,
        daemonMounted = true,
        settingsMounted = false,
      } = {},
    ) {
      const backend = serviceKeysBackend(viewer)
      releases.push(backend.dispose)
      const views = createPageViewState(backend.router)
      releases.push(views.dispose)
      views.setPages({
        [serviceKeysPage]: () => null,
        ...(sectionMounted
          ? { [HilosPages.SECURITY_OAUTH_PROVIDER]: () => null }
          : {}),
        ...(daemonMounted
          ? { [HilosPages.DAEMON_ENV_MISMATCH]: () => null }
          : {}),
        ...(settingsMounted ? { [HilosPages.SETTINGS]: () => null } : {}),
      })
      backend.answer(rows)
      const view = await mount(backend)
      releases.push(view.unmount)
      return { ...view, backend }
    }

    it.each([
      { sectionMounted: true, daemonMounted: false },
      { sectionMounted: false, daemonMounted: true },
    ])(
      'renders key metadata and links (section mounted=$sectionMounted, Daemon mounted=$daemonMounted)',
      async ({ sectionMounted, daemonMounted }) => {
        const unresolved = {
          ...otherKey,
          sectionParams: {},
          source: 'env',
          settable: false,
        } as const
        const { root, run, backend } = await open(
          [
            providerKey,
            unresolved,
            coverageKey,
            { ...outsideKey, code: 'EXPORT_KEY' },
          ],
          { sectionMounted, daemonMounted },
        )
        const heading = getByRole(root, 'heading', {
          level: 1,
          name: 'Integrations',
        })
        const tabs = getByRole(root, 'navigation', {
          name: 'Integrations pages',
        })
        expect(
          getByRole(tabs, 'link', { name: 'Service keys', current: 'page' }),
        ).toBeDefined()
        const table = getByRole(root, 'table', { name: 'Integrations' })
        expect(table.getAttribute('aria-labelledby')).toBe(heading.id)
        expect(
          getByRole(table, 'columnheader', { name: 'Key' }).getAttribute(
            'aria-sort',
          ),
        ).toBe('ascending')
        expect(
          getByRole(table, 'columnheader', { name: 'Used for' }),
        ).toBeDefined()
        expect(
          getByRole(table, 'columnheader', { name: 'Value' }),
        ).toBeDefined()

        const keyRow = row(table)!
        expect(text(part(keyRow, 'code'))).toBe(providerKey.code)
        expect(text(keyRow)).toContain(providerKey.label)
        expect(text(keyRow)).toContain(providerKey.service)
        expect(text(part(keyRow, 'section'))).toBe('Google')
        const sectionLink = queryByRole(keyRow, 'link', { name: 'Google' })
        expect(sectionLink?.getAttribute('href')).toBe(
          sectionMounted
            ? resolveHilosPath(HilosPages.SECURITY_OAUTH_PROVIDER, {
                providerId: 'google',
              })
            : undefined,
        )
        expect(text(part(row(table, unresolved.code)!, 'section'))).toBe(
          'GitHub',
        )
        expect(queryByRole(row(table, unresolved.code)!, 'link')).toBeNull()
        expect(queryByRole(row(table, unresolved.code)!, 'button')).toBeNull()
        expect(part(row(table, 'EXPORT_KEY')!, 'section')).toBeNull()

        const card = root.querySelector<HTMLElement>(
          `[data-id="hilos-table-card-${coverageKey.code}"]`,
        )!
        for (const location of [row(table, coverageKey.code)!, card]) {
          expect(text(part(location, 'value'))).toBe(
            'Set on 2 of 4 nodes · 1 node has not reported',
          )
          expect(text(part(location, 'source'))).toBe('From env')
          const link = location.querySelector('a')
          expect(text(link)).toBe(
            daemonMounted ? 'Environment differences' : undefined,
          )
          expect(link?.getAttribute('href')).toBe(
            daemonMounted
              ? resolveHilosPath(HilosPages.DAEMON_ENV_MISMATCH)
              : undefined,
          )
        }

        const sourceFilter = getByRole(root, 'listbox', { name: 'Source' })
        expect(getAllByRole(sourceFilter, 'option').slice(1).map(text)).toEqual(
          ['Set here', 'From env', 'Not set'],
        )
        const sectionFilter = getByRole(root, 'listbox', { name: 'Section' })
        expect(
          getAllByRole(sectionFilter, 'option').slice(1).map(text),
        ).toEqual(['Security', 'Outside sections'])
        await run(() => search(root, 'Google'))
        expect(backend.lastViewport()?.filter).toEqual({ search: 'Google' })
        if (sectionLink) {
          await run(() => sectionLink.click())
          expect(backend.router.currentRoute.get()).toMatchObject({
            page: HilosPages.SECURITY_OAUTH_PROVIDER,
            params: { providerId: 'google' },
          })
        }
      },
    )

    it.each([
      {
        code: 'LLM_CLAUDE_API_KEY',
        label: 'Claude API key',
        service: 'Anthropic Claude',
      },
      {
        code: 'LLM_OPENAI_API_KEY',
        label: 'OpenAI API key',
        service: 'OpenAI',
      },
      {
        code: 'LLM_EXTERNAL_API_KEY',
        label: 'External model API key',
        service: 'External model',
      },
    ] as const)(
      'opens Settings with moderation search from model key $code without changing href',
      async ({ code, label, service }) => {
        const modelKey: HilosServiceKeyRow = {
          code,
          label,
          service,
          sectionPage: HilosPages.SETTINGS,
          sectionParams: {},
          sectionLabel: 'Settings',
          section: HilosPages.SETTINGS,
          source: 'env',
          settable: true,
        }
        const { root, run, backend } = await open([modelKey], {
          settingsMounted: true,
        })
        const navigate = vi.spyOn(backend.router, 'navigate')
        const link = getByRole(row(root, code)!, 'link', { name: 'Settings' })
        expect(link.getAttribute('href')).toBe('/hilos/settings')
        expect(link.hasAttribute('search')).toBe(false)

        await run(() => link.click())
        expect(navigate.mock.calls).toStrictEqual([
          ['/hilos/settings', { search: 'moderation.' }],
        ])
        expect(backend.router.currentPath.get()).toBe('/hilos/settings')
        expect(backend.router.currentSearch?.get()).toBe('moderation.')
      },
    )

    it.each([
      {
        name: 'ordinary key pointing to another section',
        key: providerKey,
        expectedHref: resolveHilosPath(HilosPages.SECURITY_OAUTH_PROVIDER, {
          providerId: 'google',
        })!,
      },
      {
        name: 'project key pointing to Settings',
        key: {
          code: 'CUSTOM_PROJECT_KEY',
          label: 'Custom project key',
          service: 'Custom project service',
          sectionPage: HilosPages.SETTINGS,
          sectionParams: {},
          sectionLabel: 'Settings',
          section: HilosPages.SETTINGS,
          source: 'env',
          settable: true,
        } satisfies HilosServiceKeyRow,
        expectedHref: '/hilos/settings',
      },
    ])(
      'navigates without search state for $name',
      async ({ key, expectedHref }) => {
        const { root, run, backend } = await open([key], {
          sectionMounted: true,
          settingsMounted: true,
        })
        const navigate = vi.spyOn(backend.router, 'navigate')
        const link = getByRole(row(root, key.code)!, 'link', {
          name: key.sectionLabel!,
        })
        expect(link.getAttribute('href')).toBe(expectedHref)
        expect(link.hasAttribute('search')).toBe(false)

        await run(() => link.click())
        expect(navigate.mock.calls).toStrictEqual([[expectedHref]])
        expect(backend.router.currentPath.get()).toBe(expectedHref)
        expect(backend.router.currentSearch?.get()).toBe('')
      },
    )

    it('updates live values and applies a pending departure on request', async () => {
      const pending = {
        ...coverageKey,
        envPresence: { state: 'pending' },
      } as const
      const { root, run, backend } = await open([
        providerKey,
        otherKey,
        pending,
      ])
      expect(text(part(row(root, pending.code)!, 'value'))).toBe(
        'Checking environment coverage',
      )
      expect(part(row(root, pending.code)!, 'source')).toBeNull()
      await run(() => {
        backend.update(coverageKey)
        backend.update(envKey)
        backend.update(otherKey, true)
      })
      expect(text(part(row(root, pending.code)!, 'value'))).toBe(
        'Set on 2 of 4 nodes · 1 node has not reported',
      )
      expect(source(root)).toBe('From env')
      expect(row(root, otherKey.code)).not.toBeNull()
      await run(() => button(root, 'Apply').click())
      expect(row(root, otherKey.code)).toBeNull()
    })

    it.each(['env', 'none'] as const)(
      'lets a viewer read %s guidance and keeps mutations disabled',
      async (origin) => {
        const key = { ...providerKey, source: origin }
        const { root, run, backend } = await open([key, otherKey], {
          viewer: true,
        })
        const edit = button(
          row(root)!,
          `${origin === 'none' ? 'Set' : 'Replace'} ${key.label}`,
        )
        const reset = openReset(root, otherKey.label, otherKey.code)
        expect(edit.disabled).toBe(true)
        expect(reset.disabled).toBe(true)
        expect(edit.getAttribute('aria-describedby')).toBe(
          HILOS_VIEW_MODE_STRIP_TEXT_ID,
        )
        expect(reset.getAttribute('aria-describedby')).toBe(
          HILOS_VIEW_MODE_STRIP_TEXT_ID,
        )
        expect(getByRole(row(root)!, 'link', { name: 'Google' })).toBeDefined()
        await run(() => {
          edit.click()
          reset.click()
        })
        expect(findDialog()).toBeNull()
        expect(backend.actionsSent()).toEqual([])
        await run(() => why(root).click())
        expect(backend.actionsSent()).toMatchObject([
          { action: resetInfoAction, data: { code: key.code } },
        ])
        await run(() => backend.reply({ reply: { source: origin, reason } }))
        expect(
          getByRole(document.body, 'dialog', {
            name: `Why reset is unavailable · ${key.label}`,
          }),
        ).toBeDefined()
        expect(text(dialog())).toContain(reason)
        expect(queryByRole(dialog(), 'button', { name: 'Reset' })).toBeNull()
        await run(() => closeReset())
        expect(findDialog()).toBeNull()
      },
    )

    it.each(['none', 'env', 'here'] as const)(
      'opens an empty editor for %s and waits for acknowledgement and the live row',
      async (origin) => {
        const key = { ...providerKey, source: origin }
        const { root, run, backend } = await open([key])
        const verb = origin === 'none' ? 'Set' : 'Replace'
        const draft = 'sample secret'
        await run(() => button(row(root)!, `${verb} ${key.label}`).click())
        expect(
          getByRole(document.body, 'dialog', {
            name: `${verb} · ${key.label}`,
          }),
        ).toBeDefined()
        const input = getByLabelText<HTMLInputElement>(dialog(), key.label)
        expect(input.type).toBe('password')
        expect(input.autocomplete).toBe('new-password')
        expect(input.value).toBe('')
        expect(document.activeElement).toBe(input)
        expect(
          document.getElementById(input.getAttribute('aria-describedby')!)
            ?.textContent,
        ).toContain(
          'The value entered here takes precedence over the environment.',
        )
        expect(text(dialog())).toContain('Used by Google sign-in.')
        const submit = button(dialog(), verb)
        expect(submit.disabled).toBe(true)
        await run(() => {
          fireEvent.input(input, { target: { value: draft } })
        })
        expect(submit.disabled).toBe(false)
        await run(() => {
          submit.focus()
          submit.click()
          submit.click()
        })
        expect(submit.getAttribute('aria-busy')).toBe('true')
        expect(document.activeElement).toBe(submit)
        expect(backend.actionsSent()).toMatchObject([
          { action: setAction, data: { code: key.code, value: draft } },
        ])
        expect(dialog().outerHTML.includes(draft)).toBe(false)
        expect(toasts()).toHaveLength(0)
        const refusal = 'The service owner did not accept the value.'
        await run(() => backend.reply(refusal))
        expect(text(getByRole(dialog(), 'alert'))).toContain(refusal)
        expect(input.value).toBe(draft)
        expect(dialog().outerHTML.includes(draft)).toBe(false)
        const before = source(root)
        await run(() => submit.click())
        expect(backend.actionsSent()).toHaveLength(2)
        await run(() => backend.reply({}))
        expect(findDialog()).toBeNull()
        expect(toasts()).toMatchObject([
          {
            message: `${key.label} ${origin === 'none' ? 'set' : 'replaced'}.`,
            repeats: 1,
          },
        ])
        expect(source(root)).toBe(before)
        await run(() => backend.update(providerKey))
        expect(source(root)).toBe('Set here')
        expect(root.textContent?.includes(draft)).toBe(false)
        await run(() => button(row(root)!, `Replace ${key.label}`).click())
        expect(
          getByLabelText<HTMLInputElement>(dialog(), key.label).value,
        ).toBe('')
      },
    )

    it('closes a saving editor on navigation and toasts its late refusal', async () => {
      const { root, run, backend } = await open([providerKey])
      const editor = () => button(row(root)!, `Replace ${providerKey.label}`)
      await run(() => editor().click())
      await run(() =>
        fireEvent.input(getByLabelText(dialog(), providerKey.label), {
          target: { value: 'sample value' },
        }),
      )
      await run(() => button(dialog(), 'Replace').click())
      await run(() => {
        button(dialog(), 'Cancel').click()
        fireEvent.keyDown(dialog(), { key: 'Escape' })
      })
      expect(findDialog()).not.toBeNull()
      expect(backend.focusRequests().at(-1)?.rowKey).toBe(providerKey.code)

      await run(() => turnThePage())
      expect(findDialog()).toBeNull()
      expect(backend.focusRequests().at(-1)?.rowKey).toBe('')

      const refusal = 'The service owner did not accept the value.'
      await run(() => backend.reply(refusal))
      expect(findDialog()).toBeNull()
      expect(hilosToasts.toasts.get()).toMatchObject([
        { message: refusal, severity: 'error', repeats: 1 },
      ])
      await run(() => editor().click())
      expect(
        getByLabelText<HTMLInputElement>(dialog(), providerKey.label).value,
      ).toBe('')
      expect(part(dialog(), 'error')).toBeNull()
    })

    it.each([unsetKey, envKey])(
      'disables the open editor when its window is unconfirmed or the key leaves it ($source)',
      async (key) => {
        const { root, run, backend } = await open([key])
        const verb = key.source === 'none' ? 'Set' : 'Replace'
        await run(() => button(row(root)!, `${verb} ${key.label}`).click())
        const input = getByLabelText<HTMLInputElement>(dialog(), key.label)
        await run(() => {
          fireEvent.input(input, { target: { value: 'sample value' } })
          search(root, 'another service')
        })
        expect(button(dialog(), 'Deleted').disabled).toBe(true)
        await run(() => backend.answerWindow([key]))
        expect(button(dialog(), verb).disabled).toBe(false)
        await run(() => backend.update(key, true))
        expect(button(dialog(), 'Deleted').disabled).toBe(true)
        await run(() => button(dialog(), 'Deleted').click())
        expect(backend.actionsSent()).toEqual([])
      },
    )

    it('confirms the visible reset forecast, requires fresh confirmation after refusal and toasts on acknowledgement', async () => {
      const { root, run, backend } = await open([providerKey])
      const trigger = openReset(root)
      expect(
        queryByRole(row(root)!, 'button', { name: /Why reset is unavailable/ }),
      ).toBeNull()
      expect(trigger.querySelector('i')?.getAttribute('aria-hidden')).toBe(
        'true',
      )
      await run(() => {
        trigger.focus()
        trigger.click()
      })
      const modal = getByRole(document.body, 'dialog', {
        name: 'Reset to default · Google client secret',
      })
      expect(getAllByRole(modal, 'status').map(text)).toContain(
        'Loading reset details…',
      )
      expect(part(modal, 'reset-notice-slot')?.getAttribute('role')).toBe(
        'status',
      )
      expect(part(modal, 'reset-notice')).toBeNull()
      expect(confirmReset().disabled).toBe(true)
      expect(backend.actionsSent()).toMatchObject([
        { action: resetInfoAction, data: { code: providerKey.code } },
      ])
      await run(() => backend.reply({ reply: warnedPreview }))
      expect(text(modal)).toContain('This removes the key value set here.')
      expect([...modal.querySelectorAll('dt')].map(text)).toEqual([
        'Current',
        'After reset',
      ])
      expect(
        [...modal.querySelectorAll('dd')].map((dd) =>
          [...dd.children].map(text),
        ),
      ).toEqual([
        ['Set', 'Set here'],
        ['Not set', 'Not set'],
      ])
      const confirm = confirmReset()
      if (options.describesResetWarning) {
        expect(
          getByRole(modal, 'button', { name: 'Reset', description: warning }),
        ).toBe(confirm)
      }
      expect(document.activeElement).toBe(modal)
      await run(() => {
        fireEvent.keyDown(modal, { key: 'Tab', shiftKey: true })
      })
      expect(document.activeElement).toBe(confirm)
      await run(() => {
        confirm.click()
        confirm.click()
      })
      expect(confirm.getAttribute('aria-busy')).toBe('true')
      expect(document.activeElement).toBe(confirm)
      expect(backend.actionsSent()).toHaveLength(2)
      expect(backend.actionsSent().at(-1)).toMatchObject({
        action: resetAction,
        data: {
          code: providerKey.code,
          expectedAfterSource: 'none',
          warningShown: true,
        },
      })
      expect(toasts()).toHaveLength(0)

      const refusal = 'The default changed. Review the reset again.'
      await run(() => backend.reply(refusal))
      expect(text(getByRole(modal, 'alert'))).toContain(refusal)
      expect(confirmReset().disabled).toBe(true)
      expect(backend.actionsSent().at(-1)?.action).toBe(resetInfoAction)
      await run(() => backend.reply({ reply: envPreview }))
      expect(
        [...modal.querySelectorAll('dd')].map((dd) =>
          [...dd.children].map(text),
        ),
      ).toEqual([
        ['Set', 'Set here'],
        ['Set', 'From env'],
      ])
      await run(() => confirmReset().click())
      expect(backend.actionsSent().at(-1)).toMatchObject({
        action: resetAction,
        data: {
          code: providerKey.code,
          expectedAfterSource: 'env',
          warningShown: false,
        },
      })
      await run(() => backend.reply({ message: 'Service key reset.' }))
      expect(findDialog()).toBeNull()
      expect(toasts()).toMatchObject([
        { message: 'Service key reset.', repeats: 1 },
      ])
      expect(source(root)).toBe('Set here')
      await run(() => backend.update(envKey))
      expect(source(root)).toBe('From env')
    })

    it.each([
      ['From env', envKey],
      ['Not set', unsetKey],
    ] as const)(
      'keeps the Reset notice when the reply reports %s before the table does',
      async (updatedSource, key) => {
        const { root, run, backend } = await open([providerKey])
        await run(() => openReset(root).click())
        const modal = dialog()
        const notice = part(modal, 'reset-notice-slot')
        expect(notice).not.toBeNull()
        const confirm = confirmReset()
        expect(confirm.disabled).toBe(true)
        await run(() => confirm.click())
        expect(backend.actionsSent().map(({ action }) => action)).toEqual([
          resetInfoAction,
        ])

        await run(() =>
          backend.reply({ reply: { source: key.source, reason } }),
        )
        expect(source(root)).toBe('Set here')
        expect(part(modal, 'reset-notice-slot')).toBe(notice)
        expect(queryByRole(modal, 'button', { name: 'Reset' })).toBeNull()

        await run(() => backend.answerWindow([key], null))
        expect(source(root)).toBe(updatedSource)
        expect(dialog()).toBe(modal)
        expect(part(modal, 'reset-notice-slot')).toBe(notice)
        expect(text(notice)).toContain('Already reset elsewhere.')
        expect(confirmReset().disabled).toBe(true)
        expect(backend.actionsSent().map(({ action }) => action)).toEqual([
          resetInfoAction,
        ])
      },
    )

    it('holds the shown forecast through the reset echo and keeps the notice after a refusal', async () => {
      const { root, run, backend } = await open([providerKey])
      await run(() => openReset(root).click())
      const modal = dialog()
      const notice = part(modal, 'reset-notice-slot')
      expect(notice).not.toBeNull()
      await run(() => backend.reply({ reply: warnedPreview }))
      await run(() => confirmReset().click())
      await run(() => backend.update(envKey))
      expect(text(modal)).toContain(warning)
      expect(
        [...modal.querySelectorAll('dd')].map((dd) =>
          [...dd.children].map(text),
        ),
      ).toEqual([
        ['Set', 'Set here'],
        ['Not set', 'Not set'],
      ])
      expect(part(modal, 'reset-confirm')?.getAttribute('aria-busy')).toBe(
        'true',
      )
      expect(part(modal, 'reset-notice')).toBeNull()
      expect(part(modal, 'reset-notice-slot')).toBe(notice)

      const refusal = 'The default changed. Review the reset again.'
      await run(() => backend.reply(refusal))
      expect(text(getByRole(modal, 'alert'))).toContain(refusal)
      expect(text(part(modal, 'reset-notice'))).toContain(
        'Already reset elsewhere.',
      )
      expect(confirmReset().disabled).toBe(true)
      expect(backend.actionsSent().map(({ action }) => action)).toEqual([
        resetInfoAction,
        resetAction,
      ])

      await run(() => backend.update(providerKey))
      expect(part(modal, 'reset-notice-slot')).toBe(notice)
      expect(text(part(modal, 'reset-notice'))).toContain(
        'Already reset elsewhere.',
      )
      expect(confirmReset().disabled).toBe(true)
      await run(() => closeReset())
      await run(() => openReset(root).click())
      expect(part(dialog(), 'reset-notice')).toBeNull()
      expect(backend.actionsSent().at(-1)?.action).toBe(resetInfoAction)
    })

    it('uses the live key behind Apply for a reset without using the old forecast', async () => {
      const { root, run, backend } = await open([providerKey, otherKey])
      await run(() => openReset(root).click())
      const old = backend.actionsSent().at(-1)
      await run(() => backend.update(envKey, true))
      expect(source(root)).toBe('Set here')
      expect(text(dialog())).toContain('Already reset elsewhere.')
      await run(() => backend.reply({ reply: warnedPreview }, old))
      expect(confirmReset().disabled).toBe(true)
      expect(text(dialog())).not.toContain(warning)
      await run(() => closeReset())
      expect(button(root, 'Apply')).toBeDefined()
      await run(() => openReset(root).click())
      expect(findDialog()).toBeNull()
      expect(row(root)).toBeNull()
      expect(backend.actionsSent()).toHaveLength(1)
    })

    it('ignores a stale explanation trigger and keeps a live explanation read-only', async () => {
      const { root, run, backend } = await open([envKey])
      await run(() => why(root).click())
      const old = backend.actionsSent().at(-1)
      await run(() => backend.update(providerKey, true))
      await run(() => backend.reply({ reply: warnedPreview }))
      await run(() => backend.reply({ reply: { source: 'env', reason } }, old))
      expect(text(dialog())).toContain('Set here')
      expect(text(dialog())).not.toContain(reason)
      expect(text(dialog())).not.toContain(warning)
      expect(queryByRole(dialog(), 'button', { name: 'Reset' })).toBeNull()
      await run(() => closeReset())
      await run(() => why(root).click())
      expect(findDialog()).toBeNull()
      expect(backend.actionsSent()).toHaveLength(2)
    })

    it('keeps the previous explanation for a removed key without a Reset notice', async () => {
      const { root, run, backend } = await open([envKey], { viewer: true })
      await run(() => why(root).click())
      expect(part(dialog(), 'reset-notice-slot')).toBeNull()
      await run(() => backend.reply({ reply: { source: 'env', reason } }))
      expect(text(dialog())).toContain(reason)
      expect(part(dialog(), 'reset-notice-slot')).toBeNull()
      await run(() => backend.remove(envKey.code))
      expect(text(dialog())).toContain('This key is no longer available.')
      expect(part(dialog(), 'reset-notice-slot')).toBeNull()
      expect(queryByRole(dialog(), 'button', { name: 'Reset' })).toBeNull()
    })

    it.each([
      ['From env', envKey],
      ['Not set', unsetKey],
    ] as const)(
      'shows the current source in a read-only explanation before the row changes from %s',
      async (rosterSource, key) => {
        const { root, run, backend } = await open([key])
        await run(() => why(root).click())
        await run(() => backend.reply({ reply: warnedPreview }))
        expect(source(root)).toBe(rosterSource)
        const modal = dialog()
        expect([...modal.querySelectorAll('dt')].map(text)).toEqual(['Current'])
        expect(
          [...modal.querySelectorAll('dd')].map((dd) =>
            [...dd.children].map(text),
          ),
        ).toEqual([['Set', 'Set here']])
        expect(text(modal)).not.toContain(warning)
        expect(queryByRole(modal, 'button', { name: 'Reset' })).toBeNull()
      },
    )

    it('shows the domain reason for a refused reset read and the fallback for an invalid reply', async () => {
      const { root, run, backend } = await open([providerKey])
      await run(() => openReset(root).click())
      const refusal = 'This key cannot be read right now.'
      await run(() => backend.reply(refusal))
      expect(text(getByRole(dialog(), 'alert'))).toContain(refusal)
      expect(confirmReset().disabled).toBe(true)
      await run(() => closeReset())
      await run(() => openReset(root).click())
      await run(() => backend.reply({ reply: { source: 'here' } }))
      expect(text(getByRole(dialog(), 'alert'))).toContain(
        'Could not read reset details. Please try again.',
      )
      expect(confirmReset().disabled).toBe(true)
    })

    it('ignores replies after cancellation, another key, reopening and navigation', async () => {
      const { root, run, backend } = await open([providerKey, otherKey])
      await run(() => openReset(root).click())
      const canceled = backend.actionsSent().at(-1)
      await run(() => closeReset())
      await run(() => openReset(root, otherKey.label, otherKey.code).click())
      const other = backend.actionsSent().at(-1)
      await run(() => backend.reply({ reply: warnedPreview }, canceled))
      expect(confirmReset().disabled).toBe(true)
      expect(text(dialog())).not.toContain(warning)
      await run(() => closeReset())
      await run(() => openReset(root).click())
      await run(() => backend.reply({ reply: warnedPreview }, other))
      expect(text(dialog())).not.toContain(warning)
      expect(confirmReset().disabled).toBe(true)
      await run(() =>
        backend.router.navigate(resolveHilosPath(HilosPages.INTEGRATIONS)!),
      )
      await run(() => backend.reply({ reply: warnedPreview }))
      expect(findDialog()).toBeNull()
      expect(toasts()).toHaveLength(0)
    })

    it.each(['refusal', 'freeze', 'handoff'] as const)(
      'suspends the preview until a fresh window after %s',
      async (change) => {
        const { root, run, backend } = await open([providerKey])
        await run(() => openReset(root).click())
        await run(() => backend.reply({ reply: warnedPreview }))
        expect(confirmReset().disabled).toBe(false)
        await run(() => {
          if (change === 'freeze') backend.freezeWindow()
          else {
            search(root, 'Google')
            if (change === 'refusal') backend.refuseWindow()
          }
        })
        expect(confirmReset().disabled).toBe(true)
        expect(text(dialog())).not.toContain(warning)
        expect(backend.actionsSent()).toHaveLength(1)
        await run(() =>
          backend.answerWindow(
            [providerKey],
            change === 'handoff' ? backend.lastViewport() : null,
          ),
        )
        expect(backend.actionsSent()).toHaveLength(2)
        expect(confirmReset().disabled).toBe(true)
        await run(() => backend.reply({ reply: envPreview }))
        expect(confirmReset().disabled).toBe(false)
      },
    )

    it.each(['read', 'confirmation'] as const)(
      'requires a new window and forecast after reconnect during %s',
      async (interrupted) => {
        const { root, run, backend } = await open([providerKey])
        await run(() => openReset(root).click())
        if (interrupted === 'confirmation') {
          await run(() => backend.reply({ reply: warnedPreview }))
          await run(() => confirmReset().click())
        }
        const sent = backend.actionsSent().length
        await run(() => backend.context.connection.close())
        expect(confirmReset().disabled).toBe(true)
        await run(() => backend.connect())
        expect(backend.actionsSent()).toHaveLength(sent)
        expect(toasts()).toHaveLength(0)
        const focus = backend.focusRequests().length

        await run(() => backend.answer([providerKey]))
        expect(backend.focusRequests()).toHaveLength(focus + 1)
        expect(backend.actionsSent()).toHaveLength(sent + 1)
        expect(backend.actionsSent().at(-1)).toMatchObject({
          action: resetInfoAction,
          data: { code: providerKey.code },
        })
        expect(confirmReset().disabled).toBe(true)
        await run(() => backend.reply({ reply: envPreview }))
        expect(confirmReset().disabled).toBe(false)
      },
    )

    it('recovers the reset preview after a refused subscription on reconnect', async () => {
      const { root, run, backend } = await open([providerKey])
      await run(() => openReset(root).click())
      await run(() => backend.reply({ reply: warnedPreview }))
      await run(() => {
        backend.context.connection.close()
        backend.connect()
        backend.refuseSubscription()
      })
      expect(confirmReset().disabled).toBe(true)
      expect(text(dialog())).not.toContain(warning)
      expect(row(root)).toBeNull()
      expect(backend.actionsSent()).toHaveLength(1)
      await run(() => backend.answerWindow([providerKey], null))
      expect(row(root)).not.toBeNull()
      expect(backend.actionsSent()).toHaveLength(2)
      await run(() => backend.reply({ reply: envPreview }))
      expect(confirmReset().disabled).toBe(false)
    })

    it('recovers a declined viewport and accepts only its matching empty window for the focused key', async () => {
      // The request stays open through the case, and only the loading delay may
      // take the old row away: the clock stands still, so it never runs out here.
      vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
      releases.push(() => vi.useRealTimers())
      const { root, run, backend } = await open([providerKey])
      await run(() => openReset(root).click())
      const oldRead = backend.actionsSent().at(-1)
      await run(() => {
        search(root, 'Google')
        const previous = backend.lastViewport()
        vi.spyOn(
          backend.context.connection,
          'sendTableViewport',
        ).mockReturnValueOnce(false)
        search(root, 'another service')
        backend.answerWindow([], previous)
        backend.refuseWindow(previous)
      })
      await run(() => backend.reply({ reply: warnedPreview }, oldRead))
      expect(row(root)).not.toBeNull()
      expect(confirmReset().disabled).toBe(true)
      expect(text(dialog())).not.toContain(warning)
      expect(backend.actionsSent()).toHaveLength(1)

      const before = backend.focusRequests().length
      await run(() => backend.answerWindow([]))
      expect(row(root)).toBeNull()
      expect(backend.focusRequests()).toHaveLength(before + 1)
      expect(backend.focusRequests().at(-1)?.rowKey).toBe(providerKey.code)
      expect(backend.actionsSent()).toMatchObject([
        { action: resetInfoAction, data: { code: providerKey.code } },
        { action: resetInfoAction, data: { code: providerKey.code } },
      ])
      expect(confirmReset().disabled).toBe(true)
      await run(() => backend.reply({ reply: envPreview }))
      expect(confirmReset().disabled).toBe(false)
    })
  })
}
