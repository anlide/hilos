import {
  createHilosIntegrationsServiceKeysTable,
  createHilosIntegrationsServiceKeyWindows,
  INTEGRATIONS_SERVICE_KEYS_TABLE,
} from '@hilos/core/admin/integrations'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick, reactive } from 'vue'

import { registerIntegrationsServiceKeysCases } from '../../../../test-support/integrationsServiceKeysCases.js'
import {
  otherKey,
  providerKey,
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
