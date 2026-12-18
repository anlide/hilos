// @vitest-environment happy-dom
import type { ElementHandle, Locator, Page } from '@playwright/test'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { dismissToasts } from '../toasts.js'

afterEach(() => {
  document.body.replaceChildren()
  vi.restoreAllMocks()
})

interface MockHandle {
  node: HTMLButtonElement
  label: string
  click: ReturnType<typeof vi.fn>
  dispose: ReturnType<typeof vi.fn>
}

function mountCloseButton(label: string): HTMLButtonElement {
  const button = document.createElement('button')
  button.setAttribute('data-id', 'hilos-toast-close')
  button.dataset.label = label
  document.body.append(button)
  return button
}

function createToastPage(
  onClick: (
    node: HTMLButtonElement,
    label: string,
    options?: { timeout?: number },
  ) => Promise<void>,
) {
  const events: string[] = []
  const handles: MockHandle[] = []
  const nodeByHandle = new WeakMap<object, HTMLButtonElement>()
  const labelByHandle = new WeakMap<object, string>()

  const elementHandles = vi.fn(async () => {
    const nodes = Array.from(
      document.querySelectorAll<HTMLButtonElement>(
        '[data-id="hilos-toast-close"]',
      ),
    )
    return nodes.map((node) => {
      const label = node.dataset.label ?? 'unknown'
      const click = vi.fn(async (options?: { timeout?: number }) => {
        events.push(`click:${label}`)
        await onClick(node, label, options)
      })
      const dispose = vi.fn(async () => {
        events.push(`dispose:${label}`)
      })
      const handle = {
        node,
        label,
        click,
        dispose,
      }
      handles.push(handle)
      nodeByHandle.set(handle, node)
      labelByHandle.set(handle, label)
      return handle as unknown as ElementHandle<SVGElement | HTMLElement>
    })
  })

  const settleWaitFor = vi.fn(async () => undefined)
  const locator = {
    elementHandles,
    first: () => ({ waitFor: settleWaitFor }),
  } as unknown as Locator

  const waitForFunction = vi.fn(
    async (
      predicate: (node: SVGElement | HTMLElement) => boolean,
      arg: ElementHandle<SVGElement | HTMLElement>,
      options?: { timeout?: number },
    ) => {
      const node = nodeByHandle.get(arg)
      const label = labelByHandle.get(arg) ?? 'unknown'
      expect(node).toBeDefined()
      expect(options).toEqual({ timeout: 2_000 })
      events.push(`wait-start:${label}`)
      for (let tick = 0; tick < 10; tick += 1) {
        if (predicate(node!)) {
          events.push(`wait-done:${label}`)
          return undefined
        }
        await Promise.resolve()
      }
      throw new Error(`Node ${label} never detached`)
    },
  )

  const page = {
    getByTestId: vi.fn((testId: string) => {
      expect(testId).toBe('hilos-toast-close')
      return locator
    }),
    waitForFunction,
  } as unknown as Page

  return {
    page,
    events,
    handles,
    elementHandles,
    waitForFunction,
    settleWaitFor,
  }
}

describe('dismissToasts', () => {
  it('returns immediately when the stack is empty', async () => {
    const f = createToastPage(async () => undefined)

    await dismissToasts(f.page)

    expect(f.elementHandles).toHaveBeenCalledTimes(1)
    expect(f.handles).toEqual([])
    expect(f.waitForFunction).not.toHaveBeenCalled()
    expect(f.settleWaitFor).not.toHaveBeenCalled()
  })

  it('waits for the clicked toast to detach asynchronously before sweeping again', async () => {
    const first = mountCloseButton('first')
    const f = createToastPage(async (node, label) => {
      // Detach after click resolves, matching async Angular/Vue teardown.
      void Promise.resolve()
        .then(() => Promise.resolve())
        .then(() => {
          f.events.push(`detach:${label}`)
          node.remove()
        })
    })

    await dismissToasts(f.page)

    expect(first.isConnected).toBe(false)
    expect(f.elementHandles).toHaveBeenCalledTimes(2)
    expect(f.handles).toHaveLength(1)
    expect(f.handles[0].click).toHaveBeenCalledExactlyOnceWith({
      timeout: 2_000,
    })
    expect(f.waitForFunction).toHaveBeenCalledTimes(1)
    expect(f.handles[0].dispose).toHaveBeenCalledTimes(1)
    expect(f.settleWaitFor).not.toHaveBeenCalled()
    expect(f.events).toEqual([
      'click:first',
      'wait-start:first',
      'detach:first',
      'wait-done:first',
      'dispose:first',
    ])
  })

  it('dismisses a queued overflow toast that replaces the closed card at count 1', async () => {
    const first = mountCloseButton('first')
    let second: HTMLButtonElement | undefined
    const f = createToastPage(async (node, label) => {
      void Promise.resolve().then(() => {
        f.events.push(`detach:${label}`)
        node.remove()
        if (label === 'first') {
          second = mountCloseButton('second')
        }
      })
    })

    await dismissToasts(f.page)

    expect(first.isConnected).toBe(false)
    expect(second?.isConnected).toBe(false)
    expect(f.elementHandles).toHaveBeenCalledTimes(3)
    expect(f.handles.map((h) => h.label)).toEqual(['first', 'second'])
    expect(f.handles[0].click).toHaveBeenCalledExactlyOnceWith({
      timeout: 2_000,
    })
    expect(f.handles[1].click).toHaveBeenCalledExactlyOnceWith({
      timeout: 2_000,
    })
    expect(f.waitForFunction).toHaveBeenCalledTimes(2)
    expect(f.handles[0].dispose).toHaveBeenCalledTimes(1)
    expect(f.handles[1].dispose).toHaveBeenCalledTimes(1)
    expect(f.settleWaitFor).not.toHaveBeenCalled()
  })

  it('skips the detach wait and disposes every snapshotted handle when click fails on a detached button', async () => {
    const older = mountCloseButton('older')
    const newer = mountCloseButton('newer')
    const f = createToastPage(async (node, label) => {
      if (label === 'newer') {
        node.remove()
        throw new Error('Element is not attached to the DOM')
      }
      node.remove()
    })

    await dismissToasts(f.page)

    expect(older.isConnected).toBe(false)
    expect(newer.isConnected).toBe(false)
    expect(f.elementHandles).toHaveBeenCalledTimes(3)
    // Pass 1 snapshots [older, newer], tries newer (rejects), disposes both.
    // Pass 2 snapshots [older], clicks older, waits for detach, disposes it.
    expect(f.handles.map((h) => h.label)).toEqual(['older', 'newer', 'older'])
    expect(f.handles[0].click).not.toHaveBeenCalled()
    expect(f.handles[1].click).toHaveBeenCalledTimes(1)
    expect(f.handles[2].click).toHaveBeenCalledTimes(1)
    expect(f.waitForFunction).toHaveBeenCalledTimes(1)
    expect(f.handles.every((h) => h.dispose.mock.calls.length === 1)).toBe(true)
    expect(f.settleWaitFor).not.toHaveBeenCalled()
    expect(f.events).toEqual([
      'click:newer',
      'dispose:older',
      'dispose:newer',
      'click:older',
      'wait-start:older',
      'wait-done:older',
      'dispose:older',
    ])
  })
})
