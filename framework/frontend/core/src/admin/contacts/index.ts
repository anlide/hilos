// @hilos/core/admin/contacts: lazy section APIs.

export {
  HILOS_ADMIN_CONTACT_BLOCKS_LIST,
  HILOS_ADMIN_CONTACTS_LIST,
  HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY,
  HILOS_ADMIN_CONTACT_TYPES_KEY,
  CONTACT_BLOCKS_SLOT,
  CONTACTS_SLOT,
  groupAdminContacts,
  createHilosContactsAdmin,
  type HilosContactsAdminContext,
  type HilosContactTypeOption,
  type HilosAdminContactItem,
  type HilosAdminContactBlock,
  type HilosAdminContactsState,
} from './hilosContactsAdmin.js'
export {
  HILOS_CONTACT_ADD_ACTION,
  HILOS_CONTACT_ADD_COPY,
  createHilosContactAdd,
  type HilosContactAddDraft,
  type HilosContactAdd,
} from './hilosContactAdd.js'

export {
  HILOS_CONTACTS_BLOCK_ADD_ACTION,
  HILOS_CONTACTS_BLOCK_ADD_COPY,
  createHilosContactsBlockAdd,
  type HilosContactsBlockAdd,
} from './hilosContactsBlockAdd.js'
export {
  HILOS_CONTACTS_BLOCK_DELETE_ACTION,
  HILOS_CONTACTS_BLOCK_DELETE_COPY,
  createHilosContactsBlockDelete,
  type HilosContactsBlockDelete,
  type HilosContactsBlockDeleteTarget,
} from './hilosContactsBlockDelete.js'
export {
  HILOS_CONTACTS_BLOCK_UPDATE_ACTION,
  HILOS_CONTACTS_BLOCK_EDIT_COPY,
  createHilosContactsBlockEdit,
  type HilosContactsBlockEdit,
} from './hilosContactsBlockEdit.js'
export {
  HILOS_CONTACTS_INTRO_LINE_UPDATE_ACTION,
  HILOS_CONTACTS_INTRO_LINE_EDIT_COPY,
  createHilosContactsIntroLineEdit,
  type HilosContactsIntroLineEdit,
} from './hilosContactsIntroLineEdit.js'
export {
  HILOS_CONTACTS_BLOCK_MOVE_ACTION,
  HILOS_CONTACTS_CONTACT_MOVE_ACTION,
  HILOS_CONTACTS_MOVE_COPY,
  dispatchHilosContactsMove,
  hilosContactsMoveFocusTarget,
  type HilosContactsMoveDirection,
} from './hilosContactsMove.js'
export {
  HILOS_CONTACTS_CONTACT_DELETE_ACTION,
  HILOS_CONTACT_DELETE_COPY,
  createHilosContactDelete,
  type HilosContactDeleteTarget,
  type HilosContactDelete,
} from './hilosContactDelete.js'
export {
  HILOS_CONTACTS_CONTACT_UPDATE_ACTION,
  createHilosContactEdit,
  type HilosContactEdit,
} from './hilosContactEdit.js'
export {
  HILOS_CONTACTS_CONTACT_VISIBILITY_SET_ACTION,
  dispatchHilosContactVisibility,
} from './hilosContactVisibility.js'
