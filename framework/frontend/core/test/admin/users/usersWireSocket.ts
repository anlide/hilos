import { type HilosUsersContext } from '../../../src/admin/users/index.js'
import {
  type ActionHandle,
  type ActionResult,
} from '../../../src/connection/actionLifecycle.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { entityCollection } from '../../../src/state/EntityCollection.js'
import { USER_ENTITY_TYPE, userFromFields } from '../../../src/state/entity.js'
import { PAGE_SIGNAL_SCHEMAS } from '../../../src/subscription/bindPageScope.js'
import {
  sessionActionProof,
  unansweredRequestProof,
  type SessionActionSender,
} from '../../wireContract/sessionActionProof.js'
import { type readWireContract } from '../../wireContract/wireContract.js'
import { openWirePage, openWireSocket } from '../../wireContract/wireSocket.js'

/**
 * Lends the Users SDK the connection, lifecycle and scopes of an opened socket.
 *
 * @param wire The opened connection.
 */
function usersContext(
  wire: Pick<HilosUsersContext, 'connection' | 'actions' | 'scopes'>,
): HilosUsersContext {
  const { connection, actions, scopes } = wire
  return {
    scopes,
    users: entityCollection(scopes, USER_ENTITY_TYPE, userFromFields),
    connection,
    actions,
  }
}

/** Opens the Users SDK over a recording socket and a real action lifecycle. */
export function usersWireSocket() {
  const { socket, close, ...wire } = openWireSocket({ kind: 'page' })
  wire.scopes.openPage(HilosPages.USER)

  return { context: usersContext(wire), socket, close }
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
  const { scope, socket, close, ...wire } = openWirePage(page, params, {
    kind: 'page',
    entityTypes: { users: USER_ENTITY_TYPE },
  })

  return { context: usersContext(wire), scope, socket, close }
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
  const send: SessionActionSender = (harness) => {
    harness.scopes.openPage(HilosPages.USER)
    return submit(usersContext(harness))
  }
  await contract.prove({
    request: unansweredRequestProof(send, PAGE_SIGNAL_SCHEMAS),
    refused: sessionActionProof(
      send,
      { action, reason, errorCode: undefined },
      PAGE_SIGNAL_SCHEMAS,
    ),
    [accepted]: sessionActionProof(send, result, PAGE_SIGNAL_SCHEMAS),
  })
}
