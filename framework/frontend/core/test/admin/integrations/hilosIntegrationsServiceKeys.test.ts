import { describe, expect, it } from 'vitest'
import {
  HILOS_INTEGRATIONS_SERVICE_KEYS_COPY,
  createHilosIntegrationsServiceKeysTable,
  integrationsServiceKeysDataSchema,
  serviceKeyRowSchema,
} from '../../../src/admin/integrations/index.js'
import { HilosConnection } from '../../../src/connection/HilosConnection.js'
import { SIGNAL_TYPE_PAGE_RESPONSE } from '../../../src/protocol/constants.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../../src/subscription/bindPageScope.js'
import { Socket } from '../../status/fixtures.js'

const mailKey = {
  code: 'SMTP_PASSWORD',
  label: 'SMTP password',
  service: 'Email',
  sectionPage: null,
  sectionParams: {},
  sectionLabel: null,
  section: 'none',
  source: 'env',
}
const providerKey = {
  code: 'GOOGLE_CLIENT_SECRET',
  label: 'Google client secret',
  service: 'Google sign-in',
  sectionPage: HilosPages.SECURITY_OAUTH_PROVIDER,
  sectionParams: { providerId: 'google' },
  sectionLabel: 'Google',
  section: HilosPages.SECURITY,
  source: 'here',
}
const sectionData = {
  sections: [
    { value: HilosPages.SECURITY, label: 'Security' },
    { value: 'none', label: 'Outside sections' },
  ],
}

describe('Integrations Service keys wire data', () => {
  it('accepts empty route parameters and a provider route with parameters', () => {
    expect(serviceKeyRowSchema.parse(mailKey)).toEqual(mailKey)
    expect(serviceKeyRowSchema.parse(providerKey)).toEqual(providerKey)
    expect(integrationsServiceKeysDataSchema.parse(sectionData)).toEqual(
      sectionData,
    )
  })

  it.each([
    ['an extra display field', { ...mailKey, serviceLabel: 'Mail' }],
    ['an unknown source', { ...providerKey, source: 'configured' }],
    ['route parameters sent as a list', { ...mailKey, sectionParams: [] }],
  ])('rejects a row with %s', (_description, row) => {
    expect(serviceKeyRowSchema.safeParse(row).success).toBe(false)
  })
})

describe('Integrations Service keys table', () => {
  it('reads the Section options in server order and offers the three Source options', () => {
    const scopes = new ScopeManager()
    const page = scopes.openPage(HilosPages.INTEGRATIONS_SECRETS)
    const table = createHilosIntegrationsServiceKeysTable({
      scopes,
      connection: new HilosConnection({ url: 'ws://test/ws' }),
    })
    const { frame } = table.controller
    const options = (key: string) => {
      const filter = frame.filters
        .get()
        .find(
          ({ filter }) => filter.kind === 'select' && filter.key === key,
        )?.filter
      return filter?.kind === 'select' ? filter.options() : undefined
    }

    try {
      expect(options('section')).toEqual([])
      page.data.set('integrationsServiceKeys', sectionData)
      expect(options('section')).toEqual(sectionData.sections)
      page.data.set('integrationsServiceKeys', {
        sections: [{ value: 'none' }],
      })
      expect(options('section')).toEqual([])
      expect(options('source')).toEqual([
        { value: 'here', label: 'Set here' },
        { value: 'env', label: 'From env' },
        { value: 'none', label: 'Not set' },
      ])
      expect(
        frame.columns.get().map(({ key, label }) => ({ key, label })),
      ).toEqual([
        { key: 'label', label: 'Key' },
        { key: 'service', label: 'Used for' },
        { key: 'source', label: 'Value' },
      ])
      expect(
        frame.columns
          .get()
          .filter(({ sortable }) => sortable)
          .map(({ key }) => key),
      ).toEqual(['label'])
      expect(frame.searchPlaceholder.get()).toBe('Key or service…')
    } finally {
      table.dispose()
    }
  })

  it('replays the opening window in catalog order and drops it on navigation', () => {
    const socket = new Socket()
    const connection = new HilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket,
      projectSchemas: PAGE_SIGNAL_SCHEMAS,
    })
    const scopes = new ScopeManager()
    const pages = bindPageScope(connection, scopes)
    const page = HilosPages.INTEGRATIONS_SECRETS
    const table = createHilosIntegrationsServiceKeysTable({
      connection,
      scopes,
    })

    try {
      connection.connect()
      socket.emit('open')
      pages.releaseOnSession()
      pages.subscribe(page)
      socket.push(SIGNAL_TYPE_PAGE_RESPONSE, {
        page,
        payload: {
          data: { integrationsServiceKeys: sectionData },
          windows: {
            hilosIntegrationsServiceKeys: {
              filter: {},
              sort: [],
              rows: [mailKey, providerKey].map((key) => ({
                rowKey: key.code,
                slots: { key },
              })),
              totalCount: 2,
              totalExact: true,
              firstAnchor: null,
              lastAnchor: null,
              limit: 25,
            },
          },
        },
      })
      table.start()
      table.start()
      expect(table.controller.rows.get().map(({ row }) => row)).toEqual([
        mailKey,
        providerKey,
      ])
      expect(connection.tableWindowDescriptors()).toHaveProperty(
        'hilosIntegrationsServiceKeys',
      )

      pages.subscribe(HilosPages.INTEGRATIONS)
      expect(table.controller.rows.get()).toEqual([])
      expect(connection.tableWindowDescriptors()).toEqual({})
    } finally {
      table.dispose()
      pages.unsubscribe()
      connection.close()
    }
  })

  it('provides the labels used to display the key status and filters', () => {
    expect(HILOS_INTEGRATIONS_SERVICE_KEYS_COPY).toEqual({
      key: 'Key',
      usedFor: 'Used for',
      value: 'Value',
      search: 'Key or service…',
      source: 'Source',
      section: 'Section',
      set: 'Set',
      notSet: 'Not set',
      sources: { here: 'Set here', env: 'From env', none: 'Not set' },
    })
  })
})
