// The same retained worker roster in the three SDKs.
import {
  applyServerTime,
  offsetMs,
  SIGNAL_HANDSHAKE_RESPONSE,
  type ProjectSignal,
} from '@hilos/core/base'
import { getByRole } from '@testing-library/dom'
import type * as Vitest from 'vitest'
import { bindReader } from '../core/test/format/readerFixture.js'
import { readTextWithoutAriaHidden } from '../test/breadcrumb.js'

interface WorkersView {
  readonly root: Element
  projectSignal(signal: Pick<ProjectSignal, 'type' | 'data'>): void
  update(change: () => void): void | Promise<void>
  unmount(): void
}

/** Exercise the row and card at the reader's midnight without another report. */
export function registerDaemonWorkerBusyCase(
  { it, expect, vi }: Pick<typeof Vitest, 'it' | 'expect' | 'vi'>,
  mount: (deadline: number) => WorkersView | Promise<WorkersView>,
): void {
  it('keeps Busy current at local midnight and names idle workers in rows and cards', async () => {
    vi.useFakeTimers({ now: Date.UTC(2026, 0, 6, 4, 59, 59) })
    const reader = bindReader()
    const previousOffset = offsetMs()
    let view: WorkersView | undefined
    try {
      applyServerTime(Date.now())
      reader.choose('UTC')
      view = await mount(Date.UTC(2026, 0, 6, 5, 15))
      const { root, projectSignal } = view
      const headers = [...root.querySelectorAll('th[scope="col"]')]
      const column = headers.findIndex(
        (header) => header.textContent.trim() === 'Busy',
      )
      expect(headers[column - 1]?.textContent.trim()).toBe('Memory')

      const row = (key: string) =>
        root.querySelector<HTMLElement>(`[data-id="hilos-table-row-${key}"]`)!
      const cardField = (key: string) => {
        const card = root.querySelector(`[data-id="hilos-table-card-${key}"]`)!
        return [...card.querySelectorAll('dt')].find(
          (term) => term.textContent.trim() === 'Busy',
        )!.nextElementSibling!
      }
      const busy = [
        row('regular:1').querySelectorAll('td')[column]!,
        cardField('regular:1'),
      ]
      const idleRow = row('regular:2')
      const idle = [
        idleRow.querySelectorAll('td')[column]!,
        cardField('regular:2'),
      ]
      const expectBusy = (moment: string) => {
        for (const field of busy)
          expect(field.textContent.trim()).toBe(
            `until ${moment} · room:12: Saving history`,
          )
      }
      expectBusy('today, 05:15')
      for (const field of idle) {
        expect
          .soft(field.querySelector('[aria-hidden="true"]')?.textContent)
          .toBe('·')
        expect.soft(readTextWithoutAriaHidden(field)).toBe('Idle')
      }
      expect(getByRole(idleRow, 'cell', { name: 'Idle' })).toBe(idle[0])

      await view.update(() => reader.choose('America/New_York'))
      expectBusy('tomorrow, 00:15')
      await view.update(() => reader.region({ time: 'hh:mm:ss a' }))
      expectBusy('tomorrow, 12:15 AM')
      await view.update(() => window.dispatchEvent(new Event('focus')))
      const handshake = (serverTimeMs: number) => {
        applyServerTime(serverTimeMs)
        projectSignal({
          type: SIGNAL_HANDSHAKE_RESPONSE,
          data: { data: { serverTimeMs } },
        })
      }
      await view.update(() => handshake(Date.UTC(2026, 0, 6, 18)))
      expectBusy('today, 12:15 AM')
      await view.update(() => handshake(Date.now()))
      expectBusy('tomorrow, 12:15 AM')
      await view.update(() => vi.advanceTimersByTime(1000))
      expectBusy('today, 12:15 AM')
      await view.update(() => {
        vi.setSystemTime(Date.UTC(2026, 0, 7, 5))
        window.dispatchEvent(new Event('focus'))
      })
      expectBusy('yesterday, 12:15 AM')
    } finally {
      view?.unmount()
      reader.region(null)
      reader.choose(null)
      reader.release()
      applyServerTime(Date.now() + previousOffset)
      vi.useRealTimers()
    }
  })
}
