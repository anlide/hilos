// Admin /hilos/contacts ordering: one step up or down for a contact block among
// the blocks, or for a contact inside its block. An action with no parameter, so
// no window (rules-and-violations.md, section E): each press is one step from the
// order the server holds now, and a press at the edge is a success with nothing
// written. The row moves live for every reader, so a success says nothing.
import { type HilosActionRun } from '../../conflict/rowEditSession.js'
import { type HilosContactsAdminContext } from './hilosContactsAdmin.js'

/** Tracked page action stepping one contact block up or down among the blocks. */
export const HILOS_CONTACTS_BLOCK_MOVE_ACTION = 'hilos_contacts_block_move'

/** Tracked page action stepping one contact up or down inside its block. */
export const HILOS_CONTACTS_CONTACT_MOVE_ACTION = 'hilos_contacts_contact_move'

/** The way one step moves a row; the wire value of the action's `direction`. */
export type HilosContactsMoveDirection = 'up' | 'down'

/**
 * Names of the up and down arrows on a block head and a contact row. An arrow
 * goes off at the edge, so its mouse hint repeats this name and says nothing
 * else (accessibility.md, DISABLED-TITLE).
 */
export const HILOS_CONTACTS_MOVE_COPY = {
  blockFor: (title: string, direction: HilosContactsMoveDirection) =>
    `Move block ${title} ${direction}`,
  contactFor: (displayText: string, direction: HilosContactsMoveDirection) =>
    `Move contact ${displayText} ${direction}`,
} as const

/**
 * Send one step of a contact block or a contact through the view layer's
 * runner of the tracked action.
 *
 * @param context The project's page scopes and action lifecycle.
 * @param kind Whether the row is a contact block or a contact.
 * @param id Primary id of the row.
 * @param direction The way the row steps.
 * @param run The view layer's runner of the tracked action.
 * @returns Whether the server took the step; false on a refusal the runner has shown.
 */
export function dispatchHilosContactsMove(
  context: HilosContactsAdminContext,
  kind: 'block' | 'contact',
  id: number,
  direction: HilosContactsMoveDirection,
  run: HilosActionRun,
): Promise<boolean> {
  return run(
    context.actions.dispatch(
      kind === 'block'
        ? HILOS_CONTACTS_BLOCK_MOVE_ACTION
        : HILOS_CONTACTS_CONTACT_MOVE_ACTION,
      { id, direction },
    ),
  )
}

/**
 * The arrow that takes the focus back once the row has changed place: the
 * pressed one while it is still live, else the other arrow of the row; null
 * when the row stands alone and both are off.
 *
 * @param pressed The arrow that was pressed.
 * @param isFirst Whether the row is now the first of its siblings.
 * @param isLast Whether the row is now the last of its siblings.
 */
export function hilosContactsMoveFocusTarget(
  pressed: HilosContactsMoveDirection,
  isFirst: boolean,
  isLast: boolean,
): HilosContactsMoveDirection | null {
  const off = { up: isFirst, down: isLast }
  if (!off[pressed]) {
    return pressed
  }
  const other = pressed === 'up' ? 'down' : 'up'

  return off[other] ? null : other
}
