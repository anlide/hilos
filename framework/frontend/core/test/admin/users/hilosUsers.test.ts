import { formatMoment } from '../../../src/format/moment.js'
import {
  bindTimeZoneState,
  hilosTimeZone,
} from '../../../src/timeZone/timeZoneState.js'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import {
  createHilosAccountMerge,
  createHilosMergeCandidates,
  createHilosImpersonate,
  createHilosUserDetail,
  createHilosUserPhoto,
  createHilosUserCardStepUp,
  createHilosUserLifecycle,
  createHilosUserRename,
  createHilosUsersTable,
  createHilosUserStanding,
  HILOS_USER_ERASURE_SECTION,
  HILOS_USER_STANDING_SECTION,
  SIGNAL_ACCOUNT_STANDING_STATE,
  readHilosAccountErasure,
  readHilosUsersErasureBar,
  HILOS_USERS_ERASURE_PROGRESS_KEY,
  hilosUsersErasureCaption,
  HILOS_USERS_ERASURE_COPY,
  HILOS_USERS_ERASURE_LIMIT,
  type HilosAccountErasure,
  hilosPresenceBadge,
  HILOS_PRESENCE_WIDEST_LABEL,
  HILOS_USER_OVERVIEW_COPY,
  HILOS_USERS_LIST_COPY,
  hilosStandingBadge,
  HILOS_USER_ANALYTICS_ENABLED_KEY,
  hilosUserAnalyticsEnabled,
  hilosUserAnalyticsPath,
  hilosUserFrozenRow,
  hilosUserImpersonationSection,
  HILOS_USER_IMPERSONATION_COPY,
  readHilosUserImpersonationSettings,
  type HilosUserImpersonationSettings,
  HILOS_ACCOUNT_MERGE_PASSWORD_COPY,
  hilosPasswordFateChoices,
  HILOS_USER_CARD_STEP_UP_OPERATIONS,
  hilosUserLifecycleSections,
  hilosUserMergedNotice,
  hilosUserOffersActions,
  HILOS_USER_ERASURE_COPY,
  hilosUserErasingNotice,
  hilosUserErasureSection,
  hilosUserLifecyclePrompt,
  hilosUserLifecyclePromptOffered,
  type HilosUserLifecycleChoice,
  resolveHilosMergeCandidateRow,
  resolveHilosUserRow,
  toHilosPresence,
  type HilosUserCardStepUp,
  type HilosUserCardWindow,
  type HilosUserDetailRow,
  type HilosUserLifecycle,
  type HilosUsersContext,
  type HilosUsersTableOptions,
} from '../../../src/admin/users/hilosUsers.js'
import {
  HILOS_USER_MERGE_SECTION,
  HILOS_USER_MERGE_AVAILABILITY_SECTION,
  HILOS_USERS_MERGE_PROGRESS_KEY,
  readHilosAccountMergeAvailability,
  readHilosAccountMerge,
  type HilosAccountMergeProgress,
  type HilosAccountMergeRefusal,
  HILOS_USERS_MERGE_COPY,
  HILOS_USERS_MERGE_LIMIT,
  hilosUserMergeSection,
  hilosUsersMergeCaption,
  type HilosUsersMergeCaption,
  USER_OPEN_SESSION_COUNT_FIELD,
} from '../../../src/admin/users/index.js'
import { accountStandingStateSchema } from '../../../src/protocol/accountStandingSignals.js'
import { hilosLegalLapsedHref } from '../../../src/admin/legal/hilosLegal.js'
import { type ProjectSignal } from '../../../src/protocol/parseSignal.js'
import { type HilosPathResolver } from '../../../src/routing/hilosAdmin.js'
import { pageIdentity } from '../../../src/routing/hilosPageIdentity.js'
import {
  HILOS_ROUTE_DECLARATIONS,
  HilosPages,
} from '../../../src/routing/hilosPages.js'
import {
  createPageRouter,
  type PageRouteMatch,
} from '../../../src/routing/PageRouter.js'
import { bindAdminAccess } from '../../../src/session/adminAccess.js'
import {
  bindSessionScope,
  type HilosAccountStanding,
} from '../../../src/session/sessionScope.js'
import {
  computedSignal,
  createSignal,
  subscribeSignal,
} from '../../../src/state/signal.js'
import {
  ActionError,
  ActionLifecycle,
  type ActionHandle,
} from '../../../src/connection/actionLifecycle.js'
import {
  HilosConnection,
  type TableViewportDescriptor,
  type WebSocketLike,
} from '../../../src/connection/HilosConnection.js'
import {
  SIGNAL_TYPE_ACTION_SUCCESS,
  SIGNAL_TYPE_HANDSHAKE,
} from '../../../src/protocol/constants.js'
import { entityCollection } from '../../../src/state/EntityCollection.js'
import { HIDDEN_VALUE } from '../../../src/state/hiddenValue.js'
import { USER_ENTITY_TYPE, userFromFields } from '../../../src/state/entity.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import { ingest } from '../../../src/state/normalizer.js'
import { applyServerTime } from '../../../src/session/serverClock.js'
import { type TableRow } from '../../../src/state/TableRowsStore.js'
import { type HilosTableProgress } from '../../../src/table/tableProgress.js'
import {
  readWireContract,
  type WireJsonObject,
} from '../../wireContract/wireContract.js'
import {
  openUsersWirePage,
  proveUsersAction,
  usersWireSocket,
} from './usersWireSocket.js'

/** Build a page scope and the typed user collection the admin module resolves through. */
function userStore(): {
  scopes: ScopeManager
  users: HilosUsersContext['users']
} {
  const scopes = new ScopeManager()
  scopes.openPage('hilos_user')
  const users = entityCollection(scopes, USER_ENTITY_TYPE, userFromFields)

  return { scopes, users }
}

describe('resolveHilosUserRow', () => {
  it('defaults block to false until the user entity is available', () => {
    const { users } = userStore()
    expect(
      resolveHilosUserRow({ rowKey: '7', slots: {} }, users),
    ).toMatchObject({
      id: 7,
      block: false,
    })
    expect(
      resolveHilosUserRow(
        { rowKey: '7', slots: { users: { type: 'user', id: 7 } } },
        users,
      ).block,
    ).toBe(false)
  })

  it.each([false, true])(
    'reads block=%s from the reactive entity while preserving hidden name, merge and presence',
    (block) => {
      const { scopes, users } = userStore()
      const ref = { type: 'user', id: 7 }
      scopes.page()!.entities.upsert(ref, {
        id: 7,
        name: HIDDEN_VALUE,
        block,
        admin: !block,
      })
      const row: TableRow = {
        rowKey: '7',
        slots: {
          users: ref,
          connections: {
            presence: 'online',
            onlineSessionCount: 2,
            openSessionCount: 1,
          },
          merge: { merged: true },
        },
      }
      const resolved = computedSignal(() => resolveHilosUserRow(row, users))

      expect(resolved.get()).toEqual({
        id: 7,
        name: HIDDEN_VALUE,
        block,
        lastActivity: null,
        presence: 'online',
        onlineSessionCount: 2,
        openSessionCount: 1,
        merged: true,
        mergeAvailability: null,
      })
      scopes.page()!.entities.upsert(ref, { block: !block })
      expect(resolved.get()).toMatchObject({
        block: !block,
        name: HIDDEN_VALUE,
        merged: true,
        presence: 'online',
      })
    },
  )

  it('exports the open-session key from the owning users section', () => {
    expect(USER_OPEN_SESSION_COUNT_FIELD).toBe('openSessionCount')
  })

  it.each([0, 1, 3])(
    'keeps the explicit open-session count %s independent of the connection count',
    (openSessionCount) => {
      const { users } = userStore()
      const row: TableRow = {
        rowKey: '7',
        slots: {
          connections: {
            presence: 'online',
            onlineSessionCount: 4,
            openSessionCount,
          },
        },
      }

      expect(resolveHilosUserRow(row, users)).toMatchObject({
        onlineSessionCount: 4,
        openSessionCount,
      })
    },
  )

  it.each([
    undefined,
    null,
    {},
    { onlineSessionCount: 2 },
    { onlineSessionCount: 2, openSessionCount: null },
    { onlineSessionCount: 2, openSessionCount: '2' },
    { onlineSessionCount: 2, openSessionCount: 1.5 },
    { onlineSessionCount: 2, openSessionCount: NaN },
    { onlineSessionCount: 2, openSessionCount: Infinity },
  ])('keeps an unknown open-session count null for %j', (connections) => {
    const { users } = userStore()
    const row: TableRow = { rowKey: '7', slots: { connections } }

    expect(resolveHilosUserRow(row, users).openSessionCount).toBeNull()
  })

  it.each([
    [0, '0 open now'],
    [1, '1 open now'],
    [3, '3 open now'],
  ] as const)('says %s open now in the Overview copy', (count, expected) => {
    expect(HILOS_USER_OVERVIEW_COPY.openNow(count)).toBe(expected)
  })
})

describe('activity display projections', () => {
  it.each([
    null,
    undefined,
    '2026-09-24 10:00',
    NaN,
    Infinity,
    8640000000000001,
  ])(
    'returns null display text for an absent or invalid activity %j',
    (lastActivity) => {
      const { scopes, users } = userStore()
      const ref = { type: 'user', id: 7 }
      scopes.page()!.entities.upsert(ref, { id: 7, lastActivity })
      const row: TableRow = { rowKey: '7', slots: { users: ref } }
      scopes.page()!.tables.upsert('userDetail', 7, row.slots)
      expect(resolveHilosUserRow(row, users).lastActivity).toBeNull()
      expect(resolveHilosMergeCandidateRow(row, users).lastActivity).toBeNull()
      expect(
        createHilosUserDetail({ scopes, users } as HilosUsersContext).get()
          ?.lastActivity,
      ).toBeNull()
    },
  )

  it('reformats mounted rows, detail and candidates on own-zone changes and Automatic without changing table state', () => {
    const { scopes, users } = userStore()
    const browserZone = new Intl.DateTimeFormat().resolvedOptions()
    const browserZoneSpy = vi
      .spyOn(Intl.DateTimeFormat.prototype, 'resolvedOptions')
      .mockReturnValue({ ...browserZone, timeZone: 'Asia/Tokyo' })
    const listeners = new Set<(signal: ProjectSignal) => void>()
    const send = vi.fn(() => true)
    const connection = {
      projectTimeZone: 'UTC',
      on(event: string, listener: (signal: ProjectSignal) => void) {
        if (event === 'projectSignal') listeners.add(listener)
        return () => {
          listeners.delete(listener)
        }
      },
      sendTableViewport: send,
      sendTableRendered: () => true,
    } as unknown as HilosConnection
    const release = bindTimeZoneState(connection)
    const choose = (timeZone: string | null): void => {
      for (const listener of listeners) {
        listener({
          type: 'handshake_response',
          data: { entities: { currentUser: { id: 99, timeZone } } },
        } as ProjectSignal)
      }
    }
    const context = { scopes, users, connection } as HilosUsersContext
    const list = createHilosUsersTable(context)
    const candidates = createHilosMergeCandidates(context)
    const rows: TableRow[] = [7, 8].map((id) => {
      const ref = { type: 'user', id }
      scopes.page()!.entities.upsert(ref, {
        id,
        name: `Person ${id}`,
        lastActivity: id === 7 ? 0 : 1790244000000,
        timeZone: id === 7 ? 'Pacific/Honolulu' : null,
      })
      return { rowKey: String(id), slots: { users: ref } }
    })
    scopes.page()!.tables.upsert('userDetail', 7, rows[0].slots)
    const detail = createHilosUserDetail(context)
    list.controller.ingestWindow(rows, 2, true, null, null, 10)
    candidates.controller.ingestWindow(rows, 2, true, null, null, 10)
    const descriptor = list.controller.descriptor()
    const person = users.signal({ type: 'user', id: 7 })
    const raw = person.get()
    choose('Europe/Kyiv')
    const kyivActivity = formatMoment(0)
    try {
      expect(detail.get()?.timeZone).toBe('Pacific/Honolulu')
      expect(detail.get()?.lastActivity).toBe(kyivActivity)
      expect(list.controller.rows.get()[0].row?.lastActivity).toBe(kyivActivity)
      expect(candidates.controller.rows.get()[0].row?.lastActivity).toBe(
        kyivActivity,
      )

      scopes
        .page()!
        .entities.upsert({ type: 'user', id: 7 }, { timeZone: 'Asia/Tokyo' })
      expect(detail.get()?.timeZone).toBe('Asia/Tokyo')
      expect(detail.get()?.lastActivity).toBe(kyivActivity)

      choose(null)
      const automaticActivity = formatMoment(0)
      expect(automaticActivity).toBe('01.01.1970 09:00:00')
      expect(automaticActivity).not.toBe(kyivActivity)
      expect(detail.get()?.lastActivity).toBe(automaticActivity)
      expect(list.controller.rows.get()[0].row?.lastActivity).toBe(
        automaticActivity,
      )
      expect(candidates.controller.rows.get()[0].row?.lastActivity).toBe(
        automaticActivity,
      )
      expect(list.controller.rows.get().map((row) => row.rowKey)).toEqual([
        '7',
        '8',
      ])
      expect(candidates.controller.rows.get().map((row) => row.rowKey)).toEqual(
        ['7', '8'],
      )
      expect(list.controller.pendingCount.get()).toBe(0)
      expect(list.controller.descriptor()).toEqual(descriptor)
      expect(person.get()?.lastActivity).toBe(0)
      expect(raw?.lastActivity).toBe(0)
      expect(send).not.toHaveBeenCalled()
    } finally {
      list.dispose()
      candidates.dispose()
      choose('UTC')
      release()
      browserZoneSpy.mockRestore()
    }
  })
})

describe('resolveHilosMergeCandidateRow', () => {
  it('preserves hidden protection instead of treating it as an unprotected account', () => {
    const { scopes, users } = userStore()
    const row: TableRow = {
      rowKey: '7',
      slots: { merge: { hasSecondFactor: { _hidden: true } } },
    }
    expect(resolveHilosMergeCandidateRow(row, users).hasSecondFactor).toBe(
      HIDDEN_VALUE,
    )
    scopes.page()?.tables.upsert('userDetail', 7, {
      secondFactors: { hasSecondFactor: { _hidden: true } },
    })
    const detail = createHilosUserDetail({ scopes, users } as HilosUsersContext)
    expect(detail.get()?.hasSecondFactor).toBe(HIDDEN_VALUE)
    scopes.page()?.tables.upsert('userDetail', 7, {
      secondFactors: { hasSecondFactor: true },
    })
    expect(detail.get()?.hasSecondFactor).toBe(true)
  })

  it('folds the user entity and safe identity slot into a candidate', () => {
    const { scopes, users } = userStore()
    scopes
      .page()
      ?.entities.upsert(
        { type: 'user', id: 7 },
        { id: 7, name: 'Loser', lastActivity: 1790244000000 },
      )
    const row: TableRow = {
      rowKey: '7',
      slots: {
        users: { type: 'user', id: 7 },
        merge: {
          identities: [
            {
              type: 'email',
              identifier: 'loser@example.test',
              provider: null,
              verified: true,
            },
          ],
          hasPassword: true,
          hasSecondFactor: false,
          unverifiedPasswordAddress: 'loser@example.test',
        },
      },
    }

    expect(resolveHilosMergeCandidateRow(row, users)).toEqual({
      id: 7,
      name: 'Loser',
      lastActivity: '24.09.2026 10:00:00',
      identities: [
        {
          type: 'email',
          identifier: 'loser@example.test',
          provider: null,
          verified: true,
        },
      ],
      hasPassword: true,
      hasSecondFactor: false,
      unverifiedPasswordAddress: 'loser@example.test',
      mergeAvailability: null,
    })
  })

  it('reads unverified password address as string and defaults missing or hidden to null', () => {
    const { scopes, users } = userStore()
    scopes
      .page()
      ?.entities.upsert(
        { type: 'user', id: 7 },
        { id: 7, name: 'Loser', lastActivity: null },
      )
    const rowMissing: TableRow = {
      rowKey: '7',
      slots: {
        users: { type: 'user', id: 7 },
        merge: {
          identities: [],
          hasPassword: true,
          hasSecondFactor: false,
        },
      },
    }
    expect(
      resolveHilosMergeCandidateRow(rowMissing, users)
        .unverifiedPasswordAddress,
    ).toBeNull()

    const rowHidden: TableRow = {
      rowKey: '7',
      slots: {
        users: { type: 'user', id: 7 },
        merge: {
          identities: [],
          hasPassword: true,
          hasSecondFactor: false,
          unverifiedPasswordAddress: { _hidden: true },
        },
      },
    }
    expect(
      resolveHilosMergeCandidateRow(rowHidden, users).unverifiedPasswordAddress,
    ).toBeNull()
  })

  it('reads a hidden candidate name and hidden candidate identities', () => {
    const { scopes, users } = userStore()
    scopes
      .page()
      ?.entities.upsert(
        { type: 'user', id: 7 },
        { id: 7, name: { _hidden: true }, lastActivity: null },
      )
    const row: TableRow = {
      rowKey: '7',
      slots: {
        users: { type: 'user', id: 7 },
        merge: {
          identities: { _hidden: true },
          hasPassword: true,
          hasSecondFactor: false,
          unverifiedPasswordAddress: null,
        },
      },
    }

    const candidate = resolveHilosMergeCandidateRow(row, users)
    expect(candidate.name).toBe(HIDDEN_VALUE)
    expect(candidate.identities).toBe(HIDDEN_VALUE)
  })
})

afterEach(() => {
  applyServerTime(Date.now())
  vi.useRealTimers()
})

describe('Users page wire contracts', () => {
  it('opens the Users list window from the subscription answer', async () => {
    await readWireContract('page/hilos_users.json').prove({
      subscribed: (sample) => {
        const { context, scope, socket, close } = openUsersWirePage(
          HilosPages.USERS,
        )
        const table = createHilosUsersTable(context)
        table.start()
        try {
          socket.emit('message', { data: sample.text })

          expect(context.scopes.page()).toBe(scope)
          expect(table.controller.rows.get()).toMatchObject([
            { rowKey: '1', row: { id: 1, name: 'Ann', presence: 'offline' } },
          ])
          expect(table.controller.descriptor()).toMatchObject({
            filter: {},
            sort: [{ field: 'id', direction: 'asc' }],
            limit: 10,
          })
          expect(table.controller.rowsBefore.get()).toBe(0)
          expect(pageIdentity(context.scopes).get()?.label).toBe('Users')
        } finally {
          table.dispose()
          table.controller.dispose()
          close()
        }
      },
    })
  })

  it('loads the person and card metadata from the Overview subscription answer', async () => {
    await readWireContract('page/hilos_user.json').prove({
      subscribed: (sample) => {
        const { context, scope, socket, close } = openUsersWirePage(
          HilosPages.USER,
          { userId: 1 },
        )
        try {
          socket.emit('message', { data: sample.text })

          expect(context.scopes.page()).toBe(scope)
          expect(createHilosUserDetail(context).get()).toMatchObject({
            id: 1,
            name: 'Ann',
          })
          expect(createHilosUserLifecycle(context).graceDays.get()).toBe(30)
          expect(pageIdentity(context.scopes).get()?.label).toBe('User')
        } finally {
          close()
        }
      },
    })
  })
})

describe('createHilosUserDetail', () => {
  it('distinguishes a visible Automatic zone from a hidden zone and follows entity changes', () => {
    const { scopes, users } = userStore()
    const page = scopes.page()!
    const ref = { type: 'user', id: 1 }
    page.entities.upsert(ref, {
      id: 1,
      name: 'Ada',
      lastActivity: null,
      timeZone: 'Pacific/Honolulu',
    })
    page.tables.upsert('userDetail', 1, { users: ref })
    const detail = createHilosUserDetail({ scopes, users } as HilosUsersContext)

    expect(detail.get()?.timeZone).toBe('Pacific/Honolulu')
    page.entities.upsert(ref, { timeZone: null })
    expect(detail.get()?.timeZone).toBeNull()
    expect(detail.get()?.timeZone).not.toBe(HIDDEN_VALUE)

    page.entities.upsert(ref, { timeZone: { _hidden: true } })
    expect(detail.get()?.timeZone).toBe(HIDDEN_VALUE)

    page.entities.upsert(ref, { timeZone: 'America/Los_Angeles' })
    expect(detail.get()?.timeZone).toBe('America/Los_Angeles')
  })

  it("owns the shared Overview labels for a person's time zone", () => {
    expect(HILOS_USER_OVERVIEW_COPY.timeZone).toBe('Time zone')
    expect(HILOS_USER_OVERVIEW_COPY.automaticTimeZone).toBe(
      'Automatic — follows the browser',
    )
  })

  it('follows live rights and block changes while preserving the UTC deletion moment', () => {
    vi.useFakeTimers()
    vi.setSystemTime(100_000)
    applyServerTime(120_000)
    const { scopes, users } = userStore()
    const page = scopes.page()!
    const ref = { type: 'user', id: 1 }
    page.entities.upsert(ref, {
      id: 1,
      name: 'Candidate',
      admin: true,
      block: false,
    })
    page.tables.upsert('userDetail', 1, { users: ref })
    const detail = createHilosUserDetail({ scopes, users } as HilosUsersContext)

    expect(detail.get()).toMatchObject({
      admin: true,
      block: false,
      deletionEffectiveAt: null,
      deletionGraceDays: null,
    })
    page.entities.upsert(ref, { admin: false, block: true })
    page.tables.upsert('userDetail', 1, {
      users: ref,
      accountDeletions: { userId: 1, deletionEffectiveAt: 320_000 },
    })
    expect(detail.get()).toMatchObject({
      admin: false,
      block: true,
      deletionEffectiveAt: 320_000,
    })
    page.tables.upsert('userDetail', 1, {
      users: ref,
      accountDeletions: { userId: 1, deletionEffectiveAt: null },
    })
    expect(detail.get()?.deletionEffectiveAt).toBeNull()
  })

  it('reads password presence from the identities slot and defaults it to false', () => {
    const { scopes, users } = userStore()
    const page = scopes.page()
    page?.entities.upsert(
      { type: 'user', id: 1 },
      { id: 1, name: 'Survivor', lastActivity: null },
    )
    page?.tables.upsert('userDetail', 1, {
      users: { type: 'user', id: 1 },
      identities: { hasPassword: true },
    })
    const detail = createHilosUserDetail({ scopes, users } as HilosUsersContext)

    expect(detail.get()?.hasPassword).toBe(true)
    page?.tables.upsert('userDetail', 1, {
      users: { type: 'user', id: 1 },
    })
    expect(detail.get()?.hasPassword).toBe(false)
  })

  it('reads unverified password address from the identities slot and defaults missing or hidden to null', () => {
    const { scopes, users } = userStore()
    const page = scopes.page()
    page?.entities.upsert(
      { type: 'user', id: 1 },
      { id: 1, name: 'Survivor', lastActivity: null },
    )
    page?.tables.upsert('userDetail', 1, {
      users: { type: 'user', id: 1 },
      identities: {
        hasPassword: true,
        hasSecondFactor: false,
        unverifiedPasswordAddress: 'survivor@example.test',
      },
    })
    const detail = createHilosUserDetail({ scopes, users } as HilosUsersContext)
    expect(detail.get()?.unverifiedPasswordAddress).toBe(
      'survivor@example.test',
    )

    page?.tables.upsert('userDetail', 1, {
      users: { type: 'user', id: 1 },
      identities: {
        hasPassword: true,
        hasSecondFactor: false,
        unverifiedPasswordAddress: { _hidden: true },
      },
    })
    expect(detail.get()?.unverifiedPasswordAddress).toBeNull()

    page?.tables.upsert('userDetail', 1, {
      users: { type: 'user', id: 1 },
      identities: { hasPassword: true },
    })
    expect(detail.get()?.unverifiedPasswordAddress).toBeNull()
  })
})

describe('createHilosUserPhoto', () => {
  it('reads a live photo and hides it from a viewer of admin view mode', () => {
    const { scopes, users } = userStore()
    const page = scopes.page()!
    const photo = createHilosUserPhoto({ scopes, users } as HilosUsersContext)
    expect(photo.get()).toBeNull()

    page.tables.upsert('userPhoto', 7, {
      userPhotos: { photo: '/_hilos/file?id=8' },
    })
    expect(photo.get()).toBe('/_hilos/file?id=8')

    page.tables.upsert('userPhoto', 7, { userPhotos: { photo: HIDDEN_VALUE } })
    expect(photo.get()).toBeNull()
  })
})

describe('a name hidden from a viewer of the admin view mode (HIL-1260)', () => {
  it('resolves the row name to the one hidden value, and back to the name', () => {
    const { scopes, users } = userStore()
    const page = scopes.page()!
    const ref = { type: 'user', id: 4 }
    page.entities.upsert(ref, { id: 4, name: { _hidden: true } })
    page.tables.upsert('hilosUsers', 4, { users: ref })
    const rows = scopes.pageTableSignal('hilosUsers')
    const row = (): TableRow => rows.get()[0]

    expect(resolveHilosUserRow(row(), users).name).toBe(HIDDEN_VALUE)
    expect(users.signal(4).get()?.name).toBe('')

    page.entities.upsert(ref, { name: 'Olena' })
    expect(resolveHilosUserRow(row(), users).name).toBe('Olena')
  })

  it('names the hidden person "Hidden" in the confirmation title', () => {
    const { scopes, users } = userStore()
    const page = scopes.page()!
    const ref = { type: 'user', id: 4 }
    page.entities.upsert(ref, { id: 4, name: { _hidden: true } })
    page.tables.upsert('userDetail', 4, { users: ref })
    const detail = createHilosUserDetail({
      scopes,
      users,
    } as HilosUsersContext).get()!

    expect(detail.name).toBe(HIDDEN_VALUE)
    expect(hilosUserLifecyclePrompt(detail, 'block', null).title).toMatch(
      / · Hidden$/,
    )
  })
})

describe('merge availability data', () => {
  it.each([
    { reserved: false, available: true },
    { reserved: false, available: false },
    { reserved: true, available: false },
  ])(
    'reads the strict availability block %j through the lazy barrel',
    (raw) => {
      expect(
        readHilosAccountMergeAvailability({ ...raw, privateResult: 'omit' }),
      ).toEqual(raw)
      expect(HILOS_USER_MERGE_AVAILABILITY_SECTION).toBe(
        'accountMergeAvailability',
      )
    },
  )

  it.each([
    undefined,
    null,
    [],
    {},
    HIDDEN_VALUE,
    { reserved: false },
    { available: true },
    { reserved: true, available: true },
    { reserved: 'false', available: true },
    { reserved: false, available: 'true' },
    { reserved: 0, available: 1 },
    { reserved: false, available: null },
    { reserved: HIDDEN_VALUE, available: true },
    { reserved: false, available: HIDDEN_VALUE },
  ])('keeps unavailable knowledge unknown for %j without coercion', (raw) => {
    expect(readHilosAccountMergeAvailability(raw)).toBeNull()
  })

  it('resolves availability only from the inline merge slot and preserves legacy rows', () => {
    const { scopes, users } = userStore()
    const ref = { type: 'user', id: 7 }
    scopes.page()!.entities.upsert(ref, {
      id: 7,
      name: 'Person',
      accountMergeAvailability: { reserved: false, available: true },
    })
    for (const resolve of [
      resolveHilosUserRow,
      resolveHilosMergeCandidateRow,
    ]) {
      const row = { rowKey: '7', slots: { users: ref } }
      expect(resolve(row, users).mergeAvailability).toBeNull()
      for (const availability of [
        { reserved: true, available: false },
        { reserved: false, available: true },
        null,
        HIDDEN_VALUE,
      ]) {
        expect(
          resolve(
            {
              ...row,
              slots: {
                ...row.slots,
                merge: { merged: true, accountMergeAvailability: availability },
              },
            },
            users,
          ).mergeAvailability,
        ).toEqual(availability === HIDDEN_VALUE ? null : availability)
      }
      expect(
        resolve({ rowKey: '8', slots: {} }, users).mergeAvailability,
      ).toBeNull()
    }
    expect(
      resolveHilosUserRow(
        { rowKey: '7', slots: { merge: { merged: true } } },
        users,
      ),
    ).toMatchObject({
      merged: true,
      mergeAvailability: null,
    })
  })
})

describe('createHilosMergeCandidates', () => {
  it('delivers merge values and removes selection eligibility before Apply without removing reserved rows', () => {
    const { scopes, users } = userStore()
    const listeners = new Map<string, (signal: unknown) => void>()
    const sent: TableViewportDescriptor[] = []
    const connection = {
      on(event: string, listener: (signal: unknown) => void) {
        listeners.set(event, listener)
        return () => {
          listeners.delete(event)
        }
      },
      registerTableWindow: () => {},
      unregisterTableWindow: () => {},
      sendTableRendered: () => true,
      sendTableViewport: (
        _page: string,
        _table: string,
        descriptor: TableViewportDescriptor,
      ) => sent.push(descriptor) > 0,
    } as unknown as HilosConnection
    const candidates = createHilosMergeCandidates({
      scopes,
      users,
      connection,
    } as HilosUsersContext)
    const available = { reserved: false, available: true }
    const row = (id: number, availability: unknown): TableRow => ({
      rowKey: String(id),
      slots: { merge: { accountMergeAvailability: availability } },
    })
    const deliver = (data: unknown): void =>
      listeners.get('tableViewportDelta')?.({ data })
    candidates.start(12)
    const controller = candidates.controller
    controller.ingestSubscriptionWindow(
      [
        row(7, available),
        row(8, { reserved: true, available: false }),
        row(9, null),
        row(10, { reserved: false, available: false }),
        row(11, HIDDEN_VALUE),
      ],
      5,
      true,
      null,
      null,
      25,
      undefined,
      { survivor: 12 },
      [],
    )
    controller.setSearch('person')
    expect(sent.at(-1)?.rendered).toContain('accountMergeAvailability')
    expect(
      controller.frame.columns.get().find((column) => column.key === 'actions')
        ?.reads,
    ).toEqual(['hasPassword', 'hasSecondFactor', 'accountMergeAvailability'])
    expect([...candidates.selectableIds.get()]).toEqual([7])
    const address = { page: HilosPages.USER, tableKey: 'mergeCandidates' }
    deliver({
      ...address,
      kind: 'row_updated',
      rowKey: '8',
      row: row(8, available),
    })
    expect([...candidates.selectableIds.get()]).toEqual([7, 8])
    deliver({
      ...address,
      kind: 'row_updated',
      rowKey: '7',
      row: row(7, { reserved: true, available: false }),
    })
    expect([...candidates.selectableIds.get()]).toEqual([8])
    expect(controller.rows.get()[0].row?.mergeAvailability?.reserved).toBe(true)
    expect(controller.rows.get()).toHaveLength(5)
    expect(controller.pendingCount.get()).toBe(0)

    deliver({ ...address, kind: 'row_removed', rowKey: '8', reason: 'deleted' })
    expect(controller.rows.get()[1]).toMatchObject({
      placeholder: false,
      pending: 'remove',
    })
    expect(candidates.selectableIds.get().size).toBe(0)
    controller.apply()
    expect(controller.rows.get()[1].placeholder).toBe(true)
    expect(candidates.selectableIds.get().size).toBe(0)
    deliver({
      ...address,
      kind: 'row_updated',
      rowKey: '8',
      row: row(8, available),
    })
    expect(candidates.selectableIds.get().size).toBe(0)
    controller.ingestWindow([row(13, available)], 1, true, null, null, 25)
    expect([...candidates.selectableIds.get()]).toEqual([13])
    candidates.dispose()
    controller.dispose()
  })

  it('keeps the survivor preset in every server-side search window', () => {
    const { scopes, users } = userStore()
    const sent: Array<{
      page: string
      tableKey: string
      descriptor: TableViewportDescriptor
    }> = []
    const connection = {
      on: () => () => {},
      registerTableWindow: () => {},
      unregisterTableWindow: () => {},
      sendTableRendered: () => true,
      sendTableViewport: (
        page: string,
        tableKey: string,
        descriptor: TableViewportDescriptor,
      ) => sent.push({ page, tableKey, descriptor }) > 0,
    } as unknown as HilosConnection
    const candidates = createHilosMergeCandidates({
      scopes,
      users,
      connection,
    } as HilosUsersContext)

    candidates.start(12)
    candidates.controller.ingestRefusal('internal_error')
    expect(candidates.controller.filter.get()).toEqual({ survivor: 12 })
    expect(sent).toEqual([])
    candidates.controller.ingestSubscriptionWindow(
      [],
      0,
      true,
      null,
      null,
      25,
      undefined,
      {},
      [],
    )
    expect(sent.at(-1)?.descriptor.filter).toEqual({ survivor: 12 })
    candidates.controller.setSearch('loser@example.test')

    expect(sent).toHaveLength(2)
    expect(sent.at(-1)?.descriptor.rendered).toEqual(
      expect.arrayContaining(['hasPassword', 'hasSecondFactor']),
    )
    expect(sent.at(-1)).toMatchObject({
      page: 'hilos_user',
      tableKey: 'mergeCandidates',
      descriptor: {
        filter: { survivor: 12, search: 'loser@example.test' },
      },
    })
    expect(candidates.controller.frame.declaration?.search?.placeholder).toBe(
      'Search by name, address or ID',
    )
    expect(candidates.controller.frame.declaration?.empty?.title).toBe(
      'No accounts match.',
    )
    candidates.controller.resetFilters()
    expect(sent.at(-1)).toMatchObject({
      descriptor: {
        filter: { survivor: 12 },
      },
    })
    candidates.controller.setSearch('old search')
    candidates.dispose()
    candidates.start(14)
    expect(candidates.controller.filter.get()).toEqual({ survivor: 14 })
    expect(sent.at(-1)?.descriptor.filter).toEqual({ survivor: 14 })
    candidates.dispose()
    candidates.controller.dispose()
  })
})

describe('createHilosAccountMerge', () => {
  beforeEach(() => vi.useFakeTimers())
  const connections: HilosConnection[] = []
  afterEach(() => {
    for (const connection of connections.splice(0)) connection.close()
  })

  /** Real reply parsing and action lifecycle over a controlled socket. */
  function recordingContext() {
    const listeners = new Map<string, ((event: { data?: unknown }) => void)[]>()
    const socket = {
      send: vi.fn(),
      close: vi.fn(),
      addEventListener(type, listener) {
        const list = listeners.get(type) ?? []
        list.push(listener)
        listeners.set(type, list)
      },
    } satisfies WebSocketLike
    const connection = new HilosConnection({
      url: 'ws://merge-action.test/ws',
      webSocketFactory: () => socket,
    })
    connections.push(connection)
    connection.connect()
    for (const listener of listeners.get('open') ?? []) listener({})
    function message(type: string, data: unknown, requestId?: string) {
      for (const listener of listeners.get('message') ?? []) {
        listener({ data: JSON.stringify({ type, data, requestId }) })
      }
    }
    message(SIGNAL_TYPE_HANDSHAKE, { build: 'merge-action-test' })
    const calls: Array<{ action: string; payload: unknown }> = []
    const send = connection.sendAction.bind(connection)
    vi.spyOn(connection, 'sendAction').mockImplementation(
      (action, payload, requestId) => {
        calls.push({ action, payload })
        return send(action, payload, requestId)
      },
    )
    const { scopes, users } = userStore()
    const context: HilosUsersContext = {
      scopes,
      users,
      connection,
      actions: new ActionLifecycle(connection),
    }
    return {
      context,
      calls,
      reply(requestId: string, reply?: unknown, action = 'hilos_user_merge') {
        message(SIGNAL_TYPE_ACTION_SUCCESS, { action, reply }, requestId)
      },
    }
  }

  it('addresses cancellation only by the existing operation id', async () => {
    const { context, calls, reply } = recordingContext()
    const handle = createHilosAccountMerge(context).cancel(41)

    expect(calls).toEqual([
      { action: 'hilos_user_merge_cancel', payload: { operationId: 41 } },
    ])
    reply(handle.requestId, undefined, 'hilos_user_merge_cancel')
    await handle.done
  })

  it('omits passwordFate when the accounts do not need a choice', async () => {
    const { context, calls, reply } = recordingContext()
    const handle = createHilosAccountMerge(context).merge(
      12,
      57,
      undefined,
      undefined,
      false,
      false,
    )

    expect(calls).toEqual([
      {
        action: 'hilos_user_merge',
        payload: {
          survivorUserId: 12,
          loserUserId: 57,
          expectedSurvivorHasSecondFactor: false,
          expectedLoserHasSecondFactor: false,
        },
      },
    ])
    reply(handle.requestId, { operationId: 42 })
    await handle.done
  })

  it('sends the named password fate when both accounts have a password', async () => {
    const { context, calls, reply } = recordingContext()
    const handle = createHilosAccountMerge(context).merge(
      12,
      57,
      'loser',
      undefined,
      false,
      false,
    )

    expect(calls).toEqual([
      {
        action: 'hilos_user_merge',
        payload: {
          survivorUserId: 12,
          loserUserId: 57,
          passwordFate: 'loser',
          expectedSurvivorHasSecondFactor: false,
          expectedLoserHasSecondFactor: false,
        },
      },
    ])
    reply(handle.requestId, { operationId: 42 })
    await handle.done
  })

  it('reads the accepted reply with its operation id', async () => {
    const { context, reply } = recordingContext()
    const handle = createHilosAccountMerge(context).merge(
      12,
      57,
      undefined,
      undefined,
      false,
      false,
    )
    reply(handle.requestId, { operationId: 42 })
    await expect(handle.done).resolves.toEqual({
      message: undefined,
      reply: { operationId: 42 },
    })
  })

  it.each([
    { operationId: 42, extra: true },
    { operationId: 0 },
    { operationId: '42' },
    { operationId: 1.5 },
    {},
    undefined,
    null,
  ])('rejects an invalid accepted reply: %j', async (accepted) => {
    const { context, reply } = recordingContext()
    const handle = createHilosAccountMerge(context).merge(
      12,
      57,
      undefined,
      undefined,
      false,
      false,
    )
    reply(handle.requestId, accepted)
    await expect(handle.done).rejects.toBeInstanceOf(ActionError)
    await expect(handle.done).rejects.toMatchObject({
      outcome: 'invalid-reply',
    })
  })
})

describe('hilosPasswordFateChoices (HIL-1276)', () => {
  it('yields three choices without removal warnings when both addresses are null or confirmed', () => {
    const choices = hilosPasswordFateChoices(
      { unverifiedPasswordAddress: null },
      { unverifiedPasswordAddress: null },
    )

    expect(choices).toEqual([
      {
        value: 'survivor',
        label: HILOS_ACCOUNT_MERGE_PASSWORD_COPY.survivor,
        removes: [],
      },
      {
        value: 'loser',
        label: HILOS_ACCOUNT_MERGE_PASSWORD_COPY.loser,
        removes: [],
      },
      {
        value: 'none',
        label: HILOS_ACCOUNT_MERGE_PASSWORD_COPY.none,
        removes: [],
      },
    ])
  })

  it('warns about removing the second account unconfirmed address under survivor and none choices', () => {
    const choices = hilosPasswordFateChoices(
      { unverifiedPasswordAddress: null },
      { unverifiedPasswordAddress: 'bob@example.test' },
    )

    expect(choices).toEqual([
      {
        value: 'survivor',
        label: HILOS_ACCOUNT_MERGE_PASSWORD_COPY.survivor,
        removes: [
          'bob@example.test is not confirmed and will be removed, not moved.',
        ],
      },
      {
        value: 'loser',
        label: HILOS_ACCOUNT_MERGE_PASSWORD_COPY.loser,
        removes: [],
      },
      {
        value: 'none',
        label: HILOS_ACCOUNT_MERGE_PASSWORD_COPY.none,
        removes: [
          'bob@example.test is not confirmed and will be removed, not moved.',
        ],
      },
    ])
  })

  it('warns about removing the survivor unconfirmed address under loser and none choices', () => {
    const choices = hilosPasswordFateChoices(
      { unverifiedPasswordAddress: 'alice@example.test' },
      { unverifiedPasswordAddress: null },
    )

    expect(choices).toEqual([
      {
        value: 'survivor',
        label: HILOS_ACCOUNT_MERGE_PASSWORD_COPY.survivor,
        removes: [],
      },
      {
        value: 'loser',
        label: HILOS_ACCOUNT_MERGE_PASSWORD_COPY.loser,
        removes: ['alice@example.test is not confirmed and will be removed.'],
      },
      {
        value: 'none',
        label: HILOS_ACCOUNT_MERGE_PASSWORD_COPY.none,
        removes: ['alice@example.test is not confirmed and will be removed.'],
      },
    ])
  })

  it('lists both removal warnings in order (second first, then survivor) under none choice when both are unconfirmed', () => {
    const choices = hilosPasswordFateChoices(
      { unverifiedPasswordAddress: 'alice@example.test' },
      { unverifiedPasswordAddress: 'bob@example.test' },
    )

    expect(choices[2]).toEqual({
      value: 'none',
      label: HILOS_ACCOUNT_MERGE_PASSWORD_COPY.none,
      removes: [
        'bob@example.test is not confirmed and will be removed, not moved.',
        'alice@example.test is not confirmed and will be removed.',
      ],
    })
  })

  it('omits removal warnings when details are undefined or addresses are empty strings', () => {
    expect(hilosPasswordFateChoices(undefined, undefined)).toEqual([
      {
        value: 'survivor',
        label: HILOS_ACCOUNT_MERGE_PASSWORD_COPY.survivor,
        removes: [],
      },
      {
        value: 'loser',
        label: HILOS_ACCOUNT_MERGE_PASSWORD_COPY.loser,
        removes: [],
      },
      {
        value: 'none',
        label: HILOS_ACCOUNT_MERGE_PASSWORD_COPY.none,
        removes: [],
      },
    ])

    expect(
      hilosPasswordFateChoices(
        { unverifiedPasswordAddress: '' },
        { unverifiedPasswordAddress: '' },
      ),
    ).toEqual([
      {
        value: 'survivor',
        label: HILOS_ACCOUNT_MERGE_PASSWORD_COPY.survivor,
        removes: [],
      },
      {
        value: 'loser',
        label: HILOS_ACCOUNT_MERGE_PASSWORD_COPY.loser,
        removes: [],
      },
      {
        value: 'none',
        label: HILOS_ACCOUNT_MERGE_PASSWORD_COPY.none,
        removes: [],
      },
    ])
  })
})

describe('Users card wire contracts', () => {
  it('tracks the acceptance of an account merge', async () => {
    await proveUsersAction(
      readWireContract('action/hilos_user_merge.json'),
      (context) =>
        createHilosAccountMerge(context).merge(
          11,
          12,
          'none',
          'both',
          false,
          false,
        ),
      'hilos_user_merge',
      'Your confirmation has expired. Close this window and start again.',
      'accepted',
      { reply: { operationId: 1 } },
    )
  })

  it('tracks an impersonation start', async () => {
    await proveUsersAction(
      readWireContract('action/hilos_impersonate_start.json'),
      (context) => createHilosImpersonate(context).start(9),
      'hilos_impersonate_start',
      'No such user: 99',
      'started',
      {},
    )
  })

  it('sends an untracked rename', async () => {
    const { context, socket, close } = usersWireSocket()
    try {
      await readWireContract('action/hilos_user_update.json').prove({
        request: (contractCase) => {
          expect(
            createHilosUserRename(context).submitRename(1138, 'Grace'),
          ).toBe(true)
          contractCase.expectSent(String(socket.send.mock.lastCall?.[0]))
        },
      })
    } finally {
      close()
    }
  })

  it('shows the generic rename error for the rename refusal signal', async () => {
    const { context, socket, close } = usersWireSocket()
    try {
      await readWireContract('frame/hilos_user_update_fail.json').prove({
        refused: (contractCase) => {
          const rename = createHilosUserRename(context)
          expect(rename.submitRename(9999, 'Grace')).toBe(true)
          socket.emit('message', {
            data: JSON.stringify({
              ...contractCase.frame,
              type: 'unrelated_notice',
            }),
          })
          expect(rename.renameError.get()).toBeNull()

          socket.emit('message', { data: contractCase.text })
          expect(rename.renameError.get()).toBe(
            'Could not rename the user. Please try again.',
          )
        },
      })
    } finally {
      close()
    }
  })

  it.each([
    {
      address: 'action/hilos_user_admin_set.json',
      send: (lifecycle: HilosUserLifecycle) => lifecycle.setAdmin(1138, true),
    },
    {
      address: 'action/hilos_user_block_set.json',
      send: (lifecycle: HilosUserLifecycle) => lifecycle.setBlock(1138, true),
    },
    {
      address: 'action/hilos_user_deletion_set.json',
      send: (lifecycle: HilosUserLifecycle) =>
        lifecycle.setDeletion(1138, true),
    },
  ])('sends and settles $address', async ({ address, send }) => {
    await readWireContract(address).prove({
      request: async (contractCase) => {
        const { context, socket, close } = usersWireSocket()
        const { done } = send(createHilosUserLifecycle(context))
        const closed = expect(done).rejects.toBeInstanceOf(ActionError)
        try {
          contractCase.expectSent(String(socket.send.mock.lastCall?.[0]))
        } finally {
          close()
          await closed
        }
      },
      refused: async (contractCase) => {
        const { context, socket, close } = usersWireSocket()
        try {
          const { done } = send(createHilosUserLifecycle(context))
          const data = contractCase.frame.data as WireJsonObject
          const refusal = expect(done).rejects.toMatchObject({
            action: data.action,
            outcome: 'fail',
            message: data.reason,
          })
          socket.emit('message', { data: contractCase.text })
          await refusal
        } finally {
          close()
        }
      },
      reply: async (contractCase) => {
        const { context, socket, close } = usersWireSocket()
        try {
          const { done } = send(createHilosUserLifecycle(context))
          const data = contractCase.frame.data as WireJsonObject
          socket.emit('message', { data: contractCase.text })
          await expect(done).resolves.toEqual({
            message: data.message,
            reply: data.reply,
          })
        } finally {
          close()
        }
      },
    })
  })
})

describe('createHilosUserLifecycle', () => {
  it('sends all six choices as tracked actions without changing committed state', () => {
    const { scopes, users } = userStore()
    const dispatch = vi.fn().mockReturnValue({ done: Promise.resolve() })
    const context = {
      scopes,
      users,
      actions: { dispatch },
    } as unknown as HilosUsersContext
    const lifecycle = createHilosUserLifecycle(context)
    for (const requested of [true, false]) {
      expect(lifecycle.setAdmin(12, requested)).toBe(
        dispatch.mock.results.at(-1)?.value,
      )
      lifecycle.setBlock(12, requested)
      lifecycle.setDeletion(12, requested)
    }
    expect(dispatch.mock.calls).toEqual([
      ['hilos_user_admin_set', { userId: 12, admin: true }],
      ['hilos_user_block_set', { userId: 12, block: true }],
      ['hilos_user_deletion_set', { userId: 12, scheduled: true }],
      ['hilos_user_admin_set', { userId: 12, admin: false }],
      ['hilos_user_block_set', { userId: 12, block: false }],
      ['hilos_user_deletion_set', { userId: 12, scheduled: false }],
    ])
    expect(scopes.page()?.tables.signal('userDetail').get()).toEqual([])
  })

  it('reads the grace period from page data, including later subscriptions', () => {
    const { scopes, users } = userStore()
    const lifecycle = createHilosUserLifecycle({
      scopes,
      users,
    } as HilosUsersContext)
    expect(lifecycle.graceDays.get()).toBeNull()
    for (const invalid of [0, -1, 1.5, '30', null]) {
      scopes.page()?.data.set('accountDeletionGraceDays', invalid)
      expect(lifecycle.graceDays.get()).toBeNull()
    }
    scopes.page()?.data.set('accountDeletionGraceDays', 30)
    expect(lifecycle.graceDays.get()).toBe(30)
    scopes.openPage('hilos_user').data.set('accountDeletionGraceDays', 1)
    expect(lifecycle.graceDays.get()).toBe(1)
    scopes.page()?.data.set('accountDeletionGraceDays', HIDDEN_VALUE)
    expect(lifecycle.graceDays.get()).toBe(HIDDEN_VALUE)
  })
})

describe('hilosUserLifecyclePromptOffered', () => {
  const baseDetail: HilosUserDetailRow = {
    id: 5,
    name: 'Maria',
    lastActivity: null,
    timeZone: null,
    presence: 'online',
    onlineSessionCount: 1,
    openSessionCount: null,
    hasPassword: true,
    hasSecondFactor: false,
    admin: false,
    block: false,
    deletionEffectiveAt: null,
    deletionGraceDays: null,
    unverifiedPasswordAddress: null,
    merged: false,
    mergeAvailability: null,
  }

  it('checks the table of all six choices across matching and opposite states', () => {
    const table: Array<{
      choice: HilosUserLifecycleChoice
      activeDetail: HilosUserDetailRow
      oppositeDetail: HilosUserDetailRow
    }> = [
      {
        choice: 'grant',
        activeDetail: { ...baseDetail, admin: false },
        oppositeDetail: { ...baseDetail, admin: true },
      },
      {
        choice: 'revoke',
        activeDetail: { ...baseDetail, admin: true },
        oppositeDetail: { ...baseDetail, admin: false },
      },
      {
        choice: 'block',
        activeDetail: { ...baseDetail, block: false },
        oppositeDetail: { ...baseDetail, block: true },
      },
      {
        choice: 'unblock',
        activeDetail: { ...baseDetail, block: true },
        oppositeDetail: { ...baseDetail, block: false },
      },
      {
        choice: 'delete',
        activeDetail: { ...baseDetail, deletionEffectiveAt: null },
        oppositeDetail: { ...baseDetail, deletionEffectiveAt: 1_000_000 },
      },
      {
        choice: 'cancelDeletion',
        activeDetail: { ...baseDetail, deletionEffectiveAt: 1_000_000 },
        oppositeDetail: { ...baseDetail, deletionEffectiveAt: null },
      },
    ]

    for (const { choice, activeDetail, oppositeDetail } of table) {
      const prompt = hilosUserLifecyclePrompt(activeDetail, choice, 30)
      const activeSections = hilosUserLifecycleSections(
        activeDetail,
        99,
        30,
        0,
        null,
      )
      const oppositeSections = hilosUserLifecycleSections(
        oppositeDetail,
        99,
        30,
        0,
        null,
      )

      expect(
        hilosUserLifecyclePromptOffered(prompt, activeDetail, activeSections),
      ).toBe(true)
      expect(
        hilosUserLifecyclePromptOffered(
          prompt,
          oppositeDetail,
          oppositeSections,
        ),
      ).toBe(false)
    }
  })

  it('returns false when a row is disabled, sections are empty or detail is missing or mismatched', () => {
    const prompt = hilosUserLifecyclePrompt(baseDetail, 'block', 30)
    const sections = hilosUserLifecycleSections(baseDetail, 99, 30, 0, null)

    // Missing detail
    expect(hilosUserLifecyclePromptOffered(prompt, undefined, sections)).toBe(
      false,
    )

    // Other addressee
    expect(
      hilosUserLifecyclePromptOffered(
        prompt,
        { ...baseDetail, id: 6 },
        hilosUserLifecycleSections({ ...baseDetail, id: 6 }, 99, 30, 0, null),
      ),
    ).toBe(false)

    // Empty sections
    expect(hilosUserLifecyclePromptOffered(prompt, baseDetail, [])).toBe(false)

    // Own account disabled controls
    const ownRevokePrompt = hilosUserLifecyclePrompt(
      { ...baseDetail, admin: true },
      'revoke',
      30,
    )
    const ownRevokeSections = hilosUserLifecycleSections(
      { ...baseDetail, admin: true },
      5,
      30,
      0,
      null,
    )
    expect(
      hilosUserLifecyclePromptOffered(
        ownRevokePrompt,
        { ...baseDetail, admin: true },
        ownRevokeSections,
      ),
    ).toBe(false)

    const ownBlockPrompt = hilosUserLifecyclePrompt(baseDetail, 'block', 30)
    const ownBlockSections = hilosUserLifecycleSections(
      baseDetail,
      5,
      30,
      0,
      null,
    )
    expect(
      hilosUserLifecyclePromptOffered(
        ownBlockPrompt,
        baseDetail,
        ownBlockSections,
      ),
    ).toBe(false)

    const ownDeletePrompt = hilosUserLifecyclePrompt(baseDetail, 'delete', 30)
    const ownDeleteSections = hilosUserLifecycleSections(
      baseDetail,
      5,
      30,
      0,
      null,
    )
    expect(
      hilosUserLifecyclePromptOffered(
        ownDeletePrompt,
        baseDetail,
        ownDeleteSections,
      ),
    ).toBe(false)

    // Admin delete disabled
    const adminDeletePrompt = hilosUserLifecyclePrompt(
      { ...baseDetail, admin: true },
      'delete',
      30,
    )
    const adminDeleteSections = hilosUserLifecycleSections(
      { ...baseDetail, admin: true },
      99,
      30,
      0,
      null,
    )
    expect(
      hilosUserLifecyclePromptOffered(
        adminDeletePrompt,
        { ...baseDetail, admin: true },
        adminDeleteSections,
      ),
    ).toBe(false)
  })

  it('returns false after account merge', () => {
    const prompt = hilosUserLifecyclePrompt(baseDetail, 'block', 30)
    const mergedSections = hilosUserLifecycleSections(
      baseDetail,
      99,
      30,
      0,
      readStanding({ shown: 'merged', blocked: true, mergedInto: 9 }),
    )
    expect(mergedSections).toEqual([])
    expect(
      hilosUserLifecyclePromptOffered(prompt, baseDetail, mergedSections),
    ).toBe(false)
  })

  it('gives priority to standing over stale detail for block and deletion', () => {
    // Detail says unblocked, but standing says blocked
    const blockPrompt = hilosUserLifecyclePrompt(baseDetail, 'block', 30)
    const unblockPrompt = hilosUserLifecyclePrompt(baseDetail, 'unblock', 30)
    const blockedSections = hilosUserLifecycleSections(
      baseDetail,
      99,
      30,
      0,
      readStanding({ shown: 'blocked', blocked: true }),
    )
    expect(
      hilosUserLifecyclePromptOffered(blockPrompt, baseDetail, blockedSections),
    ).toBe(false)
    expect(
      hilosUserLifecyclePromptOffered(
        unblockPrompt,
        baseDetail,
        blockedSections,
      ),
    ).toBe(true)

    // Detail says unscheduled, but standing says scheduled
    const deletePrompt = hilosUserLifecyclePrompt(baseDetail, 'delete', 30)
    const cancelPrompt = hilosUserLifecyclePrompt(
      baseDetail,
      'cancelDeletion',
      30,
    )
    const scheduledSections = hilosUserLifecycleSections(
      baseDetail,
      99,
      30,
      0,
      readStanding({
        shown: 'deletion_scheduled',
        deletionEffectiveAt: 1_000_000,
      }),
    )
    expect(
      hilosUserLifecyclePromptOffered(
        deletePrompt,
        baseDetail,
        scheduledSections,
      ),
    ).toBe(false)
    expect(
      hilosUserLifecyclePromptOffered(
        cancelPrompt,
        baseDetail,
        scheduledSections,
      ),
    ).toBe(true)
  })

  it('does not change offered status on independent updates like name, presence, or day tick', () => {
    const prompt = hilosUserLifecyclePrompt(baseDetail, 'block', 30)
    const initialSections = hilosUserLifecycleSections(
      baseDetail,
      99,
      30,
      0,
      null,
    )
    expect(
      hilosUserLifecyclePromptOffered(prompt, baseDetail, initialSections),
    ).toBe(true)

    const updatedDetail: HilosUserDetailRow = {
      ...baseDetail,
      name: 'Anna',
      presence: 'offline',
      onlineSessionCount: 0,
      unverifiedPasswordAddress: 'new@example.com',
    }
    const updatedSections = hilosUserLifecycleSections(
      updatedDetail,
      99,
      30,
      100_000_000,
      null,
    )
    expect(
      hilosUserLifecyclePromptOffered(prompt, updatedDetail, updatedSections),
    ).toBe(true)
  })
})

/** One day, in ms. */
const DAY_MS = 86_400_000

/**
 * A standing as the wire carries it.
 *
 * @param facts The facts that differ from a plain account.
 */
function wireStanding(
  facts: Record<string, unknown> = {},
): Record<string, unknown> {
  return {
    shown: 'none',
    blocked: false,
    frozen: false,
    deletionEffectiveAt: null,
    deletionGraceDays: null,
    lapsed: [],
    window: [],
    mergedInto: null,
    mergedIntoName: null,
    ...facts,
  }
}

/**
 * A standing as the card reads it.
 *
 * @param facts The facts that differ from a plain account.
 */
function readStanding(
  facts: Partial<HilosAccountStanding> = {},
): HilosAccountStanding {
  return {
    shown: 'none',
    blocked: false,
    frozen: false,
    deletionEffectiveAt: null,
    deletionGraceDays: null,
    lapsed: [],
    window: [],
    mergedInto: null,
    mergedIntoName: null,
    ...facts,
  }
}

/** A connection double that replays project frames to its listeners. */
function frameConnection(): {
  connection: HilosConnection
  emit(type: string, data: unknown): void
} {
  const listeners: Array<(signal: ProjectSignal) => void> = []

  return {
    connection: {
      on(event: string, listener: (signal: ProjectSignal) => void) {
        if (event === 'projectSignal') {
          listeners.push(listener)
        }

        return () => {
          listeners.splice(listeners.indexOf(listener), 1)
        }
      },
    } as unknown as HilosConnection,
    emit(type, data) {
      for (const listener of [...listeners]) {
        listener({ kind: 'project', type, data } as unknown as ProjectSignal)
      }
    },
  }
}

describe('createHilosUserStanding (HIL-945)', () => {
  it('reads the page data first and every live frame about the person after it', () => {
    vi.useFakeTimers()
    vi.setSystemTime(100_000)
    applyServerTime(120_000)
    const { scopes } = userStore()
    const page = scopes.page()!
    page.tables.upsert('userDetail', 7, { users: { type: 'user', id: 7 } })
    const { connection, emit } = frameConnection()
    const card = createHilosUserStanding({ scopes, connection })

    card.start()
    expect(card.standing.get()).toBeNull()

    page.data.set(
      'accountStanding',
      wireStanding({
        shown: 'deletion_scheduled',
        deletionEffectiveAt: 20_000 + DAY_MS,
      }),
    )
    expect(card.standing.get()).toEqual(
      readStanding({
        shown: 'deletion_scheduled',
        deletionEffectiveAt: 20_000 + DAY_MS,
      }),
    )

    emit('hilos_account_standing_state', {
      userId: 7,
      accountStanding: wireStanding({ shown: 'blocked', blocked: true }),
    })
    expect(card.standing.get()).toEqual(
      readStanding({ shown: 'blocked', blocked: true }),
    )

    // A late frame of a card left behind is not this card's.
    emit('hilos_account_standing_state', {
      userId: 8,
      accountStanding: wireStanding(),
    })
    expect(card.standing.get()?.shown).toBe('blocked')

    // A viewer of the admin view mode is sent hidden marks: no standing to read.
    emit('hilos_account_standing_state', {
      userId: 7,
      accountStanding: { _hidden: true },
    })
    expect(card.standing.get()).toBeNull()

    card.dispose()
    emit('hilos_account_standing_state', {
      userId: 7,
      accountStanding: wireStanding({ shown: 'frozen', frozen: true }),
    })
    expect(card.standing.get()).toBeNull()
  })
})

describe('readHilosUsersErasureBar (HIL-1955)', () => {
  const detail = {
    startedAt: 1_800_000_000_000,
    parts: [
      { participant: 'profile', owner: 'user', userId: 7, done: true },
      { participant: 'sessions', owner: 'session', userId: 7, done: false },
    ],
    waits: [{ participant: 'merge', userId: 8 }],
  }

  /** A row bar as the table's viewport controller holds it. */
  function bar(
    progressKey: string,
    barDetail: Record<string, unknown>,
  ): HilosTableProgress {
    return {
      progressKey,
      current: 1,
      total: 2,
      fraction: 0.5,
      detail: barDetail,
    }
  }

  it('reads the erasure block of its own bar as the card reads it', () => {
    const read = readHilosUsersErasureBar(
      bar(HILOS_USERS_ERASURE_PROGRESS_KEY, detail),
    )
    expect(read).toEqual({ ...detail, refusals: [] })
    expect(read).toEqual(readHilosAccountErasure(detail))
  })

  it('leaves the bar of other work alone', () => {
    expect(readHilosUsersErasureBar(bar('other-work', detail))).toBeNull()
    expect(
      readHilosUsersErasureBar(bar(HILOS_USERS_ERASURE_PROGRESS_KEY, {})),
    ).toBeNull()
  })

  it('drops a malformed part or wait of the block alone', () => {
    const nextPart = {
      participant: 'export',
      owner: 'user',
      userId: 7,
      done: false,
    }
    expect(
      readHilosUsersErasureBar(
        bar(HILOS_USERS_ERASURE_PROGRESS_KEY, {
          ...detail,
          parts: [
            detail.parts[0],
            { participant: 'broken', owner: 'user', userId: 7, done: 'no' },
            { ...nextPart, userId: HIDDEN_VALUE },
            nextPart,
          ],
          waits: [{ participant: 'broken', userId: '8' }, detail.waits[0]],
        }),
      ),
    ).toEqual({
      startedAt: detail.startedAt,
      parts: [detail.parts[0], nextPart],
      waits: detail.waits,
      refusals: [],
    })
  })
})

describe('hilosUsersErasureCaption (HIL-1956)', () => {
  const startedAt = 1_800_000_000_000
  const detail = {
    startedAt,
    parts: [
      { participant: 'profile', owner: 'user', userId: 7, done: true },
      { participant: 'chat', owner: 'room', userId: 7, done: false },
      { participant: 'chat', owner: 'room', userId: 74, done: false },
    ],
    waits: [{ participant: 'delivery:email', userId: 74 }],
    refusals: [{ userId: 74, table: null }],
  }

  /** A row bar as the table's viewport controller holds it. */
  function bar(
    barDetail: Record<string, unknown>,
    total: number | null = 5,
    progressKey: string = HILOS_USERS_ERASURE_PROGRESS_KEY,
  ): HilosTableProgress {
    return {
      progressKey,
      current: 3,
      total,
      fraction: total === null ? null : 3 / total,
      detail: barDetail,
    }
  }

  it('leaves the bar of other work alone', () => {
    expect(hilosUsersErasureCaption(bar(detail, 5, 'other-work'), 7)).toBeNull()
  })

  it('counts the parts, says the start in the reader zone and lists only what stands in the way', () => {
    const zone = vi
      .spyOn(hilosTimeZone, 'get')
      .mockReturnValue('Pacific/Honolulu')
    try {
      const caption = hilosUsersErasureCaption(bar(detail), 7)

      expect(caption?.summary).toBe(
        `Erasure in progress · 3 of 5 parts done · started ${String(formatMoment(startedAt, { kind: 'dateTime' }))}`,
      )
      expect(caption?.summary).toContain('14.01.2027')
      expect(caption?.expected).toEqual({
        shown: [
          expect.objectContaining({ participant: 'chat', account: null }),
          expect.objectContaining({ participant: 'chat', account: 74 }),
        ],
        more: null,
      })
      expect(caption?.waits).toEqual({
        shown: [
          expect.objectContaining({
            participant: 'delivery:email',
            account: 74,
          }),
        ],
        more: null,
      })
      expect(caption?.refusals).toEqual({
        shown: [
          expect.objectContaining({
            account: 74,
            text: 'Another table still references the account',
          }),
        ],
        more: null,
      })
    } finally {
      zone.mockRestore()
    }
  })

  it('names no count while the work has no total', () => {
    const caption = hilosUsersErasureCaption(
      bar({ startedAt, parts: [], waits: [] }, null),
      7,
    )

    expect(caption?.summary).toBe(
      `Erasure in progress · started ${String(formatMoment(startedAt, { kind: 'dateTime' }))}`,
    )
  })

  it('says only that the erasure is in progress when the block cannot be read', () => {
    expect(hilosUsersErasureCaption(bar({}), 7)).toEqual({
      summary: 'Erasure in progress',
      expected: { shown: [], more: null },
      waits: { shown: [], more: null },
      refusals: { shown: [], more: null },
    })
  })

  it('shows three entries a line and counts the rest', () => {
    const many = [1, 2, 3, 4, 5]
    const caption = hilosUsersErasureCaption(
      bar({
        startedAt,
        parts: many.map((n) => ({
          participant: `part-${String(n)}`,
          owner: 'user',
          userId: 7,
          done: false,
        })),
        waits: many.map((n) => ({
          participant: `wait-${String(n)}`,
          userId: 7,
        })),
        refusals: many.map((n) => ({ userId: 70 + n, table: 'orders' })),
      }),
      7,
    )

    expect(HILOS_USERS_ERASURE_LIMIT).toBe(3)
    expect(caption?.expected.shown.map((part) => part.participant)).toEqual([
      'part-1',
      'part-2',
      'part-3',
    ])
    expect(caption?.expected.more).toBe('+2 more')
    expect(caption?.waits.shown.map((wait) => wait.participant)).toEqual([
      'wait-1',
      'wait-2',
      'wait-3',
    ])
    expect(caption?.waits.more).toBe('+2 more')
    expect(caption?.refusals.shown.map((refusal) => refusal.account)).toEqual([
      71, 72, 73,
    ])
    expect(caption?.refusals.more).toBe('+2 more')
    expect(HILOS_USERS_ERASURE_COPY.more).toBe('+{count} more')
  })

  it('drops a hidden entry alone', () => {
    const caption = hilosUsersErasureCaption(
      bar({
        ...detail,
        parts: [
          ...detail.parts,
          {
            participant: 'secret',
            owner: 'user',
            userId: HIDDEN_VALUE,
            done: false,
          },
        ],
      }),
      7,
    )

    expect(caption?.expected.shown.map((part) => part.account)).toEqual([
      null,
      74,
    ])
    expect(caption?.waits.shown).toHaveLength(1)
  })
})

describe('hilosUsersMergeCaption (HIL-2005)', () => {
  const baseMerge: HilosAccountMergeProgress = {
    operationId: 10,
    survivorUserId: 7,
    loserUserId: 74,
    state: 'wait',
    stage: 'go',
    outcome: null,
    given: true,
    received: false,
    choice: null,
    refusal: null,
    parts: [
      { participant: 'profile', owner: 'user', userId: 7, done: true },
      { participant: 'chat', owner: 'room', userId: 7, done: false },
      { participant: 'chat', owner: 'room', userId: 74, done: false },
    ],
    waits: [{ participant: 'delivery:email', userId: 74 }],
  }

  function bar(
    total: number | null = 5,
    progressKey: string = HILOS_USERS_MERGE_PROGRESS_KEY,
    current = 3,
  ): HilosTableProgress {
    return {
      progressKey,
      current,
      total,
      fraction: total === null ? null : current / total,
      detail: {},
    }
  }

  it('leaves the bar of other work alone', () => {
    expect(
      hilosUsersMergeCaption(bar(5, 'other-work'), 7, baseMerge),
    ).toBeNull()
  })

  it('provides a fallback caption when merge progress is null', () => {
    const fallback: HilosUsersMergeCaption | null = hilosUsersMergeCaption(
      bar(5),
      7,
      null,
    )
    expect(fallback).toEqual({
      summary: 'Merge in progress',
      expected: { shown: [], more: null },
      waits: { shown: [], more: null },
      refusal: null,
    })
  })

  it('follows summary status priorities: refusal over cancelling, cancelling, preparing, and fallback', () => {
    const refusalAndCancelling: HilosAccountMergeProgress = {
      ...baseMerge,
      stage: 'cancelling',
      refusal: { code: 'occupied', reason: 'Target account is occupied' },
    }
    expect(
      hilosUsersMergeCaption(bar(null), 7, refusalAndCancelling)?.summary,
    ).toBe('Merge refused')

    const cancelling: HilosAccountMergeProgress = {
      ...baseMerge,
      stage: 'cancelling',
      refusal: null,
    }
    expect(hilosUsersMergeCaption(bar(null), 7, cancelling)?.summary).toBe(
      'Cancelling merge preparation',
    )

    const preparing: HilosAccountMergeProgress = {
      ...baseMerge,
      stage: 'preparing',
      refusal: null,
    }
    expect(hilosUsersMergeCaption(bar(null), 7, preparing)?.summary).toBe(
      'Preparing merge',
    )

    const inProgress: HilosAccountMergeProgress = {
      ...baseMerge,
      stage: 'go',
      refusal: null,
    }
    expect(hilosUsersMergeCaption(bar(null), 7, inProgress)?.summary).toBe(
      'Merge in progress',
    )

    const endedActive: HilosAccountMergeProgress = {
      ...baseMerge,
      state: 'end',
      stage: 'go',
      refusal: null,
    }
    expect(hilosUsersMergeCaption(bar(null), 7, endedActive)?.summary).toBe(
      'Merge in progress',
    )
  })

  it('adds parts done to summary when total is present and omits count when total is null', () => {
    const caption = hilosUsersMergeCaption(
      bar(5, HILOS_USERS_MERGE_PROGRESS_KEY, 3),
      7,
      baseMerge,
    )
    expect(caption?.summary).toBe('Merge in progress · 3 of 5 parts done')
    expect(caption?.summary).not.toContain('started')

    const completeCount = hilosUsersMergeCaption(
      bar(5, HILOS_USERS_MERGE_PROGRESS_KEY, 5),
      7,
      baseMerge,
    )
    expect(completeCount?.summary).toBe('Merge in progress · 5 of 5 parts done')

    const noTotal = hilosUsersMergeCaption(bar(null), 7, baseMerge)
    expect(noTotal?.summary).toBe('Merge in progress')
  })

  it('filters completed parts, limits shown items to 3 with +N more, keeps reader order, and populates account only for foreign userIds', () => {
    const parts = [
      { participant: 'p0', owner: 'u', userId: 7, done: true },
      { participant: 'p1', owner: 'u', userId: 7, done: false },
      { participant: 'p2', owner: 'u', userId: 74, done: false },
      { participant: 'p3', owner: 'u', userId: null, done: false },
      { participant: 'p4', owner: 'u', userId: 99, done: false },
      { participant: 'p5', owner: 'u', userId: 100, done: false },
    ]
    const merge: HilosAccountMergeProgress = { ...baseMerge, parts }
    const caption = hilosUsersMergeCaption(bar(null), 7, merge)

    expect(HILOS_USERS_MERGE_LIMIT).toBe(3)
    expect(HILOS_USERS_MERGE_COPY.more).toBe('+{count} more')
    expect(HILOS_USERS_MERGE_COPY.expected).toBe('Expected')
    expect(HILOS_USERS_MERGE_COPY.waits).toBe('Waiting for an owner')
    expect(caption?.expected.shown).toEqual([
      { key: JSON.stringify(['p1', 'u', 7]), participant: 'p1', account: null },
      { key: JSON.stringify(['p2', 'u', 74]), participant: 'p2', account: 74 },
      {
        key: JSON.stringify(['p3', 'u', null]),
        participant: 'p3',
        account: null,
      },
    ])
    expect(caption?.expected.more).toBe('+2 more')
  })

  it('limits waits to 3 with +N more, preserves reader order, and populates account only for foreign userIds', () => {
    const waits = [
      { participant: 'w1', userId: 7 },
      { participant: 'w2', userId: 74 },
      { participant: 'w3', userId: null },
      { participant: 'w4', userId: 88 },
    ]
    const merge: HilosAccountMergeProgress = { ...baseMerge, waits }
    const caption = hilosUsersMergeCaption(bar(null), 7, merge)

    expect(caption?.waits.shown).toEqual([
      { key: JSON.stringify(['w1', 7]), participant: 'w1', account: null },
      { key: JSON.stringify(['w2', 74]), participant: 'w2', account: 74 },
      { key: JSON.stringify(['w3', null]), participant: 'w3', account: null },
    ])
    expect(caption?.waits.more).toBe('+1 more')
  })

  it('presents server refusal reason and keeps refusal null when reason is absent or null', () => {
    const withReason: HilosAccountMergeProgress = {
      ...baseMerge,
      refusal: { code: 'occupied', reason: 'Account occupied' },
    }
    const cap1 = hilosUsersMergeCaption(bar(null), 7, withReason)
    expect(cap1?.summary).toBe('Merge refused')
    expect(cap1?.refusal).toBe('Account occupied')

    const nullReason: HilosAccountMergeProgress = {
      ...baseMerge,
      refusal: { code: 'occupied', reason: null as unknown as string },
    }
    const cap2 = hilosUsersMergeCaption(bar(null), 7, nullReason)
    expect(cap2?.summary).toBe('Merge refused')
    expect(cap2?.refusal).toBeNull()
  })

  it('names known merge duties with card section words and preserves server words for other participants', () => {
    const merge: HilosAccountMergeProgress = {
      ...baseMerge,
      parts: [
        {
          participant: 'prepare_loser',
          owner: 'user',
          userId: 74,
          done: false,
        },
        { participant: 'chat', owner: 'room', userId: 7, done: false },
      ],
      waits: [{ participant: 'sessions', userId: 74 }],
    }
    const caption = hilosUsersMergeCaption(bar(null), 7, merge)
    const section = hilosUserMergeSection(merge, 7)

    expect(caption?.expected.shown).toEqual([
      {
        key: JSON.stringify(['prepare_loser', 'user', 74]),
        participant: 'Prepare source account',
        account: 74,
      },
      {
        key: JSON.stringify(['chat', 'room', 7]),
        participant: 'chat',
        account: null,
      },
    ])
    expect(caption?.waits.shown).toEqual([
      {
        key: JSON.stringify(['sessions', 74]),
        participant: 'Close source sessions',
        account: 74,
      },
    ])
    expect(caption?.expected.shown).toEqual(section?.pendingParts)
    expect(caption?.waits.shown).toEqual(section?.waits)
  })
})

describe('account erasure on the user card (HIL-1954)', () => {
  const erasure: HilosAccountErasure = {
    startedAt: 1_800_000_000_000,
    parts: [{ participant: 'profile', owner: 'user', userId: 7, done: false }],
    waits: [{ participant: 'merge', userId: 8 }],
    refusals: [],
  }

  it('reads page progress and live progress alongside an erasing standing', () => {
    const { scopes } = userStore()
    const page = scopes.page()!
    const { connection, emit } = frameConnection()
    const card = createHilosUserStanding({ scopes, connection })
    expect(card.erasure.get()).toBeNull()
    page.data.set(HILOS_USER_ERASURE_SECTION, erasure)
    page.data.set(
      HILOS_USER_STANDING_SECTION,
      wireStanding({ shown: 'erasing' }),
    )

    card.start()
    expect(card.erasure.get()).toEqual(erasure)
    expect(card.standing.get()).toEqual(readStanding({ shown: 'erasing' }))

    const waiting = { ...erasure, parts: [] }
    page.data.set(HILOS_USER_ERASURE_SECTION, waiting)
    expect(card.erasure.get()).toEqual(waiting)

    // Until the detail row arrives, the frame belongs to the card by address.
    emit(SIGNAL_ACCOUNT_STANDING_STATE, {
      userId: 7,
      accountStanding: wireStanding({ shown: 'erasing' }),
      accountErasure: { ...erasure, waits: [] },
    })
    expect(card.erasure.get()).toEqual({ ...erasure, waits: [] })
    expect(card.standing.get()?.shown).toBe('erasing')
    card.dispose()
  })

  it('ignores foreign frames and clears absent, null or unreadable progress', () => {
    const { scopes } = userStore()
    const page = scopes.page()!
    page.tables.upsert('userDetail', 7, { users: { type: 'user', id: 7 } })
    const { connection, emit } = frameConnection()
    const card = createHilosUserStanding({ scopes, connection })
    card.start()
    expect(card.erasure.get()).toBeNull()
    page.data.set(HILOS_USER_ERASURE_SECTION, erasure)
    page.data.set(
      HILOS_USER_STANDING_SECTION,
      wireStanding({ shown: 'erasing' }),
    )

    emit(SIGNAL_ACCOUNT_STANDING_STATE, {
      userId: 8,
      accountStanding: wireStanding(),
      accountErasure: null,
    })
    expect(card.erasure.get()).toEqual(erasure)
    expect(card.standing.get()?.shown).toBe('erasing')

    emit('unrelated_signal', {
      userId: 7,
      accountStanding: wireStanding(),
      accountErasure: null,
    })
    expect(card.erasure.get()).toEqual(erasure)

    for (const raw of [null, undefined, HIDDEN_VALUE, { parts: [] }]) {
      page.data.set(HILOS_USER_ERASURE_SECTION, raw)
      expect(card.erasure.get()).toBeNull()
      page.data.set(HILOS_USER_ERASURE_SECTION, erasure)
      emit(SIGNAL_ACCOUNT_STANDING_STATE, {
        userId: 7,
        accountStanding: wireStanding({ shown: 'erasing' }),
        ...(raw === undefined ? {} : { accountErasure: raw }),
      })
      expect(card.erasure.get()).toBeNull()
      page.data.set(HILOS_USER_ERASURE_SECTION, erasure)
    }
    card.dispose()
  })

  it('drops malformed or hidden parts and waits one at a time', () => {
    const nextPart = {
      participant: 'sessions',
      owner: 'session',
      userId: 7,
      done: false,
    }
    const nextWait = { participant: 'export', userId: 7 }
    expect(
      readHilosAccountErasure({
        ...erasure,
        future: true,
        parts: [
          { ...erasure.parts[0], future: true },
          { participant: 'broken', owner: 'user', userId: 7, done: 'no' },
          { ...nextPart, userId: HIDDEN_VALUE },
          null,
          nextPart,
        ],
        waits: [
          { ...erasure.waits[0], future: true },
          { participant: 'broken', userId: '7' },
          { ...nextWait, userId: HIDDEN_VALUE },
          null,
          nextWait,
        ],
      }),
    ).toEqual({
      startedAt: erasure.startedAt,
      parts: [...erasure.parts, nextPart],
      waits: [...erasure.waits, nextWait],
      refusals: [],
    })
    expect(
      readHilosAccountErasure({ ...erasure, parts: [], waits: [] }),
    ).toEqual({
      startedAt: erasure.startedAt,
      parts: [],
      waits: [],
      refusals: [],
    })
    for (const raw of [
      null,
      undefined,
      HIDDEN_VALUE,
      { ...erasure, startedAt: 'now' },
      { ...erasure, parts: null },
      { ...erasure, waits: {} },
    ]) {
      expect(readHilosAccountErasure(raw)).toBeNull()
    }
  })

  it('reads the refusals of the finals from the page data and the live frame', () => {
    const { scopes } = userStore()
    const page = scopes.page()!
    const { connection, emit } = frameConnection()
    const card = createHilosUserStanding({ scopes, connection })
    const refused = [
      { userId: 8, table: 'hilos_access_log' },
      { userId: 7, table: null },
    ]
    page.data.set(HILOS_USER_ERASURE_SECTION, { ...erasure, refusals: refused })
    page.data.set(
      HILOS_USER_STANDING_SECTION,
      wireStanding({ shown: 'erasing' }),
    )

    card.start()
    expect(card.erasure.get()?.refusals).toEqual(refused)

    // A refusal that passed leaves the next frame, and the frame wins.
    emit(SIGNAL_ACCOUNT_STANDING_STATE, {
      userId: 7,
      accountStanding: wireStanding({ shown: 'erasing' }),
      accountErasure: { ...erasure, refusals: [refused[1]] },
    })
    expect(card.erasure.get()?.refusals).toEqual([refused[1]])
    emit(SIGNAL_ACCOUNT_STANDING_STATE, {
      userId: 7,
      accountStanding: wireStanding({ shown: 'erasing' }),
      accountErasure: { ...erasure, refusals: [] },
    })
    expect(card.erasure.get()).toEqual(erasure)
    card.dispose()
  })

  it('drops malformed or hidden refusals one at a time and reads a missing member as none', () => {
    const next = { userId: 9, table: 'hilos_access_log' }
    const withoutRefusals = {
      startedAt: erasure.startedAt,
      parts: erasure.parts,
      waits: erasure.waits,
    }
    expect(
      readHilosAccountErasure({
        ...erasure,
        refusals: [
          { userId: 7, table: null, future: true },
          { userId: 8, table: 5 },
          { userId: 8 },
          { userId: HIDDEN_VALUE, table: 'hilos_access_log' },
          null,
          next,
        ],
      })?.refusals,
    ).toEqual([{ userId: 7, table: null }, next])
    expect(readHilosAccountErasure(withoutRefusals)).toEqual(erasure)
    expect(readHilosAccountErasure({ ...erasure, refusals: {} })).toBeNull()
  })

  it('restarts without duplicate subscriptions and forgets both values on dispose', () => {
    const { scopes } = userStore()
    const page = scopes.page()!
    const { connection, emit } = frameConnection()
    const card = createHilosUserStanding({ scopes, connection })
    const changed = vi.fn()
    const standingChanged = vi.fn()
    const offErasure = subscribeSignal(card.erasure, changed)
    const offStanding = subscribeSignal(card.standing, standingChanged)
    card.start()
    card.start()

    page.data.set(HILOS_USER_ERASURE_SECTION, erasure)
    expect(changed).toHaveBeenCalledTimes(1)
    page.data.set(
      HILOS_USER_STANDING_SECTION,
      wireStanding({ shown: 'erasing' }),
    )
    expect(standingChanged).toHaveBeenCalledTimes(1)
    emit(SIGNAL_ACCOUNT_STANDING_STATE, {
      userId: 7,
      accountStanding: wireStanding({ shown: 'erasing' }),
      accountErasure: { ...erasure, waits: [] },
    })
    expect(changed).toHaveBeenCalledTimes(2)
    expect(standingChanged).toHaveBeenCalledTimes(2)

    card.dispose()
    expect(card.erasure.get()).toBeNull()
    expect(card.standing.get()).toBeNull()
    changed.mockClear()
    standingChanged.mockClear()
    page.data.set(HILOS_USER_ERASURE_SECTION, { ...erasure, parts: [] })
    page.data.set(HILOS_USER_STANDING_SECTION, wireStanding())
    emit(SIGNAL_ACCOUNT_STANDING_STATE, {
      userId: 7,
      accountStanding: wireStanding({ shown: 'erasing' }),
      accountErasure: erasure,
    })
    expect(changed).not.toHaveBeenCalled()
    expect(standingChanged).not.toHaveBeenCalled()
    expect(card.erasure.get()).toBeNull()
    expect(card.standing.get()).toBeNull()

    card.start()
    expect(card.erasure.get()).toEqual({ ...erasure, parts: [] })
    expect(card.standing.get()?.shown).toBe('none')
    card.dispose()
    offErasure()
    offStanding()
  })
})

describe('account merge progress on the user card', () => {
  const releases: (() => void)[] = []
  beforeEach(() => {
    const scopes = new ScopeManager()
    scopes.session.data.set('currentUser', { type: USER_ENTITY_TYPE, id: 99 })
    scopes.session.entities.upsert(
      { type: USER_ENTITY_TYPE, id: 99 },
      { id: 99, admin: true },
    )
    releases.push(bindAdminAccess(scopes))
  })
  afterEach(() => {
    for (const release of releases.splice(0).reverse()) release()
  })

  const merge = {
    operationId: 41,
    survivorUserId: 7,
    loserUserId: 8,
    state: 'preparing',
    stage: 'preparing',
    outcome: null,
    given: true,
    received: false,
    choice: {
      passwordFate: 'loser',
      secondFactorFate: 'both',
      expectedSurvivorHasSecondFactor: true,
      expectedLoserHasSecondFactor: true,
    },
    refusal: null,
    parts: [{ participant: 'profile', owner: 'user', userId: 7, done: false }],
    waits: [{ participant: 'sessions', userId: 8 }],
  } satisfies HilosAccountMergeProgress

  describe('administrator snapshot and live frames', () => {
    it('carries optional unknown merge data through the eager protocol schema', () => {
      const frame = { userId: 7, accountStanding: wireStanding() }
      expect(accountStandingStateSchema.parse(frame)).toEqual(frame)
      for (const accountMerge of [merge, null, HIDDEN_VALUE, 'unreadable']) {
        expect(
          accountStandingStateSchema.parse({ ...frame, accountMerge }),
        ).toEqual({ ...frame, accountMerge })
      }
    })

    it('reads the initial section, section changes and full live replacements', () => {
      const { scopes } = userStore()
      const page = scopes.page()!
      page.tables.upsert('userDetail', 7, { users: { type: 'user', id: 7 } })
      const { connection, emit } = frameConnection()
      const card = createHilosUserStanding({ scopes, connection })
      expect(HILOS_USER_MERGE_SECTION).toBe('accountMerge')
      expect(card.merge.get()).toBeNull()
      page.data.set(HILOS_USER_MERGE_SECTION, merge)
      page.data.set(HILOS_USER_STANDING_SECTION, wireStanding())
      card.start()
      expect(card.merge.get()).toEqual(merge)

      const waiting = { ...merge, state: 'wait', parts: [] }
      page.data.set(HILOS_USER_MERGE_SECTION, waiting)
      expect(card.merge.get()).toEqual(waiting)

      const refused = {
        ...merge,
        state: 'refusal',
        refusal: { code: 'occupied', reason: 'Wait for the other operation.' },
      }
      emit(SIGNAL_ACCOUNT_STANDING_STATE, {
        userId: 7,
        accountStanding: wireStanding({ shown: 'blocked', blocked: true }),
        accountMerge: refused,
      })
      expect(card.merge.get()).toEqual(refused)
      expect(card.standing.get()?.shown).toBe('blocked')

      const ended = {
        ...merge,
        state: 'end',
        stage: 'go',
        outcome: 'completed',
        received: true,
        parts: [],
        waits: [],
      }
      emit(SIGNAL_ACCOUNT_STANDING_STATE, {
        userId: 7,
        accountStanding: wireStanding(),
        accountMerge: ended,
      })
      expect(card.merge.get()).toEqual(ended)
      expect(card.standing.get()?.shown).toBe('none')
      card.dispose()
    })
  })

  describe('merge row progress', () => {
    it('reads only merge bars with the existing strict parser and follows replacement and matching end', () => {
      const { scopes, users } = userStore()
      const table = createHilosUsersTable({
        scopes,
        users,
      } as HilosUsersContext)
      const controller = table.controller
      const bar = {
        scope: 'row' as const,
        progressKey: HILOS_USERS_MERGE_PROGRESS_KEY,
        rowKey: '7',
        current: 1,
        total: 1,
        detail: merge,
      }
      expect(HILOS_USERS_MERGE_PROGRESS_KEY).toBe('hilos-account-merge')
      expect(table.merges.get().size).toBe(0)
      controller.ingestProgress(bar)
      controller.ingestProgress({
        ...bar,
        rowKey: '8',
        detail: { ...merge, given: 'true' },
      })
      controller.ingestProgress({
        ...bar,
        rowKey: '9',
        progressKey: 'other-work',
      })
      expect([...table.merges.get()]).toEqual([['7', merge]])
      expect(table.merges.get().get('7')?.state).toBe('preparing')
      expect(table.erasures.get().size).toBe(0)
      controller.ingestProgress({
        ...bar,
        detail: {
          ...merge,
          parts: [{ ...merge.parts[0], userId: HIDDEN_VALUE }],
          choice: HIDDEN_VALUE,
        },
      })
      expect(table.merges.get().get('7')).toMatchObject({
        choice: null,
        parts: [{ ...merge.parts[0], userId: null }],
      })

      const erasure = {
        ...bar,
        progressKey: HILOS_USERS_ERASURE_PROGRESS_KEY,
        detail: { startedAt: 1_800_000_000_000, parts: [], waits: [] },
      }
      controller.ingestProgress(erasure)
      expect(table.merges.get().size).toBe(0)
      expect(table.erasures.get().has('7')).toBe(true)
      controller.ingestProgress({ ...bar, ended: true })
      expect(table.erasures.get().has('7')).toBe(true)
      controller.ingestProgress(bar)
      controller.ingestProgress({ ...erasure, ended: true })
      expect(table.merges.get().get('7')).toEqual(merge)
      controller.ingestProgress({ ...bar, ended: true })
      expect(table.merges.get().size).toBe(0)
      table.dispose()
      controller.dispose()
    })
  })

  describe('viewer privacy', () => {
    const hidden = {
      ...merge,
      operationId: HIDDEN_VALUE,
      survivorUserId: HIDDEN_VALUE,
      loserUserId: HIDDEN_VALUE,
      stage: HIDDEN_VALUE,
      outcome: HIDDEN_VALUE,
      choice: HIDDEN_VALUE,
      refusal: HIDDEN_VALUE,
      parts: [{ ...merge.parts[0], userId: HIDDEN_VALUE }],
      waits: [{ ...merge.waits[0], userId: HIDDEN_VALUE }],
    }
    const visible = {
      ...merge,
      operationId: null,
      survivorUserId: null,
      loserUserId: null,
      stage: null,
      outcome: null,
      choice: null,
      refusal: null,
      parts: [{ ...merge.parts[0], userId: null }],
      waits: [{ ...merge.waits[0], userId: null }],
    }

    function liveCard() {
      const { scopes } = userStore()
      const page = scopes.page()!
      page.tables.upsert('userDetail', 7, {
        users: { type: USER_ENTITY_TYPE, id: 7 },
      })
      scopes.session.data.set('currentUser', { type: USER_ENTITY_TYPE, id: 99 })
      function access(admin: boolean, viewMode = true): void {
        scopes.session.data.set('adminViewMode', viewMode)
        scopes.session.entities.upsert(
          { type: USER_ENTITY_TYPE, id: 99 },
          { id: 99, admin },
        )
      }
      access(true)
      releases.push(bindAdminAccess(scopes))
      const { connection, emit } = frameConnection()
      const card = createHilosUserStanding({ scopes, connection })
      const refused = {
        ...merge,
        state: 'refusal',
        refusal: {
          code: 'occupied',
          reason: 'The source account is reserved.',
        },
      }
      page.data.set(HILOS_USER_MERGE_SECTION, refused)
      card.start()
      releases.push(() => card.dispose())
      return {
        scopes,
        page,
        card,
        access,
        refused,
        frame(raw: unknown, userId = 7): void {
          emit(SIGNAL_ACCOUNT_STANDING_STATE, {
            userId,
            accountStanding: wireStanding(),
            accountMerge: raw,
          })
        },
      }
    }

    it.each(['session first', 'page first'])(
      'forgets private progress with %s and waits for fresh full progress after regrant',
      (order) => {
        const world = liveCard()
        expect(world.card.merge.get()).toEqual(world.refused)
        if (order === 'page first') world.frame(hidden)
        world.access(false)
        if (order === 'session first') {
          expect(world.card.merge.get()).toBeNull()
          world.frame(hidden)
        }
        expect(world.card.merge.get()).toEqual(visible)
        world.frame(world.refused)
        expect(world.card.merge.get()).toBeNull()
        world.frame(hidden)
        expect(world.card.merge.get()).toEqual(visible)
        world.access(true)
        expect(world.card.merge.get()).toBeNull()
        world.page.data.set(HILOS_USER_MERGE_SECTION, { ...merge })
        expect(world.card.merge.get()).toEqual(merge)
      },
    )

    it('does not revive a private snapshot after a downgrade without a replacement', () => {
      const world = liveCard()
      world.access(false)
      world.access(true)
      expect(world.card.merge.get()).toBeNull()
      world.frame(merge)
      expect(world.card.merge.get()).toEqual(merge)
      world.access(false, false)
      expect(world.card.merge.get()).toBeNull()
      world.frame(merge)
      world.frame(hidden)
      expect(world.card.merge.get()).toBeNull()
      world.access(true)
      expect(world.card.merge.get()).toBeNull()
      world.frame(merge)
      expect(world.card.merge.get()).toEqual(merge)
    })

    describe.each([true, false])(
      'restart freshness with admin view mode %s',
      (viewMode) => {
        it.each([
          { lifecycle: 'start', replacement: 'none' },
          { lifecycle: 'start', replacement: 'before downgrade' },
          { lifecycle: 'start', replacement: 'after downgrade' },
          { lifecycle: 'dispose/start', replacement: 'none' },
          { lifecycle: 'dispose/start', replacement: 'before downgrade' },
          { lifecycle: 'dispose/start', replacement: 'after downgrade' },
        ])(
          'keeps the old page snapshot forgotten across $lifecycle (hidden replacement: $replacement)',
          ({ lifecycle, replacement }) => {
            const world = liveCard()
            if (replacement === 'before downgrade') world.frame(hidden)
            world.access(false, viewMode)
            if (replacement === 'after downgrade') world.frame(hidden)
            expect(world.card.merge.get()).toEqual(
              replacement !== 'none' && viewMode ? visible : null,
            )
            expect(world.page.data.signal(HILOS_USER_MERGE_SECTION).get()).toBe(
              world.refused,
            )
            world.access(true)
            expect(world.card.merge.get()).toBeNull()
            if (lifecycle === 'dispose/start') world.card.dispose()
            world.card.start()
            expect(world.card.merge.get()).toBeNull()

            world.frame(world.refused, 8)
            expect(world.card.merge.get()).toBeNull()
            const resumed = { ...merge, operationId: 42, state: 'wait' }
            world.frame(resumed)
            expect(world.card.merge.get()).toEqual(resumed)
            world.card.start()
            expect(world.card.merge.get()).toEqual(resumed)
            world.card.dispose()
            world.card.start()
            expect(world.card.merge.get()).toBeNull()
            world.page.data.set(HILOS_USER_MERGE_SECTION, { ...merge })
            expect(world.card.merge.get()).toEqual(merge)

            world.access(false, viewMode)
            world.access(true)
            world.card.dispose()
            world.page.data.set(HILOS_USER_MERGE_SECTION, resumed)
            world.card.start()
            expect(world.card.merge.get()).toEqual(resumed)
          },
        )
      },
    )

    it.each(['before start', 'after start'])(
      'accepts a new scope and its first row when data arrives %s',
      (delivery) => {
        const world = liveCard()
        world.access(false)
        world.access(true)
        world.card.dispose()
        const page = world.scopes.openPage(HilosPages.USER)
        if (delivery === 'after start') world.card.start()
        ingest(page, {
          data: { [HILOS_USER_MERGE_SECTION]: world.refused },
          tables: { userDetail: { rows: [{ rowKey: '8', slots: {} }] } },
        })
        if (delivery === 'before start') world.card.start()
        expect(world.card.merge.get()).toEqual(world.refused)
        world.frame(merge)
        expect(world.card.merge.get()).toEqual(world.refused)
        world.frame(merge, 8)
        expect(world.card.merge.get()).toEqual(merge)
      },
    )

    it('clears the shown person and releases access and person subscriptions on dispose', () => {
      const world = liveCard()
      world.page.tables.delete('userDetail', 7)
      world.page.tables.upsert('userDetail', 8, {
        users: { type: USER_ENTITY_TYPE, id: 8 },
      })
      expect(world.card.merge.get()).toBeNull()
      world.frame(world.refused)
      expect(world.card.merge.get()).toBeNull()
      world.frame(merge, 8)
      expect(world.card.merge.get()).toEqual(merge)
      world.card.dispose()
      const changed = vi.fn()
      releases.push(subscribeSignal(world.card.merge, changed))
      world.access(false)
      world.access(true)
      world.frame(merge, 8)
      world.page.data.set(HILOS_USER_MERGE_SECTION, { ...merge })
      world.page.tables.delete('userDetail', 8)
      expect(changed).not.toHaveBeenCalled()
      expect(world.card.merge.get()).toBeNull()
    })

    it('adopts the new page source when its data precedes its first detail row', () => {
      const world = liveCard()
      const page = world.scopes.openPage(HilosPages.USER)
      expect(world.card.merge.get()).toBeNull()
      const resumed = { ...merge, operationId: 42, state: 'wait' }
      ingest(page, {
        data: { [HILOS_USER_MERGE_SECTION]: resumed },
        tables: { userDetail: { rows: [{ rowKey: '8', slots: {} }] } },
      })
      expect(world.card.merge.get()).toEqual(resumed)
      world.frame(world.refused)
      expect(world.card.merge.get()).toEqual(resumed)
      world.frame({ ...resumed, received: true }, 8)
      expect(world.card.merge.get()).toEqual({ ...resumed, received: true })
    })

    it('keeps common progress and parts in snapshots and live frames', () => {
      const { scopes } = userStore()
      scopes.page()!.tables.upsert('userDetail', 7, {
        users: { type: 'user', id: 7 },
      })
      const { connection, emit } = frameConnection()
      const card = createHilosUserStanding({ scopes, connection })
      scopes.page()!.data.set(HILOS_USER_MERGE_SECTION, hidden)
      card.start()
      expect(card.merge.get()).toEqual(visible)
      emit(SIGNAL_ACCOUNT_STANDING_STATE, {
        userId: 7,
        accountStanding: HIDDEN_VALUE,
        accountMerge: { ...hidden, state: 'end', received: true },
      })
      expect(card.merge.get()).toEqual({
        ...visible,
        state: 'end',
        received: true,
      })
      expect(card.standing.get()).toBeNull()
      card.dispose()
    })

    it('normalizes individually hidden choice fields without inferring choices', () => {
      expect(
        readHilosAccountMerge({
          ...merge,
          choice: {
            ...merge.choice,
            passwordFate: HIDDEN_VALUE,
            expectedLoserHasSecondFactor: HIDDEN_VALUE,
          },
        })?.choice,
      ).toEqual({
        ...merge.choice,
        passwordFate: null,
        expectedLoserHasSecondFactor: null,
      })
      expect(readHilosAccountMerge(HIDDEN_VALUE)).toBeNull()
    })
  })

  describe('strict parsing, independent entries and tuple deduplication', () => {
    it('rejects malformed envelopes without coercing numbers or flags', () => {
      const invalid: unknown[] = [null, undefined, [], HIDDEN_VALUE, {}]
      for (const key of ['operationId', 'survivorUserId', 'loserUserId']) {
        for (const value of ['7', 0, -1, 1.5, NaN, Infinity, 2 ** 53, true]) {
          invalid.push({ ...merge, [key]: value })
        }
      }
      for (const [key, value] of [
        ['state', 'completed'],
        ['state', HIDDEN_VALUE],
        ['stage', 'finished'],
        ['outcome', 'success'],
        ['given', 1],
        ['received', 'false'],
        ['parts', null],
        ['waits', {}],
        ['choice', {}],
        ['choice', { ...merge.choice, expectedSurvivorHasSecondFactor: 1 }],
        ['choice', { ...merge.choice, passwordFate: 'both' }],
        ['choice', { ...merge.choice, secondFactorFate: 'loser' }],
        ['refusal', { code: 'future_code', reason: 'Future reason' }],
        ['refusal', { code: 'occupied', reason: 5 }],
      ]) {
        invalid.push({ ...merge, [key as string]: value })
      }
      for (const key of Object.keys(merge)) {
        const missing: Record<string, unknown> = { ...merge }
        delete missing[key]
        invalid.push(missing)
      }
      for (const raw of invalid) {
        expect(readHilosAccountMerge(raw)).toBeNull()
      }
    })

    it('drops only invalid entries and deduplicates the complete part and wait tuple', () => {
      const part = merge.parts[0]!
      const wait = merge.waits[0]!
      const otherOwner = { ...part, owner: 'session' }
      const otherPerson = { ...part, userId: 8 }
      const otherWait = { ...wait, userId: 7 }
      expect(
        readHilosAccountMerge({
          ...merge,
          parts: [
            null,
            { ...part, done: 'false' },
            { ...part, userId: '7' },
            { ...part, userId: 0 },
            { ...part, userId: -1 },
            { ...part, userId: 1.5 },
            { ...part, owner: HIDDEN_VALUE },
            part,
            { ...part, done: true },
            otherOwner,
            otherPerson,
          ],
          waits: [
            HIDDEN_VALUE,
            { ...wait, userId: '8' },
            { ...wait, userId: 0 },
            { ...wait, userId: 1.5 },
            { ...wait, participant: null },
            wait,
            { ...wait },
            otherWait,
          ],
        }),
      ).toEqual({
        ...merge,
        parts: [part, otherOwner, otherPerson],
        waits: [wait, otherWait],
      })
    })

    it('returns only declared fields at every boundary', () => {
      expect(
        readHilosAccountMerge({
          ...merge,
          future: 'extra',
          choice: { ...merge.choice, future: true },
          parts: [{ ...merge.parts[0], future: true }],
          waits: [{ ...merge.waits[0], future: true }],
          refusal: { code: 'occupied', reason: 'Try later.', future: true },
        }),
      ).toEqual({
        ...merge,
        refusal: { code: 'occupied', reason: 'Try later.' },
      })
      expect(readHilosAccountMerge({ ...merge, parts: [], waits: [] })).toEqual(
        { ...merge, parts: [], waits: [] },
      )
    })
  })

  describe('the shown person', () => {
    it('ignores unrelated signals and late frames naming another card', () => {
      const { scopes } = userStore()
      const page = scopes.page()!
      page.tables.upsert('userDetail', 7, { users: { type: 'user', id: 7 } })
      page.data.set(HILOS_USER_MERGE_SECTION, merge)
      page.data.set(HILOS_USER_STANDING_SECTION, wireStanding())
      const { connection, emit } = frameConnection()
      const card = createHilosUserStanding({ scopes, connection })
      card.start()
      for (const [type, userId] of [
        [SIGNAL_ACCOUNT_STANDING_STATE, 8],
        ['unrelated_signal', 7],
        [SIGNAL_ACCOUNT_STANDING_STATE, '7'],
      ] as const) {
        emit(type, {
          userId,
          accountStanding: wireStanding({ shown: 'blocked', blocked: true }),
          accountMerge: null,
        })
        expect(card.merge.get()).toEqual(merge)
        expect(card.standing.get()?.shown).toBe('none')
      }
      emit(SIGNAL_ACCOUNT_STANDING_STATE, {
        userId: 7,
        accountStanding: wireStanding(),
        accountMerge: null,
      })
      expect(card.merge.get()).toBeNull()
      card.dispose()
    })
  })

  describe('subscription lifecycle and a fresh page', () => {
    it('restarts without duplicate listeners and clears memory and subscriptions on dispose', () => {
      const { scopes } = userStore()
      const page = scopes.page()!
      page.tables.upsert('userDetail', 7, { users: { type: 'user', id: 7 } })
      const { connection, emit } = frameConnection()
      const card = createHilosUserStanding({ scopes, connection })
      const changed = vi.fn()
      const off = subscribeSignal(card.merge, changed)
      card.start()
      card.start()
      page.data.set(HILOS_USER_MERGE_SECTION, merge)
      expect(changed).toHaveBeenCalledTimes(1)
      emit(SIGNAL_ACCOUNT_STANDING_STATE, {
        userId: 7,
        accountStanding: wireStanding(),
        accountMerge: { ...merge, waits: [] },
      })
      expect(changed).toHaveBeenCalledTimes(2)
      card.start()
      expect(card.merge.get()).toEqual({ ...merge, waits: [] })
      expect(changed).toHaveBeenCalledTimes(2)
      card.dispose()
      expect(card.merge.get()).toBeNull()
      changed.mockClear()
      page.data.set(HILOS_USER_MERGE_SECTION, { ...merge, parts: [] })
      emit(SIGNAL_ACCOUNT_STANDING_STATE, {
        userId: 7,
        accountStanding: wireStanding(),
        accountMerge: merge,
      })
      expect(changed).not.toHaveBeenCalled()
      expect(card.merge.get()).toBeNull()
      card.start()
      expect(card.merge.get()).toEqual({ ...merge, parts: [] })
      card.dispose()
      off()
    })

    it('reads a new page snapshot after re-subscribe and on a fresh mount', () => {
      const { scopes } = userStore()
      const { connection, emit } = frameConnection()
      const card = createHilosUserStanding({ scopes, connection })
      scopes.page()!.tables.upsert('userDetail', 7, {
        users: { type: 'user', id: 7 },
      })
      scopes.page()!.data.set(HILOS_USER_MERGE_SECTION, merge)
      card.start()
      const page = scopes.openPage(HilosPages.USER)
      expect(card.merge.get()).toBeNull()
      for (const late of [
        merge,
        { ...merge, state: 'end', stage: 'go', outcome: 'completed' },
      ]) {
        emit(SIGNAL_ACCOUNT_STANDING_STATE, {
          userId: 7,
          accountStanding: wireStanding(),
          accountMerge: late,
        })
        expect(card.merge.get()).toBeNull()
      }
      page.tables.upsert('userDetail', 8, { users: { type: 'user', id: 8 } })
      const resumed = { ...merge, operationId: 42, state: 'wait' }
      page.data.set(HILOS_USER_MERGE_SECTION, resumed)
      expect(card.merge.get()).toEqual(resumed)
      emit(SIGNAL_ACCOUNT_STANDING_STATE, {
        userId: 7,
        accountStanding: wireStanding(),
        accountMerge: merge,
      })
      expect(card.merge.get()).toEqual(resumed)
      const received = { ...resumed, received: true }
      emit(SIGNAL_ACCOUNT_STANDING_STATE, {
        userId: 8,
        accountStanding: wireStanding(),
        accountMerge: received,
      })
      expect(card.merge.get()).toEqual(received)
      card.dispose()

      const fresh = createHilosUserStanding({ scopes, connection })
      fresh.start()
      expect(fresh.merge.get()).toEqual(resumed)
      emit(SIGNAL_ACCOUNT_STANDING_STATE, {
        userId: 8,
        accountStanding: wireStanding(),
      })
      expect(fresh.merge.get()).toBeNull()
      for (const raw of [null, undefined, HIDDEN_VALUE, { parts: [] }]) {
        page.data.set(HILOS_USER_MERGE_SECTION, merge)
        page.data.set(HILOS_USER_MERGE_SECTION, raw)
        expect(fresh.merge.get()).toBeNull()
        page.data.set(HILOS_USER_MERGE_SECTION, merge)
        emit(SIGNAL_ACCOUNT_STANDING_STATE, {
          userId: 8,
          accountStanding: wireStanding(),
          accountMerge: raw,
        })
        expect(fresh.merge.get()).toBeNull()
      }
      fresh.dispose()
    })
  })

  describe('card availability alongside operation progress', () => {
    it('accepts the unknown optional protocol block and reads the first page and full live replacements', () => {
      const { scopes } = userStore()
      const page = scopes.page()!
      page.tables.upsert('userDetail', 7, {})
      const { connection, emit } = frameConnection()
      const card = createHilosUserStanding({ scopes, connection })
      const available = { reserved: false, available: true }
      const held = { reserved: true, available: false }
      const changed = vi.fn()
      const off = subscribeSignal(card.mergeAvailability, changed)
      expect(card.mergeAvailability.get()).toBeNull()
      page.data.set(HILOS_USER_MERGE_AVAILABILITY_SECTION, available)
      page.data.set(HILOS_USER_MERGE_SECTION, merge)
      card.start()
      expect(card.mergeAvailability.get()).toEqual(available)
      page.data.set(HILOS_USER_MERGE_AVAILABILITY_SECTION, held)
      expect(card.mergeAvailability.get()).toEqual(held)
      changed.mockClear()
      const frame = {
        userId: 7,
        accountStanding: wireStanding(),
        accountMerge: merge,
      }
      for (const raw of [
        available,
        null,
        HIDDEN_VALUE,
        'invalid',
        { reserved: true, available: true },
        undefined,
      ]) {
        const wire = { ...frame, accountMergeAvailability: raw }
        expect(accountStandingStateSchema.parse(wire)).toEqual(wire)
        emit(SIGNAL_ACCOUNT_STANDING_STATE, wire)
        expect(card.mergeAvailability.get()).toEqual(
          raw === available ? available : null,
        )
        expect(card.merge.get()).toEqual(merge)
        expect(card.standing.get()?.shown).toBe('none')
      }
      emit(SIGNAL_ACCOUNT_STANDING_STATE, {
        ...frame,
        accountMergeAvailability: held,
      })
      expect(card.mergeAvailability.get()).toEqual(held)
      expect(changed).toHaveBeenCalled()
      emit(SIGNAL_ACCOUNT_STANDING_STATE, frame)
      expect(card.mergeAvailability.get()).toBeNull()
      card.dispose()
      off()
    })

    it('keeps stale and deleted cards empty, restarts from fresh sections and disconnects on dispose', () => {
      const { scopes } = userStore()
      const { connection, emit } = frameConnection()
      const card = createHilosUserStanding({ scopes, connection })
      const available = { reserved: false, available: true }
      const held = { reserved: true, available: false }
      const frame = (userId: number, availability: unknown): void =>
        emit(SIGNAL_ACCOUNT_STANDING_STATE, {
          userId,
          accountStanding: wireStanding(),
          accountMergeAvailability: availability,
        })
      scopes.page()!.tables.upsert('userDetail', 7, {})
      scopes.page()!.data.set(HILOS_USER_MERGE_AVAILABILITY_SECTION, available)
      card.start()
      card.start()
      const changed = vi.fn()
      const off = subscribeSignal(card.mergeAvailability, changed)
      frame(7, held)
      expect(changed).toHaveBeenCalledTimes(1)
      const page = scopes.openPage(HilosPages.USER)
      expect(card.mergeAvailability.get()).toBeNull()
      frame(7, available)
      expect(card.mergeAvailability.get()).toBeNull()
      page.tables.upsert('userDetail', 8, {})
      page.data.set(HILOS_USER_MERGE_AVAILABILITY_SECTION, held)
      frame(7, available)
      expect(card.mergeAvailability.get()).toEqual(held)
      frame(8, available)
      expect(card.mergeAvailability.get()).toEqual(available)
      card.start()
      expect(card.mergeAvailability.get()).toEqual(held)
      card.dispose()
      expect(card.mergeAvailability.get()).toBeNull()
      changed.mockClear()
      page.data.set(HILOS_USER_MERGE_AVAILABILITY_SECTION, available)
      frame(8, held)
      expect(changed).not.toHaveBeenCalled()
      card.start()
      expect(card.mergeAvailability.get()).toEqual(available)
      page.tables.delete('userDetail', 8)
      page.data.set(HILOS_USER_MERGE_AVAILABILITY_SECTION, null)
      frame(8, held)
      expect(card.mergeAvailability.get()).toBeNull()
      card.dispose()
      off()
    })
  })

  describe('server reasons and explicit terminal outcomes', () => {
    it.each<HilosAccountMergeRefusal['code']>([
      'missing',
      'survivor_merged',
      'loser_merged',
      'being_deleted',
      'occupied',
      'password_fate_required',
      'protection_changed',
      'second_factor_fate_required',
      'loser_without_second_factor',
      'survivor_without_second_factor',
      'loser_pending_removal',
      'survivor_pending_removal',
    ])('preserves the received reason for %s verbatim', (code) => {
      const refusal = {
        code,
        reason: '  Сервер: выберите защиту заново.\nKeep these words.  ',
      }
      expect(
        readHilosAccountMerge({ ...merge, state: 'refusal', refusal })?.refusal,
      ).toEqual(refusal)
    })

    it('never infers completion from end, flags, null or hidden outcome', () => {
      for (const outcome of ['not_started', null, HIDDEN_VALUE, 'completed']) {
        const read = readHilosAccountMerge({
          ...merge,
          state: 'end',
          received: true,
          outcome,
        })
        expect(read?.state).toBe('end')
        expect(read?.outcome).toBe(outcome === HIDDEN_VALUE ? null : outcome)
        expect(read?.outcome === 'completed').toBe(outcome === 'completed')
      }
    })
  })
})

describe('hilosUserLifecycleSections with a standing (HIL-945)', () => {
  const detail: HilosUserDetailRow = {
    id: 5,
    name: 'Maria',
    lastActivity: null,
    timeZone: null,
    presence: 'online',
    onlineSessionCount: 1,
    openSessionCount: null,
    hasPassword: true,
    hasSecondFactor: false,
    admin: false,
    block: false,
    deletionEffectiveAt: null,
    deletionGraceDays: null,
    unverifiedPasswordAddress: null,
    merged: false,
    mergeAvailability: null,
  }

  it('reads the block and the deletion from the verdict rather than the row', () => {
    const now = 1_000_000
    const sections = hilosUserLifecycleSections(
      detail,
      99,
      30,
      now,
      readStanding({
        shown: 'blocked',
        blocked: true,
        deletionEffectiveAt: now + 3 * DAY_MS - 60_000,
      }),
    )
    const access = sections.find((section) => section.key === 'access')

    expect(access?.rows.map((row) => [row.key, row.state, row.choice])).toEqual(
      [
        ['block', true, 'unblock'],
        ['deletion', true, 'cancelDeletion'],
      ],
    )
    expect(access?.rows[1]?.hint).toContain('3 days left')
  })

  it('falls back to the row while the card has no verdict', () => {
    const sections = hilosUserLifecycleSections(
      { ...detail, block: true },
      99,
      30,
      0,
      null,
    )

    expect(
      sections.find((section) => section.key === 'access')?.rows[0]?.state,
    ).toBe(true)
  })

  it('keeps deletion enabled and formats hidden graceDays as Hidden in the prompt', () => {
    const sections = hilosUserLifecycleSections(
      detail,
      99,
      HIDDEN_VALUE,
      0,
      null,
    )
    const deletion = sections
      .find((section) => section.key === 'access')
      ?.rows.find((row) => row.key === 'deletion')

    expect(deletion?.disabled).toBe(false)

    const prompt = hilosUserLifecyclePrompt(detail, 'delete', HIDDEN_VALUE)
    expect(prompt.paragraphs[0]).toContain('After Hidden the account')
  })
})

describe('hilosUserFrozenRow (HIL-945)', () => {
  const lapsed = [
    { document: 'terms', deadline: '2026-09-01' },
    { document: 'privacy', deadline: '2026-09-15' },
  ] as const

  it('is absent while the card has no verdict', () => {
    expect(hilosUserFrozenRow(null)).toBeNull()
  })

  it('names every lapsed document and its day while frozen', () => {
    expect(
      hilosUserFrozenRow(
        readStanding({ shown: 'frozen', frozen: true, lapsed: [...lapsed] }),
      ),
    ).toEqual({
      key: 'frozen',
      title: 'Frozen',
      state: true,
      hint: null,
      lapsed: [
        'Terms of use — deadline passed 01.09.2026',
        'Privacy policy — deadline passed 15.09.2026',
      ],
    })
  })

  it('says "reminders only" past a deadline under the reminding setting', () => {
    expect(
      hilosUserFrozenRow(readStanding({ lapsed: [lapsed[0]] })),
    ).toMatchObject({
      state: false,
      hint: 'Past deadline — reminders only',
      lapsed: ['Terms of use — deadline passed 01.09.2026'],
    })
  })

  it('says "Not frozen" with nothing lapsed', () => {
    expect(hilosUserFrozenRow(readStanding())).toMatchObject({
      state: false,
      hint: 'Not frozen',
      lapsed: [],
    })
  })
})

describe('hilosStandingBadge (HIL-945)', () => {
  it('shows one badge for the standing shown, in the shell colors', () => {
    expect(hilosStandingBadge('none')).toBeNull()
    expect(hilosStandingBadge('blocked')).toEqual({
      label: 'Blocked',
      tone: 'danger',
      icon: 'bi-slash-circle',
    })
    expect(hilosStandingBadge('frozen')).toEqual({
      label: 'Frozen',
      tone: 'info',
      icon: 'bi-snow',
    })
    expect(hilosStandingBadge('deletion_scheduled')).toEqual({
      label: 'Deletion scheduled',
      tone: 'warning',
      icon: 'bi-trash',
    })
    expect(hilosStandingBadge('merged')).toEqual({
      label: 'Merged',
      tone: 'secondary',
      icon: 'bi-sign-merge-left',
    })
    expect(hilosStandingBadge('erasing')).toEqual({
      label: 'Being deleted',
      tone: 'danger',
      icon: 'bi-trash',
    })
  })
})

describe('a presence in doubt (HIL-1566)', () => {
  it('keeps each of the three presences and reads anything else as offline', () => {
    expect(toHilosPresence('online')).toBe('online')
    expect(toHilosPresence('probably_offline')).toBe('probably_offline')
    expect(toHilosPresence('offline')).toBe('offline')
    expect(toHilosPresence('probably offline')).toBe('offline')
    expect(toHilosPresence('away')).toBe('offline')
    expect(toHilosPresence(undefined)).toBe('offline')
    expect(toHilosPresence({ _hidden: true })).toBe('offline')
  })

  it('says every presence in words and a doubt in the warning tone', () => {
    expect(hilosPresenceBadge('online')).toEqual({
      label: 'online',
      tone: 'success',
    })
    expect(hilosPresenceBadge('probably_offline')).toEqual({
      label: 'probably offline',
      tone: 'warning',
    })
    expect(hilosPresenceBadge('offline')).toEqual({
      label: 'offline',
      tone: 'secondary',
    })
    const labels = (['online', 'probably_offline', 'offline'] as const).map(
      (presence) => hilosPresenceBadge(presence).label,
    )
    for (const label of labels) {
      expect(HILOS_PRESENCE_WIDEST_LABEL.length).toBeGreaterThanOrEqual(
        label.length,
      )
    }
    expect(labels).toContain(HILOS_PRESENCE_WIDEST_LABEL)
  })

  it('reads a doubt off the people row and counts the doubted connections still', () => {
    const { scopes, users } = userStore()
    const page = scopes.page()!
    const ref = { type: 'user', id: 4 }
    page.entities.upsert(ref, { id: 4, name: 'Olena', lastActivity: null })
    page.tables.upsert('hilosUsers', 4, {
      users: ref,
      connections: { presence: 'probably_offline', onlineSessionCount: 2 },
    })
    const rows = scopes.pageTableSignal('hilosUsers')

    expect(resolveHilosUserRow(rows.get()[0], users)).toMatchObject({
      presence: 'probably_offline',
      onlineSessionCount: 2,
      lastActivity: null,
    })
  })

  it('follows the card from its first answer through every live change', () => {
    const { scopes, users } = userStore()
    const page = scopes.page()!
    const ref = { type: 'user', id: 1 }
    page.entities.upsert(ref, { id: 1, name: 'Alice', lastActivity: null })
    const connections = (
      presence: string,
      onlineSessionCount: number,
      openSessionCount: number | null,
    ) => {
      page.tables.upsert('userDetail', 1, {
        users: ref,
        connections: { presence, onlineSessionCount, openSessionCount },
      })
    }
    connections('probably_offline', 1, null)
    const detail = createHilosUserDetail({ scopes, users } as HilosUsersContext)

    expect(detail.get()).toMatchObject({
      presence: 'probably_offline',
      onlineSessionCount: 1,
      openSessionCount: null,
    })
    connections('online', 2, 1)
    expect(detail.get()).toMatchObject({
      presence: 'online',
      onlineSessionCount: 2,
      openSessionCount: 1,
    })
    connections('probably_offline', 2, 2)
    expect(detail.get()).toMatchObject({
      presence: 'probably_offline',
      onlineSessionCount: 2,
      openSessionCount: 2,
    })
    connections('offline', 0, 0)
    expect(detail.get()).toMatchObject({
      presence: 'offline',
      onlineSessionCount: 0,
      openSessionCount: 0,
    })
  })
})

describe('a merged account on the card (HIL-1292)', () => {
  const detail: HilosUserDetailRow = {
    id: 5,
    name: 'Maria',
    lastActivity: null,
    timeZone: null,
    presence: 'offline',
    onlineSessionCount: 0,
    openSessionCount: null,
    hasPassword: true,
    hasSecondFactor: false,
    admin: false,
    block: true,
    deletionEffectiveAt: null,
    deletionGraceDays: null,
    unverifiedPasswordAddress: null,
    merged: false,
    mergeAvailability: null,
  }
  const merged = readStanding({
    shown: 'merged',
    blocked: true,
    mergedInto: 9,
    mergedIntoName: 'Bob',
  })

  it('names where the account went and the way to that card', () => {
    expect(hilosUserMergedNotice(null)).toBeNull()
    expect(
      hilosUserMergedNotice(readStanding({ shown: 'blocked', blocked: true })),
    ).toBeNull()
    expect(hilosUserMergedNotice(merged)).toEqual({
      userId: 9,
      name: 'Bob',
      path: '/hilos/user/9',
    })
    // A viewer of the admin view mode keeps the number and the way, not the name.
    expect(
      hilosUserMergedNotice(
        readStanding({
          shown: 'merged',
          mergedInto: 9,
          mergedIntoName: HIDDEN_VALUE,
        }),
      ),
    ).toEqual({ userId: 9, name: HIDDEN_VALUE, path: '/hilos/user/9' })
  })

  it('has nobody to point at when the chain leads nowhere', () => {
    expect(
      hilosUserMergedNotice(readStanding({ shown: 'merged', blocked: true })),
    ).toEqual({ userId: null, name: null, path: null })
  })

  it('offers no section at all: every action over it is refused', () => {
    expect(hilosUserLifecycleSections(detail, 99, 30, 0, merged)).toEqual([])
    expect(
      hilosUserImpersonationSection(
        detail,
        99,
        {
          allowed: true,
          scope: 'act',
          carryAdmin: false,
          blocked: true,
          frozen: true,
          equal: true,
        },
        merged,
      ),
    ).toBeNull()
    // The same card with the block alone keeps its sections.
    expect(
      hilosUserLifecycleSections(
        detail,
        99,
        30,
        0,
        readStanding({ shown: 'blocked', blocked: true }),
      ),
    ).not.toEqual([])
  })

  it('reads the merge flag of a people row off its inline merge slot', () => {
    const { scopes, users } = userStore()
    const page = scopes.page()!
    const ref = { type: 'user', id: 4 }
    page.entities.upsert(ref, { id: 4, name: 'Olena' })
    page.tables.upsert('hilosUsers', 4, { users: ref })
    const rows = scopes.pageTableSignal('hilosUsers')
    const row = (): TableRow => rows.get()[0]

    expect(resolveHilosUserRow(row(), users).merged).toBe(false)

    page.tables.upsert('hilosUsers', 4, { users: ref, merge: { merged: true } })
    expect(resolveHilosUserRow(row(), users).merged).toBe(true)
  })
})

describe('an erasing account on the card (HIL-1957)', () => {
  const detail: HilosUserDetailRow = {
    id: 5,
    name: 'Maria',
    lastActivity: null,
    timeZone: null,
    presence: 'offline',
    onlineSessionCount: 0,
    openSessionCount: null,
    hasPassword: true,
    hasSecondFactor: false,
    admin: false,
    block: false,
    deletionEffectiveAt: null,
    deletionGraceDays: null,
    unverifiedPasswordAddress: null,
    merged: false,
    mergeAvailability: null,
  }
  const erasing = readStanding({ shown: 'erasing' })
  const startedAt = Date.parse('2026-01-01T00:30:05Z')

  it('offers actions to neither a merged nor an erasing account', () => {
    expect(hilosUserOffersActions(readStanding({ shown: 'merged' }))).toBe(
      false,
    )
    expect(hilosUserOffersActions(erasing)).toBe(false)
    expect(hilosUserOffersActions(readStanding())).toBe(true)
    expect(
      hilosUserOffersActions(readStanding({ shown: 'blocked', blocked: true })),
    ).toBe(true)
    // Before the standing arrives the card offers them as it always did.
    expect(hilosUserOffersActions(null)).toBe(true)
  })

  it('says under the header that the account is being deleted', () => {
    expect(hilosUserErasingNotice(erasing)).toBe(
      'This account is being deleted.',
    )
    expect(hilosUserErasingNotice(readStanding({ shown: 'merged' }))).toBeNull()
    expect(hilosUserErasingNotice(readStanding())).toBeNull()
    expect(hilosUserErasingNotice(null)).toBeNull()
  })

  it('offers no section at all: a begun erasure cannot be taken back', () => {
    expect(hilosUserLifecycleSections(detail, 99, 30, 0, erasing)).toEqual([])
    expect(
      hilosUserImpersonationSection(
        detail,
        99,
        {
          allowed: true,
          scope: 'act',
          carryAdmin: false,
          blocked: true,
          frozen: true,
          equal: true,
        },
        erasing,
      ),
    ).toBeNull()
  })

  it('has no erasure section while no progress stands', () => {
    expect(hilosUserErasureSection(null, 5)).toBeNull()
  })

  it('lists parts, waits and refusals in the wire order, naming only a foreign account', () => {
    const erasure: HilosAccountErasure = {
      startedAt,
      parts: [
        { participant: 'sessions', owner: 'auth', userId: 5, done: true },
        { participant: 'messages', owner: 'chat', userId: 8, done: false },
      ],
      waits: [{ participant: 'messages', userId: 8 }],
      refusals: [
        { userId: 5, table: 'chat_message' },
        { userId: 8, table: null },
      ],
    }

    expect(hilosUserErasureSection(erasure, 5)).toMatchObject({
      parts: [
        {
          key: 'sessions:auth:5',
          participant: 'sessions',
          account: null,
          done: true,
          state: 'Done',
        },
        {
          key: 'messages:chat:8',
          participant: 'messages',
          account: 8,
          done: false,
          state: 'Expected',
        },
      ],
      waits: [{ key: 'messages:8', participant: 'messages', account: 8 }],
      refusals: [
        {
          key: '5',
          account: null,
          text: 'Table chat_message still references the account',
        },
        {
          key: '8',
          account: 8,
          text: 'Another table still references the account',
        },
      ],
    })
    expect(HILOS_USER_ERASURE_COPY.title).toBe('Account erasure')
  })

  it('says when the erasure started in the reader zone', () => {
    const zone = vi
      .spyOn(hilosTimeZone, 'get')
      .mockReturnValue('America/Los_Angeles')
    try {
      const section = hilosUserErasureSection(
        { startedAt, parts: [], waits: [], refusals: [] },
        5,
      )

      expect(section?.started).toBe(
        `Started ${String(formatMoment(startedAt, { kind: 'dateTime' }))} — it cannot be canceled`,
      )
      expect(section?.started).toContain('31.12.2025')
      expect(section).toMatchObject({ parts: [], waits: [], refusals: [] })
    } finally {
      zone.mockRestore()
    }
  })
})

describe('the card link to the person in Analytics (HIL-1420)', () => {
  const frameworkRoutes = createPageRouter(HILOS_ROUTE_DECLARATIONS)
  const frameworkPath: HilosPathResolver = (page, params) =>
    frameworkRoutes.path(page, params)

  it('opens only for a literal true in the card answer and follows each answer', () => {
    const { scopes } = userStore()
    const enabled = hilosUserAnalyticsEnabled(scopes)
    const path = () => hilosUserAnalyticsPath(enabled.get(), 7, frameworkPath)
    expect(HILOS_USER_ANALYTICS_ENABLED_KEY).toBe('analyticsEnabled')

    expect(enabled.get()).toBe(false)
    expect(path()).toBeNull()

    scopes.page()?.data.set('analyticsEnabled', true)
    expect(enabled.get()).toBe(true)
    expect(path()).toBe('/hilos/analytics/person/7')

    scopes.page()?.data.set('analyticsEnabled', false)
    expect(enabled.get()).toBe(false)
    expect(path()).toBeNull()

    for (const malformed of [HIDDEN_VALUE, 'true', 1, null, {}]) {
      scopes.page()?.data.set('analyticsEnabled', malformed)
      expect(enabled.get()).toBe(false)
    }

    scopes.page()?.data.set('analyticsEnabled', true)
    scopes.openPage('hilos_user')
    expect(enabled.get()).toBe(false)
  })

  it('links only a positive whole account id through the application resolver', () => {
    for (const userId of [undefined, 0, -3, 1.5, Number.NaN, 2 ** 53]) {
      expect(hilosUserAnalyticsPath(true, userId, frameworkPath)).toBeNull()
    }
    const customPath = vi.fn((page: string, params?: Record<string, string>) =>
      page === HilosPages.ANALYTICS_PERSON
        ? `/custom/people/${params?.['userId']}`
        : undefined,
    )
    expect(hilosUserAnalyticsPath(false, 7, customPath)).toBeNull()
    expect(customPath).not.toHaveBeenCalled()
    expect(hilosUserAnalyticsPath(true, 7, customPath)).toBe('/custom/people/7')
    expect(customPath).toHaveBeenCalledWith(HilosPages.ANALYTICS_PERSON, {
      userId: '7',
    })
    expect(hilosUserAnalyticsPath(true, 7, () => undefined)).toBeNull()
  })
})

describe('createHilosUsersTable', () => {
  /**
   * The users table over a recording connection and a fake address.
   *
   * @param params The route params the page opened on.
   * @param options The optional users-list presentation configuration.
   */
  function usersTable(
    params: Record<string, string>,
    options?: HilosUsersTableOptions,
  ) {
    const { scopes, users } = userStore()
    const sent: TableViewportDescriptor[] = []
    const connection = {
      on: () => () => {},
      registerTableWindow: () => {},
      unregisterTableWindow: () => {},
      sendTableRendered: () => true,
      sendTableViewport: (
        _page: string,
        _tableKey: string,
        descriptor: TableViewportDescriptor,
      ) => sent.push(descriptor) > 0,
    } as unknown as HilosConnection
    const route = createSignal<PageRouteMatch>({
      page: HilosPages.USERS,
      params,
      admin: true,
    })
    const replaced: string[] = []
    const table = createHilosUsersTable(
      { scopes, users, connection } as HilosUsersContext,
      {
        currentRoute: route,
        replacePath(pathname) {
          replaced.push(pathname)
          route.set({
            page: HilosPages.USERS,
            params: pathname.endsWith('/users')
              ? {}
              : { lapsed: pathname.split('/').at(-1) ?? '' },
            admin: true,
          })
        },
      },
      options,
    )

    return { table, sent, replaced, scopes, users }
  }

  it('keeps the original factory call and follows the session identity without a viewport request', () => {
    const { scopes, users } = userStore()
    const send = vi.fn(() => true)
    const table = createHilosUsersTable({
      scopes,
      users,
      connection: { sendTableViewport: send },
    } as unknown as HilosUsersContext)

    expect(table.currentUserId.get()).toBeNull()
    scopes.session.data.set('currentUser', { type: 'user', id: 7 })
    expect(table.currentUserId.get()).toBe(7)
    scopes.session.data.set('currentUser', { type: 'user', id: 12 })
    expect(table.currentUserId.get()).toBe(12)
    scopes.session.data.set('currentUser', null)
    expect(table.currentUserId.get()).toBeNull()
    expect(send).not.toHaveBeenCalled()
    expect(HILOS_USERS_LIST_COPY.you).toBe('You')
    table.dispose()
  })

  it.each([undefined, { idInName: false }, { idInName: true }])(
    'preserves row data, operations and the server opening order with options %j',
    (options) => {
      const { table, scopes, sent } = usersTable({}, options)
      const controller = table.controller
      table.start()
      const ref = { type: 'user', id: 7 }
      scopes.page()!.entities.upsert(ref, {
        id: 7,
        name: 'Maria',
        block: false,
        lastActivity: 1790244000000,
      })
      const rows: TableRow[] = [
        {
          rowKey: '7',
          slots: {
            users: ref,
            connections: {
              presence: 'probably_offline',
              onlineSessionCount: 2,
            },
            merge: { merged: true },
          },
        },
      ]
      controller.ingestSubscriptionWindow(
        rows,
        1,
        true,
        null,
        null,
        10,
        [{ field: 'id', direction: 'asc' }],
        {},
        [],
      )

      expect(controller.rows.get()[0]).toMatchObject({
        rowKey: '7',
        row: {
          id: 7,
          name: 'Maria',
          block: false,
          lastActivity: '24.09.2026 10:00:00',
          presence: 'probably_offline',
          onlineSessionCount: 2,
          merged: true,
        },
      })
      scopes.page()!.entities.upsert(ref, { block: true })
      expect(controller.rows.get()[0].row?.block).toBe(true)
      expect(controller.pendingCount.get()).toBe(0)
      const columns = controller.frame.columns.get()
      expect(columns.some((column) => column.key === 'id')).toBe(
        options?.idInName !== true,
      )
      expect(columns.find((column) => column.key === 'name')?.reads).toEqual(
        options?.idInName ? ['id', 'block', 'merged'] : ['merged'],
      )
      expect(
        columns.filter((column) => column.sortable).map((column) => column.key),
      ).toEqual(
        options?.idInName
          ? ['name', 'presence', 'openSessionCount', 'lastActivity']
          : ['id', 'name', 'presence', 'openSessionCount', 'lastActivity'],
      )
      expect(columns.find((column) => column.key === 'actions')?.reads).toEqual(
        ['id'],
      )
      expect(controller.frame.rowHeight.mode).toBe('height')
      expect(
        columns
          .filter((column) => column.heightContent !== undefined)
          .map((column) => column.key),
      ).toEqual(['name', 'openSessionCount', 'lastActivity'])
      expect(
        columns.find((column) => column.key === 'name')?.heightContent,
      ).toBe('parts')
      expect(
        columns.find((column) => column.key === 'openSessionCount')
          ?.heightContent,
      ).toBe('text')
      expect(
        columns.find((column) => column.key === 'openSessionCount')?.source,
      ).toBe('connections')
      expect(
        columns.find((column) => column.key === 'lastActivity')?.heightContent,
      ).toBe('text')
      expect(
        columns.find((column) => column.key === 'id')?.heightContent,
      ).toBeUndefined()
      expect(
        columns.find((column) => column.key === 'presence')?.heightContent,
      ).toBeUndefined()
      expect(
        columns.find((column) => column.key === 'actions')?.heightContent,
      ).toBeUndefined()
      expect(controller.frame.searchPlaceholder.get()).toBe('Search users…')
      expect(controller.frame.declaration.empty?.title).toBe('No users yet.')
      expect(controller.descriptor()?.sort).toEqual([
        { field: 'id', direction: 'asc' },
      ])
      controller.setSort('name')
      expect(sent.at(-1)?.sort).toEqual([{ field: 'name', direction: 'asc' }])
      controller.setSort('name')
      expect(sent.at(-1)?.sort).toEqual([{ field: 'name', direction: 'desc' }])
      controller.setSort('name')
      expect(sent.at(-1)?.sort).toEqual([{ field: 'id', direction: 'asc' }])
      controller.setSort('openSessionCount')
      expect(sent.at(-1)?.sort).toEqual([
        { field: 'openSessionCount', direction: 'asc' },
      ])
      expect(sent.at(-1)?.rendered).toEqual(
        options?.idInName
          ? [
              'name',
              'id',
              'block',
              'merged',
              'presence',
              'openSessionCount',
              'lastActivity',
            ]
          : [
              'id',
              'name',
              'merged',
              'presence',
              'openSessionCount',
              'lastActivity',
            ],
      )
      table.dispose()
    },
  )

  it('captions the erasure bars of its rows and nothing else', () => {
    const { table } = usersTable({})
    const controller = table.controller
    const erasureDetail = {
      startedAt: 1_800_000_000_000,
      parts: [{ participant: 'chat', owner: 'room', userId: 7, done: false }],
      waits: [],
    }

    expect(table.erasures.get().size).toBe(0)
    controller.ingestProgress({
      scope: 'row',
      progressKey: HILOS_USERS_ERASURE_PROGRESS_KEY,
      rowKey: '7',
      current: 0,
      total: 1,
      detail: erasureDetail,
    })
    controller.ingestProgress({
      scope: 'row',
      progressKey: 'other-work',
      rowKey: '8',
      current: 1,
      total: 2,
    })

    expect([...table.erasures.get().keys()]).toEqual(['7'])
    expect(table.erasures.get().get('7')?.summary).toContain(
      '0 of 1 parts done',
    )
    expect(controller.progress.rows.get().has('8')).toBe(true)

    controller.ingestProgress({
      scope: 'row',
      progressKey: HILOS_USERS_ERASURE_PROGRESS_KEY,
      rowKey: '7',
      current: 1,
      total: 1,
      ended: true,
    })
    expect(table.erasures.get().size).toBe(0)
  })

  it('captions the merge bars of its rows reactively, isolates erasure and ignores other work', () => {
    const { table } = usersTable({})
    const controller = table.controller
    const mergeDetail = {
      operationId: 10,
      survivorUserId: 7,
      loserUserId: 74,
      state: 'wait',
      stage: 'go',
      outcome: null,
      given: true,
      received: false,
      choice: null,
      refusal: null,
      parts: [{ participant: 'chat', owner: 'room', userId: 7, done: false }],
      waits: [],
    }
    const erasureDetail = {
      startedAt: 1_800_000_000_000,
      parts: [
        { participant: 'profile', owner: 'user', userId: 8, done: false },
      ],
      waits: [],
    }

    expect(table.mergeCaptions.get().size).toBe(0)
    expect(table.erasures.get().size).toBe(0)

    controller.ingestProgress({
      scope: 'row',
      progressKey: HILOS_USERS_MERGE_PROGRESS_KEY,
      rowKey: '7',
      current: 1,
      total: 2,
      detail: mergeDetail,
    })
    controller.ingestProgress({
      scope: 'row',
      progressKey: 'other-work',
      rowKey: '9',
      current: 1,
      total: 2,
    })
    controller.ingestProgress({
      scope: 'row',
      progressKey: HILOS_USERS_ERASURE_PROGRESS_KEY,
      rowKey: '8',
      current: 0,
      total: 1,
      detail: erasureDetail,
    })
    controller.ingestProgress({
      scope: 'row',
      progressKey: HILOS_USERS_MERGE_PROGRESS_KEY,
      rowKey: 'not-an-id',
      current: 1,
      total: 2,
      detail: mergeDetail,
    })
    controller.ingestProgress({
      scope: 'row',
      progressKey: HILOS_USERS_MERGE_PROGRESS_KEY,
      rowKey: '0',
      current: 1,
      total: 2,
      detail: mergeDetail,
    })

    expect([...table.mergeCaptions.get().keys()]).toEqual(['7'])
    expect(table.mergeCaptions.get().get('7')?.summary).toBe(
      'Merge in progress · 1 of 2 parts done',
    )
    expect(table.mergeCaptions.get().get('7')?.expected.shown).toEqual([
      {
        key: JSON.stringify(['chat', 'room', 7]),
        participant: 'chat',
        account: null,
      },
    ])
    expect([...table.erasures.get().keys()]).toEqual(['8'])
    expect(table.mergeCaptions.get().has('8')).toBe(false)
    expect(table.mergeCaptions.get().has('9')).toBe(false)
    expect(table.mergeCaptions.get().has('not-an-id')).toBe(false)
    expect(table.mergeCaptions.get().has('0')).toBe(false)

    controller.ingestProgress({
      scope: 'row',
      progressKey: HILOS_USERS_MERGE_PROGRESS_KEY,
      rowKey: '7',
      current: 2,
      total: 2,
      ended: true,
    })
    expect(table.mergeCaptions.get().size).toBe(0)
    expect(table.erasures.get().has('8')).toBe(true)

    table.dispose()
  })

  it.each([undefined, { idInName: true }])(
    'opens on the document its address names and keeps the address in step with options %j',
    (options) => {
      const { table, sent, replaced } = usersTable({ lapsed: 'terms' }, options)
      table.start()
      table.controller.ingestSubscriptionWindow(
        [],
        0,
        true,
        null,
        null,
        25,
        undefined,
        { lapsed: 'terms' },
        [],
      )

      expect(table.controller.filter.get()).toEqual({ lapsed: 'terms' })
      table.controller.setSearch('maria')
      expect(sent.at(-1)?.filter).toEqual({ lapsed: 'terms', search: 'maria' })
      expect(replaced).toEqual([])

      table.controller.setFilter('lapsed', 'privacy')
      expect(replaced).toEqual(['/hilos/users/privacy'])

      // The reset brings back the whole list, not the filter the address opened on.
      table.controller.resetFilters()
      expect(table.controller.filter.get()).toEqual({})
      expect(sent.at(-1)?.filter).toEqual({})
      expect(replaced).toEqual(['/hilos/users/privacy', '/hilos/users'])
      table.dispose()
    },
  )

  it('refuses the whole-list reset from its own notification and takes it afterwards', () => {
    const { table, sent } = usersTable({ lapsed: 'terms' })
    table.start()
    table.controller.ingestSubscriptionWindow(
      [],
      0,
      true,
      null,
      null,
      25,
      undefined,
      { lapsed: 'terms' },
      [],
    )
    const stop = subscribeSignal(table.controller.frozenSince, () =>
      table.controller.resetFilters(),
    )

    expect(() => table.controller.ingestFrozen(5)).toThrow(
      "setFilters is refused: it was called from inside this table's own notification",
    )
    expect(table.controller.filter.get()).toEqual({ lapsed: 'terms' })
    expect(sent).toEqual([])

    stop()
    table.controller.resetFilters()
    expect(table.controller.filter.get()).toEqual({})
    expect(sent).toHaveLength(1)
    table.dispose()
  })

  it.each([undefined, { idInName: true }])(
    'offers the filter in the bar and ignores a tail it does not know with options %j',
    (options) => {
      const { table, replaced } = usersTable({ lapsed: 'cookies' }, options)
      table.start()
      table.controller.ingestSubscriptionWindow(
        [],
        0,
        true,
        null,
        null,
        25,
        undefined,
        {},
        [],
      )

      expect(table.controller.filter.get()).toEqual({})
      const filter = table.controller.frame.filters.get()[0]?.filter
      expect(filter).toMatchObject({
        kind: 'select',
        key: 'lapsed',
        label: 'Past deadline on',
        anyLabel: 'All',
      })
      expect(filter?.kind === 'select' ? filter.options() : undefined).toEqual([
        { value: 'terms', label: 'Terms of use' },
        { value: 'privacy', label: 'Privacy policy' },
      ])

      table.controller.setFilter('lapsed', 'terms')
      expect(replaced).toEqual(['/hilos/users/terms'])
      table.dispose()
    },
  )

  it('is where the legal root sends its third count', () => {
    expect(hilosLegalLapsedHref('terms')).toBe('/hilos/users/terms')
    expect(hilosLegalLapsedHref('privacy')).toBe('/hilos/users/privacy')
  })
})

describe('createHilosUserCardStepUp', () => {
  /** A context whose start action answers with the given word, recording what was sent. */
  function stepUpContext(answer: { required: boolean } | ActionError): {
    context: HilosUsersContext
    calls: Array<{ action: string; payload: Record<string, unknown> }>
  } {
    const calls: Array<{ action: string; payload: Record<string, unknown> }> =
      []
    const context = {
      actions: {
        dispatch(
          action: string,
          payload: Record<string, unknown>,
        ): ActionHandle {
          calls.push({ action, payload })
          const done =
            answer instanceof ActionError
              ? Promise.reject(answer)
              : Promise.resolve({
                  reply: {
                    ...answer,
                    purpose: 'merge an account into this one',
                    method: 'password',
                  },
                })

          return { done } as unknown as ActionHandle
        },
      },
    } as unknown as HilosUsersContext

    return { context, calls }
  }

  it('names the operation of every window that takes something away', () => {
    expect(HILOS_USER_CARD_STEP_UP_OPERATIONS).toEqual({
      merge: 'merge_accounts',
      grant: 'grant_admin',
      revoke: 'revoke_admin',
      block: 'block_account',
      delete: 'delete_other_account',
      impersonate: 'impersonate',
      endSession: 'end_user_sessions',
      endAllSessions: 'end_user_sessions',
    })
  })

  it('opens a window that gives back without asking the server', async () => {
    const { context, calls } = stepUpContext({ required: true })
    const stepUp = createHilosUserCardStepUp(context)

    expect(await stepUp.open('unblock')).toBe('skip')
    expect(await stepUp.open('cancelDeletion')).toBe('skip')
    expect(calls).toEqual([])
  })

  it('asks the server by the operation of every other window, whatever the list says', async () => {
    const { context, calls } = stepUpContext({ required: false })
    const stepUp = createHilosUserCardStepUp(context)
    const windows: (keyof typeof HILOS_USER_CARD_STEP_UP_OPERATIONS &
      HilosUserCardWindow)[] = [
      'merge',
      'grant',
      'revoke',
      'block',
      'delete',
      'endSession',
      'endAllSessions',
    ]

    for (const window of windows) {
      expect(await stepUp.open(window)).toBe('skip')
    }
    expect(calls).toEqual(
      windows.map((window) => ({
        action: 'hilos_step_up_start',
        payload: { operation: HILOS_USER_CARD_STEP_UP_OPERATIONS[window] },
      })),
    )
  })

  it('draws the step when the server asks, and the refusal when it refuses', async () => {
    const asking = createHilosUserCardStepUp(
      stepUpContext({ required: true }).context,
    )
    const { dispose, ...step } = asking.step
    const card: HilosUserCardStepUp = { open: asking.open, step }
    expect(await card.open('merge')).toBe('ask')
    expect(card.step.opening.get()?.method).toBe('password')
    dispose()

    const refusing = createHilosUserCardStepUp(
      stepUpContext(
        new ActionError(
          'hilos_step_up_start',
          'fail',
          'Add a password, an email or a phone to your account to do this',
        ),
      ).context,
    )
    expect(await refusing.open('grant')).toBe('refused')
    expect(refusing.step.refusal.get()).toBe(
      'Add a password, an email or a phone to your account to do this',
    )
  })

  function bindSession(
    user: { id: number; admin: boolean } | null,
    viewMode: boolean,
  ): () => void {
    const listeners: ((signal: ProjectSignal) => void)[] = []
    const connection = {
      on(event: string, listener: (payload: never) => void): () => void {
        if (event === 'projectSignal') {
          listeners.push(listener as (signal: ProjectSignal) => void)
        }

        return () => {}
      },
    } as unknown as HilosConnection
    const scopes = new ScopeManager()
    bindSessionScope(connection, scopes)
    const release = bindAdminAccess(scopes)

    const signal = {
      kind: 'project',
      type: 'handshake_response',
      data: {
        entities: {
          currentUser: user === null ? null : { ...user, name: 'Olena' },
        },
        data: { adminViewMode: viewMode },
      },
      envelope: {},
    } as unknown as ProjectSignal
    for (const listener of listeners) {
      listener(signal)
    }

    return release
  }

  it('skips the step for a viewer in the admin view mode without asking the server', async () => {
    for (const user of [null, { id: 10, admin: false }]) {
      const release = bindSession(user, true)
      try {
        const { context, calls } = stepUpContext({ required: true })
        const stepUp = createHilosUserCardStepUp(context)
        const windows: (keyof typeof HILOS_USER_CARD_STEP_UP_OPERATIONS &
          HilosUserCardWindow)[] = [
          'merge',
          'grant',
          'revoke',
          'block',
          'delete',
          'endSession',
          'endAllSessions',
        ]

        for (const window of windows) {
          expect(await stepUp.open(window)).toBe('skip')
        }
        expect(calls).toEqual([])
      } finally {
        release()
      }
    }
  })

  it('asks the server when an administrator is on a node in the admin view mode', async () => {
    const release = bindSession({ id: 1, admin: true }, true)
    try {
      const { context, calls } = stepUpContext({ required: false })
      const stepUp = createHilosUserCardStepUp(context)
      const windows: (keyof typeof HILOS_USER_CARD_STEP_UP_OPERATIONS &
        HilosUserCardWindow)[] = ['merge', 'grant', 'revoke', 'block', 'delete']

      for (const window of windows) {
        expect(await stepUp.open(window)).toBe('skip')
      }
      expect(calls).toEqual(
        windows.map((window) => ({
          action: 'hilos_step_up_start',
          payload: { operation: HILOS_USER_CARD_STEP_UP_OPERATIONS[window] },
        })),
      )
    } finally {
      release()
    }
  })
})

describe('readHilosUserImpersonationSettings (HIL-1170)', () => {
  it('reads every flag as true only when it is true, and the scope as view or act', () => {
    expect(
      readHilosUserImpersonationSettings({
        allowed: true,
        scope: 'view',
        carryAdmin: true,
        blocked: false,
        frozen: true,
        equal: false,
      }),
    ).toStrictEqual({
      allowed: true,
      scope: 'view',
      carryAdmin: true,
      blocked: false,
      frozen: true,
      equal: false,
    })
    expect(
      readHilosUserImpersonationSettings({ allowed: 'true', scope: 'all' }),
    ).toStrictEqual({
      allowed: false,
      scope: 'act',
      carryAdmin: false,
      blocked: false,
      frozen: false,
      equal: false,
    })
  })

  it('is null for an answer that carried no settings', () => {
    for (const value of [undefined, null, 'allowed', 1, []]) {
      expect(readHilosUserImpersonationSettings(value)).toBeNull()
    }
  })

  it('is read by the card lifecycle from the page data when no session policy is present', () => {
    const { scopes, users } = userStore()
    const lifecycle = createHilosUserLifecycle({
      scopes,
      users,
    } as HilosUsersContext)

    expect(lifecycle.impersonation.get()).toBeNull()
    scopes.page()?.data.set('impersonation', {
      allowed: true,
      scope: 'act',
      carryAdmin: false,
      blocked: true,
      frozen: true,
      equal: true,
    })
    expect(lifecycle.impersonation.get()).toStrictEqual({
      allowed: true,
      scope: 'act',
      carryAdmin: false,
      blocked: true,
      frozen: true,
      equal: true,
    })
  })

  it('overrides initial page data with live session policy and translates viewOnly to scope', () => {
    const { scopes, users } = userStore()
    const lifecycle = createHilosUserLifecycle({
      scopes,
      users,
    } as HilosUsersContext)

    scopes.page()?.data.set('impersonation', {
      allowed: true,
      scope: 'act',
      carryAdmin: false,
      blocked: true,
      frozen: true,
      equal: true,
    })
    expect(lifecycle.impersonation.get()?.allowed).toBe(true)
    expect(lifecycle.impersonation.get()?.scope).toBe('act')

    // Live frame arrives in session slot with viewOnly=true and allowed=false.
    scopes.session.data.set('impersonationPolicy', {
      viewOnly: true,
      carryAdmin: true,
      allowed: false,
      accountAccess: true,
      blocked: false,
      frozen: false,
      equal: false,
    })

    expect(lifecycle.impersonation.get()).toStrictEqual({
      allowed: false,
      scope: 'view',
      carryAdmin: true,
      blocked: false,
      frozen: false,
      equal: false,
    })
  })

  it('does not overwrite newer live session policy with older stale page response payload', () => {
    const { scopes, users } = userStore()
    const lifecycle = createHilosUserLifecycle({
      scopes,
      users,
    } as HilosUsersContext)

    // Newer live frame already landed in session.
    scopes.session.data.set('impersonationPolicy', {
      viewOnly: false,
      carryAdmin: false,
      allowed: false,
      accountAccess: false,
      blocked: true,
      frozen: true,
      equal: true,
    })
    expect(lifecycle.impersonation.get()).toBeNull()

    // Stale page response arrives afterwards with older allowed=true.
    scopes.page()?.data.set('impersonation', {
      allowed: true,
      scope: 'act',
      carryAdmin: false,
      blocked: true,
      frozen: true,
      equal: true,
    })

    expect(lifecycle.impersonation.get()?.allowed).toBe(false)
  })

  it('preserves hidden page data verdict and does not fall back to session policy', () => {
    const { scopes, users } = userStore()
    const lifecycle = createHilosUserLifecycle({
      scopes,
      users,
    } as HilosUsersContext)

    // Session has an active policy that allows impersonation.
    scopes.session.data.set('impersonationPolicy', {
      viewOnly: false,
      carryAdmin: false,
      allowed: true,
      accountAccess: false,
      blocked: true,
      frozen: true,
      equal: true,
    })

    // But page data was marked hidden for view-mode viewer.
    scopes.page()?.data.set('impersonation', HIDDEN_VALUE)

    expect(lifecycle.impersonation.get()).toBeNull()
  })

  it('ignores accountAccess in section projection and updates section dynamically', () => {
    const { scopes, users } = userStore()
    const lifecycle = createHilosUserLifecycle({
      scopes,
      users,
    } as HilosUsersContext)

    scopes.page()?.data.set('impersonation', {
      allowed: true,
      scope: 'act',
      carryAdmin: false,
      blocked: true,
      frozen: true,
      equal: true,
    })
    scopes.session.data.set('impersonationPolicy', {
      viewOnly: false,
      carryAdmin: false,
      allowed: true,
      accountAccess: false,
      blocked: true,
      frozen: true,
      equal: true,
    })

    const detail: HilosUserDetailRow = {
      id: 5,
      name: 'Maria',
      lastActivity: null,
      timeZone: null,
      presence: 'online',
      onlineSessionCount: 1,
      openSessionCount: null,
      hasPassword: true,
      hasSecondFactor: false,
      admin: false,
      block: false,
      deletionEffectiveAt: null,
      deletionGraceDays: null,
      unverifiedPasswordAddress: null,
      merged: false,
      mergeAvailability: null,
    }

    const sectionOff = hilosUserImpersonationSection(
      detail,
      99,
      lifecycle.impersonation.get(),
    )
    expect(sectionOff?.hint).toBe(
      'You will see the product through their eyes, without your admin rights',
    )

    // accountAccess toggled to true: section projection is identical.
    scopes.session.data.set('impersonationPolicy', {
      viewOnly: false,
      carryAdmin: false,
      allowed: true,
      accountAccess: true,
      blocked: true,
      frozen: true,
      equal: true,
    })
    const sectionOn = hilosUserImpersonationSection(
      detail,
      99,
      lifecycle.impersonation.get(),
    )
    expect(sectionOn).toStrictEqual(sectionOff)
  })
})

describe('hilosUserImpersonationSection (HIL-1170)', () => {
  const detail: HilosUserDetailRow = {
    id: 5,
    name: 'Maria',
    lastActivity: null,
    timeZone: null,
    presence: 'online',
    onlineSessionCount: 1,
    openSessionCount: null,
    hasPassword: true,
    hasSecondFactor: false,
    admin: false,
    block: false,
    deletionEffectiveAt: null,
    deletionGraceDays: null,
    unverifiedPasswordAddress: null,
    merged: false,
    mergeAvailability: null,
  }

  /**
   * The installation's settings: everything allowed, look and act.
   *
   * @param overrides The settings that differ.
   */
  function settings(
    overrides: Partial<HilosUserImpersonationSettings> = {},
  ): HilosUserImpersonationSettings {
    return {
      allowed: true,
      scope: 'act',
      carryAdmin: false,
      blocked: true,
      frozen: true,
      equal: true,
      ...overrides,
    }
  }

  const copy = HILOS_USER_IMPERSONATION_COPY

  it('is null while impersonation is off, the card has no settings, or no row', () => {
    expect(
      hilosUserImpersonationSection(detail, 99, settings({ allowed: false })),
    ).toBeNull()
    expect(hilosUserImpersonationSection(detail, 99, null)).toBeNull()
    expect(hilosUserImpersonationSection(undefined, 99, settings())).toBeNull()
  })

  it('names the person and draws an open button by default', () => {
    expect(hilosUserImpersonationSection(detail, 99, settings())).toStrictEqual(
      {
        title: 'Impersonation',
        rowTitle: 'Act as Maria',
        hint: copy.withoutRights,
        disabled: false,
        reason: null,
        reasonSpace: copy.equalReason,
        windowTitle: 'Impersonate · Maria',
        paragraphs: [`${copy.withoutRights}.`, copy.strip],
        note: copy.journal,
      },
    )
  })

  it('says what the takeover will be by the scope and the carried rights', () => {
    expect(
      hilosUserImpersonationSection(detail, 99, settings({ carryAdmin: true }))
        ?.hint,
    ).toBe(copy.withRights)
    const viewOnly = hilosUserImpersonationSection(
      detail,
      99,
      settings({ scope: 'view', carryAdmin: true }),
    )
    expect(viewOnly?.hint).toBe(copy.viewOnly)
    expect(viewOnly?.paragraphs[0]).toBe(
      'You will only look: nothing can be changed.',
    )
  })

  it('switches the button off on the own card, whatever the settings', () => {
    const own = hilosUserImpersonationSection(detail, 5, settings())

    expect(own?.disabled).toBe(true)
    expect(own?.reason).toBe('You cannot impersonate yourself')
  })

  it('switches the button off for a blocked person only while their row is off', () => {
    const blocked = { ...detail, block: true }

    expect(
      hilosUserImpersonationSection(blocked, 99, settings({ blocked: false }))
        ?.reason,
    ).toBe('Impersonating a blocked person is switched off')
    expect(
      hilosUserImpersonationSection(blocked, 99, settings())?.disabled,
    ).toBe(false)
    // The verdict outranks the row: a lifted block reads as lifted.
    expect(
      hilosUserImpersonationSection(
        blocked,
        99,
        settings({ blocked: false }),
        readStanding({ blocked: false }),
      )?.disabled,
    ).toBe(false)
  })

  it('switches the button off for a frozen person only while their row is off', () => {
    const frozen = readStanding({ shown: 'frozen', frozen: true })

    expect(
      hilosUserImpersonationSection(
        detail,
        99,
        settings({ frozen: false }),
        frozen,
      )?.reason,
    ).toBe('Impersonating a frozen person is switched off')
    expect(
      hilosUserImpersonationSection(detail, 99, settings(), frozen)?.disabled,
    ).toBe(false)
  })

  it('switches the button off for another administrator only while equals are off', () => {
    const admin = { ...detail, admin: true }

    expect(
      hilosUserImpersonationSection(admin, 99, settings({ equal: false }))
        ?.reason,
    ).toBe('Impersonating another administrator is switched off')
    expect(hilosUserImpersonationSection(admin, 99, settings())?.disabled).toBe(
      false,
    )
  })

  it('holds the room of its longest reason', () => {
    const reasons = [
      copy.ownReason,
      copy.blockedReason,
      copy.frozenReason,
      copy.equalReason,
    ]
    const space = hilosUserImpersonationSection(
      detail,
      99,
      settings(),
    )?.reasonSpace

    for (const reason of reasons) {
      expect(space?.length).toBeGreaterThanOrEqual(reason.length)
    }
  })
})

it.each([-300_000, 300_000])(
  'displays absolute moments in the reader zone with clock drift %i',
  (drift) => {
    vi.useFakeTimers()
    vi.setSystemTime(1_700_000_000_000)
    const zone = vi
      .spyOn(hilosTimeZone, 'get')
      .mockReturnValue('America/Los_Angeles')
    applyServerTime(Date.now() + drift)
    try {
      const at = Date.parse('2026-01-01T00:30:05Z')
      const { scopes, users } = userStore()
      const ref = { type: 'user', id: 1 }
      scopes.page()!.entities.upsert(ref, {
        id: 1,
        name: 'Ada',
        admin: false,
        block: false,
      })
      scopes.page()!.tables.upsert('userDetail', 1, {
        users: ref,
        accountDeletions: { userId: 1, deletionEffectiveAt: at },
      })
      const detail = createHilosUserDetail({
        scopes,
        users,
      } as HilosUsersContext).get()!
      expect(detail.deletionEffectiveAt).toBe(1_767_227_405_000)
      const sections = hilosUserLifecycleSections(
        detail,
        99,
        30,
        at - 2 * DAY_MS - drift,
        null,
      )
      expect(
        sections.find((section) => section.key === 'access')?.rows[1]?.hint,
      ).toContain('31.12.2025')
      expect(
        sections.find((section) => section.key === 'access')?.rows[1]?.hint,
      ).toContain('2 days left')
    } finally {
      zone.mockRestore()
      applyServerTime(Date.now())
      vi.useRealTimers()
    }
  },
)

describe('historical deletion duration on the card', () => {
  it('keeps deadline and cap paired through fallback, live changes and resubscription', () => {
    const now = 1_800_000_000_000
    applyServerTime(Date.now())
    const { scopes, users } = userStore()
    const page = scopes.page()!
    const ref = { type: 'user', id: 1 }
    page.entities.upsert(ref, {
      id: 1,
      name: 'Candidate',
      admin: false,
      block: false,
    })
    page.tables.upsert('userDetail', 1, {
      users: ref,
      accountDeletions: {
        deletionEffectiveAt: now + 30 * DAY_MS + 1,
        deletionGraceDays: 30,
      },
    })
    const detail = createHilosUserDetail({ scopes, users } as HilosUsersContext)
    const { connection, emit } = frameConnection()
    const card = createHilosUserStanding({ scopes, connection })
    card.start()
    const deletionRow = (graceDays: number | typeof HIDDEN_VALUE) =>
      hilosUserLifecycleSections(
        detail.get(),
        99,
        graceDays,
        now,
        card.standing.get(),
      )
        .find((section) => section.key === 'access')
        ?.rows.find((row) => row.key === 'deletion')
    try {
      expect(detail.get()?.deletionGraceDays).toBe(30)
      expect(deletionRow(30)?.hint).toContain('30 days left')
      expect(deletionRow(7)?.hint).toContain('30 days left')
      expect(deletionRow(HIDDEN_VALUE)?.hint).toContain('30 days left')
      page.data.set(
        'accountStanding',
        wireStanding({
          shown: 'deletion_scheduled',
          deletionEffectiveAt: now + 7 * DAY_MS + 1,
          deletionGraceDays: 7,
        }),
      )
      expect(deletionRow(HIDDEN_VALUE)?.hint).toContain('7 days left')
      emit('hilos_account_standing_state', {
        userId: 1,
        accountStanding: wireStanding(),
      })
      expect(deletionRow(7)?.state).toBe(false)
      emit('hilos_account_standing_state', {
        userId: 1,
        accountStanding: wireStanding({
          shown: 'deletion_scheduled',
          deletionEffectiveAt: now + 60 * DAY_MS,
          deletionGraceDays: 60,
        }),
      })
      expect(deletionRow(7)?.hint).toContain('60 days left')
      // A newer browser row cannot replace either half of an authoritative standing.
      page.tables.upsert('userDetail', 1, {
        users: ref,
        accountDeletions: {
          deletionEffectiveAt: now + DAY_MS,
          deletionGraceDays: 1,
        },
      })
      expect(deletionRow(7)?.hint).toContain('60 days left')
      page.data.set(
        'accountStanding',
        wireStanding({
          shown: 'deletion_scheduled',
          deletionEffectiveAt: now + 7 * DAY_MS + 1,
        }),
      )
      // An older standing keeps legacy rounding instead of borrowing the browser cap.
      expect(deletionRow(7)?.hint).toContain('8 days left')
      card.dispose()
      card.start()
      expect(deletionRow(HIDDEN_VALUE)?.hint).toContain('8 days left')
    } finally {
      card.dispose()
      applyServerTime(Date.now())
    }
  })

  it.each([undefined, null, 0, -1, 1.5, '30', true])(
    'reads invalid browser cap %s as null',
    (cap) => {
      const { scopes, users } = userStore()
      const page = scopes.page()!
      const ref = { type: 'user', id: 1 }
      page.entities.upsert(ref, { id: 1, name: 'Candidate' })
      page.tables.upsert('userDetail', 1, {
        users: ref,
        accountDeletions: {
          deletionEffectiveAt: 320_000,
          deletionGraceDays: cap,
        },
      })
      const detail = createHilosUserDetail({
        scopes,
        users,
      } as HilosUsersContext)
      expect(detail.get()?.deletionEffectiveAt).toBe(320_000)
      expect(detail.get()?.deletionGraceDays).toBeNull()
    },
  )
})
