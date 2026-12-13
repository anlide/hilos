import { expect } from 'vitest'

import { type HilosUsersContext } from '../../../src/admin/users/index.js'
import {
  ActionError,
  ActionLifecycle,
  type ActionHandle,
  type ActionResult,
} from '../../../src/connection/actionLifecycle.js'
import { HilosConnection } from '../../../src/connection/HilosConnection.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { entityCollection } from '../../../src/state/EntityCollection.js'
import { USER_ENTITY_TYPE, userFromFields } from '../../../src/state/entity.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../../src/subscription/bindPageScope.js'
import { Socket } from '../../status/fixtures.js'
import { type readWireContract } from '../../wireContract/wireContract.js'

/** Opens the Users SDK over a recording socket and a real action lifecycle. */
export function usersWireSocket() {
  const socket = new Socket()
  const connection = new HilosConnection({
    url: 'ws://users-card.test/ws',
    webSocketFactory: () => socket,
    projectSchemas: PAGE_SIGNAL_SCHEMAS,
  })
  const scopes = new ScopeManager()
  scopes.openPage(HilosPages.USER)
  const context: HilosUsersContext = {
    scopes,
    users: entityCollection(scopes, USER_ENTITY_TYPE, userFromFields),
    connection,
    actions: new ActionLifecycle(connection),
  }
  connection.connect()
  socket.emit('open')

  return { context, socket, close: () => connection.close() }
}

/**
 * Drives a real scoped subscription with a recorded server answer.
 *
 * @param page The Users page being opened.
 * @param params The parameters from its address.
 */
export function openUsersWirePage(
  page: string,
  params: Record<string, unknown> = {},
) {
  const { context, socket, close } = usersWireSocket()
  const pages = bindPageScope(context.connection, context.scopes, {
    entityTypes: { users: USER_ENTITY_TYPE },
  })
  pages.releaseOnSession()
  const scope = pages.subscribe(page, params)

  return {
    context,
    scope,
    socket,
    close() {
      pages.unsubscribe()
      close()
    },
  }
}

/**
 * Checks the request and both outcomes on separate socket openings so each
 * tracked action gets the same first correlation id.
 *
 * @param contract Wire sample for the declared SDK action.
 * @param submit SDK entry point and the arguments used to press it.
 * @param action Name that the rejection must report to the submitter.
 * @param reason Refusal wording shown to the submitter.
 * @param accepted Name of the sample's successful case.
 * @param result Message and domain reply the successful submit expects.
 */
export async function proveUsersAction(
  contract: ReturnType<typeof readWireContract>,
  submit: (context: HilosUsersContext) => ActionHandle,
  action: string,
  reason: string,
  accepted: string,
  result: ActionResult,
): Promise<void> {
  await contract.prove({
    request: async (contractCase) => {
      const { context, socket, close } = usersWireSocket()
      const { done } = submit(context)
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
        const { done } = submit(context)
        const refusal = expect(done).rejects.toMatchObject({
          action,
          outcome: 'fail',
          message: reason,
        })
        socket.emit('message', { data: contractCase.text })
        await refusal
      } finally {
        close()
      }
    },
    [accepted]: async (contractCase) => {
      const { context, socket, close } = usersWireSocket()
      try {
        const { done } = submit(context)
        socket.emit('message', { data: contractCase.text })
        await expect(done).resolves.toEqual(result)
      } finally {
        close()
      }
    },
  })
}
