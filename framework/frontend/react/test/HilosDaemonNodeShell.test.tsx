import { act, cleanup, within } from '@testing-library/react'
import { bindAdminAccess, HilosPages, hilosAdminAccess } from '@hilos/core/base'
import * as core from '@hilos/core/base'
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  nodeHarness,
  nodeHeading,
  nodeOverview,
  nodeTabs,
} from './helpers/hilosDaemonNode.js'
import { readerTimeZone } from './readerTimeZone.js'
import { readTextWithoutAriaHidden } from '../../test/breadcrumb.js'
import { readerMomentText } from '../../test-support/readerMomentText.js'

const el = (name: string) =>
  document.querySelector<HTMLElement>(`[data-id="${name}"]`)
const node = (name: string) => el(`hilos-daemon-node-${name}`)
const text = (selector: string) =>
  [...document.querySelectorAll(selector)].map((item) => item.textContent)
afterEach(() => {
  cleanup()
  vi.restoreAllMocks()
})

describe('HilosDaemonNodeShell', () => {
  it.each([false, true])(
    'follows the reader zone independently on an actual child=%s and releases its subscription',
    (child) => {
      const resolved = new Intl.DateTimeFormat().resolvedOptions()
      vi.spyOn(
        Intl.DateTimeFormat.prototype,
        'resolvedOptions',
      ).mockReturnValue({
        ...resolved,
        timeZone: 'America/New_York',
      })
      vi.spyOn(Date, 'now').mockReturnValue(Date.parse('2026-10-24T00:15:00Z'))
      const reader = readerTimeZone()
      const subscribe = core.subscribeSignal
      const deliveries = vi.fn()
      const releases: ReturnType<typeof vi.fn>[] = []
      vi.spyOn(core, 'subscribeSignal').mockImplementation(
        <T,>(source: core.ReadonlySignal<T>, listener: (value: T) => void) => {
          if (source !== core.hilosReaderDisplay)
            return subscribe(source, listener)
          const stop = vi.fn(
            subscribe(source, (value) => {
              deliveries(value)
              listener(value)
            }),
          )
          releases.push(stop)
          return stop
        },
      )
      try {
        act(() => reader.choose('UTC'))
        const h = nodeHarness({
          shell: !child,
          child,
          page: HilosPages.DAEMON_ENV,
        })
        const at = Date.parse('2026-10-24T03:30:00Z')
        act(() =>
          h.answer(null, nodeHeading({ state: 'silent', silentSince: at })),
        )
        const heading = h.scopes.pageDataSignal('node').get()
        const head = el('hilos-page-head')
        const body = child
          ? h.view.container.querySelector('table')
          : el('node-child-body')
        expect(body).not.toBeNull()
        const requests = h.sendViewport.mock.calls.length
        const registrations = h.registerTableWindow.mock.calls.length
        for (const [own, zone] of [
          ['UTC', 'UTC'],
          ['Pacific/Honolulu', 'Pacific/Honolulu'],
          [null, 'America/New_York'],
        ] as const) {
          act(() => reader.choose(own))
          const time = readerMomentText(at, zone, {
            kind: 'time',
            seconds: false,
          })
          expect(node('silent')!.textContent).toBe(
            `Silent since today, ${time}`,
          )
          expect(h.scopes.pageDataSignal('node').get()).toBe(heading)
          expect(el('hilos-page-head')).toBe(head)
          expect(
            child
              ? h.view.container.querySelector('table')
              : el('node-child-body'),
          ).toBe(body)
          expect(h.sendViewport).toHaveBeenCalledTimes(requests)
          expect(h.registerTableWindow).toHaveBeenCalledTimes(registrations)
          expect(h.send).not.toHaveBeenCalled()
          expect(h.sendAction).not.toHaveBeenCalled()
        }
        expect(releases).toHaveLength(child ? 2 : 1)
        const delivered = deliveries.mock.calls.length
        h.view.unmount()
        for (const stop of releases) expect(stop).toHaveBeenCalledTimes(1)
        act(() => reader.choose('Asia/Tokyo'))
        expect(deliveries).toHaveBeenCalledTimes(delivered)
      } finally {
        cleanup()
        reader.release()
      }
    },
  )

  it('waits in the real entity skeleton and shows the bound name in its first committed paint', () => {
    const h = nodeHarness()
    expect(el('hilos-page-head-skeleton')).not.toBeNull()
    expect(document.querySelector('h1')).toBeNull()
    expect(document.querySelector('nav')).toBeNull()
    expect(node('visual')).toBeNull()
    act(() => h.answer())
    expect(text('h1')).toEqual(['n1'])
    expect(el('hilos-page-head-title')!.textContent).toBe('n1')
    expect(el('hilos-admin-children')).toBeNull()
    expect(node('line')).toBeNull()
    expect(
      node('visual')!.querySelector('i')!.classList.contains('bi-hdd-network'),
    ).toBe(true)
    expect(node('visual')!.getAttribute('aria-hidden')).toBe('true')
    const crumbs = document.querySelector('nav[aria-label="Breadcrumb"]')!
    expect(
      [...crumbs.querySelectorAll('li')].map((item) =>
        readTextWithoutAriaHidden(item),
      ),
    ).toEqual(['Hilos', 'Daemon', 'n1'])
    expect(
      [...crumbs.querySelectorAll('a')].map((link) =>
        link.getAttribute('href'),
      ),
    ).toEqual(['/hilos', '/hilos/daemon'])
    expect(crumbs.querySelector('[aria-current="page"]')!.tagName).toBe('LI')
    expect(h.router.pageIdentity.get()?.pageHeadOwner?.label).toBe('n1')
    h.view.unmount()
    expect(h.router.pageIdentity.get()?.pageHeadOwner?.label).toBe('Node')
    const ready = nodeHarness({ initial: true, nodeId: 'ready-node' })
    expect(text('h1')).toEqual(['ready-node'])
    expect(ready.router.pageIdentity.get()?.pageHeadOwner?.label).toBe(
      'ready-node',
    )
  })

  it.each([false, true])(
    'uses the permitted name for the head, crumb and table with clustered=%s',
    (clustered) => {
      const h = nodeHarness({ child: true, page: HilosPages.DAEMON_WORKERS })
      act(() => h.answer(null, nodeHeading({ name: 'North', clustered })))

      expect(h.view.getByRole('heading', { level: 1 }).textContent).toBe(
        'North',
      )
      expect(
        readTextWithoutAriaHidden(
          h.view
            .getByRole('navigation', { name: 'Breadcrumb' })
            .querySelector('[aria-current="page"]')!,
        ),
      ).toBe('North')
      expect(h.view.getByRole('table', { name: 'North' })).not.toBeNull()
      expect(h.view.getByText('n1').textContent).toBe('n1')
      expect(node('log')!.getAttribute('href')).toBe('/hilos/logs/view/n1/live')
      expect(h.send).not.toHaveBeenCalled()
      expect(h.sendAction).not.toHaveBeenCalled()
    },
  )

  it('falls back to the id in the head, crumb and table when the name becomes unknown', () => {
    const h = nodeHarness({ child: true, page: HilosPages.DAEMON_WORKERS })
    act(() => h.answer(null, nodeHeading({ name: 'North' })))
    const table = h.view.getByRole('table', { name: 'North' })
    const requests = h.sendViewport.mock.calls.length
    const registrations = h.registerTableWindow.mock.calls.length

    act(() => h.publish({ node: nodeHeading({ name: null }) }))

    expect(h.view.getByRole('heading', { level: 1 }).textContent).toBe('n1')
    expect(
      readTextWithoutAriaHidden(
        h.view
          .getByRole('navigation', { name: 'Breadcrumb' })
          .querySelector('[aria-current="page"]')!,
      ),
    ).toBe('n1')
    expect(h.view.getByRole('table', { name: 'n1' })).toBe(table)
    expect(el('hilos-page-head')!.textContent).not.toContain('North')
    expect(
      within(el('hilos-page-head-block')!).getAllByText('n1', { exact: true }),
    ).toHaveLength(1)
    expect(h.sendViewport).toHaveBeenCalledTimes(requests)
    expect(h.registerTableWindow).toHaveBeenCalledTimes(registrations)
    expect(h.send).not.toHaveBeenCalled()
    expect(h.sendAction).not.toHaveBeenCalled()
  })

  it.each(nodeTabs)(
    'marks $label by page key in the one ordered link row',
    ({ page }) => {
      const nodeId = 'node /?#%2F🌍'
      const h = nodeHarness({ shell: true, page, nodeId })
      act(() => h.answer(nodeOverview({ nodeId })))
      expect(
        document.querySelectorAll('nav[aria-label="Node pages"]'),
      ).toHaveLength(1)
      const nav = document.querySelector('nav[aria-label="Node pages"]')!
      const links = [...nav.querySelectorAll('a')]
      expect(links.map((link) => link.textContent)).toEqual([
        'Overview',
        'Workers',
        'Agents',
        'Cron',
        'WebSockets',
        'HTTP',
        'Environment',
        'Env orphans',
      ])
      const active = nodeTabs.find((tab) => tab.page === page)!
      expect(
        [...nav.querySelectorAll('[aria-current="page"]')].map(
          (link) => link.textContent,
        ),
      ).toEqual([active.label])
      for (const tab of nodeTabs) {
        const link = links.find((link) => link.textContent === tab.label)!
        expect(link.getAttribute('href')).toBe(
          h.router.resolvePath(tab.page, { nodeId }),
        )
        expect(link.hasAttribute('role')).toBe(false)
      }
      expect(text('h1')).toEqual([nodeId])
      expect(
        [...document.querySelectorAll('nav[aria-label="Breadcrumb"] li')].map(
          (item) => readTextWithoutAriaHidden(item),
        ),
      ).toEqual(['Hilos', 'Daemon', nodeId])
      expect(document.body.textContent).not.toContain('hilos_daemon')
      expect(document.querySelector('a[href=""]')).toBeNull()
      expect(h.send).not.toHaveBeenCalled()
      expect(h.sendAction).not.toHaveBeenCalled()
    },
  )

  it('omits unavailable and unbuilt tabs and all unavailable body and log links', () => {
    const h = nodeHarness({
      unavailable: [
        HilosPages.DAEMON_ENV,
        HilosPages.DAEMON_ENV_MISMATCH,
        HilosPages.LOGS_VIEW,
      ],
    })
    act(() => h.answer())
    expect(text('nav[aria-label="Node pages"] a')).toEqual([
      'Overview',
      'Workers',
      'Agents',
      'Cron',
      'WebSockets',
      'HTTP',
      'Env orphans',
    ])
    expect(node('log')).toBeNull()
    expect(el('hilos-daemon-environment-link')).toBeNull()
    expect(el('hilos-daemon-environment-unbuilt')!.textContent).toBe(
      'Environment page is not available yet',
    )
    expect(el('hilos-daemon-mismatch-link')).toBeNull()
    expect(document.querySelector('a[href=""]')).toBeNull()
  })

  it.each(
    nodeTabs.filter(
      (tab) =>
        tab.page !== HilosPages.DAEMON_ENV &&
        tab.page !== HilosPages.DAEMON_ENV_ORPHANS,
    ),
  )(
    'keeps the server clock warning on $label through silence and recovery',
    ({ page }) => {
      const h = nodeHarness({ shell: true, page })
      const clock = {
        reference: false,
        offsetMs: -812,
        measuredAt: 1_700_000_000_000,
        thresholdMs: 300,
        beyond: false,
      }
      act(() =>
        h.answer(
          null,
          nodeHeading({
            clock: {
              ...clock,
              reference: true,
              offsetMs: null,
              measuredAt: null,
            },
          }),
        ),
      )
      const body = el('node-child-body')
      const title = document.querySelector('h1')
      expect(el('hilos-daemon-node-clock-warning')).toBeNull()
      act(() =>
        h.publish({
          node: nodeHeading({
            clock: { ...clock, offsetMs: null, measuredAt: null },
          }),
        }),
      )
      expect(el('hilos-daemon-node-clock-warning')).toBeNull()
      act(() => h.publish({ node: nodeHeading({ clock }) }))
      expect(el('hilos-daemon-node-clock-warning')).toBeNull()
      act(() =>
        h.publish({ node: nodeHeading({ clock: { ...clock, beyond: true } }) }),
      )
      const warning = el('hilos-daemon-node-clock-warning')!
      expect(warning.textContent).toBe(
        'Clock 812 ms off the leader (threshold 300 ms)',
      )
      expect(warning.querySelector('i')?.getAttribute('aria-hidden')).toBe(
        'true',
      )
      expect(warning.closest('[aria-hidden="true"]')).toBeNull()
      act(() =>
        h.publish({
          node: nodeHeading({
            state: 'silent',
            clock: { ...clock, beyond: true },
          }),
        }),
      )
      expect(el('hilos-daemon-node-clock-warning')?.textContent).toBe(
        'Clock 812 ms off the leader (threshold 300 ms)',
      )
      act(() =>
        h.publish({ node: nodeHeading({ clock: { ...clock, offsetMs: 0 } }) }),
      )
      expect(el('hilos-daemon-node-clock-warning')).toBeNull()
      act(() =>
        h.publish({
          node: nodeHeading({ clock: { ...clock, offsetMs: 812 } }),
        }),
      )
      expect(el('hilos-daemon-node-clock-warning')).toBeNull()
      act(() => h.publish({ node: nodeHeading({ clock: null }) }))
      expect(el('hilos-daemon-node-clock-warning')).toBeNull()
      expect(document.body.textContent).not.toContain('Clock:')
      expect(el('node-child-body')).toBe(body)
      expect(document.querySelector('h1')).toBe(title)
      expect(h.send).not.toHaveBeenCalled()
      expect(h.sendAction).not.toHaveBeenCalled()
      expect(h.registerTableWindow).not.toHaveBeenCalled()
    },
  )

  it.each(['recovery', 'null'])(
    'offers a named warning reader and returns focus before native hiding on %s under StrictMode',
    (clear) => {
      const h = nodeHarness({
        shell: true,
        page: HilosPages.DAEMON_AGENTS,
        strict: true,
      })
      const clock = {
        reference: false,
        offsetMs: 812,
        measuredAt: 1_700_000_000_000,
        thresholdMs: 300,
        beyond: true,
      }
      act(() => h.answer(null))
      expect(
        h.view.queryByRole('region', { name: 'Node clock warning' }),
      ).toBeNull()
      act(() => h.publish({ node: nodeHeading({ clock }) }))
      const scrollport = h.view.getByRole('region', {
        name: 'Node clock warning',
      })
      const role = node('role')!
      expect(scrollport.tabIndex).toBe(0)
      expect(scrollport.textContent).toBe(
        'Clock 812 ms off the leader (threshold 300 ms)',
      )
      expect(scrollport.closest('[aria-hidden="true"], [inert]')).toBeNull()
      const focusRole = vi.spyOn(role, 'focus')
      scrollport.focus()
      expect(document.activeElement).toBe(scrollport)
      act(() =>
        h.publish({
          node: nodeHeading({ clock: { ...clock, offsetMs: -999 } }),
        }),
      )
      expect(h.view.getByRole('region', { name: 'Node clock warning' })).toBe(
        scrollport,
      )
      expect(scrollport.textContent).toBe(
        'Clock 999 ms off the leader (threshold 300 ms)',
      )
      expect(document.activeElement).toBe(scrollport)
      expect(focusRole).not.toHaveBeenCalled()

      // A browser can blur at the DOM mutation, before a layout/passive effect.
      const setAttribute = scrollport.setAttribute.bind(scrollport)
      const hiding = vi.fn()
      vi.spyOn(scrollport, 'setAttribute').mockImplementation((name, value) => {
        if (name === 'inert' || (name === 'aria-hidden' && value === 'true')) {
          hiding(document.activeElement)
          scrollport.blur()
        }
        setAttribute(name, value)
      })
      const clearedClock =
        clear === 'null' ? null : { ...clock, offsetMs: 0, beyond: false }
      act(() => h.publish({ node: nodeHeading({ clock: clearedClock }) }))
      expect(hiding).toHaveBeenCalled()
      for (const [active] of hiding.mock.calls) expect(active).toBe(role)
      expect(role.textContent).toBe('Role: master')
      expect(role.tabIndex).toBe(-1)
      expect(document.activeElement).toBe(role)
      expect(focusRole).toHaveBeenCalledTimes(1)
      expect(
        h.view.queryByRole('region', { name: 'Node clock warning' }),
      ).toBeNull()
      expect(h.view.queryByLabelText('Node clock warning')).toBeNull()
      expect(node('clock-warning')).toBeNull()
      expect(scrollport.hasAttribute('tabindex')).toBe(false)
      expect(scrollport.hasAttribute('role')).toBe(false)
      expect(scrollport.getAttribute('aria-hidden')).toBe('true')
      expect(scrollport.hasAttribute('inert')).toBe(true)
      expect(scrollport.querySelector('[tabindex], [id], [data-id]')).toBeNull()
      expect(document.body.textContent).not.toContain('Clock')

      const log = node('log')!
      log.focus()
      act(() => h.publish({ node: nodeHeading({ clock }) }))
      expect(document.activeElement).toBe(log)
      act(() => h.publish({ node: nodeHeading({ clock: clearedClock }) }))
      expect(document.activeElement).toBe(log)
      expect(focusRole).toHaveBeenCalledTimes(1)
      expect(h.send).not.toHaveBeenCalled()
      expect(h.sendAction).not.toHaveBeenCalled()
      expect(h.registerTableWindow).not.toHaveBeenCalled()

      act(() => h.publish({ node: nodeHeading({ clock }) }))
      scrollport.focus()
      h.view.unmount()
      expect(scrollport.isConnected).toBe(false)
      act(() => h.publish({ node: nodeHeading({ clock: clearedClock }) }))
      expect(focusRole).toHaveBeenCalledTimes(1)
    },
  )

  it.each([
    ['leader', 'master', 'Leader', 'warning'],
    ['standby', 'master', 'Standby', 'secondary'],
    ['data', 'slave', 'Data', 'info'],
    ['silent', null, 'Silent', 'danger'],
  ] as const)(
    'separates %s from declared role %s',
    (state, role, label, tone) => {
      const h = nodeHarness({ shell: true, page: HilosPages.DAEMON_AGENTS })
      act(() =>
        h.answer(
          null,
          nodeHeading({
            state,
            role,
            silentSince: state === 'silent' ? 1_700_000_000_000 : null,
          }),
        ),
      )
      expect(node('state')!.textContent).toBe(label)
      expect(node('state')!.classList.contains(`bg-${tone}-subtle`)).toBe(true)
      expect(node('role')!.textContent).toBe(`Role: ${role ?? '—'}`)
      expect(el('hilos-page-head-action')!.textContent).toBe(
        'Change on the diagram',
      )
      expect(el('hilos-page-head-action')!.getAttribute('href')).toBe(
        '/hilos/daemon',
      )
      if (state === 'silent') {
        expect(
          node('visual')!.querySelector('i')!.classList.contains('bi-plug'),
        ).toBe(true)
        expect(node('silent')!.textContent).toMatch(/^Silent since /)
      }
    },
  )

  it('uses Environment’s own nullable state and declared role through silence and recovery', () => {
    const h = nodeHarness({ shell: true, page: HilosPages.DAEMON_ENV })
    act(() => h.answer(null, nodeHeading({ state: null, role: 'master' })))
    expect(text('h1')).toEqual(['n1'])
    expect(node('role')!.textContent).toBe('Role: master')
    expect(node('state')).toBeNull()
    expect(document.body.textContent).not.toContain('Leader')
    expect(document.body.textContent).not.toContain('Clock:')
    expect(el('hilos-daemon-node-clock-warning')).toBeNull()
    act(() =>
      h.publish({ node: nodeHeading({ state: 'silent', role: 'slave' }) }),
    )
    expect(node('state')!.textContent).toBe('Silent')
    expect(node('role')!.textContent).toBe('Role: slave')
    expect(node('silent')).toBeNull()
    act(() => h.publish({ node: nodeHeading({ state: null, role: null }) }))
    expect(node('state')).toBeNull()
    expect(node('role')!.textContent).toBe('Role: —')
  })

  it('keeps standalone free of state, role, mismatch and diagram transition', () => {
    const h = nodeHarness()
    act(() =>
      h.answer(
        nodeOverview(),
        nodeHeading({
          clustered: false,
          name: null,
          state: 'silent',
          role: 'master',
          silentSince: 1_700_000_000_000,
          clock: null,
        }),
      ),
    )
    expect(node('solo')!.textContent).toBe('Single installation')
    for (const name of ['state', 'role', 'silent'])
      expect(node(name)).toBeNull()
    expect(
      node('visual')!.querySelector('i')!.classList.contains('bi-hdd-network'),
    ).toBe(true)
    expect(el('hilos-page-head-action')).toBeNull()
    expect(el('hilos-daemon-mismatch-link')).toBeNull()
    expect(el('hilos-daemon-environment-differences')!.textContent).toBe('—')
    expect(document.body.textContent).not.toContain('Clock:')
    expect(el('hilos-daemon-node-clock-warning')).toBeNull()
  })

  it('updates addressed links and releases the name on switch, clear and unmount', () => {
    const h = nodeHarness()
    act(() => h.answer(nodeOverview(), nodeHeading({ name: 'North' })))
    expect(text('h1')).toEqual(['North'])
    expect(node('log')!.getAttribute('href')).toBe('/hilos/logs/view/n1/live')
    act(() =>
      h.router.navigate(
        h.router.resolvePath(HilosPages.DAEMON_NODE, { nodeId: 'n2' })!,
      ),
    )
    expect(h.router.pageIdentity.get()).toBeUndefined()
    expect(document.querySelector('h1')).toBeNull()
    expect(node('overview')).toBeNull()
    expect(document.body.textContent).not.toContain('North')
    act(() =>
      h.answer(
        nodeOverview({ nodeId: 'n1' }),
        nodeHeading({ name: 'Wrong node' }),
      ),
    )
    expect(h.router.pageIdentity.get()?.pageHeadOwner?.label).toBe('Node')
    expect(el('hilos-page-head')!.textContent).not.toContain('Wrong node')
    act(() =>
      h.answer(nodeOverview({ nodeId: 'n2' }), nodeHeading({ name: 'East' })),
    )
    expect(text('h1')).toEqual(['East'])
    expect(node('log')!.getAttribute('href')).toBe('/hilos/logs/view/n2/live')
    expect(el('hilos-daemon-environment-link')!.getAttribute('href')).toBe(
      '/hilos/daemon/node/n2/env',
    )
    act(() => h.scopes.openPage(HilosPages.DAEMON_NODE))
    expect(document.querySelector('h1')).toBeNull()
    expect(node('overview')).toBeNull()
    expect(document.body.textContent).not.toContain('East')
    act(() =>
      h.answer(nodeOverview({ nodeId: 'n2' }), nodeHeading({ name: 'East' })),
    )
    act(() => h.scopes.openPage(HilosPages.DAEMON))
    expect(document.querySelector('h1')).toBeNull()
    expect(document.body.textContent).not.toContain('East')
    act(() => h.scopes.openPage(HilosPages.DAEMON_NODE))
    act(() =>
      h.answer(nodeOverview({ nodeId: 'n2' }), nodeHeading({ name: 'East' })),
    )
    h.view.unmount()
    expect(h.router.pageIdentity.get()?.pageHeadOwner?.label).toBe('Node')
    expect(h.router.pageIdentity.get()?.breadcrumb.at(-1)?.label).toBe('Node')
  })

  it('inherits the real outlet refusal and recovery without retaining the previous head', async () => {
    const h = nodeHarness({ outlet: true })
    await act(async () =>
      h.answer(nodeOverview(), nodeHeading({ name: 'North' })),
    )
    expect(text('h1')).toEqual(['North'])
    await act(async () => h.refuse())
    expect(document.body.textContent).toContain('This page is closed.')
    expect(el('hilos-page-head')).toBeNull()
    expect(node('overview')).toBeNull()
    expect(h.router.pageIdentity.get()).toBeUndefined()
    expect(document.body.textContent).not.toContain('North')
    await act(async () => h.answer(nodeOverview({ uptimeMinutes: 126 })))
    expect(text('h1')).toEqual(['n1'])
    expect(el('hilos-daemon-uptime')!.textContent).toBe('2 h 6 min')
    expect(h.send).not.toHaveBeenCalled()
  })

  it.each([false, true])(
    'suppresses every node log link on %s Shell mode with an available route through live switch',
    (shell) => {
      const h = nodeHarness({ shell, showLogLinks: false })
      expect(
        h.router.resolvePath(HilosPages.LOGS_VIEW, {
          nodeId: 'n1',
          source: 'live',
        }),
      ).toBe('/hilos/logs/view/n1/live')
      act(() => h.answer())
      expect(node('log')).toBeNull()
      act(() =>
        h.publish({
          node: nodeHeading({ state: 'leader' }),
          overview: nodeOverview({ uptimeMinutes: 126 }),
        }),
      )
      expect(node('log')).toBeNull()
      act(() =>
        h.router.navigate(
          h.router.resolvePath(HilosPages.DAEMON_NODE, { nodeId: 'n2' })!,
        ),
      )
      act(() => h.answer(nodeOverview({ nodeId: 'n2' })))
      expect(text('h1')).toEqual(['n2'])
      expect(node('log')).toBeNull()
      expect(document.querySelector('a[href*="/logs/"]')).toBeNull()
    },
  )

  it('offers the same value-free diagnostics and links to an admin-view-mode viewer', () => {
    const h = nodeHarness()
    act(() => h.scopes.session.data.set('adminViewMode', true))
    let release: () => void
    act(() => {
      release = bindAdminAccess(h.scopes)
    })
    try {
      act(() =>
        h.answer(
          nodeOverview(),
          nodeHeading({
            clock: {
              reference: false,
              offsetMs: 812,
              measuredAt: 1_700_000_000_000,
              thresholdMs: 300,
              beyond: true,
            },
          }),
        ),
      )
      expect(hilosAdminAccess.get()).toBe('view')
      expect(text('h1')).toEqual(['n1'])
      expect(el('hilos-daemon-node-clock-warning')?.textContent).toBe(
        'Clock 812 ms off the leader (threshold 300 ms)',
      )
      expect(
        document.querySelectorAll('nav[aria-label="Node pages"] a'),
      ).toHaveLength(8)
      expect(el('hilos-daemon-environment-link')!.textContent).toBe(
        'On the environment page',
      )
      expect(document.body.textContent).not.toMatch(/APP_ENV\s+prod/)
      expect(document.querySelector('input')).toBeNull()
      expect(h.sendAction).not.toHaveBeenCalled()
    } finally {
      act(() => release!())
    }
  })

  it('keeps a child table’s window, expansion and focus through name-only and clock updates', () => {
    const h = nodeHarness({
      shell: true,
      workers: true,
      page: HilosPages.DAEMON_WORKERS,
    })
    act(() => h.answer(null, nodeHeading({ name: 'North' })))
    const rows = [
      {
        rowKey: 'regular:0',
        slots: {
          worker: {
            index: 0,
            kind: 'regular',
            pid: 123,
            memoryBytes: 1024,
            agentCount: 1,
            agentIds: ['room:1'],
            logStream: 'worker-regular-0.log',
          },
        },
      },
    ]
    act(() => {
      h.publish(
        {},
        {
          windows: {
            hilosDaemonWorkers: {
              filter: {},
              rows,
              totalCount: 1,
              totalExact: true,
              hasRowsBefore: false,
              hasRowsAfter: false,
              firstAnchor: null,
              lastAnchor: null,
              limit: 25,
              sort: [],
              rowsBefore: 0,
            },
          },
        },
      )
      h.emit('tableWindow', {
        data: {
          page: HilosPages.DAEMON_WORKERS,
          tableKey: 'hilosDaemonWorkers',
          requestId: h.sendViewport.mock.calls.at(-1)?.[2].requestId,
          rows,
          totalCount: 1,
          totalExact: true,
          firstAnchor: null,
          lastAnchor: null,
          limit: 25,
          hasRowsBefore: false,
          hasRowsAfter: false,
          sort: [],
          rowsBefore: 0,
        },
      })
      h.workers!.controller.expandRow('regular:0', true)
    })
    const table = document.querySelector('table')
    const window = h.workers!.controller.rows.get()
    const descriptor = h.workers!.controller.descriptor()
    const requests = h.sendViewport.mock.calls.length
    expect(el('hilos-table-row-detail-regular:0')).not.toBeNull()
    const detailToggle = table!.querySelector<HTMLButtonElement>(
      'button[aria-expanded="true"]',
    )!
    detailToggle.focus()
    act(() => h.publish({ node: nodeHeading({ name: 'South' }) }))
    expect(h.view.getByRole('heading', { level: 1 }).textContent).toBe('South')
    expect(
      readTextWithoutAriaHidden(
        h.view
          .getByRole('navigation', { name: 'Breadcrumb' })
          .querySelector('[aria-current="page"]')!,
      ),
    ).toBe('South')
    expect(h.view.getByRole('table', { name: 'South' })).toBe(table)
    expect(document.activeElement).toBe(detailToggle)
    expect(h.workers!.controller.rows.get()).toBe(window)
    expect(h.workers!.controller.descriptor()).toEqual(descriptor)
    expect(el('hilos-table-row-detail-regular:0')).not.toBeNull()
    expect(h.sendViewport).toHaveBeenCalledTimes(requests)
    expect(h.registerTableWindow).toHaveBeenCalledTimes(1)
    act(() =>
      h.publish({
        node: nodeHeading({
          name: 'South',
          state: 'leader',
          clock: {
            reference: false,
            offsetMs: 812,
            measuredAt: 1_700_000_000_000,
            thresholdMs: 300,
            beyond: true,
          },
        }),
      }),
    )
    expect(el('hilos-daemon-node-clock-warning')?.textContent).toBe(
      'Clock 812 ms off the leader (threshold 300 ms)',
    )
    expect(document.activeElement).toBe(detailToggle)
    act(() =>
      h.publish({
        node: nodeHeading({ name: 'South', state: 'leader', clock: null }),
      }),
    )
    expect(el('hilos-daemon-node-clock-warning')).toBeNull()
    expect(document.activeElement).toBe(detailToggle)
    expect(document.querySelector('table')).toBe(table)
    expect(h.workers!.controller.rows.get()).toBe(window)
    expect(h.workers!.controller.descriptor()).toEqual(descriptor)
    expect(el('hilos-table-row-detail-regular:0')).not.toBeNull()
    expect(h.sendViewport).toHaveBeenCalledTimes(requests)
    expect(h.registerTableWindow).toHaveBeenCalledTimes(1)
    expect(text('h1')).toEqual(['South'])
    expect(h.send).not.toHaveBeenCalled()
    expect(h.sendAction).not.toHaveBeenCalled()
  })
})

describe('actual node child pages', () => {
  it.each(
    nodeTabs.filter(
      (tab) =>
        tab.page !== HilosPages.DAEMON_NODE &&
        tab.page !== HilosPages.DAEMON_WEBSOCKETS,
    ),
  )(
    'keeps $label tables and no-LOGS policy under the live head',
    ({ page, label }) => {
      const h = nodeHarness({ child: true, page, showLogLinks: false })
      act(() => h.answer())
      expect(text('h1')).toEqual(['n1'])
      expect(
        text('nav[aria-label="Node pages"] [aria-current="page"]'),
      ).toEqual([label])
      expect(el('hilos-admin-children')).toBeNull()
      expect(node('line')).toBeNull()
      expect(node('log')).toBeNull()
      const tables = [...h.view.container.querySelectorAll('table.table-hover')]
      expect(tables).toHaveLength(1)
      const windows = h.registerTableWindow.mock.calls.length
      act(() =>
        h.publish({
          node: nodeHeading({
            role: 'slave',
            state: page === HilosPages.DAEMON_ENV ? null : 'data',
          }),
        }),
      )
      expect(node('role')!.textContent).toBe('Role: slave')
      expect(node('log')).toBeNull()
      expect([
        ...h.view.container.querySelectorAll('table.table-hover'),
      ]).toEqual(tables)
      expect(h.registerTableWindow).toHaveBeenCalledTimes(windows)
      if (page === HilosPages.DAEMON_ENV) {
        expect(
          tables.map((table) =>
            document
              .getElementById(table.getAttribute('aria-labelledby')!)
              ?.textContent?.trim(),
          ),
        ).toEqual(['Catalog keys'])
      } else {
        expect(tables[0]!.getAttribute('aria-labelledby')).toBe(
          el('hilos-page-head-title')!.id,
        )
      }
    },
  )
})
