import { fireEvent, screen, within } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import {
  HILOS_INTEGRATIONS_SERVICE_KEYS_COPY,
  INTEGRATIONS_SERVICE_KEYS_TABLE,
  SERVICE_KEY_LABEL_FIELD,
  type HilosServiceKeyRow,
} from '@hilos/core/admin/integrations'
import {
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  HilosPages,
  resolveHilosPath,
} from '@hilos/core/base'

import { HilosIntegrationsSecretsPage } from '../src/admin/integrations/HilosIntegrationsSecretsPage.js'
import { integrationsHarness } from './hilosIntegrationsHarness.js'

const page = HilosPages.INTEGRATIONS_SECRETS
const copy = HILOS_INTEGRATIONS_SERVICE_KEYS_COPY
const providerKey = {
  code: 'GOOGLE_CLIENT_SECRET',
  label: 'Google client secret',
  service: 'Google sign-in',
  sectionPage: HilosPages.SECURITY_OAUTH_PROVIDER,
  sectionParams: { providerId: 'google' },
  sectionLabel: 'Google',
  section: HilosPages.SECURITY,
  source: 'here',
  settable: true,
} satisfies HilosServiceKeyRow
const envKey = { ...providerKey, source: 'env' } satisfies HilosServiceKeyRow
const unsetKey = { ...providerKey, source: 'none' } satisfies HilosServiceKeyRow
const setAction = 'integrations_service_key_set'
const resetInfoAction = 'integrations_service_key_reset_info'
const resetAction = 'integrations_service_key_reset'
const envPreview = {
  reply: { source: 'here', afterSource: 'env', warning: null },
}
const warnedPreview = {
  reply: {
    source: 'here',
    afterSource: 'none',
    warning: 'Google sign-in will no longer be offered.',
  },
}

function mount(options?: Parameters<typeof integrationsHarness>[0]) {
  const harness = integrationsHarness(options)
  const view = harness.mount(
    <HilosIntegrationsSecretsPage context={harness.context} />,
  )
  return { ...harness, view }
}

const serviceKey = () =>
  within(screen.getByRole('row', { name: /GOOGLE_CLIENT_SECRET/ }))
const dialog = () => within(screen.getByRole('dialog'))
const resetButton = () =>
  serviceKey().getByRole<HTMLButtonElement>('button', {
    name: `Reset ${providerKey.label} to default`,
  })
const confirmReset = () =>
  dialog().getByRole<HTMLButtonElement>('button', { name: 'Reset' })
const password = () =>
  dialog().getByLabelText<HTMLInputElement>(providerKey.label)

function valueStatus(): string | null {
  return screen
    .getByRole('row', { name: /GOOGLE_CLIENT_SECRET/ })
    .querySelector('[data-id="integrations-service-key-value"]')!.textContent
}

describe('HilosIntegrationsSecretsPage', () => {
  it('mounts the standard window with the opening order, search and facets', () => {
    const h = mount()
    h.answerSubscription([providerKey])
    const heading = h.view.getByRole('heading', {
      level: 1,
      name: 'Integrations',
    })
    expect(h.view.getByRole('table').getAttribute('aria-labelledby')).toBe(
      heading.id,
    )
    expect(
      h.view.getByRole('link', { name: 'Service keys', current: 'page' }),
    ).toBeDefined()
    expect(
      h.view
        .getByRole('columnheader', { name: copy.key })
        .getAttribute('aria-sort'),
    ).toBe('ascending')
    expect(
      within(h.view.getByRole('listbox', { name: copy.source })).getByRole(
        'option',
        { name: copy.sources.here },
      ),
    ).toBeDefined()
    expect(
      within(h.view.getByRole('listbox', { name: copy.section })).getByRole(
        'option',
        { name: 'Security' },
      ),
    ).toBeDefined()
    expect(
      serviceKey()
        .getByRole('link', { name: providerKey.sectionLabel })
        .getAttribute('href'),
    ).toBe(resolveHilosPath(providerKey.sectionPage, providerKey.sectionParams))
    fireEvent.change(h.view.getByPlaceholderText(copy.search), {
      target: { value: providerKey.code },
    })
    expect(h.viewport).toHaveBeenLastCalledWith(
      page,
      INTEGRATIONS_SERVICE_KEYS_TABLE,
      expect.objectContaining({
        filter: expect.objectContaining({ search: providerKey.code }),
        sort: [{ field: SERVICE_KEY_LABEL_FIELD, direction: 'asc' }],
      }),
    )
  })

  it('sets and replaces via an empty password editor, showing the refusal and the live source', async () => {
    const h = mount()
    h.answerSubscription([unsetKey])
    const draft = 'synthetic local draft'
    fireEvent.click(
      serviceKey().getByRole('button', { name: `Set ${providerKey.label}` }),
    )
    expect(password().type).toBe('password')
    expect(password().autocomplete).toBe('new-password')
    expect(password().value === '', 'password opens empty').toBe(true)
    expect(
      dialog().getByRole<HTMLButtonElement>('button', { name: 'Set' }).disabled,
    ).toBe(true)
    fireEvent.change(password(), { target: { value: draft } })
    expect(password().value === draft, 'password contains the draft').toBe(true)
    expect(
      screen.getByRole('dialog').outerHTML.includes(draft),
      'draft in open dialog markup',
    ).toBe(false)
    fireEvent.submit(password().form!)
    const sent = h.sent.at(-1)!
    const payload = sent.payload as { code: string; value: string }
    expect({
      action: sent.action,
      code: payload.code,
      matchesDraft: payload.value === draft,
    }).toEqual({
      action: setAction,
      code: providerKey.code,
      matchesDraft: true,
    })
    expect(
      dialog().getByRole('button', { name: 'Set' }).getAttribute('aria-busy'),
    ).toBe('true')
    await h.settle({ reason: 'The service owner did not accept the value.' })
    expect(dialog().getByRole('alert').textContent).toContain(
      'The service owner did not accept the value.',
    )
    expect(password().value === draft, 'password retains the draft').toBe(true)
    expect(
      screen.getByRole('dialog').outerHTML.includes(draft),
      'draft in refused dialog markup',
    ).toBe(false)

    fireEvent.click(dialog().getByRole('button', { name: 'Set' }))
    await h.settle()
    expect(screen.queryByRole('dialog')).toBeNull()
    expect(valueStatus()).toBe(copy.notSet)
    h.updateRow(providerKey)
    expect(valueStatus()).toBe(copy.set)
    expect(serviceKey().getByText(copy.sources.here)).toBeDefined()
    expect(h.view.container.textContent?.includes(draft)).toBe(false)
    fireEvent.click(
      serviceKey().getByRole('button', {
        name: `Replace ${providerKey.label}`,
      }),
    )
    expect(password().value === '', 'replacement password opens empty').toBe(
      true,
    )
  })

  it('lets a viewer read reset reasons and disables the writing controls', async () => {
    const h = mount({ viewer: true })
    h.answerSubscription([providerKey])
    for (const control of [
      serviceKey().getByRole<HTMLButtonElement>('button', {
        name: `Replace ${providerKey.label}`,
      }),
      resetButton(),
    ]) {
      expect(control.disabled).toBe(true)
      expect(control.getAttribute('aria-describedby')).toBe(
        HILOS_VIEW_MODE_STRIP_TEXT_ID,
      )
    }
    for (const key of [envKey, unsetKey]) {
      h.updateRow(key)
      expect(resetButton().disabled).toBe(true)
      fireEvent.click(
        serviceKey().getByRole('button', {
          name: `Why reset is unavailable for ${providerKey.label}`,
        }),
      )
      expect(h.sent.at(-1)).toMatchObject({
        action: resetInfoAction,
        payload: { code: key.code },
      })
      const reason =
        key.source === 'env'
          ? 'The key comes from the environment.'
          : 'The key is not configured.'
      await h.settle({ reply: { source: key.source, reason } })
      expect(dialog().getByText(reason)).toBeDefined()
      expect(dialog().queryByRole('button', { name: 'Reset' })).toBeNull()
      fireEvent.click(dialog().getByText('Close', { selector: 'button' }))
    }
    expect(h.sent.map(({ action }) => action)).toEqual([
      resetInfoAction,
      resetInfoAction,
    ])
  })

  it.each([true, false])(
    'distinguishes partial reports and resolves the Daemon link when served (%s)',
    (daemonServed) => {
      const h = mount({ daemonServed })
      const daemonMismatchPage = HilosPages.DAEMON_ENV_MISMATCH
      const clusterKey = { ...envKey, settable: false, daemonMismatchPage }
      h.answerSubscription([
        { ...clusterKey, envPresence: { state: 'pending' } },
      ])
      expect(valueStatus()).toBe('Checking environment coverage')
      expect(
        serviceKey().queryByRole('link', { name: 'Environment differences' }),
      ).toBeNull()
      expect(serviceKey().queryByRole('button')).toBeNull()

      for (const [setNodes, unansweredNodes, label] of [
        [0, 3, 'No nodes have reported'],
        [0, 1, 'Not set on reporting nodes · 1 node has not reported'],
        [2, 1, 'Set on 2 of 3 nodes · 1 node has not reported'],
        [1, 1, 'Set on 1 of 3 nodes · 1 node has not reported'],
      ] as const) {
        h.updateRow({
          ...clusterKey,
          envPresence: {
            state: 'ready',
            setNodes,
            totalNodes: 3,
            unansweredNodes,
          },
        })
        expect(valueStatus()).toBe(label)
        const link = serviceKey().queryByRole('link', {
          name: 'Environment differences',
        })
        expect(link?.getAttribute('href') ?? null).toBe(
          daemonServed && setNodes === 1
            ? resolveHilosPath(daemonMismatchPage)
            : null,
        )
      }
    },
  )

  it('shows the owner warning and submits the forecast that was confirmed', async () => {
    const h = mount()
    h.answerSubscription([providerKey])
    fireEvent.click(resetButton())
    expect(h.sent.at(-1)).toMatchObject({
      action: resetInfoAction,
      payload: { code: providerKey.code },
    })
    expect(confirmReset().disabled).toBe(true)
    await h.settle(warnedPreview)
    expect(dialog().getByText('Current')).toBeDefined()
    expect(dialog().getByText('After reset')).toBeDefined()
    expect(dialog().getByText(copy.sources.here)).toBeDefined()
    expect(dialog().getAllByText(copy.sources.none)).toHaveLength(2)
    expect(dialog().getByText(warnedPreview.reply.warning)).toBeDefined()
    fireEvent.click(confirmReset())
    expect(h.sent.at(-1)).toMatchObject({
      action: resetAction,
      payload: {
        code: providerKey.code,
        expectedAfterSource: 'none',
        warningShown: true,
      },
    })
    await h.settle({ message: 'Client secret reset.' })
    expect(screen.queryByRole('dialog')).toBeNull()
    expect(serviceKey().getByText(copy.sources.here)).toBeDefined()
    h.updateRow(unsetKey)
    expect(valueStatus()).toBe(copy.notSet)
  })

  it('ignores canceled reads and refreshes the preview after a reset refusal', async () => {
    const h = mount()
    h.answerSubscription([providerKey])
    fireEvent.click(resetButton())
    const canceled = h.sent.at(-1)!
    fireEvent.click(dialog().getByRole('button', { name: 'Cancel' }))
    fireEvent.click(resetButton())
    await h.settle(warnedPreview, canceled)
    expect(confirmReset().disabled).toBe(true)
    expect(dialog().queryByText(warnedPreview.reply.warning)).toBeNull()
    await h.settle(envPreview)
    fireEvent.click(confirmReset())
    expect(h.sent.at(-1)).toMatchObject({
      action: resetAction,
      payload: {
        code: providerKey.code,
        expectedAfterSource: 'env',
        warningShown: false,
      },
    })

    await h.settle({ reason: 'The reset outcome changed. Confirm it again.' })
    expect(dialog().getByRole('alert').textContent).toContain(
      'The reset outcome changed. Confirm it again.',
    )
    expect(confirmReset().disabled).toBe(true)
    expect(h.sent.at(-1)?.action).toBe(resetInfoAction)
    await h.settle(warnedPreview)
    expect(confirmReset().disabled).toBe(false)
    expect(dialog().getByText(warnedPreview.reply.warning)).toBeDefined()
  })

  it('requires a new window and preview after reconnect, then closes on a different page scope', async () => {
    const h = mount()
    h.answerSubscription([providerKey])
    fireEvent.click(resetButton())
    await h.settle(envPreview)
    expect(confirmReset().disabled).toBe(false)
    h.setConnectionState('reconnecting')
    h.setConnectionState('connected')
    expect(h.sent).toHaveLength(1)
    expect(confirmReset().disabled).toBe(true)
    expect(dialog().queryByText('After reset')).toBeNull()
    h.pushWindow([providerKey])
    expect(h.focus).toHaveBeenLastCalledWith(
      page,
      INTEGRATIONS_SERVICE_KEYS_TABLE,
      providerKey.code,
    )
    expect(h.sent.map(({ action }) => action)).toEqual([
      resetInfoAction,
      resetInfoAction,
    ])
    expect(confirmReset().disabled).toBe(true)
    await h.settle(warnedPreview)
    expect(confirmReset().disabled).toBe(false)
    h.leave()
    expect(screen.queryByRole('dialog')).toBeNull()
  })

  it('updates reset information when the focused key is set elsewhere', async () => {
    const h = mount()
    h.answerSubscription([envKey])
    fireEvent.click(
      serviceKey().getByRole('button', {
        name: `Why reset is unavailable for ${providerKey.label}`,
      }),
    )
    const stale = h.sent.at(-1)!
    h.updateRow(providerKey, true)
    expect(h.sent.map(({ action }) => action)).toEqual([
      resetInfoAction,
      resetInfoAction,
    ])
    await h.settle(warnedPreview)
    const reason = 'The key comes from the environment.'
    await h.settle({ reply: { source: 'env', reason } }, stale)

    expect(dialog().getByText('Current')).toBeDefined()
    expect(dialog().getByText(copy.sources.here)).toBeDefined()
    expect(dialog().queryByText(reason)).toBeNull()
    expect(dialog().queryByText('After reset')).toBeNull()
    expect(dialog().queryByText(warnedPreview.reply.warning)).toBeNull()
    expect(dialog().queryByRole('button', { name: 'Reset' })).toBeNull()
    fireEvent.click(dialog().getByText('Close', { selector: 'button' }))
    expect(screen.queryByRole('dialog')).toBeNull()
  })

  it('invalidates an open preview when the focused source changes behind Apply', async () => {
    const h = mount()
    h.answerSubscription([providerKey])
    fireEvent.click(resetButton())
    const stale = h.sent.at(-1)!
    h.updateRow(envKey, true)
    expect(serviceKey().getByText(copy.sources.here)).toBeDefined()
    expect(dialog().getByText('Already reset elsewhere.')).toBeDefined()
    expect(confirmReset().disabled).toBe(true)
    await h.settle(warnedPreview, stale)
    expect(dialog().queryByText('After reset')).toBeNull()
    expect(confirmReset().disabled).toBe(true)
  })
})
