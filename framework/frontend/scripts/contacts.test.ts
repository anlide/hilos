import net from 'node:net'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'

import * as contacts from './contacts.mjs'

beforeEach(() => {
  vi.stubEnv('COMMAND_HOST', 'command.test')
  vi.stubEnv('COMMAND_PORT', '9000')
})

afterEach(() => {
  vi.unstubAllEnvs()
  vi.restoreAllMocks()
})

/** Exercise the existing transport with one socket reply, without opening TCP. */
function exchange(
  run: () => Promise<unknown>,
  payload: Record<string, unknown>,
  status = 'ok',
) {
  const socket = new net.Socket()
  const write = vi.spyOn(socket, 'write').mockReturnValue(true)
  const connect = vi.spyOn(net, 'connect').mockReturnValueOnce(socket)
  const reply = run()
  socket.emit('connect')
  const request = JSON.parse(String(write.mock.calls[0]?.[0]))
  socket.emit('data', Buffer.from(JSON.stringify({ status, payload }) + '\n'))
  expect(connect).toHaveBeenCalledExactlyOnceWith(9000, 'command.test')
  expect(socket.destroyed).toBe(true)
  return { reply, request }
}

it('exports the contacts intro line settings key', () => {
  expect(contacts.CONTACTS_INTRO_LINE_KEY).toBe('contacts.intro_line')
})

it('createContactBlock sends literal defaults and returns the committed block', async () => {
  const row = { id: 11, title: 'Support', description: null, position: 1 }
  const { reply, request } = exchange(
    () => contacts.createContactBlock({ title: 'Support' }),
    row,
  )

  expect(request).toEqual({
    correlationId: expect.any(String),
    command: 'test:contacts:block:create',
    payload: { title: 'Support', description: null, position: null },
  })
  await expect(reply).resolves.toEqual(row)
})

it('createContactBlock preserves explicit description and position', async () => {
  const row = {
    id: 12,
    title: 'Sales',
    description: 'Reach our team directly',
    position: 2,
  }
  const { reply, request } = exchange(
    () =>
      contacts.createContactBlock({
        title: 'Sales',
        description: 'Reach our team directly',
        position: 2,
      }),
    row,
  )

  expect(request).toEqual({
    correlationId: expect.any(String),
    command: 'test:contacts:block:create',
    payload: {
      title: 'Sales',
      description: 'Reach our team directly',
      position: 2,
    },
  })
  await expect(reply).resolves.toEqual(row)
})

it('clearContactBlock sends only id and returns deletedIds', async () => {
  const { reply, request } = exchange(() => contacts.clearContactBlock(12), {
    deletedIds: [12],
  })

  expect(request).toEqual({
    correlationId: expect.any(String),
    command: 'test:contacts:block:clear',
    payload: { id: 12 },
  })
  await expect(reply).resolves.toEqual({ deletedIds: [12] })
})

it('clearContactBlocksByTitle sends only title and returns deletedIds', async () => {
  const { reply, request } = exchange(
    () => contacts.clearContactBlocksByTitle('Support'),
    { deletedIds: [12, 15] },
  )

  expect(request).toEqual({
    correlationId: expect.any(String),
    command: 'test:contacts:block:clear',
    payload: { title: 'Support' },
  })
  await expect(reply).resolves.toEqual({ deletedIds: [12, 15] })
})

it('createContact sends literal defaults and returns the committed contact', async () => {
  const row = {
    id: 31,
    blockId: 11,
    type: 'email',
    label: null,
    value: 'support@example.com',
    position: 1,
    visible: true,
  }
  const { reply, request } = exchange(
    () =>
      contacts.createContact({
        blockId: 11,
        type: 'email',
        value: 'support@example.com',
      }),
    row,
  )

  expect(request).toEqual({
    correlationId: expect.any(String),
    command: 'test:contacts:contact:create',
    payload: {
      blockId: 11,
      type: 'email',
      value: 'support@example.com',
      label: null,
      visible: true,
      position: null,
    },
  })
  await expect(reply).resolves.toEqual(row)
})

it('createContact preserves explicit label, visible, and position', async () => {
  const row = {
    id: 32,
    blockId: 11,
    type: 'website',
    label: 'Documentation',
    value: 'https://example.com/docs',
    position: 3,
    visible: false,
  }
  const { reply, request } = exchange(
    () =>
      contacts.createContact({
        blockId: 11,
        type: 'website',
        value: 'https://example.com/docs',
        label: 'Documentation',
        visible: false,
        position: 3,
      }),
    row,
  )

  expect(request).toEqual({
    correlationId: expect.any(String),
    command: 'test:contacts:contact:create',
    payload: {
      blockId: 11,
      type: 'website',
      value: 'https://example.com/docs',
      label: 'Documentation',
      visible: false,
      position: 3,
    },
  })
  await expect(reply).resolves.toEqual(row)
})

it('clearContact sends only id and returns id and deleted flag', async () => {
  const { reply, request } = exchange(() => contacts.clearContact(31), {
    id: 31,
    deleted: true,
  })

  expect(request).toEqual({
    correlationId: expect.any(String),
    command: 'test:contacts:contact:clear',
    payload: { id: 31 },
  })
  await expect(reply).resolves.toEqual({ id: 31, deleted: true })
})

it.each(['Write to our team anytime.', ''])(
  'setContactsIntroLine writes %j via settings:set and resolves void',
  async (value) => {
    const { reply, request } = exchange(
      () => contacts.setContactsIntroLine(value),
      { key: 'contacts.intro_line', value },
    )

    expect(request).toEqual({
      correlationId: expect.any(String),
      command: 'settings:set',
      payload: { key: 'contacts.intro_line', value },
    })
    await expect(reply).resolves.toBeUndefined()
  },
)

it.each([0, -1, 1.5, Number.NaN, Number.POSITIVE_INFINITY, '1', null])(
  'clearContactBlock rejects invalid id %p before opening a socket',
  async (invalidId) => {
    const connect = vi.spyOn(net, 'connect')

    await expect(
      contacts.clearContactBlock(invalidId as number),
    ).rejects.toThrow('Contact block id must be a positive integer.')
    expect(connect).not.toHaveBeenCalled()
  },
)

it.each([0, -4, 2.5, Number.NaN, Number.POSITIVE_INFINITY, '3', undefined])(
  'clearContact rejects invalid id %p before opening a socket',
  async (invalidId) => {
    const connect = vi.spyOn(net, 'connect')

    await expect(contacts.clearContact(invalidId as number)).rejects.toThrow(
      'Contact id must be a positive integer.',
    )
    expect(connect).not.toHaveBeenCalled()
  },
)

it.each(['', '   ', '\t\n', null, undefined, 42])(
  'clearContactBlocksByTitle rejects blank or non-string title %p before opening a socket',
  async (invalidTitle) => {
    const connect = vi.spyOn(net, 'connect')

    await expect(
      contacts.clearContactBlocksByTitle(invalidTitle as string),
    ).rejects.toThrow('Contact block title must be a non-empty string.')
    expect(connect).not.toHaveBeenCalled()
  },
)

it.each([null, undefined, 123, true, {}])(
  'setContactsIntroLine rejects non-string value %p before opening a socket',
  async (invalidValue) => {
    const connect = vi.spyOn(net, 'connect')

    await expect(
      contacts.setContactsIntroLine(invalidValue as string),
    ).rejects.toThrow('Contacts intro line must be a string.')
    expect(connect).not.toHaveBeenCalled()
  },
)

it.each([
  {
    command: 'test:contacts:block:create',
    run: () => contacts.createContactBlock({ title: 'Support' }),
  },
  {
    command: 'test:contacts:block:clear',
    run: () => contacts.clearContactBlock(11),
  },
  {
    command: 'test:contacts:block:clear',
    run: () => contacts.clearContactBlocksByTitle('Support'),
  },
  {
    command: 'test:contacts:contact:create',
    run: () =>
      contacts.createContact({
        blockId: 11,
        type: 'email',
        value: 'support@example.com',
      }),
  },
  {
    command: 'test:contacts:contact:clear',
    run: () => contacts.clearContact(31),
  },
  {
    command: 'settings:set',
    run: () => contacts.setContactsIntroLine('Hello'),
  },
])('$command exposes the server refusal', async (c) => {
  const { reply } = exchange(
    c.run,
    { message: 'Contacts test commands are test-only.' },
    'error',
  )

  await expect(reply).rejects.toThrow(
    `${c.command} failed: Contacts test commands are test-only.`,
  )
})
