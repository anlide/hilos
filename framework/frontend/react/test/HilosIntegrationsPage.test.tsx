import { within } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import { HilosPages, resolveHilosPath } from '@hilos/core/base'

import { HilosIntegrationsPage } from '../src/admin/integrations/HilosIntegrationsPage.js'
import { integrationsHarness } from './hilosIntegrationsHarness.js'

describe('HilosIntegrationsPage', () => {
  it('waits for the page snapshot and updates the Service keys tile from live data', () => {
    const harness = integrationsHarness()
    const view = harness.mount(
      <HilosIntegrationsPage context={harness.context} />,
    )
    const overview = view.container.querySelector(
      '[data-id="integrations-overview"]',
    )!
    const skeleton = () => overview.querySelector('[data-id="hilos-skeleton"]')
    const tile = () =>
      overview.querySelector<HTMLElement>(
        '[data-id="integrations-overview-service-keys"]',
      )

    expect(skeleton()).not.toBeNull()
    expect(tile()).toBeNull()
    expect(view.getByRole('heading', { level: 1 }).textContent).toBe(
      'Integrations',
    )
    const tabs = within(
      view.getByRole('navigation', { name: 'Integrations pages' }),
    )
    expect(
      tabs.getByRole('link', { name: 'Overview', current: 'page' }),
    ).toBeDefined()
    expect(
      tabs.getByRole('link', { name: 'Service keys' }).getAttribute('href'),
    ).toBe(resolveHilosPath(HilosPages.INTEGRATIONS_SECRETS))

    harness.showOverview({
      serviceKeys: { count: 8, notSet: 0, envCoverage: 'pending' },
    })
    expect(skeleton()).toBeNull()
    expect(within(tile()!).getByRole('heading', { level: 2 }).textContent).toBe(
      'Service keys',
    )
    const before = tile()!.textContent

    harness.showOverview({
      serviceKeys: {
        count: 8,
        notSet: 2,
        notOnAllNodes: 1,
        envCoverage: 'partial',
      },
    })
    expect(tile()!.textContent).not.toBe(before)
  })
})
