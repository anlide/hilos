import { expect } from 'vitest'

import {
  ActionError,
  ActionLifecycle,
  type ActionResult,
} from '../../src/connection/actionLifecycle.js'
import { createHilosConnection } from '../../src/connection/createHilosConnection.js'
import {
  HilosConnection,
  type TableViewportDescriptor,
} from '../../src/connection/HilosConnection.js'
import {
  SIGNAL_TYPE_ACTION_ERROR,
  SIGNAL_TYPE_ACTION_SUCCESS,
} from '../../src/protocol/constants.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
  type BindPageScopeOptions,
} from '../../src/subscription/bindPageScope.js'
import { Socket } from '../status/fixtures.js'
import { type WireContractCase, type WireJsonObject } from './wireContract.js'

export interface WireSocketOptions {
  /**
   * How the connection is built: `'app'` as an application builds it, through
   * {@link createHilosConnection} with every framework signal schema merged;
   * `'page'` as a bare {@link HilosConnection} that knows the page schemas only.
   */
  readonly kind?: 'app' | 'page'
}

export interface WirePageOptions
  extends WireSocketOptions, BindPageScopeOptions {
  /** Table windows the subscription reports, registered before it is sent. */
  readonly tableWindows?: Readonly<Record<string, TableViewportDescriptor>>
}

/** The answer a case of an action's sample stands for: done, or refused. */
export type WireAnswer = 'success' | 'refused'

/**
 * Build the connection of the given kind over a socket.
 *
 * @param kind How the connection is built.
 * @param socket The socket the connection writes to.
 */
function wireConnection(
  kind: NonNullable<WireSocketOptions['kind']>,
  socket: Socket,
): { connection: HilosConnection; actions: ActionLifecycle } {
  const url = 'ws://test/ws'
  const webSocketFactory = () => socket
  if (kind === 'app') return createHilosConnection({ url, webSocketFactory })

  const connection = new HilosConnection({
    url,
    webSocketFactory,
    projectSchemas: PAGE_SIGNAL_SCHEMAS,
  })
  return { connection, actions: new ActionLifecycle(connection) }
}

/**
 * Open a real connection and its action lifecycle over a recording socket.
 *
 * @param options How the connection is built; an application's by default.
 */
export function openWireSocket({ kind = 'app' }: WireSocketOptions = {}) {
  const socket = new Socket()
  const { connection, actions } = wireConnection(kind, socket)
  connection.connect()
  socket.emit('open')

  return {
    socket,
    connection,
    actions,
    scopes: new ScopeManager(),
    close: () => connection.close(),
  }
}

/**
 * Open a connection as {@link openWireSocket} does and subscribe its page scope
 * to a page; the server's answer is delivered by the caller.
 *
 * @param page The page to subscribe to.
 * @param params The page's parameters.
 * @param options How the connection is built, the scope's entity types and the
 * table windows to report.
 */
export function openWirePage(
  page: string,
  params: Record<string, unknown> = {},
  { kind, tableWindows = {}, ...scopeOptions }: WirePageOptions = {},
) {
  const wire = openWireSocket({ kind })
  const pages = bindPageScope(wire.connection, wire.scopes, scopeOptions)
  pages.releaseOnSession()
  for (const [table, descriptor] of Object.entries(tableWindows)) {
    wire.connection.registerTableWindow(table, { descriptor: () => descriptor })
  }
  const scope = pages.subscribe(page, params)

  return {
    ...wire,
    pages,
    scope,
    deliver(text: string) {
      wire.socket.emit('message', { data: text })
    },
    close() {
      pages.unsubscribe()
      wire.close()
    },
  }
}

/**
 * Expect the case's frame to be the answer the case stands for, and the action
 * it was just delivered to as already settled that way: `success` is an
 * `action_success` frame resolving with its message and reply, `refused` an
 * `action_error` frame rejecting with an {@link ActionError} that carries the
 * frame's outcome, reason and error fields.
 *
 * @param done The action's settlement.
 * @param contractCase The answer case of the action's sample.
 * @param answer The answer the case stands for.
 */
export async function expectSettledAsCase(
  done: Promise<ActionResult>,
  contractCase: WireContractCase,
  answer: WireAnswer,
): Promise<void> {
  expect(contractCase.frame.type).toBe(
    answer === 'success'
      ? SIGNAL_TYPE_ACTION_SUCCESS
      : SIGNAL_TYPE_ACTION_ERROR,
  )
  // Socket delivery settles a correlated answer before the next microtask.
  const settled = Promise.race([done, 'the action remained pending'])
  const data = contractCase.frame.data as WireJsonObject
  if (answer === 'success') {
    await expect(settled).resolves.toStrictEqual({
      message: data.message,
      reply: data.reply,
    })
    return
  }

  await expect(settled).rejects.toBeInstanceOf(ActionError)
  await expect(settled).rejects.toMatchObject({
    action: data.action,
    outcome: contractCase.frame.outcome,
    message: data.reason,
    errorType: data.errorType,
    errorDetail: data.errorDetail,
    errorCode: data.errorCode,
  })
}
