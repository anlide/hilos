import {
  createHilosIntegrationsServiceKeysTable,
  createHilosIntegrationsServiceKeyWindows,
  INTEGRATIONS_SERVICE_KEYS_TABLE,
} from '@hilos/core/admin/integrations'
import { hilosToasts } from '@hilos/core/base'
import { flushPromises, mount } from '@vue/test-utils'
import { getByRole, queryByRole } from '@testing-library/dom'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { markRaw, nextTick, reactive } from 'vue'

import { registerIntegrationsServiceKeysCases } from '../../../../test-support/integrationsServiceKeysCases.js'
import {
  envPreview,
  otherKey,
  providerKey,
  resetAction,
  resetInfoAction,
  serviceKeysBackend,
} from '../../../../test-support/integrationsServiceKeysFixtures.js'
import { hilosRouterKey } from '../../hilosRouterKey.js'
import HilosIntegrationsSecretsPage from './HilosIntegrationsSecretsPage.vue'

registerIntegrationsServiceKeysCases(
  'Vue',
  { afterEach, describe, expect, it, vi },
  async ({ context, router }) => {
    const view = mount(HilosIntegrationsSecretsPage, {
      props: { context },
      attachTo: document.body,
      global: { provide: { [hilosRouterKey as symbol]: router } },
    })
    await nextTick()

    return {
      root: view.element as HTMLElement,
      async run(operation) {
        operation()
        await flushPromises()
        await nextTick()
      },
      unmount: () => view.unmount(),
    }
  },
)

it.each(['reading', 'ready', 'saving'] as const)(
  'releases the %s reset on context replacement and opens on the replacement',
  async (state) => {
    const old = serviceKeysBackend()
    const next = serviceKeysBackend()
    old.answer([providerKey])
    next.answer([otherKey])
    const view = mount(HilosIntegrationsSecretsPage, {
      props: { context: markRaw(old.context) },
      attachTo: document.body,
      global: { provide: { [hilosRouterKey as symbol]: old.router } },
    })
    const dialog = () => getByRole(document.body, 'dialog')
    const openReset = (label: string) =>
      view
        .get(`table button[aria-label="Reset ${label} to default"]`)
        .trigger('click')
    try {
      await nextTick()
      await openReset(providerKey.label)
      if (state !== 'reading') {
        old.reply({ reply: envPreview })
        await flushPromises()
      }
      if (state === 'saving') {
        getByRole(dialog(), 'button', { name: 'Reset' }).click()
        await nextTick()
      }
      expect(old.focusRequests().at(-1)?.rowKey).toBe(providerKey.code)
      expect(old.actionsSent().at(-1)?.action).toBe(
        state === 'saving' ? resetAction : resetInfoAction,
      )

      await view.setProps({ context: markRaw(next.context) })
      expect(queryByRole(document.body, 'dialog')).toBeNull()
      expect(old.focusRequests().at(-1)?.rowKey).toBe('')
      await openReset(otherKey.label)
      expect(next.focusRequests().at(-1)?.rowKey).toBe(otherKey.code)
      expect(next.actionsSent()).toMatchObject([
        { action: resetInfoAction, data: { code: otherKey.code } },
      ])

      const refusal = 'The service owner refused the reset.'
      if (state !== 'ready') old.reply(refusal)
      await flushPromises()
      expect(dialog().textContent).not.toContain(refusal)
      expect(hilosToasts.toasts.get().map(({ message }) => message)).toEqual(
        state === 'saving' ? [refusal] : [],
      )
      next.reply({ reply: envPreview })
      await flushPromises()
      expect(
        getByRole<HTMLButtonElement>(dialog(), 'button', { name: 'Reset' })
          .disabled,
      ).toBe(false)
    } finally {
      view.unmount()
      next.dispose()
      old.dispose()
      hilosToasts.clear()
    }
  },
)

it('keeps the active Service keys window and focus through a reactive context', () => {
  const backend = serviceKeysBackend()
  // Vue unwraps private class members in its type while proxying the same instances.
  const context = reactive(backend.context) as typeof backend.context
  const first = createHilosIntegrationsServiceKeysTable(context)
  const firstWindows = createHilosIntegrationsServiceKeyWindows(context, first)
  const next = createHilosIntegrationsServiceKeysTable(context)
  const nextWindows = createHilosIntegrationsServiceKeyWindows(context, next)

  try {
    backend.answer([providerKey, otherKey])
    first.start()
    firstWindows.openReset(providerKey.code)
    next.start()
    nextWindows.openReset(otherKey.code)

    const before = backend.focusRequests().length
    firstWindows.dispose()
    first.dispose()
    expect(backend.focusRequests()).toHaveLength(before)
    expect(backend.focusRequests().at(-1)?.rowKey).toBe(otherKey.code)
    expect(backend.context.connection.tableWindowDescriptors()).toEqual({
      [INTEGRATIONS_SERVICE_KEYS_TABLE]: next.controller.descriptor(),
    })

    backend.answerWindow([otherKey], null)
    expect(next.controller.appliedWindowRevision.get()).toBe(2)
    nextWindows.close()
    expect(backend.focusRequests().at(-1)?.rowKey).toBe('')
  } finally {
    firstWindows.dispose()
    first.dispose()
    nextWindows.dispose()
    next.dispose()
    backend.dispose()
  }
})
