import { expect, it, vi } from 'vitest'

import {
  dispatchHilosContactVisibility,
  HILOS_CONTACTS_CONTACT_VISIBILITY_SET_ACTION,
} from '../../../src/admin/contacts/hilosContactVisibility.js'
import { ActionLifecycle } from '../../../src/connection/actionLifecycle.js'
import { HilosConnection } from '../../../src/connection/HilosConnection.js'
import { createSignal } from '../../../src/state/signal.js'

it('dispatches the tracked contact visibility action with the id and false', () => {
  const actions = new ActionLifecycle(
    new HilosConnection({ url: 'ws://test/ws' }),
  )
  const handle = {
    requestId: '1',
    loading: createSignal(false),
    done: Promise.resolve({}),
  }
  const dispatch = vi.spyOn(actions, 'dispatch').mockReturnValue(handle)

  expect(dispatchHilosContactVisibility(actions, 42, false)).toBe(handle)
  expect(HILOS_CONTACTS_CONTACT_VISIBILITY_SET_ACTION).toBe(
    'hilos_contacts_contact_visibility_set',
  )
  expect(dispatch).toHaveBeenCalledExactlyOnceWith(
    'hilos_contacts_contact_visibility_set',
    { id: 42, visible: false },
  )
})
