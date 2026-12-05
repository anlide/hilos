import { describe, expect, it, vi } from 'vitest'

import {
  coverageKey,
  outsideKey,
  providerKey,
} from '../../../../test-support/integrationsServiceKeysFixtures.js'
import {
  hilosServiceKeyValue,
  type HilosServiceKeyRow,
} from '../../../src/admin/integrations/index.js'
import { createAppPageRouter } from '../../../src/routing/appPageRouter.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import {
  HILOS_INTEGRATIONS_SECRET_POINTER_COPY,
  resolveMountedHilosPath,
} from '../../../src/routing/routedPages.js'

const routes = createAppPageRouter({})
const mismatchPage = HilosPages.DAEMON_ENV_MISMATCH
const mounted = new Set([mismatchPage])
const coverage = (
  setNodes: number,
  totalNodes: number,
  unansweredNodes: number,
) =>
  ({
    ...coverageKey,
    source: setNodes > 0 ? 'env' : 'none',
    envPresence: { state: 'ready', setNodes, totalNodes, unansweredNodes },
  }) satisfies HilosServiceKeyRow

describe('hilosServiceKeyValue', () => {
  it.each([
    [providerKey, 'Set', 'Set here'],
    [{ ...providerKey, envPresence: { state: 'pending' } }, 'Set', 'Set here'],
    [{ ...outsideKey, source: 'env' }, 'Set', 'From env'],
    [outsideKey, 'Not set', 'Not set'],
    [
      { ...coverageKey, envPresence: { state: 'pending' } },
      'Checking environment coverage',
    ],
    [coverage(0, 3, 3), 'No nodes have reported'],
    [
      coverage(0, 3, 2),
      'Not set on reporting nodes · 2 nodes have not reported',
    ],
    [coverage(0, 3, 0), 'Not set', 'Not set'],
    [coverage(3, 3, 0), 'Set', 'From env'],
    [
      coverage(2, 3, 1),
      'Set on 2 of 3 nodes · 1 node has not reported',
      'From env',
    ],
    [coverage(1200, 2000, 0), 'Set on 1,200 of 2,000 nodes', 'From env', true],
    [
      coverageKey,
      'Set on 2 of 4 nodes · 1 node has not reported',
      'From env',
      true,
    ],
  ] satisfies Array<[HilosServiceKeyRow, string, string?, boolean?]>)(
    'reports %j as %s',
    (row, label, sourceLabel?: string, links?: boolean) => {
      const value = hilosServiceKeyValue(row, mounted, routes.path)
      expect(value.label).toBe(label)
      expect(value.sourceLabel).toBe(sourceLabel)
      expect(value.mismatchPath).toBe(
        links ? routes.path(mismatchPage) : undefined,
      )
    },
  )

  it('keeps coverage text when the differences page cannot be drawn', () => {
    const expected = {
      label: 'Set on 2 of 4 nodes · 1 node has not reported',
      sourceLabel: 'From env',
    }
    expect(hilosServiceKeyValue(coverageKey, new Set(), routes.path)).toEqual(
      expected,
    )
    expect(hilosServiceKeyValue(coverageKey, mounted, () => undefined)).toEqual(
      expected,
    )
    const withoutPage = { ...coverageKey, daemonMismatchPage: undefined }
    expect(hilosServiceKeyValue(withoutPage, mounted, routes.path)).toEqual(
      expected,
    )
  })
})

describe('mounted Integrations and service links', () => {
  it('includes the number of secrets in a section pointer', () => {
    expect(HILOS_INTEGRATIONS_SECRET_POINTER_COPY.count(2)).toBe(
      '2 secret, kept in Integrations',
    )
  })

  it('only resolves mounted pages with valid route parameters', () => {
    const resolve = vi.fn(routes.path)
    const page = providerKey.sectionPage
    const params = providerKey.sectionParams
    const mounted = new Set([page, HilosPages.INTEGRATIONS_SECRETS])

    expect(
      resolveMountedHilosPath(resolve, new Set(), page, params),
    ).toBeUndefined()
    expect(resolve).not.toHaveBeenCalled()
    expect(resolveMountedHilosPath(resolve, mounted, page, {})).toBeUndefined()
    expect(resolveMountedHilosPath(resolve, mounted, page, params)).toBe(
      '/hilos/security/oauth/provider/google',
    )
    expect(resolve).toHaveBeenLastCalledWith(page, params)
    expect(
      resolveMountedHilosPath(
        resolve,
        mounted,
        HilosPages.INTEGRATIONS_SECRETS,
      ),
    ).toBe('/hilos/integrations/secrets')
  })
})
