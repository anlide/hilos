import { describe, expect, it, vi } from 'vitest'

import { createHilosLogViewer } from '../../../src/admin/logs/hilosLogViewer.js'
import { formatBytes } from '../../../src/format/bytes.js'
import { createAppPageRouter } from '../../../src/routing/appPageRouter.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { createSignal } from '../../../src/state/signal.js'
import {
  readWireContract,
  type WireContractCase,
} from '../../wireContract/wireContract.js'
import { openWirePage } from '../../wireContract/wireSocket.js'

function openViewer(follow: boolean) {
  const page = openWirePage(HilosPages.LOGS_VIEW)
  const route = createAppPageRouter({}).match(
    '/hilos/logs/view/node-1/live/worker-0.log',
  )
  const viewer = createHilosLogViewer(page, {
    currentRoute: createSignal(route),
    replacePath: vi.fn(),
  })
  if (!follow) viewer.setFollow(false)
  viewer.start()
  return {
    viewer,
    deliver: page.deliver,
    sent: () => String(page.socket.send.mock.lastCall?.[0]),
    close() {
      viewer.dispose()
      page.close()
    },
  }
}

type Viewer = ReturnType<typeof openViewer>

async function withViewer(
  follow: boolean,
  proof: (view: Viewer) => void | Promise<void>,
) {
  const view = openViewer(follow)
  try {
    await proof(view)
  } finally {
    view.close()
  }
}

function deliverTrackedReply(view: Viewer, sample: WireContractCase) {
  const request = JSON.parse(view.sent()) as { requestId: string }
  expect(sample.frame.requestId).toBe(request.requestId)
  expect(sample.frame.data).toHaveProperty('requestId', request.requestId)
  view.deliver(sample.text)
}

function proveAction(file: string, follow: boolean, success: string) {
  return readWireContract(file).prove({
    request: (sample) =>
      withViewer(follow, ({ sent }) => sample.expectSent(sent())),
    [success]: (sample) =>
      withViewer(follow, async (view) => {
        const { viewer } = view
        expect(viewer.busy.get()).toBe(true)
        deliverTrackedReply(view, sample)
        await Promise.resolve()
        expect(viewer.busy.get()).toBe(false)
        expect(viewer.refusal.get()).toBeNull()
        expect(viewer.readable.get()).toBe(true)
        expect(viewer.following.get()).toBe(follow)
        expect(viewer.rows.get()).toMatchObject([
          { kind: 'entry', level: 'INFO', text: 'first entry' },
        ])
      }),
    refused: (sample) =>
      withViewer(follow, async (view) => {
        const { viewer } = view
        expect(viewer.busy.get()).toBe(true)
        deliverTrackedReply(view, sample)
        await Promise.resolve()
        expect(viewer.busy.get()).toBe(false)
        expect(viewer.following.get()).toBe(false)
        expect(viewer.rows.get()).toEqual([])
        expect(viewer.refusal.get()).toBe(
          'Cluster node Archive (node-1) is offline',
        )
      }),
  })
}

/** Start the stream with a cursor available, so a rotation visibly cancels Earlier. */
async function confirmFollow({ deliver, viewer }: Viewer, requestId: string) {
  deliver(
    JSON.stringify({
      type: 'action_success',
      outcome: 'success',
      requestId,
      data: {
        action: 'logs_follow_start',
        requestId,
        reply: {
          readable: true,
          lines: [],
          nextCursor: 32,
          hasMore: true,
          fileId: '12:345',
        },
      },
    }),
  )
  await Promise.resolve()
  expect(viewer.following.get()).toBe(true)
  expect(viewer.hasMore.get()).toBe(true)
}

function proveFrame(sample: WireContractCase, check: (view: Viewer) => void) {
  expect(sample.from).toBe('server')
  return withViewer(true, async (view) => {
    await confirmFollow(view, '1')
    view.deliver(sample.text)
    check(view)

    view.viewer.setFollow(true)
    await confirmFollow(view, '2')
    view.deliver(sample.text)
    expect(view.viewer.rows.get()).toEqual([])
    expect(view.viewer.following.get()).toBe(true)
    expect(view.viewer.hasMore.get()).toBe(true)
  })
}

describe('Logs viewer wire contracts', () => {
  it('reads the selected file and reports an offline node', () =>
    proveAction('action/logs_read_lines.json', false, 'read'))

  it('starts the requested follow or shows the refusal', () =>
    proveAction('action/logs_follow_start.json', true, 'started'))

  it('stops the current follow without waiting for a reply', () =>
    readWireContract('action/logs_follow_stop.json').prove({
      request: (sample) =>
        withViewer(true, async (view) => {
          await confirmFollow(view, '1')
          view.viewer.setFollow(false)
          sample.expectSent(view.sent())
          expect(view.viewer.following.get()).toBe(false)
          expect(view.viewer.busy.get()).toBe(false)
        }),
    }))

  it('delivers append, rotate, skip and stop only to the matching follow', () =>
    readWireContract('frame/logs_lines_appended.json').prove({
      append: (sample) =>
        proveFrame(sample, ({ viewer }) => {
          expect(viewer.rows.get()).toMatchObject([
            { kind: 'entry', level: 'INFO', text: 'next entry' },
          ])
        }),
      rotate: (sample) =>
        proveFrame(sample, ({ viewer }) => {
          expect(viewer.rows.get()).toMatchObject([
            { kind: 'notice', notice: 'rotated' },
          ])
          expect(viewer.hasMore.get()).toBe(false)
        }),
      skip: (sample) =>
        proveFrame(sample, ({ viewer }) => {
          expect(viewer.rows.get()).toMatchObject([
            {
              kind: 'notice',
              notice: 'skipped',
              text: `Jumped over ${formatBytes(1_100_000)} to catch up.`,
            },
          ])
        }),
      stop: (sample) =>
        proveFrame(sample, ({ viewer }) => {
          expect(viewer.rows.get()).toMatchObject([
            { kind: 'notice', notice: 'stopped' },
          ])
          expect(viewer.following.get()).toBe(false)
          expect(viewer.followRequested.get()).toBe(false)
        }),
    }))
})
