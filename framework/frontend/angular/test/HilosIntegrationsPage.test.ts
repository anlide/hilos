import { TestBed } from '@angular/core/testing'
import { HilosIntegrationsPage } from '@hilos/angular/admin/integrations'
import { HILOS_ROUTER } from '@hilos/angular/base'
import {
  INTEGRATIONS_OVERVIEW_DATA,
  type HilosIntegrationsOverview,
} from '@hilos/core/admin/integrations'
import {
  createAppPageRouter,
  createSignal,
  HilosPages,
  pageIdentity,
  ScopeManager,
} from '@hilos/core/base'
import { describe, expect, it } from 'vitest'

const page = HilosPages.INTEGRATIONS
const routes = createAppPageRouter({})

function answer(scopes: ScopeManager, data: HilosIntegrationsOverview): void {
  const scope = scopes.page()!
  scope.data.set('pageLabel', 'Integrations')
  scope.data.set('pageHeadOwner', {
    page,
    label: 'Integrations',
    lead: '',
    icon: null,
  })
  scope.data.set('pageTabs', [
    { page, label: 'Overview' },
    { page: HilosPages.INTEGRATIONS_SECRETS, label: 'Service keys' },
  ])
  scope.data.set(INTEGRATIONS_OVERVIEW_DATA, data)
}

describe('HilosIntegrationsPage', () => {
  it('waits for the server overview and renders current cluster counts under the shared head', () => {
    const scopes = new ScopeManager()
    scopes.openPage(page)
    TestBed.configureTestingModule({
      providers: [
        {
          provide: HILOS_ROUTER,
          useValue: {
            currentRoute: createSignal({ page, params: {}, admin: true }),
            currentPath: createSignal(routes.path(page, {})),
            pageIdentity: pageIdentity(scopes),
            resolvePath: routes.path,
          },
        },
      ],
    })
    const fixture = TestBed.createComponent(HilosIntegrationsPage)
    fixture.componentRef.setInput('context', { scopes })
    fixture.detectChanges()
    const root = fixture.nativeElement as HTMLElement
    const tile = () =>
      root.querySelector('[data-id="integrations-overview-service-keys"]')
    expect(tile()).toBeNull()
    expect(root.querySelector('[role="status"]')?.textContent?.trim()).toBe(
      'Loading service key counts',
    )

    answer(scopes, {
      serviceKeys: { count: 8, notSet: 2, envCoverage: 'pending' },
    })
    fixture.detectChanges()
    expect(
      [...root.querySelectorAll('h1')].map((heading) =>
        heading.textContent?.trim(),
      ),
    ).toEqual(['Integrations'])
    expect(tile()?.querySelector('h2')?.textContent?.trim()).toBe(
      'Service keys',
    )
    expect(tile()?.querySelector('i')?.getAttribute('aria-hidden')).toBe('true')
    expect(tile()?.textContent).toContain('8')
    expect(tile()?.textContent).toContain(
      '2 not set · Checking environment coverage',
    )

    answer(scopes, {
      serviceKeys: {
        count: 8,
        notSet: 1,
        notOnAllNodes: 3,
        envCoverage: 'partial',
      },
    })
    fixture.detectChanges()
    expect(tile()?.textContent).toContain(
      '1 not set · 3 set on some nodes · Some nodes have not reported',
    )
    expect(
      root
        .querySelector(
          '[aria-label="Integrations pages"] a[aria-current="page"]',
        )
        ?.textContent?.trim(),
    ).toBe('Overview')

    const replacement = new ScopeManager()
    replacement.openPage(page)
    fixture.componentRef.setInput('context', { scopes: replacement })
    fixture.detectChanges()
    expect(tile()).toBeNull()
    answer(replacement, { serviceKeys: { count: 4, notSet: 0 } })
    answer(scopes, { serviceKeys: { count: 8, notSet: 8 } })
    fixture.detectChanges()
    expect(tile()?.textContent).toContain('4')
    expect(tile()?.textContent).toContain('All set')
  })
})
