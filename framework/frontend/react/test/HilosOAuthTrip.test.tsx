// The React peer of vue/src/auth/HilosOAuthWaitModal.test.ts (HIL-633): the
// shell-mounted waiting modal over a real trip.
import {
  cancelOAuthTrip,
  createHilosAuthContext,
  createOAuthLogin,
  createSignal,
  ScopeManager,
  type ActionHandle,
  type ActionLifecycle,
  type AuthMethodEntry,
  type HilosConnection,
  type HilosOAuthLogin,
} from '@hilos/core/base'
import { act, cleanup, fireEvent, render } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { HilosOAuthWaitModal } from '../src/auth/HilosOAuthWaitModal.js'

/**
 * A scope manager holding the enabled sign-in methods, the way a handshake puts
 * them in the session scope (HIL-427): the surface reads its set there.
 *
 * @param entries The enabled methods, in button order.
 */
function scopesWith(entries: readonly AuthMethodEntry[]): ScopeManager {
  const scopes = new ScopeManager()
  scopes.session.data.set('authMethods', entries)

  return scopes
}

/** The provider every trip here is for. */
const GITHUB = 'oauth:github'

/**
 * Find a rendered element by its `data-id`. The dialog teleports to the document
 * body, so queries are scoped to the document rather than to a render container.
 *
 * @param id The `data-id` to look for.
 * @returns The element, or null when it is not on screen.
 */
function byId(id: string): HTMLElement | null {
  return document.querySelector<HTMLElement>(`[data-id="${id}"]`)
}

/** One test's world: the bound client and its window double. */
interface TripWorld {
  oauth: HilosOAuthLogin
  window: { closed: boolean }
  unbind(): void
}

/**
 * Stand up a client whose starts are accepted and whose provider window is a
 * double that records being closed rather than navigating anywhere.
 *
 * @returns The world the tests run trips in.
 */
function tripWorld(): TripWorld {
  const opened = {
    closed: false,
    close: (): void => {
      opened.closed = true
    },
    location: { replace: (): void => undefined },
  }

  const connection = {
    on: () => () => undefined,
  } as unknown as HilosConnection

  const actions = {
    dispatch: () => {
      return {
        requestId: 'req-1',
        loading: createSignal(false),
        done: Promise.resolve({}),
      } as unknown as ActionHandle
    },
  } as unknown as ActionLifecycle

  const context = createHilosAuthContext({
    connection,
    scopes: scopesWith([
      { key: 'password', name: null },
      { key: GITHUB, name: 'GitHub' },
    ]),
    actions,
    channels: [],
  })

  vi.spyOn(window, 'open').mockImplementation(() => opened as unknown as Window)

  const oauth = createOAuthLogin(context)

  return {
    oauth,
    window: opened,
    unbind: oauth.bindOAuthTrip(),
  }
}

let active: TripWorld | null = null

afterEach(() => {
  cleanup()
  cancelOAuthTrip()
  active?.unbind()
  active = null
  vi.restoreAllMocks()
})

describe('HilosOAuthWaitModal', () => {
  it('shows nothing when no trip is running', () => {
    render(<HilosOAuthWaitModal />)

    expect(byId('auth-oauth-wait')).toBeNull()
  })

  it('stays out of the way of a sign-in, which has a screen of its own', async () => {
    const world = tripWorld()
    active = world
    render(<HilosOAuthWaitModal />)

    await act(async () => {
      await world.oauth.startOAuthLogin(GITHUB)
    })

    expect(byId('auth-oauth-wait')).toBeNull()
  })

  it('names the provider and ends the trip on Cancel while a link waits', async () => {
    const world = tripWorld()
    active = world
    render(<HilosOAuthWaitModal />)

    await act(async () => {
      await world.oauth.startOAuthLink(GITHUB)
    })

    expect(byId('auth-oauth-wait')?.textContent).toContain(
      'Confirm in the window that just opened',
    )
    expect(byId('modal')?.textContent).toContain('Waiting for GitHub')

    await act(async () => {
      fireEvent.click(byId('auth-oauth-wait-cancel') as HTMLElement)
    })

    expect(world.window.closed).toBe(true)
    expect(world.oauth.trip.get()).toBeNull()
  })
})
