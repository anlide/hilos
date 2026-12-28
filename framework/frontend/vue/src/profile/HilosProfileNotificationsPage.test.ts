import {
  HILOS_PROFILE_IDENTITIES_LIST,
  HilosPages,
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_PAGE_RESPONSE,
  bindPageScope,
  bindPageTurn,
  bindSessionScope,
  createHilosConnection,
  createSignal,
  ScopeManager,
  hilosNotificationPreferences,
  type HilosRouter,
} from '@hilos/core/base'
import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, onTestFinished } from 'vitest'
import { markRaw } from 'vue'
import { Socket } from '../../../core/test/status/fixtures.js'
import { hilosRouterKey } from '../hilosRouterKey.js'
import { profileSectionFixture } from '../../../core/test/profile/profileSectionFixture.js'
import HilosProfileNotificationsPage from './HilosProfileNotificationsPage.vue'

function openNotifications(
  mandatoryNote: boolean,
  includeAddressSection = false,
) {
  const socket = new Socket()
  const { connection, actions, actionErrors } = createHilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
  })
  const userId = 1
  const scopes = new ScopeManager()
  bindSessionScope(connection, scopes)
  const pages = bindPageScope(connection, scopes)
  const stopTurns = bindPageTurn(
    { onLeave: () => () => {} } as unknown as HilosRouter,
    scopes,
    connection,
  )
  const stopSession = connection.on('projectSignal', (signal) => {
    if (signal.type === SIGNAL_HANDSHAKE_RESPONSE) pages.releaseOnSession()
  })
  onTestFinished(() => {
    stopSession()
    stopTurns()
    actionErrors.dispose()
    pages.unsubscribe()
    connection.close()
  })
  connection.connect()
  pages.subscribe(HilosPages.PROFILE_NOTIFICATIONS)
  socket.emit('open')
  socket.push(SIGNAL_HANDSHAKE_RESPONSE, {
    data: { accessLossReason: null, accountStanding: null },
    entities: { currentUser: { id: userId, name: 'Ann Lee' } },
  })
  socket.push(SIGNAL_TYPE_PAGE_RESPONSE, {
    page: HilosPages.PROFILE_NOTIFICATIONS,
    payload: {
      data: {
        notificationPreferences: {
          userId,
          channels: [
            {
              channel: 'email',
              label: 'Email',
              allowed: true,
              hasAddress: false,
            },
          ],
          mandatoryNote,
        },
        addressSection: includeAddressSection
          ? {
              page: HilosPages.PROFILE_SIGN_IN,
              label: 'Ways to sign in',
              lead: '',
            }
          : null,
      },
      lists: {
        [HILOS_PROFILE_IDENTITIES_LIST]: {
          items: [{ itemKey: userId, slots: {} }],
        },
      },
    },
  })
  // Keep the scope identity shared by the wire binding and the mounted view.
  return markRaw({ connection, scopes, actions })
}

describe('profile notifications page', () => {
  it('renders channels from the subscription and releases them on unmount', async () => {
    const context = openNotifications(true)
    const wrapper = mount(HilosProfileNotificationsPage, {
      props: { context },
      global: {
        provide: {
          [hilosRouterKey as symbol]: {
            ...profileSectionFixture(
              context.scopes,
              HilosPages.PROFILE_NOTIFICATIONS,
            ),
            resolvePath: () => undefined,
          },
        },
      },
    })
    await flushPromises()
    expect(wrapper.get('h2').text()).toBe('Delivery channels')
    expect(
      wrapper
        .get('[data-id="hilos-notification-preference-toggle-email"]')
        .attributes('disabled'),
    ).toBeDefined()
    expect(wrapper.text()).toContain('Security messages are always delivered.')
    wrapper.unmount()
    expect(hilosNotificationPreferences.channels.get()).toEqual([])
  })

  it('links the no-address hint to the section the answer names, through the router', async () => {
    const context = openNotifications(false, true)
    const router = {
      ...profileSectionFixture(
        context.scopes,
        HilosPages.PROFILE_NOTIFICATIONS,
      ),
      currentPath: createSignal('/profile/notifications'),
      resolvePath: (key: string) =>
        key === HilosPages.PROFILE_SIGN_IN ? '/profile/sign-in' : undefined,
      navigate: () => {},
    } as unknown as HilosRouter
    const linked = mount(HilosProfileNotificationsPage, {
      props: { context },
      global: {
        provide: { [hilosRouterKey as symbol]: router },
      },
    })
    await flushPromises()
    expect(
      linked
        .get('[data-id="hilos-notification-preference-address-email"]')
        .attributes('href'),
    ).toBe('/profile/sign-in')
    linked.unmount()

    const plain = mount(HilosProfileNotificationsPage, {
      props: { context },
      global: {
        provide: {
          [hilosRouterKey as symbol]: {
            ...router,
            resolvePath: () => undefined,
          },
        },
      },
    })
    await flushPromises()
    expect(
      plain
        .find('[data-id="hilos-notification-preference-address-email"]')
        .exists(),
    ).toBe(false)
    expect(
      plain.get('[data-id="hilos-notification-preference-hint-email"]').text(),
    ).toBe('Add an address in your profile to enable this channel.')
    plain.unmount()
  })
})
