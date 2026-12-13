import { expect, it } from 'vitest'

import {
  createHilosAppearanceTable,
  HilosAppearanceSettingKey,
} from '../../../src/admin/appearance/hilosAppearance.js'
import { ActionLifecycle } from '../../../src/connection/actionLifecycle.js'
import { HilosConnection } from '../../../src/connection/HilosConnection.js'
import { pageIdentity } from '../../../src/routing/hilosPageIdentity.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../../src/subscription/bindPageScope.js'
import { Socket } from '../../status/fixtures.js'
import { readWireContract } from '../../wireContract/wireContract.js'

it('reads the Appearance page identity and both theme settings', async () => {
  await readWireContract('page/hilos_appearance.json').prove({
    subscribed: (sample) => {
      const socket = new Socket()
      const connection = new HilosConnection({
        url: 'ws://test/ws',
        webSocketFactory: () => socket,
        projectSchemas: PAGE_SIGNAL_SCHEMAS,
      })
      const scopes = new ScopeManager()
      const pages = bindPageScope(connection, scopes)
      const table = createHilosAppearanceTable({
        connection,
        scopes,
        actions: new ActionLifecycle(connection),
      })

      try {
        connection.connect()
        socket.emit('open')
        pages.releaseOnSession()
        pages.subscribe(HilosPages.APPEARANCE)
        socket.emit('message', { data: sample.text })
        table.start()

        expect(pageIdentity(scopes).get()).toMatchObject({
          label: 'Appearance',
          breadcrumb: [
            { page: HilosPages.DASHBOARD, label: 'Hilos' },
            { page: HilosPages.APPEARANCE, label: 'Appearance' },
          ],
        })
        expect(table.controller.rows.get().map(({ row }) => row)).toEqual([
          {
            rowKey: HilosAppearanceSettingKey.switchingEnabled,
            value: false,
            defaultValue: true,
          },
          {
            rowKey: HilosAppearanceSettingKey.defaultTheme,
            value: 'dark',
            defaultValue: 'system',
          },
        ])
      } finally {
        table.dispose()
        pages.unsubscribe()
        connection.close()
      }
    },
  })
})
