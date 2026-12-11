import { afterEach, beforeEach, expect, it, vi } from 'vitest'

import * as commands from './contacts.mjs'
import {
  contactsFixtures,
  createContactsFixtureScope,
  type ContactsFixtureScope,
} from './contactsFixtures.mjs'
import * as settings from './settings.mjs'

const originalIntroSnapshot = {
  key: commands.CONTACTS_INTRO_LINE_KEY,
  exists: false,
  type: 'string',
  rawValue: null,
  valueSource: 'default' as const,
}

beforeEach(() => {
  vi.spyOn(commands, 'clearContactBlock').mockImplementation(async (id) => ({
    deletedIds: [id],
  }))
  vi.spyOn(commands, 'clearContactBlocksByTitle').mockResolvedValue({
    deletedIds: [],
  })
  vi.spyOn(commands, 'clearContact').mockImplementation(async (id) => ({
    id,
    deleted: true,
  }))
  vi.spyOn(commands, 'setContactsIntroLine').mockResolvedValue()
  vi.spyOn(settings, 'captureSetting').mockResolvedValue(originalIntroSnapshot)
  vi.spyOn(settings, 'restoreSetting').mockResolvedValue()
})

afterEach(() => vi.restoreAllMocks())

it('tears down contacts and intro line before blocks in LIFO order', async () => {
  const events: string[] = []
  const block = { id: 10, title: 'Support', description: null, position: 1 }
  const contact = {
    id: 20,
    blockId: 10,
    type: 'email',
    label: null,
    value: 'support@example.com',
    position: 1,
    visible: true,
  }
  vi.spyOn(commands, 'createContactBlock').mockResolvedValue(block)
  vi.spyOn(commands, 'createContact').mockResolvedValue(contact)
  vi.mocked(commands.clearContactBlock).mockImplementation(async (id) => {
    events.push(`clearBlock:${id}`)
    return { deletedIds: [id] }
  })
  vi.mocked(commands.clearContact).mockImplementation(async (id) => {
    events.push(`clearContact:${id}`)
    return { id, deleted: true }
  })
  vi.mocked(settings.restoreSetting).mockImplementation(async (snapshot) => {
    events.push(`restore:${snapshot.key}`)
  })

  await contactsFixtures({}, async (scope) => {
    expect(await scope.block({ title: 'Support' })).toBe(block)
    expect(
      await scope.contact({
        blockId: block.id,
        type: 'email',
        value: 'support@example.com',
      }),
    ).toBe(contact)
    await scope.introLine('Write to us anytime.')

    expect(commands.clearContactBlock).not.toHaveBeenCalled()
    expect(commands.clearContact).not.toHaveBeenCalled()
    expect(settings.restoreSetting).not.toHaveBeenCalled()
  })

  expect(events).toEqual([
    'restore:contacts.intro_line',
    'clearContact:20',
    'clearBlock:10',
  ])
})

it('does not claim a failed block or contact create, while cleaning earlier setup', async () => {
  const block = { id: 10, title: 'Support', description: null, position: 1 }
  const refusal = new Error('Unknown contact type')
  vi.spyOn(commands, 'createContactBlock').mockResolvedValue(block)
  vi.spyOn(commands, 'createContact').mockRejectedValue(refusal)

  await expect(
    contactsFixtures({}, async (scope) => {
      await scope.block({ title: 'Support' })
      await scope.contact({ blockId: block.id, type: 'fax', value: '123' })
    }),
  ).rejects.toBe(refusal)

  expect(commands.clearContact).not.toHaveBeenCalled()
  expect(commands.clearContactBlock).toHaveBeenCalledExactlyOnceWith(10)
})

it('failed block creation registers no cleanup', async () => {
  const refusal = new Error('Block title cannot be empty')
  vi.spyOn(commands, 'createContactBlock').mockRejectedValue(refusal)

  await expect(
    contactsFixtures({}, async (scope) => {
      await scope.block({ title: '' })
    }),
  ).rejects.toBe(refusal)

  expect(commands.clearContactBlock).not.toHaveBeenCalled()
})

it('captures committed block and contact ids even if the caller mutates the returned objects', async () => {
  vi.spyOn(commands, 'createContactBlock').mockResolvedValue({
    id: 14,
    title: 'Support',
    description: null,
    position: 1,
  })
  vi.spyOn(commands, 'createContact').mockResolvedValue({
    id: 42,
    blockId: 14,
    type: 'email',
    label: null,
    value: 'support@example.com',
    position: 1,
    visible: true,
  })

  await contactsFixtures({}, async (scope) => {
    const block = await scope.block({ title: 'Support' })
    const contact = await scope.contact({
      blockId: block.id,
      type: 'email',
      value: 'support@example.com',
    })
    block.id = 999
    contact.id = 888
  })

  expect(commands.clearContact).toHaveBeenCalledExactlyOnceWith(42)
  expect(commands.clearContactBlock).toHaveBeenCalledExactlyOnceWith(14)
})

it('ownBlockTitle clears before and after a UI step even when the test fails', async () => {
  const events: string[] = []
  vi.mocked(commands.clearContactBlocksByTitle).mockImplementation(
    async (title) => {
      events.push(`clearTitle:${title}`)
      return { deletedIds: [] }
    },
  )
  const failure = new Error('Assertion failed after UI add')

  await expect(
    contactsFixtures({}, async (scope) => {
      expect(await scope.ownBlockTitle('UI Created Block')).toBe(
        'UI Created Block',
      )
      events.push('UI submit')
      throw failure
    }),
  ).rejects.toBe(failure)

  expect(events).toEqual([
    'clearTitle:UI Created Block',
    'UI submit',
    'clearTitle:UI Created Block',
  ])
})

it('ownBlockTitle does not register teardown if the initial clear refuses', async () => {
  const refusal = new Error('Contacts library unavailable')
  vi.mocked(commands.clearContactBlocksByTitle).mockRejectedValue(refusal)

  await expect(
    contactsFixtures({}, async (scope) => {
      await scope.ownBlockTitle('UI Created Block')
      throw new Error('Must not reach UI step')
    }),
  ).rejects.toBe(refusal)

  expect(commands.clearContactBlocksByTitle).toHaveBeenCalledTimes(1)
})

it.each(['', '   ', '\n', null, undefined, 99])(
  'ownBlockTitle rejects blank or non-string title %p before clearing or arming teardown',
  async (invalidTitle) => {
    await expect(
      contactsFixtures({}, async (scope) => {
        await scope.ownBlockTitle(invalidTitle as string)
      }),
    ).rejects.toThrow('Contact block title must be a non-empty string.')

    expect(commands.clearContactBlocksByTitle).not.toHaveBeenCalled()
  },
)

it('introLine captures the original snapshot, writes the value, and restores even if the write fails', async () => {
  const writeFailure = new Error('Intro line exceeds maximum length')
  vi.mocked(commands.setContactsIntroLine).mockRejectedValueOnce(writeFailure)

  await expect(
    contactsFixtures({}, async (scope) => {
      await scope.introLine('Too long intro line')
    }),
  ).rejects.toBe(writeFailure)

  expect(settings.captureSetting).toHaveBeenCalledExactlyOnceWith(
    'contacts.intro_line',
  )
  expect(commands.setContactsIntroLine).toHaveBeenCalledExactlyOnceWith(
    'Too long intro line',
  )
  expect(settings.restoreSetting).toHaveBeenCalledExactlyOnceWith(
    originalIntroSnapshot,
  )
})

it('introLine restores its snapshot when the test body fails after writing', async () => {
  const testFailure = new Error('Visible intro line mismatch')

  await expect(
    contactsFixtures({}, async (scope) => {
      await scope.introLine('Questions? Reach out.')
      throw testFailure
    }),
  ).rejects.toBe(testFailure)

  expect(settings.restoreSetting).toHaveBeenCalledExactlyOnceWith(
    originalIntroSnapshot,
  )
})

it('introLine does not write or register restore when snapshot capture fails', async () => {
  const captureFailure = new Error('Settings snapshot failed')
  vi.mocked(settings.captureSetting).mockRejectedValueOnce(captureFailure)

  await expect(
    contactsFixtures({}, async (scope) => {
      await scope.introLine('Questions? Reach out.')
    }),
  ).rejects.toBe(captureFailure)

  expect(commands.setContactsIntroLine).not.toHaveBeenCalled()
  expect(settings.restoreSetting).not.toHaveBeenCalled()
})

it('awaits each LIFO teardown sequentially and does not repeat consumed steps on a second cleanup', async () => {
  const scope = createContactsFixtureScope()
  const events: string[] = []
  let finish!: () => void
  const pending = new Promise<void>((resolve) => {
    finish = resolve
  })

  scope.defer(async () => {
    events.push('block')
  })
  scope.defer(async () => {
    events.push('contact:start')
    await pending
    events.push('contact:end')
  })

  const firstCleanup = scope.cleanup()
  expect(events).toEqual(['contact:start'])
  finish()
  await firstCleanup
  await scope.cleanup()

  expect(events).toEqual(['contact:start', 'contact:end', 'block'])
})

it('cleanup attempts every remaining step after a failure and throws AggregateError', async () => {
  const scope = createContactsFixtureScope()
  const firstFailure = new Error('Clear contact refused')
  const secondFailure = new Error('Restore intro line refused')
  const events: string[] = []

  scope.defer(async () => {
    events.push('block cleared')
  })
  scope.defer(async () => {
    events.push('restore intro line')
    throw secondFailure
  })
  scope.defer(async () => {
    events.push('clear contact')
    throw firstFailure
  })

  const error = await scope.cleanup().catch((caught: unknown) => caught)
  expect(error).toBeInstanceOf(AggregateError)
  const aggregate = error as AggregateError
  expect(aggregate.message).toBe('Contacts fixture cleanup failed')
  expect(aggregate.errors).toEqual([firstFailure, secondFailure])
  expect(events).toEqual([
    'clear contact',
    'restore intro line',
    'block cleared',
  ])

  // Consumed steps are not retried on a subsequent cleanup call.
  await expect(scope.cleanup()).resolves.toBeUndefined()
  expect(events).toHaveLength(3)
})

it('contactsFixtures preserves original test error first alongside cleanup failures in AggregateError', async () => {
  const original = new Error('Original test failure')
  const contactFailure = new Error('Contact clear refused')
  const blockFailure = new Error('Block clear refused')
  const events: string[] = []

  const result = contactsFixtures({}, async (scope) => {
    scope.defer(async () => {
      events.push('clear block')
      throw blockFailure
    })
    scope.defer(async () => {
      events.push('restore intro')
    })
    scope.defer(async () => {
      events.push('clear contact')
      throw contactFailure
    })
    throw original
  })

  const error = await result.catch((caught: unknown) => caught)
  expect(error).toBeInstanceOf(AggregateError)
  const aggregate = error as AggregateError
  expect(aggregate.message).toBe('Contacts fixture teardown failed')
  expect(aggregate.errors).toEqual([original, contactFailure, blockFailure])
  expect(aggregate.cause).toBe(original)
  expect(events).toEqual(['clear contact', 'restore intro', 'clear block'])
})

it('contactsFixtures reports cleanup-only failures in AggregateError with first error as cause', async () => {
  const cleanupFailure = new Error('Teardown refused')
  const teardown = vi.fn(async () => {
    throw cleanupFailure
  })

  const error = await contactsFixtures({}, async (scope) => {
    scope.defer(teardown)
  }).catch((caught: unknown) => caught)

  expect(error).toBeInstanceOf(AggregateError)
  const aggregate = error as AggregateError
  expect(aggregate.message).toBe('Contacts fixture teardown failed')
  expect(aggregate.errors).toEqual([cleanupFailure])
  expect(aggregate.cause).toBe(cleanupFailure)
  expect(teardown).toHaveBeenCalledTimes(1)
})

it('keeps scopes independent when overlapping tests run concurrently', async () => {
  const events: string[] = []
  let firstScope: ContactsFixtureScope | undefined
  let release!: () => void
  const gate = new Promise<void>((resolve) => {
    release = resolve
  })

  const first = contactsFixtures({}, async (scope) => {
    firstScope = scope
    scope.defer(async () => {
      events.push('first')
    })
    await gate
  })

  await contactsFixtures({}, async (scope) => {
    expect(scope).not.toBe(firstScope)
    scope.defer(async () => {
      events.push('second')
    })
  })

  expect(events).toEqual(['second'])
  release()
  await first
  expect(events).toEqual(['second', 'first'])
})
