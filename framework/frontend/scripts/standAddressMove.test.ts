import { existsSync } from 'node:fs'
import {
  mkdir,
  mkdtemp,
  readFile,
  rename,
  rm,
  writeFile,
} from 'node:fs/promises'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'

import { standAddressMoveControl } from './standAddressMove.mjs'

let directory: string

beforeEach(async () => {
  directory = await mkdtemp(join(tmpdir(), 'stand-address-move-'))
  vi.stubEnv('STAND_ADDRESS_MOVE_CONTROL_DIR', directory)
  vi.stubEnv('STAND_ADDRESS_MOVE_RUN_ID', 'run-a')
})

afterEach(async () => {
  vi.unstubAllEnvs()
  await rm(directory, { recursive: true, force: true })
})

/** Take the next request the way the host does: read it whole, then remove it. */
async function takeRequest(): Promise<unknown> {
  const path = join(directory, 'request.json')
  await vi.waitFor(() => expect(existsSync(path)).toBe(true))
  const request: unknown = JSON.parse(await readFile(path, 'utf8'))
  await rm(path)

  return request
}

/** Leave an answer the way the host does. */
async function answer(response: object): Promise<void> {
  const draft = join(directory, 'response.tmp')
  await writeFile(draft, JSON.stringify(response))
  await rename(draft, join(directory, 'response.json'))
}

it.each(['STAND_ADDRESS_MOVE_CONTROL_DIR', 'STAND_ADDRESS_MOVE_RUN_ID'])(
  'refuses a runner that was not given %s',
  (variable) => {
    vi.stubEnv(variable, undefined)

    expect(() => standAddressMoveControl()).toThrow(
      'the address move needs its run-scoped fixture',
    )
  },
)

it('sends its run and a growing number, and hands back what the operation left', async () => {
  const control = standAddressMoveControl()

  const moved = control.request('move')
  await expect(takeRequest()).resolves.toEqual({
    runId: 'run-a',
    sequence: 1,
    operation: 'move',
  })
  await answer({
    sequence: 1,
    result: { origins: ['https://new.example.test'] },
  })
  await expect(moved).resolves.toEqual({
    origins: ['https://new.example.test'],
  })

  const restored = control.request('restore')
  await expect(takeRequest()).resolves.toEqual({
    runId: 'run-a',
    sequence: 2,
    operation: 'restore',
  })
  await answer({
    sequence: 2,
    result: { origins: ['https://old.example.test'] },
  })
  await expect(restored).resolves.toEqual({
    origins: ['https://old.example.test'],
  })
})

it('counts on across the tests of a run, a new worker process included', async () => {
  // Every test opens its own control; a new worker process loads the module anew.
  const inNewWorker = async () => {
    vi.resetModules()

    return (await import('./standAddressMove.mjs')).standAddressMoveControl()
  }
  const controls = [
    standAddressMoveControl(),
    standAddressMoveControl(),
    await inNewWorker(),
  ]

  for (const [index, control] of controls.entries()) {
    const restored = control.request('restore')
    await expect(takeRequest()).resolves.toEqual({
      runId: 'run-a',
      sequence: index + 1,
      operation: 'restore',
    })
    await answer({
      sequence: index + 1,
      result: { origins: ['https://old.example.test'] },
    })
    await restored
  }
})

it('passes over the answer a worker process that is gone was waiting for', async () => {
  // The first request ends unanswered: its waiting trips over a directory in the
  // place of the answer, the way a killed worker process ends its own.
  const abandoned = standAddressMoveControl().request('move')
  await takeRequest()
  await mkdir(join(directory, 'response.json'))
  await expect(abandoned).rejects.toMatchObject({ code: 'EISDIR' })
  await rm(join(directory, 'response.json'), { recursive: true })
  await answer({
    sequence: 1,
    result: { origins: ['https://new.example.test'] },
  })

  const restored = standAddressMoveControl().request('restore')
  await expect(takeRequest()).resolves.toMatchObject({ sequence: 2 })
  await vi.waitFor(() =>
    expect(existsSync(join(directory, 'response.json'))).toBe(false),
  )
  await answer({
    sequence: 2,
    result: { origins: ['https://old.example.test'] },
  })
  await expect(restored).resolves.toEqual({
    origins: ['https://old.example.test'],
  })
})

it('refuses the answer to another request', async () => {
  const moved = standAddressMoveControl().request('move')
  await takeRequest()
  await answer({
    sequence: 7,
    result: { origins: ['https://new.example.test'] },
  })

  await expect(moved).rejects.toThrow(
    'the stand answered address-move request 7 instead of 1',
  )
})

it('throws the reason the host gives', async () => {
  const moved = standAddressMoveControl().request('move')
  await takeRequest()
  await answer({ sequence: 1, error: 'the daemon did not answer within 240s' })

  await expect(moved).rejects.toThrow(
    'the stand could not move: the daemon did not answer within 240s',
  )
})

it('puts a request in place whole, through a file of another name', async () => {
  // The draft's name is taken by a directory, so a request that is written there
  // first fails, and one written straight into place does not.
  await mkdir(join(directory, 'request.tmp'))

  await expect(standAddressMoveControl().request('move')).rejects.toMatchObject(
    {
      code: 'EISDIR',
      path: join(directory, 'request.tmp'),
    },
  )
  expect(existsSync(join(directory, 'request.json'))).toBe(false)
})

it('keeps a request back until the one before it is answered', async () => {
  const control = standAddressMoveControl()
  const moved = control.request('move')
  const restored = control.request('restore')

  await expect(takeRequest()).resolves.toMatchObject({ operation: 'move' })
  await answer({ sequence: 1, error: 'docker did not answer' })
  await expect(moved).rejects.toThrow('docker did not answer')

  await expect(takeRequest()).resolves.toMatchObject({
    sequence: 2,
    operation: 'restore',
  })
  await answer({
    sequence: 2,
    result: { origins: ['https://old.example.test'] },
  })
  await expect(restored).resolves.toEqual({
    origins: ['https://old.example.test'],
  })
})
