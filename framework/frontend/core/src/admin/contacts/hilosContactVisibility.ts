import {
  type ActionHandle,
  type ActionLifecycle,
} from '../../connection/actionLifecycle.js'

/** Tracked page action for setting the public visibility of one contact by id. */
export const HILOS_CONTACTS_CONTACT_VISIBILITY_SET_ACTION =
  'hilos_contacts_contact_visibility_set'

/**
 * Dispatch the desired visibility for a saved contact.
 *
 * @param actions The page's action lifecycle.
 * @param id The contact's primary id.
 * @param visible The desired public visibility.
 */
export function dispatchHilosContactVisibility(
  actions: ActionLifecycle,
  id: number,
  visible: boolean,
): ActionHandle {
  return actions.dispatch(HILOS_CONTACTS_CONTACT_VISIBILITY_SET_ACTION, {
    id,
    visible,
  })
}
