import {
  bindAdminAccess,
  HilosPages,
  hilosAdminAccess,
  ScopeManager,
  pageIdentity,
} from '@hilos/core/base'
import { describe, expect, it, vi } from 'vitest'
import { readTextWithoutAriaHidden } from '../../test/breadcrumb.js'
import {
  nodeHarness,
  nodeHeading,
  nodeOverview,
  nodeTabs,
} from './helpers/hilosDaemonNode.js'
import { bindTestTimeZone } from './timeZoneTestHarness.js'

const el = (name: string) =>
  document.querySelector<HTMLElement>(`[data-id="${name}"]`)
const node = (name: string) => el(`hilos-daemon-node-${name}`)
const text = (selector: string) =>
  [...document.querySelectorAll(selector)].map((item) =>
    readTextWithoutAriaHidden(item).replace(/\s+/g, ' '),
  )

describe('HilosDaemonNodeShell', () => {
  it('waits in the real entity skeleton and shows the bound name in its first committed paint', () => {
    const h = nodeHarness()
    expect(el('hilos-page-head-skeleton')).not.toBeNull()
    expect(document.querySelector('h1')).toBeNull()
    expect(document.querySelector('nav')).toBeNull()
    expect(node('visual')).toBeNull()
    h.act(() =>
      h.answer(nodeOverview(), nodeHeading({ name: 'Варшава <main>' })),
    )
    expect(text('h1')).toEqual(['Варшава <main>'])
    expect(
      el('hilos-page-head-title')!.textContent?.replace(/\s+/g, ' ').trim(),
    ).toBe('Варшава <main>')
    expect(el('hilos-page-head')!.textContent).toContain('n1')
    expect(document.querySelector('main')).toBeNull()
    expect(el('hilos-admin-children')).toBeNull()
    expect(node('line')).toBeNull()
    expect(
      node('visual')!.querySelector('i')!.classList.contains('bi-hdd-network'),
    ).toBe(true)
    expect(node('visual')!.getAttribute('aria-hidden')).toBe('true')
    const crumbs = document.querySelector('nav[aria-label="Breadcrumb"]')!
    expect(crumbs.querySelectorAll('li')).toHaveLength(3)
    expect(text('nav[aria-label="Breadcrumb"] li:last-child')).toEqual([
      'Варшава <main>',
    ])
    expect(
      readTextWithoutAriaHidden(crumbs.querySelector('[aria-current="page"]')!),
    ).toBe('Варшава <main>')
    expect(
      [...crumbs.querySelectorAll('a')].map((link) =>
        link.getAttribute('href'),
      ),
    ).toEqual(['/hilos', '/hilos/daemon'])
    expect(crumbs.querySelector('[aria-current="page"]')!.tagName).toBe('LI')
    expect(h.router.pageIdentity.get()?.pageHeadOwner?.label).toBe(
      'Варшава <main>',
    )
    h.view.unmount()
    expect(h.router.pageIdentity.get()?.pageHeadOwner?.label).toBe('Node')
    const ready = nodeHarness({ initial: true, nodeId: 'ready-node' })
    expect(text('h1')).toEqual(['ready-node'])
    expect(ready.router.pageIdentity.get()?.pageHeadOwner?.label).toBe(
      'ready-node',
    )
  })

  it.each(nodeTabs)(
    'marks $label by page key in the one ordered link row',
    ({ page }) => {
      const nodeId = 'node /?#%2F🌍'
      const h = nodeHarness({ shell: true, page, nodeId })
      h.act(() => h.answer(nodeOverview({ nodeId })))
      expect(
        document.querySelectorAll('nav[aria-label="Node pages"]'),
      ).toHaveLength(1)
      const nav = document.querySelector('nav[aria-label="Node pages"]')!
      const links = [...nav.querySelectorAll('a')]
      expect(
        links.map((link) => link.textContent?.replace(/\s+/g, ' ').trim()),
      ).toEqual([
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
        [...nav.querySelectorAll('[aria-current="page"]')].map((link) =>
          link.textContent?.replace(/\s+/g, ' ').trim(),
        ),
      ).toEqual([active.label])
      for (const tab of nodeTabs) {
        const link = links.find(
          (link) => link.textContent?.replace(/\s+/g, ' ').trim() === tab.label,
        )!
        expect(link.getAttribute('href')).toBe(
          h.router.resolvePath(tab.page, { nodeId }),
        )
        expect(link.hasAttribute('role')).toBe(false)
      }
      expect(text('h1')).toEqual([nodeId])
      const crumbs = document.querySelector('nav[aria-label="Breadcrumb"]')!
      expect(crumbs.querySelectorAll('li')).toHaveLength(3)
      expect(text('nav[aria-label="Breadcrumb"] li:last-child')).toEqual([
        nodeId,
      ])
      expect(
        readTextWithoutAriaHidden(
          crumbs.querySelector('[aria-current="page"]')!,
        ),
      ).toBe(nodeId)
      expect(
        document.body.textContent?.replace(/\s+/g, ' ').trim(),
      ).not.toContain('hilos_daemon')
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
    h.act(() => h.answer())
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
    expect(
      el('hilos-daemon-environment-unbuilt')!
        .textContent?.replace(/\s+/g, ' ')
        .trim(),
    ).toBe('Environment page is not available yet')
    expect(el('hilos-daemon-mismatch-link')).toBeNull()
    expect(document.querySelector('a[href=""]')).toBeNull()
  })

  it.each([
    ['leader', 'master', 'Leader', 'warning'],
    ['standby', 'master', 'Standby', 'secondary'],
    ['data', 'slave', 'Data', 'info'],
    ['silent', null, 'Silent', 'danger'],
  ] as const)(
    'separates %s from declared role %s',
    (state, role, label, tone) => {
      const h = nodeHarness({ shell: true, page: HilosPages.DAEMON_AGENTS })
      h.act(() =>
        h.answer(
          null,
          nodeHeading({
            state,
            role,
            silentSince: state === 'silent' ? 1_700_000_000_000 : null,
          }),
        ),
      )
      expect(node('state')!.textContent?.replace(/\s+/g, ' ').trim()).toBe(
        label,
      )
      expect(node('state')!.classList.contains(`bg-${tone}-subtle`)).toBe(true)
      expect(node('role')!.textContent?.replace(/\s+/g, ' ').trim()).toBe(
        `Role: ${role ?? '—'}`,
      )
      expect(
        el('hilos-page-head-action')!.textContent?.replace(/\s+/g, ' ').trim(),
      ).toBe('Change on the diagram')
      expect(el('hilos-page-head-action')!.getAttribute('href')).toBe(
        '/hilos/daemon',
      )
      if (state === 'silent') {
        expect(
          node('visual')!.querySelector('i')!.classList.contains('bi-plug'),
        ).toBe(true)
        expect(
          node('silent')!.textContent?.replace(/\s+/g, ' ').trim(),
        ).toMatch(/^Silent since /)
      }
    },
  )

  it('reformats the shared silent node head in the reader zone', () => {
    const timeZone = bindTestTimeZone('UTC')
    const h = nodeHarness({ shell: true, page: HilosPages.DAEMON_AGENTS })
    try {
      timeZone.receive('UTC')
      h.act(() =>
        h.answer(
          null,
          nodeHeading({ state: 'silent', silentSince: 1_700_000_000_000 }),
        ),
      )
      const line = node('silent')!
      const initialLabel = line.textContent

      timeZone.receive('Pacific/Honolulu')
      h.detect()

      expect(line.textContent).not.toBe(initialLabel)
      expect(node('silent')).toBe(line)
      expect(text('h1')).toEqual(['n1'])
    } finally {
      h.view.unmount()
      vi.restoreAllMocks()
      timeZone.receive(null)
      timeZone.release()
      expect(timeZone.listenerCount()).toBe(0)
    }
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
      h.act(() => h.answer(null, nodeHeading({ clock })))
      const body = el('node-child-body')
      const heading = document.querySelector('h1')
      expect(el('hilos-daemon-node-clock-warning')).toBeNull()

      h.act(() =>
        h.publish({
          node: nodeHeading({
            clock: { ...clock, offsetMs: null, measuredAt: null },
          }),
        }),
      )
      expect(el('hilos-daemon-node-clock-warning')).toBeNull()
      h.act(() => h.publish({ node: nodeHeading({ clock }) }))
      expect(el('hilos-daemon-node-clock-warning')).toBeNull()
      h.act(() =>
        h.publish({ node: nodeHeading({ clock: { ...clock, beyond: true } }) }),
      )
      const warning = el('hilos-daemon-node-clock-warning')!
      expect(warning.textContent?.replace(/\s+/g, ' ').trim()).toBe(
        'Clock 812 ms off the leader (threshold 300 ms)',
      )
      expect(warning.querySelector('i')?.getAttribute('aria-hidden')).toBe(
        'true',
      )
      expect(warning.closest('[aria-hidden="true"]')).toBeNull()

      h.act(() =>
        h.publish({
          node: nodeHeading({
            state: 'silent',
            clock: { ...clock, beyond: true },
          }),
        }),
      )
      expect(el('hilos-daemon-node-clock-warning')?.textContent).toContain(
        'Clock 812 ms off the leader',
      )
      h.act(() =>
        h.publish({ node: nodeHeading({ clock: { ...clock, offsetMs: 0 } }) }),
      )
      expect(el('hilos-daemon-node-clock-warning')).toBeNull()
      h.act(() =>
        h.publish({
          node: nodeHeading({ clock: { ...clock, offsetMs: 812 } }),
        }),
      )
      expect(el('hilos-daemon-node-clock-warning')).toBeNull()
      h.act(() => h.publish({ node: nodeHeading({ clock: null }) }))
      expect(el('hilos-daemon-node-clock-warning')).toBeNull()
      expect(document.body.textContent).not.toContain('Clock:')
      expect(el('node-child-body')).toBe(body)
      expect(document.querySelector('h1')).toBe(heading)
      expect(h.sendAction).not.toHaveBeenCalled()
      expect(h.registerTableWindow).not.toHaveBeenCalled()
    },
  )

  it.each(['recovery', 'null'])(
    'offers a named warning reader and returns focus before native hiding on %s',
    (clear) => {
      const h = nodeHarness({ shell: true, page: HilosPages.DAEMON_AGENTS })
      const clock = {
        reference: false,
        offsetMs: 812,
        measuredAt: 1_700_000_000_000,
        thresholdMs: 300,
        beyond: true,
      }
      const reader = () =>
        h.root.querySelector<HTMLElement>(
          '[role="region"][aria-label="Node clock warning"]',
        )
      h.act(() => h.answer(null))
      expect(reader()).toBeNull()
      h.act(() => h.publish({ node: nodeHeading({ clock }) }))
      const scrollport = reader()!
      const role = node('role')!
      expect(scrollport.tabIndex).toBe(0)
      expect(scrollport.textContent?.replace(/\s+/g, ' ').trim()).toBe(
        'Clock 812 ms off the leader (threshold 300 ms)',
      )
      expect(scrollport.closest('[aria-hidden="true"], [inert]')).toBeNull()
      const focusRole = vi.spyOn(role, 'focus')
      scrollport.focus()
      expect(document.activeElement).toBe(scrollport)
      h.act(() =>
        h.publish({
          node: nodeHeading({ clock: { ...clock, offsetMs: -999 } }),
        }),
      )
      expect(reader()).toBe(scrollport)
      expect(scrollport.textContent?.replace(/\s+/g, ' ').trim()).toBe(
        'Clock 999 ms off the leader (threshold 300 ms)',
      )
      expect(document.activeElement).toBe(scrollport)
      expect(focusRole).not.toHaveBeenCalled()

      // A browser can blur at the DOM mutation, before a later Angular effect.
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
      h.act(() => h.publish({ node: nodeHeading({ clock: clearedClock }) }))
      expect(hiding).toHaveBeenCalled()
      for (const [active] of hiding.mock.calls) expect(active).toBe(role)
      expect(role.textContent?.trim()).toBe('Role: master')
      expect(role.tabIndex).toBe(-1)
      expect(role.closest('[aria-hidden="true"], [inert]')).toBeNull()
      expect(document.activeElement).toBe(role)
      expect(focusRole).toHaveBeenCalledTimes(1)
      expect(reader()).toBeNull()
      expect(
        h.root.querySelector('[aria-label="Node clock warning"]'),
      ).toBeNull()
      expect(node('clock-warning')).toBeNull()
      expect(scrollport.hasAttribute('tabindex')).toBe(false)
      expect(scrollport.hasAttribute('role')).toBe(false)
      expect(scrollport.getAttribute('aria-hidden')).toBe('true')
      expect(scrollport.hasAttribute('inert')).toBe(true)
      expect(scrollport.querySelector('[tabindex], [id], [data-id]')).toBeNull()
      expect(scrollport.textContent?.trim()).toBe('')

      const log = node('log')!
      log.focus()
      h.act(() => h.publish({ node: nodeHeading({ clock }) }))
      expect(document.activeElement).toBe(log)
      h.act(() => h.publish({ node: nodeHeading({ clock: clearedClock }) }))
      expect(document.activeElement).toBe(log)
      expect(focusRole).toHaveBeenCalledTimes(1)
      expect(h.send).not.toHaveBeenCalled()
      expect(h.sendAction).not.toHaveBeenCalled()
      expect(h.registerTableWindow).not.toHaveBeenCalled()

      h.act(() => h.publish({ node: nodeHeading({ clock }) }))
      scrollport.focus()
      h.view.unmount()
      expect(scrollport.isConnected).toBe(false)
      h.act(() => h.publish({ node: nodeHeading({ clock: clearedClock }) }))
      expect(focusRole).toHaveBeenCalledTimes(1)
    },
  )

  it('releases the warning reader on navigation without taking focus from the new page', () => {
    const h = nodeHarness({ shell: true })
    const clock = {
      reference: false,
      offsetMs: 812,
      measuredAt: 1_700_000_000_000,
      thresholdMs: 300,
      beyond: true,
    }
    h.act(() => h.answer(nodeOverview(), nodeHeading({ clock })))
    const reader = h.root.querySelector<HTMLElement>(
      '[role="region"][aria-label="Node clock warning"]',
    )!
    reader.focus()
    expect(document.activeElement).toBe(reader)
    h.act(() => h.router.navigate('/hilos/logs/view/n1/live'))
    expect(reader.isConnected).toBe(false)
    expect(node('clock-warning')).toBeNull()
    const control = document.createElement('button')
    document.body.append(control)
    try {
      control.focus()
      h.act(() => h.publish({ node: nodeHeading({ clock: null }) }))
      expect(document.activeElement).toBe(control)
      expect(node('role')).toBeNull()
      expect(h.sendAction).not.toHaveBeenCalled()
    } finally {
      control.remove()
    }
  })

  it.each(
    nodeTabs.filter(
      (tab) =>
        tab.page === HilosPages.DAEMON_ENV ||
        tab.page === HilosPages.DAEMON_ENV_ORPHANS,
    ),
  )('has no clock warning on the local $label tab', ({ page }) => {
    const h = nodeHarness({ shell: true, page })
    h.act(() => h.answer(null, nodeHeading({ clock: null })))
    expect(el('hilos-daemon-node-clock-warning')).toBeNull()
    expect(document.body.textContent).not.toContain('Clock')
    h.view.unmount()
  })

  it('uses Environment’s own nullable state and declared role through silence and recovery', () => {
    const h = nodeHarness({ shell: true, page: HilosPages.DAEMON_ENV })
    h.act(() => h.answer(null, nodeHeading({ state: null, role: 'master' })))
    expect(text('h1')).toEqual(['n1'])
    expect(node('role')!.textContent?.replace(/\s+/g, ' ').trim()).toBe(
      'Role: master',
    )
    expect(node('state')).toBeNull()
    expect(
      document.body.textContent?.replace(/\s+/g, ' ').trim(),
    ).not.toContain('Leader')
    h.act(() =>
      h.publish({ node: nodeHeading({ state: 'silent', role: 'slave' }) }),
    )
    expect(node('state')!.textContent?.replace(/\s+/g, ' ').trim()).toBe(
      'Silent',
    )
    expect(node('role')!.textContent?.replace(/\s+/g, ' ').trim()).toBe(
      'Role: slave',
    )
    expect(node('silent')).toBeNull()
    h.act(() => h.publish({ node: nodeHeading({ state: null, role: null }) }))
    expect(node('state')).toBeNull()
    expect(node('role')!.textContent?.replace(/\s+/g, ' ').trim()).toBe(
      'Role: —',
    )
  })

  it('keeps standalone free of state, role, mismatch and diagram transition', () => {
    const h = nodeHarness()
    h.act(() =>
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
    expect(node('solo')!.textContent?.replace(/\s+/g, ' ').trim()).toBe(
      'Single installation',
    )
    for (const name of ['state', 'role', 'silent'])
      expect(node(name)).toBeNull()
    expect(
      node('visual')!.querySelector('i')!.classList.contains('bi-hdd-network'),
    ).toBe(true)
    expect(el('hilos-page-head-action')).toBeNull()
    expect(el('hilos-daemon-mismatch-link')).toBeNull()
    expect(
      el('hilos-daemon-environment-differences')!
        .textContent?.replace(/\s+/g, ' ')
        .trim(),
    ).toBe('—')
  })

  it('updates addressed links and releases the name on switch, clear and unmount', () => {
    const h = nodeHarness()
    h.act(() => h.answer(nodeOverview(), nodeHeading({ name: 'Первый' })))
    expect(node('log')!.getAttribute('href')).toBe('/hilos/logs/view/n1/live')
    h.act(() =>
      h.router.navigate(
        h.router.resolvePath(HilosPages.DAEMON_NODE, { nodeId: 'n2' })!,
      ),
    )
    expect(h.router.pageIdentity.get()).toBeUndefined()
    expect(document.querySelector('h1')).toBeNull()
    expect(node('overview')).toBeNull()
    h.act(() =>
      h.answer(nodeOverview({ nodeId: 'n2' }), nodeHeading({ name: 'Второй' })),
    )
    expect(text('h1')).toEqual(['Второй'])
    expect(h.root.textContent).not.toContain('Первый')
    expect(node('log')!.getAttribute('href')).toBe('/hilos/logs/view/n2/live')
    expect(el('hilos-daemon-environment-link')!.getAttribute('href')).toBe(
      '/hilos/daemon/node/n2/env',
    )
    h.act(() => h.scopes.openPage(HilosPages.DAEMON_NODE))
    expect(document.querySelector('h1')).toBeNull()
    expect(node('overview')).toBeNull()
    h.act(() =>
      h.answer(nodeOverview({ nodeId: 'n2' }), nodeHeading({ name: 'Второй' })),
    )
    h.view.unmount()
    expect(h.router.pageIdentity.get()?.pageHeadOwner?.label).toBe('Node')
    expect(h.router.pageIdentity.get()?.breadcrumb.at(-1)?.label).toBe('Node')
  })

  it('inherits the real outlet refusal and recovery without retaining the previous head', async () => {
    const h = nodeHarness({ outlet: true })
    await h.act(async () =>
      h.answer(nodeOverview(), nodeHeading({ name: 'Первый' })),
    )
    expect(text('h1')).toEqual(['Первый'])
    await h.act(async () => h.refuse())
    expect(document.body.textContent?.replace(/\s+/g, ' ').trim()).toContain(
      'This page is closed.',
    )
    expect(el('hilos-page-head')).toBeNull()
    expect(node('overview')).toBeNull()
    expect(h.router.pageIdentity.get()).toBeUndefined()
    await h.act(async () => h.answer(nodeOverview({ uptimeMinutes: 126 })))
    expect(text('h1')).toEqual(['n1'])
    expect(
      el('hilos-daemon-uptime')!.textContent?.replace(/\s+/g, ' ').trim(),
    ).toBe('2 h 6 min')
    expect(h.send).not.toHaveBeenCalled()
  })

  it('offers the same value-free diagnostics and links to an admin-view-mode viewer', () => {
    const h = nodeHarness()
    h.act(() => h.scopes.session.data.set('adminViewMode', true))
    let release: () => void
    h.act(() => {
      release = bindAdminAccess(h.scopes)
    })
    try {
      h.act(() =>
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
      expect(
        document.querySelectorAll('nav[aria-label="Node pages"] a'),
      ).toHaveLength(8)
      expect(
        el('hilos-daemon-environment-link')!
          .textContent?.replace(/\s+/g, ' ')
          .trim(),
      ).toBe('On the environment page')
      expect(
        document.body.textContent?.replace(/\s+/g, ' ').trim(),
      ).not.toMatch(/APP_ENV\s+prod/)
      expect(document.querySelector('input')).toBeNull()
      expect(el('hilos-daemon-node-clock-warning')?.textContent).toContain(
        'Clock 812 ms off the leader (threshold 300 ms)',
      )
      expect(h.sendAction).not.toHaveBeenCalled()
    } finally {
      h.act(() => release!())
    }
  })

  it('keeps a child table’s window, expansion and mount through live heading updates', () => {
    const h = nodeHarness({
      shell: true,
      workers: true,
      page: HilosPages.DAEMON_WORKERS,
    })
    h.act(() => h.answer(null, nodeHeading({ name: 'Первый' })))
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
    h.act(() => {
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
    const heading = document.querySelector('h1')!
    expect(document.querySelectorAll('h1')).toHaveLength(1)
    expect(heading.id).not.toBe('')
    expect(table?.getAttribute('aria-labelledby')).toBe(heading.id)
    expect(document.querySelector('[id^="hilos-table-title-"]')).toBeNull()
    const window = h.workers!.controller.rows.get()
    const descriptor = h.workers!.controller.descriptor()
    const requests = h.sendViewport.mock.calls.length
    expect(el('hilos-table-row-detail-regular:0')).not.toBeNull()
    const detailToggle = table!.querySelector<HTMLButtonElement>(
      'button[aria-expanded="true"]',
    )!
    detailToggle.focus()
    h.act(() =>
      h.publish({
        node: nodeHeading({
          name: 'Новый <node>',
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
    expect(el('hilos-daemon-node-clock-warning')?.textContent).toContain(
      'Clock 812 ms off the leader (threshold 300 ms)',
    )
    expect(document.activeElement).toBe(detailToggle)
    expect(heading.textContent?.trim()).toBe('Новый <node>')
    expect(h.router.pageIdentity.get()?.breadcrumb.at(-1)?.label).toBe(
      'Новый <node>',
    )
    expect(table?.getAttribute('aria-labelledby')).toBe(heading.id)
    expect(h.router.pageIdentity.get()?.pageHeadOwner?.label).toBe(
      'Новый <node>',
    )
    h.act(() =>
      h.publish({ node: nodeHeading({ state: 'leader', clock: null }) }),
    )
    expect(el('hilos-daemon-node-clock-warning')).toBeNull()
    expect(document.activeElement).toBe(detailToggle)
    expect(document.querySelector('table')).toBe(table)
    expect(h.workers!.controller.rows.get()).toBe(window)
    expect(h.workers!.controller.descriptor()).toEqual(descriptor)
    expect(el('hilos-table-row-detail-regular:0')).not.toBeNull()
    expect(h.sendViewport).toHaveBeenCalledTimes(requests)
    expect(h.registerTableWindow).toHaveBeenCalledTimes(1)
    expect(text('h1')).toEqual(['n1'])
    expect(el('hilos-page-head')!.textContent!.match(/n1/g)).toHaveLength(2)
    expect(h.sendAction).not.toHaveBeenCalled()
  })
  it('inherits the real AdminPage viewer provider in table operations and follows grants live', () => {
    const h = nodeHarness({
      shell: true,
      operations: true,
      page: HilosPages.DAEMON_WORKERS,
    })
    h.scopes.session.data.set('adminViewMode', true)
    const release = bindAdminAccess(h.scopes)
    try {
      h.act(() => h.answer(null))
      // The real table’s controller is owned by its caller, without a local lock.
      const content = h.fixture.componentInstance
      if (!('operations' in content))
        throw new Error('Expected the content harness')
      const controller = content.operations!
      h.act(() => {
        controller.ingestWindow(
          [{ rowKey: 'one', slots: { nodeId: 'n1' } }],
          1,
          true,
          null,
          null,
          25,
        )
        controller.selectRow('one', true)
      })
      const table = document.querySelector('table')!
      const heading = document.querySelector('h1')!
      expect(table.getAttribute('aria-labelledby')).toBe(heading.id)
      const operation = el('hilos-table-bulk-change') as HTMLButtonElement
      expect(operation.disabled).toBe(true)
      expect(operation.getAttribute('aria-describedby')).toBe(
        'hilos-view-mode-strip-text',
      )
      operation.click()
      h.detect()
      expect(el('modal')).toBeNull()
      expect(content.mutate).not.toHaveBeenCalled()
      h.act(() => h.scopes.session.data.set('adminViewMode', false))
      expect(operation.disabled).toBe(false)
      h.act(() => h.scopes.session.data.set('adminViewMode', true))
      expect(operation.disabled).toBe(true)
      h.act(() => h.publish({ node: nodeHeading({ state: 'silent' }) }))
      expect(document.querySelector('table')).toBe(table)
      expect(operation.disabled).toBe(true)
      expect(h.sendAction).not.toHaveBeenCalled()
    } finally {
      release()
    }
  })

  it('releases the former context’s name and data before observing a replacement', () => {
    const h = nodeHarness()
    h.act(() => h.answer())
    const scopes = new ScopeManager()
    const page = scopes.openPage(HilosPages.DAEMON_NODE)
    page.data.set('pageLabel', 'Overview')
    page.data.set('pageHeadOwner', {
      page: HilosPages.DAEMON_NODE,
      label: 'Node',
      lead: '',
      icon: null,
    })
    h.fixture.componentRef.setInput('context', {
      connection: h.connection,
      scopes,
    })
    h.detect()
    expect(h.router.pageIdentity.get()?.pageHeadOwner?.label).toBe('Node')
    expect(node('overview')).toBeNull()
    h.act(() => h.publish({ overview: nodeOverview({ uptimeMinutes: 999 }) }))
    expect(node('overview')).toBeNull()
    h.act(() => {
      page.data.set('node', nodeHeading())
      page.data.set('overview', nodeOverview({ uptimeMinutes: 130 }))
    })
    expect(pageIdentity(scopes).get()?.pageHeadOwner?.label).toBe('n1')
    expect(h.router.pageIdentity.get()?.pageHeadOwner?.label).toBe('Node')
    expect(el('hilos-daemon-uptime')?.textContent?.trim()).toBe('2 h 10 min')
    h.view.unmount()
    expect(h.router.pageIdentity.get()?.pageHeadOwner?.label).toBe('Node')
  })
  it('never names a different page from otherwise valid node-shaped data', () => {
    const h = nodeHarness({ shell: true })
    h.act(() => h.answer())
    h.act(() => h.router.navigate('/hilos/logs/view/n1/live'))
    h.act(() => {
      h.answer()
      h.publish({ pageLabel: 'Logs' })
    })
    expect(h.router.pageIdentity.get()?.pageHeadOwner?.label).toBe('Node')
    expect(node('visual')).toBeNull()
    expect(node('role')).toBeNull()
    expect(node('log')).toBeNull()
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
    'keeps $label tables mounted under the real admin injector and live head',
    ({ page, label }) => {
      const h = nodeHarness({ child: true, page })
      h.answer()
      h.detect()
      expect(text('h1')).toEqual(['n1'])
      expect(
        text('nav[aria-label="Node pages"] [aria-current="page"]'),
      ).toEqual([label])
      expect(el('hilos-admin-children')).toBeNull()
      expect(node('line')).toBeNull()
      const tables = [...h.root.querySelectorAll('table.table-hover')]
      expect(tables).toHaveLength(1)
      const windows = h.registerTableWindow.mock.calls.length
      h.publish({
        node: nodeHeading({
          role: 'slave',
          state: page === HilosPages.DAEMON_ENV ? null : 'data',
        }),
      })
      h.detect()
      expect(node('role')!.textContent?.trim()).toBe('Role: slave')
      expect([...h.root.querySelectorAll('table.table-hover')]).toEqual(tables)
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
