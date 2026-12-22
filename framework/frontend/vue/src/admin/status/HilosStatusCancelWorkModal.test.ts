import { nextTick } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { hilosToasts, HILOS_VIEW_MODE_STRIP_TEXT_ID } from '@hilos/core/base'

import {
  announcement,
  body,
  settled,
  worksPage,
  workRow,
} from '../../../test/statusWorksFixtures.js'

const cleanups: (() => void)[] = []
beforeEach(() => vi.useFakeTimers())
afterEach(() => {
  for (const cleanup of cleanups.splice(0).reverse()) cleanup()
  hilosToasts.clear()
  vi.useRealTimers()
})
async function open(mode?: 'stale' | 'viewer') {
  const h = await worksPage(cleanups, mode === 'viewer')
  h.window()
  if (mode === 'stale')
    h.delta({ kind: 'row_stale', rowKey: '7', staleSources: ['work'] })
  await nextTick()
  const opener = await h.open('cancel')
  return { ...h, opener }
}
const form = () => body().get('[data-id="hilos-status-work-cancel-form"]')
const confirm = () => body().get('[data-id="hilos-status-work-cancel-confirm"]')

describe('HilosStatusCancelWorkModal with the real focused target and action handle', () => {
  it('names the confirmation, traps focus and returns to the opener', async () => {
    const h = await open()
    const modal = body().get('[data-id="modal"]')
    expect(modal.attributes('aria-label')).toBe('Cancel scheduled maintenance')
    expect(modal.attributes('aria-modal')).toBe('true')
    expect(document.activeElement).toBe(modal.element)
    ;(confirm().element as HTMLElement).focus()
    await modal.trigger('keydown', { key: 'Tab' })
    expect(document.activeElement).toBe(
      body().get('[data-id="modal-close"]').element,
    )
    await modal.trigger('keydown', { key: 'Tab', shiftKey: true })
    expect(document.activeElement).toBe(confirm().element)
    await modal.trigger('keydown', { key: 'Escape' })
    await settled()
    expect(body().find('[data-id="modal"]').exists()).toBe(false)
    expect(document.activeElement).toBe(h.opener.element)
    expect(h.sent).toEqual([])
    expect(h.focuses.at(-1)).toEqual([
      'hilos_status_works',
      'hilosStatusWorks',
      '',
    ])
  })

  it('sends the live version once, holds every busy close path and leaves the mail mark unchanged until a real row echo', async () => {
    const h = await open()
    h.update({ description: 'Latest description', version: 4 })
    await nextTick()
    await form().trigger('submit')
    expect(h.sent).toEqual([
      {
        action: 'hilos_status_work_cancel',
        requestId: expect.any(String),
        data: {
          workId: 7,
          publicId: announcement.publicId,
          expectedVersion: 4,
        },
      },
    ])
    expect(confirm().attributes('aria-busy')).toBe('true')
    expect(confirm().attributes('disabled')).toBeUndefined()
    expect(confirm().text()).toBe('Cancel maintenance')
    expect(
      (form().element.closest('fieldset') as HTMLFieldSetElement).disabled,
    ).toBe(true)
    await form().trigger('submit')
    await confirm().trigger('click')
    await body().get('[data-id="modal-close"]').trigger('click')
    await body().get('[data-id="modal"]').trigger('click')
    await body().get('[data-id="modal"]').trigger('keydown', { key: 'Escape' })
    await body()
      .get('[data-id="hilos-status-work-cancel-close"]')
      .trigger('click')
    expect(h.sent).toHaveLength(1)
    expect(body().find('[data-id="modal"]').exists()).toBe(true)
    expect(hilosToasts.toasts.get()).toEqual([])
    h.reply(true)
    await settled()
    expect(body().find('[data-id="modal"]').exists()).toBe(false)
    expect(hilosToasts.toasts.get().map((toast) => toast.message)).toEqual([
      'Announcement canceled.',
    ])
    expect(
      h.wrapper.get('table [data-id="hilos-status-work-mail-7"]').text(),
    ).toBe('—')
  })

  it('keeps the original title and interval and blocks cancellation after a change', async () => {
    const h = await open()
    const interval = () =>
      body().get('[data-id="hilos-status-work-cancel-interval"]').text()
    const original = interval()
    h.update({
      title: 'Latest title',
      startsAt: announcement.startsAt + 1000,
      version: 2,
    })
    await nextTick()
    expect(
      body().get('[data-id="hilos-status-work-cancel-target"]').text(),
    ).toBe(announcement.title)
    expect(interval()).toBe(original)
    expect(
      body().get('[data-id="hilos-status-work-cancel-blocked"]').text(),
    ).toContain(
      'This announcement changed. Close this window and confirm again.',
    )
    h.update({ ...announcement, version: 3 })
    await nextTick()
    expect(confirm().text()).toBe('Cancel maintenance')
    expect(confirm().attributes('disabled')).toBeDefined()
    await form().trigger('submit')
    expect(h.sent).toEqual([])
  })

  it.each([
    'deleted',
    'recreated',
    'canceled',
    'consumed',
    'expired',
    'stale',
    'viewer',
  ] as const)(
    'blocks a %s target with a reserved explanation and keeps Back available',
    async (outcome) => {
      const h = await open()
      if (outcome === 'deleted')
        h.delta({ kind: 'row_removed', rowKey: '7', reason: 'deleted' })
      else if (outcome === 'recreated')
        h.window([workRow({ publicId: 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb' })])
      else if (outcome === 'stale')
        h.delta({ kind: 'row_stale', rowKey: '7', staleSources: ['work'] })
      else if (outcome === 'viewer') h.viewer()
      else h.update({ [`${outcome}At`]: 1_900_000_000_000 })
      await nextTick()
      expect(confirm().attributes('disabled')).toBeDefined()
      expect(confirm().text()).toBe('Cancel maintenance')
      expect(
        body().get('[data-id="hilos-status-work-cancel-target"]').text(),
      ).toBe(announcement.title)
      expect(
        body().get('[data-id="hilos-status-work-cancel-interval"]').text(),
      ).not.toBe('')
      if (outcome === 'viewer')
        expect(confirm().attributes('aria-describedby')).toContain(
          HILOS_VIEW_MODE_STRIP_TEXT_ID,
        )
      expect(
        body().get('[data-id="hilos-status-work-cancel-blocked"]').text(),
      ).not.toBe('')
      await form().trigger('submit')
      expect(h.sent).toEqual([])
      await body()
        .get('[data-id="hilos-status-work-cancel-close"]')
        .trigger('click')
      expect(body().find('[data-id="modal"]').exists()).toBe(false)
    },
  )

  it('opens on visible stale maintenance and enables confirmation when the same row recovers', async () => {
    const h = await open('stale')
    const dialog = body().get('[data-id="modal"]').element
    const blocked = '[data-id="hilos-status-work-cancel-blocked"]'
    const back = body().get('[data-id="hilos-status-work-cancel-close"]')
    expect(
      body().get('[data-id="hilos-status-work-cancel-target"]').text(),
    ).toBe(announcement.title)
    expect(
      body().get('[data-id="hilos-status-work-cancel-interval"]').text(),
    ).not.toBe('')
    expect(body().get(blocked).text()).toContain(
      'Scheduled maintenance data is unavailable.',
    )
    expect(confirm().attributes('disabled')).toBeDefined()
    expect(back.attributes('disabled')).toBeUndefined()
    await form().trigger('submit')

    h.delta({ kind: 'row_stale', rowKey: '7', staleSources: [] })
    await nextTick()
    expect(body().get('[data-id="modal"]').element).toBe(dialog)
    expect(body().find(blocked).exists()).toBe(false)
    expect(confirm().attributes('disabled')).toBeUndefined()
    expect(h.sent).toEqual([])
    await back.trigger('click')
    expect(body().find('[data-id="modal"]').exists()).toBe(false)
  })

  it('opens the cancellation for a viewer with an explanation and Back', async () => {
    const h = await open('viewer')
    const back = body().get('[data-id="hilos-status-work-cancel-close"]')
    expect(
      body().get('[data-id="hilos-status-work-cancel-blocked"]').text(),
    ).not.toBe('')
    expect(confirm().attributes('aria-describedby')).toContain(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    expect(confirm().attributes('disabled')).toBeDefined()
    expect(back.attributes('disabled')).toBeUndefined()
    await form().trigger('submit')
    expect(h.sent).toEqual([])
    await back.trigger('click')
    expect(body().find('[data-id="modal"]').exists()).toBe(false)
  })

  it('shows exact backend refusal and diagnostics through the standard reserved form error', async () => {
    const h = await open()
    const slot = body().get(
      '[data-id="hilos-status-work-cancel-error-slot"]',
    ).element
    expect(
      body().find('[data-id="hilos-status-work-cancel-error-idle"]').exists(),
    ).toBe(true)
    await form().trigger('submit')
    h.reply(false, {
      reason: 'This announcement has already started.',
      errorType: 'WorkFailure',
      errorDetail: 'Diagnostic details',
    })
    await settled()
    expect(
      body().get('[data-id="hilos-status-work-cancel-error-slot"]').element,
    ).toBe(slot)
    expect(
      body().get('[data-id="hilos-status-work-cancel-error"]').text(),
    ).toContain('This announcement has already started.')
    await body()
      .get('[data-id="hilos-status-work-cancel-error-details"]')
      .trigger('click')
    expect(body().text()).toContain('Diagnostic details')
    expect(body().findAll('[data-id="modal"]')).toHaveLength(2)
    expect(hilosToasts.toasts.get()).toEqual([])
  })

  it('does not close a later dialog or toast when an old request answers after timeout', async () => {
    const h = await open()
    await form().trigger('submit')
    await vi.advanceTimersByTimeAsync(1001)
    expect(
      body().get('[data-id="hilos-status-work-cancel-error"]').text(),
    ).toContain('The operation may have completed.')
    await body()
      .get('[data-id="hilos-status-work-cancel-close"]')
      .trigger('click')
    h.update({ title: 'New opening', version: 2 })
    await nextTick()
    await h.open('cancel')
    h.reply(true, {}, 0)
    await settled()
    expect(
      body().get('[data-id="hilos-status-work-cancel-target"]').text(),
    ).toBe('New opening')
    expect(body().find('[data-id="modal"]').exists()).toBe(true)
    expect(hilosToasts.toasts.get()).toEqual([])
  })
})
