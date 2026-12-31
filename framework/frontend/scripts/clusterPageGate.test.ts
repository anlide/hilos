import { expect, it, vi } from 'vitest'

import {
  createClusterPageGate,
  pageGateSessionHash,
} from './clusterPageGate.mjs'

const target = {
  token: 'run-a',
  page: 'example_page',
  kind: 'page_subscribe',
  nodeId: 'remote-node',
} as const

it('arms with the exact page coordinates and a fingerprint of the session cookie', async () => {
  const armed = { phase: 'armed', ...target }
  const send = vi.fn().mockResolvedValue(armed)
  const gate = createClusterPageGate(send, target)
  const cookie = 'abc'

  await expect(gate.arm(cookie)).rejects.toThrow('requires a SHA-256')
  expect(send).not.toHaveBeenCalled()
  await expect(gate.arm(pageGateSessionHash(cookie))).resolves.toEqual(armed)
  expect(send).toHaveBeenCalledExactlyOnceWith('test:cluster:page:gate', {
    operation: 'arm',
    ...target,
    sessionTokenHash:
      'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad',
  })
})

it('accepts a held receipt only for this run with matching coordinates and an attempt id', async () => {
  const held = { phase: 'held', ...target, deliveryId: '42' }
  const released = { ...held, phase: 'released' }
  const canceled = { phase: 'canceled', token: target.token }
  const send = vi.fn()
  const gate = createClusterPageGate(send, target)

  for (const reply of [
    { ...held, token: 'run-b' },
    { ...held, page: 'another_page' },
    { ...held, kind: 'page_update_subscription' },
    { ...held, nodeId: 'another-node' },
    { ...held, phase: undefined },
    { ...held, phase: 'unknown' },
    { ...held, deliveryId: undefined },
    { ...held, deliveryId: 42 },
    { ...held, deliveryId: '' },
    { ...held, deliveryId: '0' },
    { ...held, deliveryId: '042' },
    { ...held, deliveryId: 'not-a-number' },
    { ...held, phase: 'armed' },
  ]) {
    send.mockResolvedValueOnce(reply)
    await expect(gate.status()).rejects.toThrow(
      'Invalid test:cluster:page:gate status reply',
    )
  }

  send.mockClear()
  const largeAttempt = { ...held, deliveryId: '9007199254740993' }
  send.mockResolvedValueOnce(held)
  send.mockResolvedValueOnce(largeAttempt)
  send.mockResolvedValueOnce(released)
  send.mockResolvedValueOnce(canceled)
  await expect(gate.status()).resolves.toEqual(held)
  await expect(gate.status()).resolves.toEqual(largeAttempt)
  await expect(gate.release()).resolves.toEqual(released)
  await expect(gate.cancel()).resolves.toEqual(canceled)
  expect(send.mock.calls).toEqual(
    ['status', 'status', 'release', 'cancel'].map((operation) => [
      'test:cluster:page:gate',
      { operation, token: target.token },
    ]),
  )
})
