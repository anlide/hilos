import {
  ActionError,
  createHilosConnection,
  type ActionLifecycle,
  type HilosConnection,
} from '@hilos/core/base'
import { expect, vi } from 'vitest'
import { Socket } from '../status/fixtures.js'
import {
  type WireContract,
  type WireContractCase,
  type WireJsonObject,
} from '../wireContract/wireContract.js'

interface PrivacyEraseView {
  confirm(): Promise<void>
  update(run: () => void): Promise<void>
  find(id: string): HTMLElement | null
  unmount(): void
}

/**
 * Exercise the same Privacy confirmation and socket replies through each SDK.
 *
 * @param contract Shared browser-erase sample.
 * @param mount Mounts the SDK's real Privacy page with the fresh connection and lifecycle.
 */
export function proveBrowserErase(
  contract: WireContract,
  mount: (
    connection: HilosConnection,
    actions: ActionLifecycle,
  ) => PrivacyEraseView,
): Promise<void> {
  async function run(
    kind: 'request' | 'success' | 'refused',
    contractCase: WireContractCase,
  ) {
    const socket = new Socket()
    const { connection, actions } = createHilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket,
    })
    connection.connect()
    socket.emit('open')
    const dispatch = vi.spyOn(actions, 'dispatch')
    const view = mount(connection, actions)

    try {
      await view.confirm()
      expect(view.find('privacy-erase-confirm')).not.toBeNull()
      expect(view.find('privacy-erase-done')).toBeNull()
      expect(dispatch).toHaveBeenCalledTimes(1)
      const handle = dispatch.mock.results[0].value
      expect(handle.requestId).toBe('1')
      if (kind === 'request') {
        contractCase.expectSent(String(socket.send.mock.lastCall?.[0]))
        return
      }

      await view.update(() =>
        socket.emit('message', { data: contractCase.text }),
      )
      if (kind === 'success') {
        await expect(handle.done).resolves.toStrictEqual({
          message: undefined,
          reply: undefined,
        })
        expect(view.find('privacy-erase-confirm')).toBeNull()
        const done = view.find('privacy-erase-done')
        expect(done?.textContent).toContain(
          'Nothing about your account changed.',
        )
        expect(done?.textContent).toContain('a new one begun')
        expect(view.find('privacy-erase-partial')).toBeNull()
      } else {
        const data = contractCase.frame.data as WireJsonObject
        await expect(handle.done).rejects.toBeInstanceOf(ActionError)
        await expect(handle.done).rejects.toMatchObject({
          action: data.action,
          outcome: contractCase.frame.outcome,
          message: data.reason,
          errorCode: undefined,
        })
        expect(
          view.find('privacy-erase-confirm')?.closest('[role="dialog"]'),
        ).toBeInstanceOf(HTMLElement)
        expect(view.find('privacy-erase-error')?.textContent).toContain(
          data.reason,
        )
        expect(view.find('privacy-erase-done')).toBeNull()

        await view.update(() => view.find('privacy-erase-cancel')!.click())

        expect(view.find('privacy-erase-confirm')).toBeNull()
        const done = view.find('privacy-erase-done')
        expect(done?.textContent).toContain(
          'Nothing about your account changed.',
        )
        expect(view.find('privacy-erase-partial')?.textContent).toContain(
          data.reason,
        )
        expect(done?.textContent).not.toContain('a new one begun')
      }
    } finally {
      await view.update(() => connection.close())
      view.unmount()
    }
  }

  return contract.prove({
    request: (contractCase) => run('request', contractCase),
    success: (contractCase) => run('success', contractCase),
    refused: (contractCase) => run('refused', contractCase),
  })
}
