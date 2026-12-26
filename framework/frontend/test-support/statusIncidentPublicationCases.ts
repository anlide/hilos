import type { HilosStatusIncident } from '@hilos/core/admin/status'
import type * as Vitest from 'vitest'

interface StatusIncidentPublicationView {
  readonly sent: readonly {
    action: string
    data: unknown
    requestId?: string
  }[]
  change(change: () => void): Promise<void>
  setIncidents(incidents: readonly HilosStatusIncident[]): void
  reply(success: boolean, extra?: Record<string, unknown>): void
}

function query<T extends HTMLElement = HTMLElement>(id: string): T | null {
  return document.querySelector<T>(`[data-id="${id}"]`)
}

function byId<T extends HTMLElement = HTMLElement>(id: string): T {
  const found = query<T>(id)
  if (found === null) throw new Error(`Missing ${id}`)
  return found
}

function enter(form: HTMLElement): void {
  form.dispatchEvent(
    new KeyboardEvent('keydown', {
      key: 'Enter',
      bubbles: true,
      cancelable: true,
    }),
  )
}

/**
 * Run the publication confirmation cases on the real Status page in each SDK.
 *
 * @param runner The Vitest instance that owns the component test.
 * @param incident The pending incident supplied by the page fixture.
 * @param mount Mount the page with that incident and flush each user or wire event.
 */
export function registerStatusIncidentPublicationCases(
  { it, expect }: Pick<typeof Vitest, 'it' | 'expect'>,
  incident: HilosStatusIncident,
  mount: () =>
    StatusIncidentPublicationView | Promise<StatusIncidentPublicationView>,
): void {
  const windows = [
    {
      operation: 'cancel-publication',
      action: 'hilos_status_cancel_publication',
      title: 'Do not publish',
      updated: { ...incident, suppressedAt: incident.detectedAt },
      reason: 'Publication was canceled for this incident.',
    },
    {
      operation: 'publish-now',
      action: 'hilos_status_publish_now',
      title: 'Publish the outage now',
      updated: { ...incident, publishedAt: incident.detectedAt },
      reason: 'This incident is already published.',
    },
  ]
  const caption = `${incident.componentName} · #${incident.incidentId}`
  const refusal = 'The operation was declined.'
  const confirm = () => byId<HTMLButtonElement>('hilos-status-incident-confirm')
  const cancel = () => byId<HTMLButtonElement>('hilos-status-incident-cancel')
  const noticeId = 'hilos-status-incident-blocked'
  const errorId = 'hilos-status-incident-error'

  it.each(windows)(
    'holds $operation through the early list update and rechecks on refusal',
    async ({ operation, action, title, updated, reason }) => {
      const view = await mount()
      const opener = byId(`hilos-status-${operation}-${incident.incidentId}`)
      await view.change(() => opener.click())
      const modal = byId('modal')
      const form = byId('hilos-status-incident-form')
      const target = byId('hilos-status-incident-target')
      const time = byId('hilos-status-incident-time').textContent
      const notice = byId(`${noticeId}-slot`)
      const error = byId(`${errorId}-slot`)
      expect(modal.getAttribute('aria-label')).toBe(title)
      expect(target.textContent?.trim().replace(/\s+/g, ' ')).toBe(caption)
      expect(query('hilos-status-update-text')).toBeNull()
      await view.change(() => {
        confirm().click()
        enter(form)
      })
      expect(view.sent).toEqual([
        {
          action,
          data: { incidentId: incident.incidentId },
          requestId: expect.any(String),
        },
      ])

      await view.change(() => view.setIncidents([updated]))
      expect(query('modal')).toBe(modal)
      expect(query('hilos-status-incident-target')).toBe(target)
      expect(byId('hilos-status-incident-time').textContent).toBe(time)
      expect(query(noticeId)).toBeNull()
      expect(query(errorId)).toBeNull()
      expect(confirm().getAttribute('aria-busy')).toBe('true')
      expect(cancel().disabled).toBe(true)
      await view.change(() => cancel().click())
      expect(query('modal')).toBe(modal)

      await view.change(() => view.reply(false, { reason: refusal }))
      expect(query('modal')).toBe(modal)
      expect(byId(noticeId).closest('[role="status"]')).toBe(notice)
      expect(notice.getAttribute('aria-live')).toBe('polite')
      expect(notice.textContent?.trim()).toBe(reason)
      expect(byId(errorId).closest('[role="alert"]')).toBe(error)
      expect(error.textContent?.trim()).toBe(refusal)
      expect(confirm().disabled).toBe(true)
      expect(cancel().disabled).toBe(false)
      await view.change(() => enter(form))
      expect(view.sent).toHaveLength(1)
    },
  )

  it.each(windows)(
    'keeps $operation blocked when the incident disappears and comes back',
    async ({ operation, title }) => {
      const view = await mount()
      const openerId = `hilos-status-${operation}-${incident.incidentId}`
      await view.change(() => byId(openerId).click())
      const modal = byId('modal')
      const form = byId('hilos-status-incident-form')
      const notice = byId(`${noticeId}-slot`)
      expect(confirm().disabled).toBe(false)

      await view.change(() =>
        view.setIncidents([
          { ...incident, incidentId: incident.incidentId + 1 },
        ]),
      )
      expect(query('modal')).toBe(modal)
      expect(modal.getAttribute('aria-label')).toBe(title)
      expect(
        byId('hilos-status-incident-target')
          .textContent?.trim()
          .replace(/\s+/g, ' '),
      ).toBe(caption)
      expect(byId(noticeId).closest('[role="status"]')).toBe(notice)
      expect(notice.textContent?.trim()).toBe('This incident has ended.')
      expect(query(errorId)).toBeNull()
      expect(confirm().disabled).toBe(true)

      await view.change(() => view.setIncidents([incident]))
      expect(notice.textContent?.trim()).toBe('This incident has ended.')
      expect(confirm().disabled).toBe(true)
      await view.change(() => {
        confirm().click()
        enter(form)
      })
      expect(view.sent).toEqual([])

      await view.change(() => cancel().click())
      expect(query('modal')).toBeNull()
      await view.change(() => byId(openerId).click())
      expect(query(noticeId)).toBeNull()
      expect(confirm().disabled).toBe(false)
    },
  )
}
