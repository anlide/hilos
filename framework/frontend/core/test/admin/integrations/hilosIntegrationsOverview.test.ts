import { describe, expect, it } from 'vitest'
import {
  INTEGRATIONS_OVERVIEW_DATA,
  createHilosIntegrationsOverview,
  hilosServiceKeysTile,
  type HilosIntegrationsOverview,
} from '../../../src/admin/integrations/index.js'
import { HilosConnection } from '../../../src/connection/HilosConnection.js'
import { formatNumber } from '../../../src/format/number.js'
import { pageIdentity } from '../../../src/routing/hilosPageIdentity.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../../src/subscription/bindPageScope.js'
import { Socket } from '../../status/fixtures.js'
import { readWireContract } from '../../wireContract/wireContract.js'

const overview = {
  serviceKeys: { count: 5, notSet: 3 },
} satisfies HilosIntegrationsOverview

const allSet = {
  serviceKeys: { count: 0, notSet: 0 },
} satisfies HilosIntegrationsOverview

describe('createHilosIntegrationsOverview', () => {
  it('reads a complete overview on the Integrations page and follows updates', () => {
    const scopes = new ScopeManager()
    const signal = createHilosIntegrationsOverview({ scopes })
    expect(signal.get()).toBeUndefined()

    const page = scopes.openPage(HilosPages.INTEGRATIONS)
    expect(signal.get()).toBeUndefined()
    expect(INTEGRATIONS_OVERVIEW_DATA).toBe('integrationsOverview')
    page.data.set('integrationsOverview', overview)
    expect(signal.get()).toEqual(overview)

    page.data.set('integrationsOverview', allSet)
    expect(signal.get()).toEqual(allSet)
  })

  it('reads the initial overview from its subscribed page wire answer', async () => {
    await readWireContract('page/hilos_integrations.json').prove({
      subscribed: (sample) => {
        const socket = new Socket()
        const connection = new HilosConnection({
          url: 'ws://test/ws',
          webSocketFactory: () => socket,
          projectSchemas: PAGE_SIGNAL_SCHEMAS,
        })
        const scopes = new ScopeManager()
        const pages = bindPageScope(connection, scopes)
        const projection = createHilosIntegrationsOverview({ scopes })

        try {
          connection.connect()
          socket.emit('open')
          pages.releaseOnSession()
          pages.subscribe(HilosPages.INTEGRATIONS)
          expect(projection.get()).toBeUndefined()
          socket.emit('message', { data: sample.text })

          expect(projection.get()).toEqual({
            serviceKeys: { count: 7, notSet: 6 },
          })
          expect(pageIdentity(scopes).get()).toMatchObject({
            label: 'Integrations',
            breadcrumb: [
              { page: HilosPages.DASHBOARD, label: 'Hilos' },
              { page: HilosPages.INTEGRATIONS, label: 'Integrations' },
            ],
          })
        } finally {
          pages.unsubscribe()
          connection.close()
        }
      },
    })
  })

  it('accepts notSet equal to the declared count', () => {
    const scopes = new ScopeManager()
    const page = scopes.openPage(HilosPages.INTEGRATIONS)
    const signal = createHilosIntegrationsOverview({ scopes })
    const exact = { serviceKeys: { count: 3, notSet: 3 } }
    page.data.set('integrationsOverview', exact)
    expect(signal.get()).toEqual(exact)
  })

  it('reads cluster coverage alongside the original counts', () => {
    const scopes = new ScopeManager()
    const page = scopes.openPage(HilosPages.INTEGRATIONS)
    const signal = createHilosIntegrationsOverview({ scopes })
    page.data.set('integrationsOverview', overview)
    expect(signal.get()).toEqual(overview)

    const serviceKeys = { ...overview.serviceKeys, notOnAllNodes: 1 }
    const clustered = {
      serviceKeys: { ...serviceKeys, envCoverage: 'partial' },
    }
    page.data.set('integrationsOverview', clustered)
    expect(signal.get()).toEqual(clustered)

    for (const notOnAllNodes of [-1, 0.5]) {
      page.data.set('integrationsOverview', {
        serviceKeys: { ...clustered.serviceKeys, notOnAllNodes },
      })
      expect(signal.get()).toBeUndefined()
    }
    page.data.set('integrationsOverview', {
      serviceKeys: { ...serviceKeys, envCoverage: 'unknown' },
    })
    expect(signal.get()).toBeUndefined()
  })

  it.each([
    ['notSet above count', { serviceKeys: { count: 2, notSet: 3 } }],
    ['an extra overview field', { ...overview, extra: true }],
    [
      'an extra serviceKeys field',
      { serviceKeys: { count: 5, notSet: 3, extra: true } },
    ],
  ])('returns undefined on %s', (_description, data) => {
    const scopes = new ScopeManager()
    const page = scopes.openPage(HilosPages.INTEGRATIONS)
    const signal = createHilosIntegrationsOverview({ scopes })
    page.data.set('integrationsOverview', overview)
    expect(signal.get()).toEqual(overview)

    page.data.set('integrationsOverview', data)
    expect(signal.get()).toBeUndefined()
  })

  it('stays undefined on another page', () => {
    const scopes = new ScopeManager()
    const page = scopes.openPage(HilosPages.SECURITY)
    const signal = createHilosIntegrationsOverview({ scopes })
    page.data.set('integrationsOverview', overview)
    expect(signal.get()).toBeUndefined()
  })
})

describe('hilosServiceKeysTile', () => {
  it('says every key is set when none are missing', () => {
    expect(hilosServiceKeysTile(allSet)).toEqual({
      label: 'Service keys',
      value: formatNumber(0),
      note: 'All set',
    })
  })

  it('counts missing keys through the regional number format', () => {
    const tile = hilosServiceKeysTile(overview)
    expect(formatNumber(3)).toBe('3')
    expect(tile).toEqual({
      label: 'Service keys',
      value: formatNumber(overview.serviceKeys.count),
      note: '3 not set',
    })
  })

  it('reports incomplete coverage and counts only confirmed differences', () => {
    const serviceKeys = { count: 2000, notSet: 0, notOnAllNodes: 0 }
    const pending = hilosServiceKeysTile({
      serviceKeys: { ...serviceKeys, envCoverage: 'pending' },
    })
    expect(pending.note).toBe('Checking environment coverage')

    const partial = hilosServiceKeysTile({
      serviceKeys: { ...serviceKeys, envCoverage: 'partial' },
    })
    expect(partial.note).toBe('Some nodes have not reported')

    const withDifferences = { ...serviceKeys, notOnAllNodes: 1200, notSet: 3 }
    expect(
      hilosServiceKeysTile({
        serviceKeys: { ...withDifferences, envCoverage: 'partial' },
      }).note,
    ).toBe('3 not set · 1,200 set on some nodes · Some nodes have not reported')
    expect(
      hilosServiceKeysTile({
        serviceKeys: { ...withDifferences, notSet: 0, envCoverage: 'complete' },
      }).note,
    ).toBe('1,200 set on some nodes')
    expect(
      hilosServiceKeysTile({
        serviceKeys: { ...serviceKeys, envCoverage: 'complete' },
      }).note,
    ).toBe('All set')
  })
})
