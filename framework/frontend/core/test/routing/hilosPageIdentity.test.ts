import { describe, expect, it } from 'vitest'

import { pageTranslations } from '../../src/language/pageTranslations.js'
import {
  dashboardSections,
  pageIdentity,
} from '../../src/routing/hilosPageIdentity.js'
import { bindPageInstanceName } from '../../src/routing/hilosPageInstanceName.js'
import { HilosPages } from '../../src/routing/hilosPages.js'
import { ingest } from '../../src/state/normalizer.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import {
  computedSignal,
  createSignal,
  subscribeSignal,
} from '../../src/state/signal.js'

describe('pageIdentity', () => {
  it('reads nothing before a page is subscribed', () => {
    expect(pageIdentity(new ScopeManager()).get()).toBeUndefined()
  })

  it('reads nothing while the answer is still on the wire', () => {
    // The page scope opens on the subscribe, empty; that emptiness is what the
    // shell draws its skeleton for.
    const scopes = new ScopeManager()
    scopes.openPage('hilos_logs')

    expect(pageIdentity(scopes).get()).toBeUndefined()
  })

  it('reads the identity the page answered with', () => {
    const scopes = new ScopeManager()
    const scope = scopes.openPage('hilos_logs')
    const identity = pageIdentity(scopes)

    scope.data.set('pageLabel', 'Logs')
    scope.data.set('pageLead', 'Rotation stats, log keys, workers.')
    scope.data.set('pageBreadcrumb', [
      { page: 'hilos', label: 'Hilos' },
      { page: 'hilos_logs', label: 'Logs' },
    ])
    scope.data.set('pageChildren', [
      {
        page: 'hilos_logs_keys',
        label: 'By key',
        lead: 'Log volume grouped by log key.',
      },
    ])

    expect(identity.get()).toEqual({
      label: 'Logs',
      lead: 'Rotation stats, log keys, workers.',
      breadcrumb: [
        { page: 'hilos', label: 'Hilos' },
        { page: 'hilos_logs', label: 'Logs' },
      ],
      children: [
        {
          page: 'hilos_logs_keys',
          label: 'By key',
          lead: 'Log volume grouped by log key.',
          icon: null,
        },
      ],
    })
  })

  it('reads a leaf as an identity with no children', () => {
    const scopes = new ScopeManager()
    const scope = scopes.openPage('hilos_logs_keys')
    const identity = pageIdentity(scopes)
    scope.data.set('pageLabel', 'By key')
    scope.data.set('pageLead', 'Log volume grouped by log key.')
    scope.data.set('pageBreadcrumb', [])
    scope.data.set('pageChildren', [])

    expect(identity.get()?.children).toEqual([])
  })

  it('ignores a legacy wire card icon until the frontend resolves the page key', () => {
    const scopes = new ScopeManager()
    const scope = scopes.openPage('hilos')
    const identity = pageIdentity(scopes)
    scope.data.set('pageLabel', 'Hilos')
    scope.data.set('pageChildren', [
      {
        page: 'hilos_users',
        label: 'Users',
        lead: 'Who is who.',
        icon: 'bi-people',
      },
    ])

    expect(identity.get()?.children[0].icon).toBeNull()
  })

  it('switches to the new page on navigation, dropping the old name', () => {
    // A page scope is opened per subscription, so the previous screen's name
    // cannot outlive the screen — which is the whole reason there is no store.
    const scopes = new ScopeManager()
    const identity = pageIdentity(scopes)
    scopes.openPage('hilos_logs').data.set('pageLabel', 'Logs')

    expect(identity.get()?.label).toBe('Logs')

    const next = scopes.openPage('hilos_users')

    expect(identity.get()).toBeUndefined()

    next.data.set('pageLabel', 'Users')

    expect(identity.get()?.label).toBe('Users')
  })

  it('reads an answer without a catalog entry as no identity at all', () => {
    // The public footer pages and a project page outside the admin tree answer
    // with none of the identity keys; printing the raw page key instead would
    // leak an internal name onto the screen.
    const scopes = new ScopeManager()
    scopes.openPage('hilos_profile').data.set('greeting', 'hi')

    expect(pageIdentity(scopes).get()).toBeUndefined()
  })

  it('projects the owner without changing the subscribing tab or child cards', () => {
    const scopes = new ScopeManager()
    const scope = scopes.openPage('names')
    scope.data.set('pageLabel', 'Names')
    scope.data.set('pageLead', 'The subscribing tab lead')
    scope.data.set('pageHeadOwner', {
      page: 'country',
      label: 'Country',
      lead: 'Owner lead',
      icon: 'bi-flag',
    })
    scope.data.set('pageChildren', [
      { page: 'country', label: 'Country', lead: 'Child lead' },
    ])
    scope.data.set('pageTabs', [
      { page: 'country', label: 'Overview' },
      { page: 'names', label: 'Names' },
    ])
    bindPageInstanceName(scopes, 'country', createSignal('Ireland'))
    expect(pageIdentity(scopes).get()).toStrictEqual({
      label: 'Names',
      lead: 'The subscribing tab lead',
      breadcrumb: [],
      children: [
        { page: 'country', label: 'Country', lead: 'Child lead', icon: null },
      ],
      pageHeadOwner: {
        page: 'country',
        label: 'Ireland',
        lead: 'Owner lead',
        icon: null,
      },
      pageTabs: [
        { page: 'country', label: 'Overview' },
        { page: 'names', label: 'Names' },
      ],
    })
  })

  it('follows the tab row of the current scope and never names a tab after the instance', () => {
    const scopes = new ScopeManager()
    const identity = pageIdentity(scopes)
    const name = createSignal<string | undefined>('Ireland')
    bindPageInstanceName(scopes, 'country', name)
    const owner = { page: 'country', label: 'Country', lead: '' }
    const first = scopes.openPage('country')
    first.data.set('pageLabel', 'Country')
    first.data.set('pageHeadOwner', owner)
    expect(identity.get()?.pageTabs).toStrictEqual([])
    first.data.set('pageTabs', [
      { page: 'country', label: 'Overview' },
      { page: 'names', label: 'Names' },
    ])
    expect(identity.get()?.pageTabs).toStrictEqual([
      { page: 'country', label: 'Overview' },
      { page: 'names', label: 'Names' },
    ])
    name.set('Renamed')
    expect(identity.get()?.pageHeadOwner?.label).toBe('Renamed')
    expect(identity.get()?.pageTabs?.map((tab) => tab.label)).toEqual([
      'Overview',
      'Names',
    ])
    const next = scopes.openPage('names')
    expect(identity.get()).toBeUndefined()
    next.data.set('pageLabel', 'Names')
    next.data.set('pageHeadOwner', owner)
    next.data.set('pageTabs', [{ page: 'country', label: 'Overview' }])
    expect(identity.get()?.pageTabs).toStrictEqual([
      { page: 'country', label: 'Overview' },
    ])
    first.data.set('pageTabs', [{ page: 'stale', label: 'Stale' }])
    expect(identity.get()?.pageTabs).toStrictEqual([
      { page: 'country', label: 'Overview' },
    ])
    next.data.set('pageHeadOwner', null)
    expect(identity.get()).toStrictEqual({
      label: 'Names',
      lead: '',
      breadcrumb: [],
      children: [],
    })
    scopes.dropPage()
    expect(identity.get()).toBeUndefined()
  })

  it.each([
    undefined,
    null,
    'Overview',
    {},
    { page: 'country', label: 'Overview' },
  ])(
    'reads a missing or non-list tab row beside an owner as no tabs: %j',
    (tabs) => {
      const scopes = new ScopeManager()
      const scope = scopes.openPage('country')
      scope.data.set('pageLabel', 'Country')
      scope.data.set('pageHeadOwner', {
        page: 'country',
        label: 'Country',
        lead: '',
      })
      scope.data.set('pageTabs', tabs)
      expect(pageIdentity(scopes).get()?.pageTabs).toStrictEqual([])
    },
  )

  it('skips tab entries without a string page and label, keeping the rest in order', () => {
    const scopes = new ScopeManager()
    const scope = scopes.openPage('country')
    scope.data.set('pageLabel', 'Country')
    scope.data.set('pageHeadOwner', {
      page: 'country',
      label: 'Country',
      lead: '',
    })
    scope.data.set('pageTabs', [
      { page: 'country', label: 'Overview' },
      null,
      'names',
      [],
      {},
      { page: 'names' },
      { label: 'Names' },
      { page: 1, label: 'Names' },
      { page: 'names', label: null },
      { page: 'names', label: 'Names', lead: 'Not a tab field' },
      { page: 'blank', label: '' },
    ])
    expect(pageIdentity(scopes).get()?.pageTabs).toStrictEqual([
      { page: 'country', label: 'Overview' },
      { page: 'names', label: 'Names' },
      { page: 'blank', label: '' },
    ])
  })

  it.each([
    undefined,
    null,
    'Country',
    [],
    {},
    { page: 1, label: 'Country', lead: '' },
    { page: 'country', label: null, lead: '' },
    { page: 'country', label: 'Country' },
    { page: 'country', label: 'Country', lead: 1 },
  ])('omits a missing or malformed owner entirely: %j', (owner) => {
    const scopes = new ScopeManager()
    const scope = scopes.openPage('legacy')
    scope.data.set('pageLabel', 'Legacy')
    scope.data.set('pageHeadOwner', owner)
    expect(pageIdentity(scopes).get()).toEqual({
      label: 'Legacy',
      lead: '',
      breadcrumb: [],
      children: [],
    })
  })

  it.each([undefined, { page: 'country', label: 'Country' }])(
    'keeps the exact legacy shape without a valid owner, even beside tabs: %j',
    (owner) => {
      const scopes = new ScopeManager()
      const scope = scopes.openPage('legacy')
      scope.data.set('pageLabel', 'Legacy')
      scope.data.set('pageHeadOwner', owner)
      scope.data.set('pageTabs', [{ page: 'legacy', label: 'Overview' }])
      const identity = pageIdentity(scopes).get()
      expect(identity).toStrictEqual({
        label: 'Legacy',
        lead: '',
        breadcrumb: [],
        children: [],
      })
      expect(Object.keys(identity ?? {})).toEqual([
        'label',
        'lead',
        'breadcrumb',
        'children',
      ])
    },
  )

  it('reads an absent owner icon as null', () => {
    const scopes = new ScopeManager()
    const scope = scopes.openPage('names')
    scope.data.set('pageLabel', 'Names')
    scope.data.set('pageHeadOwner', {
      page: 'country',
      label: 'Country',
      lead: '',
    })
    expect(pageIdentity(scopes).get()?.pageHeadOwner).toEqual({
      page: 'country',
      label: 'Country',
      lead: '',
      icon: null,
    })
  })

  it('uses only the permitted page name for a viewer, with no session fallback', () => {
    const scopes = new ScopeManager()
    scopes.session.data.set('instanceName', 'Hidden real name')
    scopes.user.data.set('instanceName', 'Another hidden name')
    const scope = scopes.openPage('entity_names')
    scope.data.set('pageLabel', 'Names')
    scope.data.set('pageBreadcrumb', [{ page: 'entity', label: 'Entity' }])
    scope.data.set('pageHeadOwner', {
      page: 'entity',
      label: 'Entity',
      lead: '',
    })
    scope.data.set('instanceName', 'Permitted alias')
    const name = scopes.pageDataSignal('instanceName')
    bindPageInstanceName(
      scopes,
      'entity',
      computedSignal(() => {
        const value = name.get()
        return typeof value === 'string' ? value : undefined
      }),
    )
    const identity = pageIdentity(scopes)
    expect(identity.get()?.breadcrumb[0].label).toBe('Permitted alias')
    expect(identity.get()?.pageHeadOwner?.label).toBe('Permitted alias')
    scope.data.set('instanceName', undefined)
    expect(identity.get()?.breadcrumb[0].label).toBe('Entity')
    expect(identity.get()?.pageHeadOwner?.label).toBe('Entity')
    scopes.dropPage()
    expect(identity.get()).toBeUndefined()
  })

  it('names only the bound entity key, including an intermediate repeated caption', () => {
    const scopes = new ScopeManager()
    const scope = scopes.openPage('child_names')
    scope.data.set('pageLabel', 'Names')
    scope.data.set('pageBreadcrumb', [
      { page: 'root', label: 'Root' },
      { page: 'parent', label: 'Entity' },
      { page: 'child', label: 'Entity' },
    ])
    scope.data.set('pageHeadOwner', {
      page: 'child',
      label: 'Entity',
      lead: '',
    })
    const identity = pageIdentity(scopes)
    expect(identity.get()?.breadcrumb.map((crumb) => crumb.label)).toEqual([
      'Root',
      'Entity',
      'Entity',
    ])
    const parent = createSignal<string | undefined>('Parent instance')
    bindPageInstanceName(scopes, 'parent', parent)
    expect(identity.get()?.breadcrumb).toEqual([
      { page: 'root', label: 'Root' },
      { page: 'parent', label: 'Parent instance' },
      { page: 'child', label: 'Entity' },
    ])
    expect(identity.get()?.pageHeadOwner?.label).toBe('Entity')
    const child = createSignal<string | undefined>('Child instance')
    bindPageInstanceName(scopes, 'child', child)
    child.set('Renamed')
    expect(identity.get()?.breadcrumb[2].label).toBe('Renamed')
    expect(identity.get()?.pageHeadOwner?.label).toBe('Renamed')
    parent.set('')
    child.set(undefined)
    expect(identity.get()?.breadcrumb.map((crumb) => crumb.label)).toEqual([
      'Root',
      '',
      'Entity',
    ])
    expect(identity.get()?.pageHeadOwner?.label).toBe('Entity')
    bindPageInstanceName(scopes, 'absent', createSignal('No synthetic crumb'))
    expect(identity.get()?.breadcrumb).toHaveLength(3)
  })

  it('reads the new scope after reset and drops the old name on an error', () => {
    const scopes = new ScopeManager()
    const identity = pageIdentity(scopes)
    const name = scopes.pageDataSignal('name')
    bindPageInstanceName(
      scopes,
      'country',
      computedSignal(() => {
        const value = name.get()
        return typeof value === 'string' ? value : undefined
      }),
    )
    const answer = (name: string) => {
      const scope = scopes.openPage('names')
      scope.data.set('pageLabel', 'Names')
      scope.data.set('name', name)
      scope.data.set('pageHeadOwner', {
        page: 'country',
        label: 'Country',
        lead: '',
      })
      scope.data.set('pageBreadcrumb', [{ page: 'country', label: 'Country' }])
      return scope
    }
    const first = answer('First')
    expect(identity.get()?.pageHeadOwner?.label).toBe('First')
    scopes.dropPage()
    expect(identity.get()).toBeUndefined()
    answer('Second')
    expect(identity.get()?.breadcrumb[0].label).toBe('Second')
    first.data.set('name', 'Old answer')
    expect(identity.get()?.pageHeadOwner?.label).toBe('Second')
    scopes.openPage('names')
    expect(identity.get()).toBeUndefined()
    scopes.openPage('unrelated').data.set('pageLabel', 'Other page')
    expect(identity.get()).toEqual({
      label: 'Other page',
      lead: '',
      breadcrumb: [],
      children: [],
    })
  })
})

describe('dashboardSections', () => {
  it('reads nothing on a page that is not the dashboard', () => {
    const scopes = new ScopeManager()
    scopes.openPage('hilos_logs').data.set('pageLabel', 'Logs')

    expect(dashboardSections(scopes).get()).toBeUndefined()
  })

  it('reads the groups and their cards in the order they arrived', () => {
    const scopes = new ScopeManager()
    const scope = scopes.openPage('hilos')
    const sections = dashboardSections(scopes)

    scope.data.set('dashboardSections', [
      {
        title: 'Access & identity',
        description: 'Users and the roles that grant them access.',
        items: [
          {
            page: 'hilos_users',
            label: 'Users',
            lead: 'Who is who.',
            icon: 'bi-people',
          },
        ],
      },
      {
        title: 'Chat administration',
        description: 'What this product adds to the panel.',
        items: [
          {
            page: 'admin_users',
            label: 'Users',
            lead: 'Chat users.',
            icon: 'bi-people',
          },
        ],
      },
    ])

    expect(sections.get()?.map((section) => section.title)).toEqual([
      'Access & identity',
      'Chat administration',
    ])
    expect(sections.get()?.[1].items[0].page).toBe('admin_users')
    expect(sections.get()?.map((section) => section.items[0].icon)).toEqual([
      null,
      null,
    ])
  })

  it('updates translated child cards, dashboard sections and page translations in place on a repeat answer', () => {
    const scopes = new ScopeManager()
    const scope = scopes.openPage(HilosPages.DASHBOARD)
    const identity = pageIdentity(scopes)
    const sections = dashboardSections(scopes)
    const texts = pageTranslations(scopes)
    const hint = computedSignal(() => texts.string('dashboard_hint'))
    const seenSectionTitles: Array<readonly string[] | undefined> = []
    const seenHints: Array<string | undefined> = []
    const stopSections = subscribeSignal(sections, (value) => {
      seenSectionTitles.push(value?.map((section) => section.title))
    })
    const stopHint = subscribeSignal(hint, (value) => {
      seenHints.push(value)
    })

    try {
      ingest(scope, {
        data: {
          pageLabel: 'Hilos',
          pageLead: 'Administration overview.',
          pageBreadcrumb: [{ page: HilosPages.DASHBOARD, label: 'Hilos' }],
          pageChildren: [
            {
              page: HilosPages.USERS,
              label: 'Users',
              lead: 'Who is who.',
              icon: 'bi-people',
            },
            {
              page: HilosPages.LOGS,
              label: 'Logs',
              lead: 'Rotation stats and workers.',
              icon: 'bi-journal-text',
            },
          ],
          dashboardSections: [
            {
              title: 'Access & identity',
              description: 'Users and the roles that grant them access.',
              items: [
                {
                  page: HilosPages.USERS,
                  label: 'Users',
                  lead: 'Who is who.',
                  icon: 'bi-people',
                },
                {
                  page: HilosPages.ROLES,
                  label: 'Roles',
                  lead: 'Access groups.',
                  icon: 'bi-person-badge',
                },
              ],
            },
            {
              title: 'Chat administration',
              description: 'What this product adds to the panel.',
              items: [
                {
                  page: 'admin_users',
                  label: 'Users',
                  lead: 'Chat users.',
                  icon: 'bi-people',
                },
              ],
            },
          ],
          pageTranslations: {
            strings: [
              {
                key: 'dashboard_hint',
                tag: 'en',
                params: [],
                number: null,
                text: 'Pick a section',
              },
            ],
            nouns: [
              {
                key: 'section',
                tag: 'en',
                title: 'Sections',
                forms: { one: 'section', other: 'sections' },
              },
            ],
          },
        },
      })

      expect(identity.get()).toStrictEqual({
        label: 'Hilos',
        lead: 'Administration overview.',
        breadcrumb: [{ page: HilosPages.DASHBOARD, label: 'Hilos' }],
        children: [
          {
            page: HilosPages.USERS,
            label: 'Users',
            lead: 'Who is who.',
            icon: null,
          },
          {
            page: HilosPages.LOGS,
            label: 'Logs',
            lead: 'Rotation stats and workers.',
            icon: null,
          },
        ],
      })
      expect(sections.get()).toStrictEqual([
        {
          title: 'Access & identity',
          description: 'Users and the roles that grant them access.',
          items: [
            {
              page: HilosPages.USERS,
              label: 'Users',
              lead: 'Who is who.',
              icon: null,
            },
            {
              page: HilosPages.ROLES,
              label: 'Roles',
              lead: 'Access groups.',
              icon: null,
            },
          ],
        },
        {
          title: 'Chat administration',
          description: 'What this product adds to the panel.',
          items: [
            {
              page: 'admin_users',
              label: 'Users',
              lead: 'Chat users.',
              icon: null,
            },
          ],
        },
      ])
      expect(texts.string('dashboard_hint')).toBe('Pick a section')
      expect(texts.nounHeading('section')).toBe('Sections')
      expect(texts.nounForCount('section', 2)).toBe('sections')

      ingest(scope, {
        data: {
          pageLabel: 'Панель управления',
          pageLead: 'Обзор администрирования.',
          pageBreadcrumb: [{ page: HilosPages.DASHBOARD, label: 'Панель' }],
          pageChildren: [
            {
              page: HilosPages.USERS,
              label: 'Пользователи',
              lead: 'Учётные записи и доступ.',
              icon: 'bi-people',
            },
            {
              page: HilosPages.LOGS,
              label: 'Журналы',
              lead: 'Ротация и рабочие процессы.',
              icon: 'bi-journal-text',
            },
          ],
          dashboardSections: [
            {
              title: 'Доступ и учётные записи',
              description: 'Пользователи и роли, дающие доступ.',
              items: [
                {
                  page: HilosPages.USERS,
                  label: 'Пользователи',
                  lead: 'Учётные записи и доступ.',
                  icon: 'bi-people',
                },
                {
                  page: HilosPages.ROLES,
                  label: 'Роли',
                  lead: 'Группы прав.',
                  icon: 'bi-person-badge',
                },
              ],
            },
            {
              title: 'Администрирование чата',
              description: 'Разделы этого продукта в панели.',
              items: [
                {
                  page: 'admin_users',
                  label: 'Пользователи',
                  lead: 'Пользователи чата.',
                  icon: 'bi-people',
                },
              ],
            },
          ],
          pageTranslations: {
            strings: [
              {
                key: 'dashboard_hint',
                tag: 'ru',
                params: [],
                number: null,
                text: 'Выберите раздел',
              },
            ],
            nouns: [
              {
                key: 'section',
                tag: 'ru',
                title: 'Разделы',
                forms: {
                  one: 'раздел',
                  few: 'раздела',
                  many: 'разделов',
                },
              },
            ],
          },
        },
      })

      expect(scopes.page()).toBe(scope)
      expect(identity.get()).toStrictEqual({
        label: 'Панель управления',
        lead: 'Обзор администрирования.',
        breadcrumb: [{ page: HilosPages.DASHBOARD, label: 'Панель' }],
        children: [
          {
            page: HilosPages.USERS,
            label: 'Пользователи',
            lead: 'Учётные записи и доступ.',
            icon: null,
          },
          {
            page: HilosPages.LOGS,
            label: 'Журналы',
            lead: 'Ротация и рабочие процессы.',
            icon: null,
          },
        ],
      })
      expect(sections.get()).toStrictEqual([
        {
          title: 'Доступ и учётные записи',
          description: 'Пользователи и роли, дающие доступ.',
          items: [
            {
              page: HilosPages.USERS,
              label: 'Пользователи',
              lead: 'Учётные записи и доступ.',
              icon: null,
            },
            {
              page: HilosPages.ROLES,
              label: 'Роли',
              lead: 'Группы прав.',
              icon: null,
            },
          ],
        },
        {
          title: 'Администрирование чата',
          description: 'Разделы этого продукта в панели.',
          items: [
            {
              page: 'admin_users',
              label: 'Пользователи',
              lead: 'Пользователи чата.',
              icon: null,
            },
          ],
        },
      ])
      expect(texts.string('dashboard_hint')).toBe('Выберите раздел')
      expect(texts.nounHeading('section')).toBe('Разделы')
      expect(texts.nounSingle('section')).toBe('раздел')
      expect(texts.nounForCount('section', 2)).toBe('раздела')
      expect(seenSectionTitles).toEqual([
        ['Access & identity', 'Chat administration'],
        ['Доступ и учётные записи', 'Администрирование чата'],
      ])
      expect(seenHints).toEqual(['Pick a section', 'Выберите раздел'])
    } finally {
      stopHint()
      stopSections()
    }
  })
})
