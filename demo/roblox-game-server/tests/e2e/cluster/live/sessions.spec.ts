import { randomUUID } from 'node:crypto'
import { dirname, join } from 'node:path'

import { expect, test } from '../../test.js'

import {
  logout,
  nameFromEmail,
  openSignIn,
  register,
  uniqueEmail,
  leaveSecondAdmin,
  gotoPage,
  PAGE_REFUSED,
  grantAdminToSelf,
  bindTestUser,
  clickSubmit,
  clusterCommandChannel,
  clusterPlacementNode,
  clusterSlotUsage,
  createClusterPinnedProbeScope,
  createTestUser,
  deliveryObject,
  expectClusterSingleAgents,
  expectDocumentUnchanged,
  expectPageReady,
  expectProfileSessionNumericMoments,
  inspectClusterNode,
  markClusterNodeLogs,
  markDocument,
  profileSessionSnapshot,
  readClusterBrowserStand,
  readClusterNodeLogSince,
  typeInto,
  watchClusterMasterUpgrades,
  watchDeliveryFrames,
  watchSocketFrames,
  type ClusterBrowserStand,
  type DeliveryFrameLog,
  type SocketFrame,
} from '../../../../../../framework/frontend/e2e/index.js'
import { HilosPages } from '../../../../../../framework/frontend/core/src/routing/hilosPages.js'
import { resolveHilosPath } from '../../../../../../framework/frontend/core/src/routing/hilosAdmin.js'
import { setAdmin } from '../../../../../../framework/frontend/scripts/adminGrant.mjs'
import {
  CLUSTER_FOLLOWER,
  CLUSTER_LEADER,
  CLUSTER_MASTERS,
  clusterInspect,
  expectLeaderUnmoved,
  newMasterPage,
  nodeHost,
  onMaster,
} from '../../helpers/cluster.js'

// spec-owner: demo — Roblox serves its profile name through selfConnection.

test("a sign-in and a sign-out on a follower master reach the same person's tab on another master", async ({
  browser,
}) => {
  // Registration and both remote session rotations must settle on two real sockets.
  test.slow()
  const before = await clusterInspect(CLUSTER_FOLLOWER)
  await expectLeaderUnmoved(before)
  const otherMaster = CLUSTER_MASTERS.find(
    (node) => node !== CLUSTER_LEADER && node !== CLUSTER_FOLLOWER,
  )
  if (!otherMaster)
    throw new Error('The cluster browser stand needs a third master')
  const tabA = await newMasterPage(browser, CLUSTER_FOLLOWER)
  const framesA: SocketFrame[] = []
  const framesB: SocketFrame[] = []
  const stops: (() => void | Promise<void>)[] = []
  const stand = readClusterBrowserStand()
  let extraBrowser: Awaited<ReturnType<typeof newMasterPage>> | undefined
  try {
    const observerA = watchSocketFrames(tabA, (frame) => framesA.push(frame))
    stops.push(observerA.stop)
    const masterA = await watchClusterMasterUpgrades(
      expect,
      tabA,
      stand,
      CLUSTER_FOLLOWER,
    )
    stops.push(masterA.stop)
    await gotoPage(expect, tabA, '/')
    await expect(tabA.getByTestId('conn-state')).toHaveText('connected')
    await onMaster(tabA, otherMaster)
    const tabB = await tabA.context().newPage()
    stops.push(watchSocketFrames(tabB, (frame) => framesB.push(frame)).stop)
    await gotoPage(expect, tabB, '/')
    await expect(tabB.getByTestId('conn-state')).toHaveText('connected')
    // Only future sockets follow this cookie. B is still connected to the other master.
    await onMaster(tabA, CLUSTER_FOLLOWER)

    const email = uniqueEmail()
    await openSignIn(expect, tabA)
    await register(expect, tabA, email)
    await expect(tabA.getByTestId('self-user')).toHaveText(nameFromEmail(email))
    await expect(tabB.getByTestId('self-user')).toHaveText(nameFromEmail(email))
    await expect(tabB.getByTestId('conn-state')).toHaveText('connected')
    const userId = Number(await tabA.getByTestId('self-user-id').textContent())
    expect(Number.isSafeInteger(userId)).toBe(true)
    expect(userId).toBeGreaterThan(0)

    const masterB =
      await test.step('raw session moments agree on two physical masters', async () => {
        const sessionsPath = resolveHilosPath(HilosPages.PROFILE_SESSIONS)
        await gotoPage(expect, tabA, sessionsPath)
        await onMaster(tabA, otherMaster)
        const masterB = await watchClusterMasterUpgrades(
          expect,
          tabB,
          stand,
          otherMaster,
        )
        stops.push(masterB.stop)
        await gotoPage(expect, tabB, sessionsPath)
        await expect.poll(() => profileSessionSnapshot(framesA)).toBeDefined()
        await expect.poll(() => profileSessionSnapshot(framesB)).toBeDefined()
        const snapshotA = profileSessionSnapshot(framesA)!
        const snapshotB = profileSessionSnapshot(framesB)!
        await test.info().attach('profile-sessions-cross-master', {
          body: JSON.stringify(
            { [CLUSTER_FOLLOWER]: snapshotA, [otherMaster]: snapshotB },
            null,
            2,
          ),
          contentType: 'application/json',
        })
        expectProfileSessionNumericMoments(expect, snapshotA)
        expectProfileSessionNumericMoments(expect, snapshotB)
        const sessionA = snapshotA.sessions.find(
          (session) => session.userId === userId,
        )
        expect(sessionA).toBeDefined()
        const sessionB = snapshotB.sessions.find(
          (session) => session.id === sessionA!.id,
        )
        expect(sessionB).toBeDefined()
        expect({
          id: sessionB!.id,
          userId: sessionB!.userId,
          createdAt: sessionB!.createdAt,
        }).toEqual({
          id: sessionA!.id,
          userId: sessionA!.userId,
          createdAt: sessionA!.createdAt,
        })
        const sharedConnections = snapshotA.connections.filter((connection) =>
          snapshotB.connections.some(
            (other) => other.acceptKey === connection.acceptKey,
          ),
        )
        expect(sharedConnections.length).toBeGreaterThan(0)
        for (const connection of sharedConnections) {
          const other = snapshotB.connections.find(
            (row) => row.acceptKey === connection.acceptKey,
          )!
          expect(other.connectedAt).toBe(connection.connectedAt)
        }
        await masterA.assert()
        await masterB.assert()
        return masterB
      })

    // Every later A reconnect must keep reaching the follower despite the shared cookie.
    await onMaster(tabA, CLUSTER_FOLLOWER)
    await test.step('a bound browser on another master updates the subscribed tab', async () => {
      const subscribed = profileSessionSnapshot(framesA)!
      const existingIds = new Set(
        subscribed.sessions.map((session) => session.id),
      )
      const firstLiveFrame = framesA.length
      const socketsBeforeBind = observerA.sockets()
      await markDocument(tabA)
      extraBrowser = await newMasterPage(browser, otherMaster)
      const extraMaster = await watchClusterMasterUpgrades(
        expect,
        extraBrowser,
        stand,
        otherMaster,
      )
      stops.push(extraMaster.stop)
      await bindTestUser(
        expect,
        extraBrowser,
        { email, name: nameFromEmail(email), userId },
        { commandHost: nodeHost(otherMaster) },
      )
      await expect
        .poll(() => {
          const snapshot = profileSessionSnapshot(framesA.slice(firstLiveFrame))
          return snapshot?.sessions.some(
            (session) =>
              !existingIds.has(session.id) &&
              session.userId === userId &&
              snapshot.connections.some(
                (connection) => connection.sessionId === session.id,
              ),
          )
        })
        .toBe(true)
      const live = profileSessionSnapshot(framesA.slice(firstLiveFrame))!
      await test.info().attach('profile-sessions-live', {
        body: JSON.stringify(live, null, 2),
        contentType: 'application/json',
      })
      expect(live.frame.socket).toBe(subscribed.frame.socket)
      expect(live.frame.message).toBeGreaterThan(subscribed.frame.message)
      expect(observerA.sockets()).toBe(socketsBeforeBind)
      expectProfileSessionNumericMoments(expect, live)
      const added = live.sessions.find(
        (session) => !existingIds.has(session.id),
      )!
      expect(added.id).toEqual(expect.any(Number))
      expect(Number.isSafeInteger(added.id)).toBe(true)
      expect(
        live.connections.some(
          (connection) => connection.sessionId === added.id,
        ),
      ).toBe(true)
      await extraMaster.assert()
      await masterA.assert()
      await expectDocumentUnchanged(expect, tabA)
    })

    // Return B to the original main-page identity check before cross-master sign-out.
    await onMaster(tabA, otherMaster)
    await gotoPage(expect, tabB, '/')
    await expect(tabB.getByTestId('self-user')).toHaveText(nameFromEmail(email))
    await expect(tabB.getByTestId('conn-state')).toHaveText('connected')
    await masterB.assert()
    await onMaster(tabA, CLUSTER_FOLLOWER)
    const siblingReconnect = tabB.waitForEvent('websocket')
    await logout(expect, tabA)
    await siblingReconnect
    await expect(tabB.getByTestId('nav-profile')).toHaveCount(0)
    await expect(tabB.getByTestId('conn-state')).toHaveText('connected')
  } finally {
    const cleanup = await Promise.allSettled(
      stops.reverse().map(async (stop) => stop()),
    )
    try {
      await extraBrowser?.context().close()
    } finally {
      try {
        await tabA.context().close()
      } finally {
        await expectLeaderUnmoved(before)
      }
    }
    expect(
      cleanup.filter((result) => result.status === 'rejected'),
      'Session watchers stopped',
    ).toEqual([])
  }
})

test('a change of rights reaches an admin page open on a follower master: a grant opens it, a revoke shuts it', async ({
  browser,
}) => {
  const before = await clusterInspect(CLUSTER_FOLLOWER)
  await expectLeaderUnmoved(before)
  const page = await newMasterPage(browser, CLUSTER_FOLLOWER)
  try {
    // Revocation requires another administrator, even when this test runs alone.
    const { baseURL, ignoreHTTPSErrors } = test.info().project.use
    await leaveSecondAdmin(
      browser,
      async (secondPage) => {
        await onMaster(secondPage, CLUSTER_FOLLOWER)
        return grantAdminToSelf(expect, secondPage)
      },
      { baseURL, ignoreHTTPSErrors },
    )
    const userId = await grantAdminToSelf(expect, page)
    await setAdmin(userId, false)
    await gotoPage(expect, page, '/hilos/backup', PAGE_REFUSED)
    const error = page.getByTestId('page-error')
    await expect(error).toHaveAttribute('data-error-code', '403')

    await setAdmin(userId, true)
    // A refused page can open only when its holder answers again through the peer mesh.
    await expect(page.getByTestId('hilos-viewport-table')).toBeVisible()
    await expect(error).toHaveCount(0)
    await expect(page.getByTestId('hilos-table-main-action')).toBeVisible()

    await setAdmin(userId, false)
    await expect(error).toHaveAttribute('data-error-code', '403')
    await expect(page.getByTestId('hilos-viewport-table')).toHaveCount(0)
    await expect(page.getByTestId('hilos-table-main-action')).toHaveCount(0)
  } finally {
    await page.context().close()
    await expectLeaderUnmoved(before)
  }
})

const PROFILE_MASTER = 'm1'
// The Roblox stand's node env files give m1 no placement slots.
const PROFILE_SLOTS = { m2: 64, m3: 64, s1: 64 }

function profileFrames(
  log: DeliveryFrameLog,
  from: number,
  socket: number,
  type: 'page_response' | 'page_resubscribe',
  after = 0,
) {
  return log.packets.slice(from).flatMap(({ socket: on, at, frames }) => {
    if (on !== socket || at <= after) return []
    return frames.flatMap(({ wire: value, failure }) => {
      const wire = deliveryObject(value)
      const data = deliveryObject(wire.data)
      if (failure || wire.type !== type || data.page !== HilosPages.PROFILE)
        return []
      const payload = deliveryObject(deliveryObject(data.payload).data)
      return [{ at, name: deliveryObject(payload.selfConnection).name }]
    })
  })
}

function profileRequests(log: DeliveryFrameLog, from: number, socket: number) {
  return log.sent.slice(from).filter((frame) => {
    const wire = deliveryObject(frame.wire)
    return (
      frame.socket === socket &&
      wire.type === 'page_subscribe' &&
      wire.page === HilosPages.PROFILE
    )
  })
}

async function prepareProfileMove(
  stand: ClusterBrowserStand,
  probes: ReturnType<typeof createClusterPinnedProbeScope>,
  agentId: string,
  source: string,
) {
  const usage = async () =>
    clusterSlotUsage(
      await inspectClusterNode(stand, stand.leader),
      PROFILE_SLOTS,
      agentId,
    )
  const settled = async () => {
    let rows = await usage()
    await expect
      .poll(async () => {
        rows = await usage()
        return rows.map(({ placing }) => placing)
      })
      .toEqual(Object.keys(PROFILE_SLOTS).map(() => 0))
    return rows
  }
  const betterNodes = (rows: Awaited<ReturnType<typeof usage>>) => {
    const origin = rows.find(({ nodeId }) => nodeId === source)
    if (!origin) throw new Error(`No profile placement capacity for ${source}`)
    const sourceLoad = origin.usedAfterPlacement / origin.capacity
    return rows
      .filter(
        ({ nodeId, usedAfterPlacement, capacity }) =>
          nodeId !== source &&
          usedAfterPlacement <= capacity &&
          usedAfterPlacement / capacity < sourceLoad,
      )
      .map(({ nodeId }) => nodeId)
  }

  const initial = await settled()
  const alreadyBetter = betterNodes(initial)
  if (alreadyBetter.length > 0)
    return { destinations: alreadyBetter, placed: 0 }

  // Equalize the three slot-only hosts, then free two of our slots on one
  // alternate host. Moving there must win even after crediting the old slot.
  const level = Math.max(...initial.map(({ used }) => used)) + 2
  const target = initial.find(({ nodeId }) => nodeId !== source)!.nodeId
  const budget = initial.reduce((sum, { used, capacity }) => {
    expect(level, 'Space to equalize the profile hosts').toBeLessThanOrEqual(
      capacity,
    )
    return sum + level - used
  }, 0)
  const prefix = `profile-${randomUUID()}`
  const owned = new Map<string, string>()
  for (let index = 0; index < budget; index++) {
    const probe = `${prefix}-${index}`
    owned.set(await probes.place(probe), probe)
  }
  const view = await inspectClusterNode(stand, stand.leader)
  const release = view.placements
    .flatMap(({ nodeId, agentId, state }) => {
      const index = owned.get(agentId)
      return nodeId === target && state === 'started' && index ? [index] : []
    })
    .slice(0, 2)
  expect(release, `Owned slots to release on ${target}`).toHaveLength(2)
  await probes.cancel(release)
  const destinations = betterNodes(await settled())
  expect(destinations, 'Strictly preferred host before restart').toEqual([
    target,
  ])
  return { destinations, placed: owned.size }
}

test('a remote profile keeps its live name through an agent move and releases the new owner on departure', async ({
  browser,
}) => {
  const stand = readClusterBrowserStand()
  const before = await inspectClusterNode(stand, stand.leader)
  await expectLeaderUnmoved(before)
  const adminMaster = stand.masters.find((node) => node !== PROFILE_MASTER)
  if (!adminMaster) throw new Error('The profile move needs another master')
  const probes = createClusterPinnedProbeScope(expect, stand)
  const profile = await newMasterPage(browser, PROFILE_MASTER)
  const wire = watchDeliveryFrames(profile)
  const cleanup: (() => void | Promise<void>)[] = [wire.stop]
  let adminContext: ReturnType<typeof profile.context> | undefined
  try {
    const profileUpgrades = await watchClusterMasterUpgrades(
      expect,
      profile,
      stand,
      PROFILE_MASTER,
    )
    cleanup.push(profileUpgrades.stop)
    const admin = await newMasterPage(browser, adminMaster)
    adminContext = admin.context()
    const adminUpgrades = await watchClusterMasterUpgrades(
      expect,
      admin,
      stand,
      adminMaster,
    )
    cleanup.push(adminUpgrades.stop)
    const person = await createTestUser(expect, profile, {
      commandHost: nodeHost(PROFILE_MASTER),
    })
    const adminId = await grantAdminToSelf(expect, admin)
    expect(person.userId).not.toBe(adminId)
    const agentType = 'hilos_user'
    const agentIndex = String(person.userId)
    const agentId = `${agentType}:${agentIndex}`
    await gotoPage(
      expect,
      admin,
      resolveHilosPath(HilosPages.USER, { userId: agentIndex }),
    )
    const title = admin.getByRole('heading', { level: 1 })
    await expect(title).toHaveText(person.name)
    await profileUpgrades.assert()
    await adminUpgrades.assert()

    await markDocument(profile)
    const connection = wire.connections.at(-1)!
    const socket = connection.socket
    const checkpoint = () => ({
      received: wire.packets.length,
      sent: wire.sent.length,
    })
    const profileName = profile.getByTestId('profile-name')
    const expectOriginalConnection = async () => {
      await expectDocumentUnchanged(expect, profile)
      await expect(profile.getByTestId('conn-state')).toHaveText('connected')
      expect(wire.connections.at(-1)?.socket).toBe(socket)
      expect(connection.closed).toBeUndefined()
    }
    const names = [
      person.name,
      `First ${agentIndex}`,
      `Second ${agentIndex}`,
    ] as const
    expect(new Set(names).size).toBe(names.length)
    const opening = checkpoint()
    await profile.getByTestId('nav-profile').click()
    await expect(profile).toHaveURL(
      new URL(resolveHilosPath(HilosPages.PROFILE), stand.baseURL).href,
    )
    await expect
      .poll(
        () =>
          profileFrames(wire, opening.received, socket, 'page_response')[0]
            ?.name,
      )
      .toBe(names[0])
    await expect(profileName).toHaveText(names[0])
    await expectOriginalConnection()
    await expectClusterSingleAgents(expect, stand, [agentId])
    const source = await clusterPlacementNode(expect, stand, agentId)
    expect(Object.keys(PROFILE_SLOTS)).toContain(source)

    const rename = async (name: string) => {
      await admin.getByTestId('hilos-user-edit').click()
      const input = admin.getByTestId('hilos-user-name-input')
      await typeInto(input, name)
      const change = checkpoint()
      await clickSubmit(expect, admin.getByTestId('hilos-user-save'))
      await expect(input).toHaveCount(0)
      await expect(title).toHaveText(name)
      await expect
        .poll(() =>
          profileFrames(wire, change.received, socket, 'page_response').map(
            (frame) => frame.name,
          ),
        )
        .toContain(name)
      await expect(profileName).toHaveText(name)
      expect(
        profileRequests(wire, change.sent, socket),
        'Name delivered to the existing profile opening',
      ).toHaveLength(0)
      await expectOriginalConnection()
    }
    await test.step('The open profile receives the first saved name', () =>
      rename(names[1]))
    const { destinations, placed } = await prepareProfileMove(
      stand,
      probes,
      agentId,
      source,
    )
    expect(profileRequests(wire, opening.sent, socket)).toHaveLength(1)
    const restart = checkpoint()
    const restartLogs = markClusterNodeLogs(stand, Object.keys(stand.nodeLogs))
    await clusterCommandChannel(stand, stand.leader)('agent:restart', {
      agentType,
      agentIndex,
      nodeId: source,
    })
    await expectClusterSingleAgents(expect, stand, [agentId])
    const destination = await clusterPlacementNode(expect, stand, agentId)
    expect(destinations).toContain(destination)
    const priorStop = new RegExp(
      `Agent '${agentId}' stopped on worker #\\d+$`,
      'm',
    )
    const newStart = new RegExp(
      `Agent '${agentId}' started on worker #(\\d+)$`,
      'm',
    )
    const intervalOn = (node: string) =>
      readClusterNodeLogSince(
        expect,
        restartLogs.find((mark) => mark.node === node)!,
      )
    expect(
      priorStop.test(intervalOn(source)),
      'Original instance stopped on its old node',
    ).toBe(true)
    const recoveredStart = newStart.exec(intervalOn(destination))
    if (!recoveredStart)
      throw new Error(`No new worker recorded for ${agentId} on ${destination}`)
    const worker = recoveredStart[1]
    const afterStart = recoveredStart.index + recoveredStart[0].length

    await test.step('The client resubscribes and receives the first name on its original socket', async () => {
      await expect
        .poll(() => {
          const hint = profileFrames(
            wire,
            restart.received,
            socket,
            'page_resubscribe',
          )[0]
          if (!hint) return undefined
          const request = profileRequests(wire, restart.sent, socket)[0]
          if (!request || request.at <= hint.at) return undefined
          return profileFrames(
            wire,
            restart.received,
            socket,
            'page_response',
            request.at,
          )[0]?.name
        })
        .toBe(names[1])
      await expect(profileName).toHaveText(names[1])
      await expectOriginalConnection()
    })

    const expectOneRecoveryRequest = () =>
      expect(
        profileRequests(wire, restart.sent, socket),
        'One restored profile opening through departure and idle stop',
      ).toHaveLength(1)
    const stop = new RegExp(
      `Agent '${agentId}' stopped on worker #${worker}$`,
      'm',
    )
    const workerReplaced = new RegExp(
      `Worker #${worker} (?:died hosting|started \\[type=)`,
      'm',
    )
    const expectRecoveredOwner = (allowStop = false) => {
      const interval = intervalOn(destination).slice(afterStart)
      expect(
        [newStart, workerReplaced, ...(allowStop ? [] : [stop])].some((event) =>
          event.test(interval),
        ),
        'The recovered owner and worker stay in place',
      ).toBe(false)
    }
    const idleProbe = (action: 'expire-idle' | 'inspect') =>
      clusterCommandChannel(stand, destination)(
        'test:account:operation-probe',
        { agentId, action },
      )
    await test.step('The restored opening keeps its owner alive past the idle check', async () => {
      expectOneRecoveryRequest()
      expectRecoveredOwner()
      await idleProbe('expire-idle')
      // The worker reads its command queue before ticking. An inspect sent
      // after the age reply reaches a later pass and leaves the deadline alone.
      expect((await idleProbe('inspect')).profileSubscribed).toBe(true)
      expectRecoveredOwner()
      expectOneRecoveryRequest()
      await expect(profileName).toHaveText(names[1])
      await expectOriginalConnection()
    })
    await test.step('The same opening receives the second saved name', () =>
      rename(names[2]))
    await expectClusterSingleAgents(expect, stand, [agentId])
    expect(await clusterPlacementNode(expect, stand, agentId)).toBe(destination)

    // This fixture opens the person's profile in A alone; the admin uses
    // the separate user card, which does not match the probe's profile mirror.
    const subscriptionBeforeDeparture = (await idleProbe('inspect'))
      .profileSubscribed
    expect(subscriptionBeforeDeparture, 'A holds the recovered profile').toBe(
      true,
    )
    const leaving = checkpoint()
    expectRecoveredOwner()
    expectOneRecoveryRequest()
    const [departure] = markClusterNodeLogs(stand, [destination])
    const workerPath = join(
      dirname(departure.path),
      `worker-regular-${worker}.log`,
    )
    const [workerDeparture] = markClusterNodeLogs(
      { ...stand, nodeLogs: { [destination]: workerPath } },
      [destination],
    )
    await profile.getByTestId('nav-brand').click()
    await expect(profile).toHaveURL(new URL('/', stand.baseURL).href)
    await expectPageReady(expect, profile)
    await expect
      .poll(() =>
        wire.sent
          .slice(leaving.sent)
          .some(
            (frame) =>
              frame.socket === socket &&
              deliveryObject(frame.wire).type === 'page_subscribe' &&
              deliveryObject(frame.wire).page === 'main',
          ),
      )
      .toBe(true)
    await expectOriginalConnection()

    const idle = new RegExp(
      `Agent ${agentId} stopped \\(idle for \\d+s\\)$`,
      'm',
    )
    let subscriptionAfterDeparture: unknown
    await test.step('The same worker stops its released owner for idleness before the tab closes', async () => {
      await expect
        .poll(
          async () => {
            const state = await idleProbe('inspect')
            expectRecoveredOwner()
            expectOneRecoveryRequest()
            subscriptionAfterDeparture = state.profileSubscribed
            return subscriptionAfterDeparture
          },
          { message: 'A releases the recovered profile on its serving worker' },
        )
        .toBe(false)
      await idleProbe('expire-idle')

      async function observeIdleStop() {
        expectOneRecoveryRequest()
        const view = await inspectClusterNode(stand, stand.leader)
        expect({ leaderId: view.leaderId, term: view.term }).toEqual({
          leaderId: before.leaderId,
          term: before.term,
        })
        const placement = view.placements.find((row) => row.agentId === agentId)
        expectRecoveredOwner(true)
        return {
          stoppedIdle: idle.test(
            readClusterNodeLogSince(expect, workerDeparture),
          ),
          stopped: stop.test(readClusterNodeLogSince(expect, departure)),
          placement,
        }
      }

      await expect
        .poll(observeIdleStop, {
          message: 'Idle stop reaches the worker, daemon and leader',
        })
        .toEqual({
          stoppedIdle: true,
          stopped: true,
          placement: undefined,
        })
    })
    await expectOriginalConnection()
    await profileUpgrades.assert()
    await adminUpgrades.assert()
    expectOneRecoveryRequest()
    expectRecoveredOwner(true)
    await test.info().attach('profile-owner-move', {
      body: JSON.stringify({
        source,
        destination,
        worker,
        socket,
        pinnedProbes: placed,
        subscriptionBeforeDeparture,
        subscriptionAfterDeparture,
      }),
      contentType: 'application/json',
    })
  } finally {
    try {
      await test.step('All owned placement probes disappear', probes.cleanup)
    } finally {
      try {
        const stopped = await Promise.allSettled(
          cleanup.map(async (close) => close()),
        )
        expect(stopped.filter(({ status }) => status === 'rejected')).toEqual(
          [],
        )
      } finally {
        try {
          await Promise.all([profile.context().close(), adminContext?.close()])
        } finally {
          await expectLeaderUnmoved(before)
        }
      }
    }
  }
})
