import { flushPromises, mount } from '@vue/test-utils'
import {
  HILOS_CONTACTS_BLOCK_MOVE_ACTION,
  HILOS_CONTACTS_CONTACT_MOVE_ACTION,
} from '@hilos/core/admin/contacts'
import {
  ActionLifecycle,
  HilosConnection,
  HilosPages,
  ScopeManager,
  hilosToasts,
  type WebSocketLike,
} from '@hilos/core/base'
import { afterEach, describe, expect, it } from 'vitest'
import { nextTick, ref } from 'vue'

import { hilosAdminViewModeKey } from '../../hilosAdminViewMode.js'
import HilosContactsOrderButtons from './HilosContactsOrderButtons.vue'

const cleanups: Array<() => void> = []
afterEach(() => {
  for (const cleanup of cleanups.splice(0)) cleanup()
  hilosToasts.clear()
})

interface RowProps {
  kind: 'block' | 'contact'
  id: number
  name: string
  index: number
  isFirst: boolean
  isLast: boolean
}

/** Real lifecycle and buttons; only the socket is scripted. */
function harness(row: RowProps, options: { viewer?: boolean } = {}) {
  const listeners = new Map<string, (event: { data?: unknown }) => void>()
  const sent: Array<Record<string, unknown>> = []
  const socket: WebSocketLike = {
    send: (text) => sent.push(JSON.parse(String(text))),
    close: () => {},
    addEventListener: (name, listener) => listeners.set(name, listener),
  }
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
  })
  const actions = new ActionLifecycle(connection)
  const scopes = new ScopeManager()
  scopes.openPage(HilosPages.CONTACTS)
  connection.connect()
  listeners.get('open')?.({})

  const view = mount(HilosContactsOrderButtons, {
    props: { ...row, context: { scopes, actions } },
    attachTo: document.body,
    global: {
      provide: {
        [hilosAdminViewModeKey as symbol]: ref(options.viewer ?? false),
      },
    },
  })
  cleanups.push(() => {
    view.unmount()
    connection.close()
  })

  const requests = () => sent.filter((frame) => frame.type === 'action')
  const reply = (success: boolean): void => {
    const request = requests().at(-1)!
    listeners.get('message')?.({
      data: JSON.stringify({
        type: success ? 'action_success' : 'action_error',
        requestId: request.requestId,
        outcome: success ? 'success' : 'fail',
        data: {
          action: request.action,
          requestId: request.requestId,
          ...(success ? {} : { reason: 'This contact no longer exists.' }),
        },
      }),
    })
  }
  const button = (direction: 'up' | 'down') =>
    view.get<HTMLButtonElement>(
      `[data-id="contacts-admin-${row.kind}-move-${direction}-${row.id}"]`,
    )

  return { view, requests, reply, button }
}

describe('HilosContactsOrderButtons', () => {
  it('names both arrows after the row and turns off the arrow toward each edge', async () => {
    const block = harness({
      kind: 'block',
      id: 3,
      name: 'Support desk',
      index: 0,
      isFirst: true,
      isLast: false,
    })
    expect(block.button('up').attributes('aria-label')).toBe(
      'Move block Support desk up',
    )
    expect(block.button('up').attributes('title')).toBe(
      'Move block Support desk up',
    )
    expect(block.button('down').attributes('aria-label')).toBe(
      'Move block Support desk down',
    )
    expect(block.button('down').attributes('title')).toBe(
      'Move block Support desk down',
    )
    expect(block.button('up').element.disabled).toBe(true)
    expect(block.button('down').element.disabled).toBe(false)
    for (const icon of block.view.findAll('i')) {
      expect(icon.attributes('aria-hidden')).toBe('true')
    }

    const contact = harness({
      kind: 'contact',
      id: 7,
      name: 'support@example.com',
      index: 2,
      isFirst: false,
      isLast: true,
    })
    expect(contact.button('up').attributes('aria-label')).toBe(
      'Move contact support@example.com up',
    )
    expect(contact.button('down').attributes('aria-label')).toBe(
      'Move contact support@example.com down',
    )
    expect(contact.button('up').element.disabled).toBe(false)
    expect(contact.button('down').element.disabled).toBe(true)

    await contact.view.setProps({ isFirst: true, isLast: true })
    expect(contact.button('up').element.disabled).toBe(true)
    expect(contact.button('down').element.disabled).toBe(true)
  })

  it('sends one step per press, swallows a press while it is in flight, and toasts a refusal', async () => {
    const h = harness({
      kind: 'contact',
      id: 7,
      name: 'support@example.com',
      index: 1,
      isFirst: false,
      isLast: false,
    })

    await h.button('down').trigger('click')
    await h.button('down').trigger('click')
    await h.button('up').trigger('click')
    expect(h.requests().map(({ action, data }) => ({ action, data }))).toEqual([
      {
        action: HILOS_CONTACTS_CONTACT_MOVE_ACTION,
        data: { id: 7, direction: 'down' },
      },
    ])
    expect(h.button('down').attributes('aria-busy')).toBe('true')
    expect(h.button('up').attributes('aria-busy')).toBe('true')

    h.reply(true)
    await flushPromises()
    expect(h.button('down').attributes('aria-busy')).toBeUndefined()
    expect(hilosToasts.toasts.get()).toEqual([])

    await h.button('up').trigger('click')
    expect(h.requests().at(-1)).toMatchObject({
      action: HILOS_CONTACTS_CONTACT_MOVE_ACTION,
      data: { id: 7, direction: 'up' },
    })
    h.reply(false)
    await flushPromises()
    expect(
      hilosToasts.toasts
        .get()
        .map(({ severity, message }) => [severity, message]),
    ).toEqual([['error', 'This contact no longer exists.']])

    const block = harness({
      kind: 'block',
      id: 3,
      name: 'Support desk',
      index: 0,
      isFirst: true,
      isLast: false,
    })
    await block.button('down').trigger('click')
    expect(block.requests().at(-1)).toMatchObject({
      action: HILOS_CONTACTS_BLOCK_MOVE_ACTION,
      data: { id: 3, direction: 'down' },
    })
  })

  it('takes the focus back to the pressed arrow once the row has moved, and to the other arrow at the edge', async () => {
    const h = harness({
      kind: 'contact',
      id: 7,
      name: 'support@example.com',
      index: 0,
      isFirst: true,
      isLast: false,
    })

    h.button('down').element.focus()
    await h.button('down').trigger('click')
    h.reply(true)
    await flushPromises()
    // The keyed move takes the node out of the document for a moment, and its
    // focus falls to the body.
    h.button('down').element.blur()
    expect(document.activeElement).toBe(document.body)
    await h.view.setProps({ index: 1, isFirst: false })
    await nextTick()
    expect(document.activeElement).toBe(h.button('down').element)

    // The move arrives before the reply, and the row lands on the edge.
    await h.button('down').trigger('click')
    await h.view.setProps({ index: 2, isLast: true })
    await nextTick()
    expect(h.button('down').element.disabled).toBe(true)
    expect(document.activeElement).toBe(h.button('up').element)
    h.reply(true)
    await flushPromises()
    expect(document.activeElement).toBe(h.button('up').element)

    // A redraw with no press waiting leaves the focus alone.
    h.button('up').element.blur()
    await h.view.setProps({ index: 1, isLast: false })
    await nextTick()
    expect(document.activeElement).toBe(document.body)

    // A reader who went elsewhere keeps the focus there.
    const elsewhere = document.createElement('button')
    document.body.append(elsewhere)
    cleanups.push(() => elsewhere.remove())
    await h.button('up').trigger('click')
    elsewhere.focus()
    await h.view.setProps({ index: 0, isFirst: true })
    await nextTick()
    expect(document.activeElement).toBe(elsewhere)
  })

  it('turns both arrows off in the admin view mode', async () => {
    const h = harness(
      {
        kind: 'block',
        id: 3,
        name: 'Support desk',
        index: 1,
        isFirst: false,
        isLast: false,
      },
      { viewer: true },
    )

    expect(h.button('up').element.disabled).toBe(true)
    expect(h.button('down').element.disabled).toBe(true)
    await h.button('up').trigger('click')
    expect(h.requests()).toEqual([])
  })
})
