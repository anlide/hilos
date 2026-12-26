// The framework Hilos users/user admin headless: the view-model, the row
// resolver, and the controller/selector/actions factories the per-framework
// views render from. It is framework-agnostic (imports no UI framework) and
// reads only @hilos/core primitives, so the Vue/React/Angular HilosUsersPage /
// HilosUserPage views stay thin (multiframework-core.md).
//
// The page is a hybrid: its identity, view-model, and behavior are the
// framework's, but the data arrives through slots a project fills on its backend
// (the `users` entity slot and the inline `connections` slot). A project supplies
// a HilosUsersContext — its scope manager, its connection, its action lifecycle,
// and its typed user collection — and the framework owns the rest.
//
// The card reads a person's standing as ONE verdict (HIL-945): the page's
// `accountStanding` data and the live `hilos_account_standing_state` frame after
// it. The rows of the access section and the badge in the card's header are
// drawn from it, so what the rows say and what the badge shows cannot differ.

import {
  SIGNAL_ACCOUNT_STANDING_STATE,
  accountStandingStateSchema,
} from '../../protocol/accountStandingSignals.js'
import { z } from 'zod'
import {
  createHilosStepUpActions,
  createHilosStepUpStep,
  type HilosStepUpOpenOutcome,
  type HilosStepUpStep,
} from '../../auth/stepUp.js'
import {
  type ActionHandle,
  type ActionLifecycle,
} from '../../connection/actionLifecycle.js'
import { type HilosConnection } from '../../connection/HilosConnection.js'
import { formatCalendarDate } from '../../format/date.js'
import { formatMoment } from '../../format/moment.js'
import {
  formatHilosLegalDate,
  hilosLegalDocumentLabel,
  type HilosLegalDocumentKey,
} from '../../legal/legalAgreements.js'
import {
  accountDeletionDaysLeft,
  formatAccountDeletionDays,
} from '../../profile/accountDeletion.js'
import { type ProjectSignal } from '../../protocol/parseSignal.js'
import {
  resolveHilosPath,
  type HilosPathResolver,
} from '../../routing/hilosAdmin.js'
import { HilosPages } from '../../routing/hilosPages.js'
import { type PageRouteMatch } from '../../routing/PageRouter.js'
import { hilosAdminAccess } from '../../session/adminAccess.js'
import {
  hilosStandingTone,
  type HilosStandingTone,
} from '../../session/accountStanding.js'
import {
  IMPERSONATION_POLICY_KEY,
  impersonationPolicySchema,
  readHilosAccountStanding,
  sessionUserId,
  type HilosAccountStanding,
  type HilosAccountStandingKind,
} from '../../session/sessionScope.js'
import { type User } from '../../state/entity.js'
import { type EntityCollection } from '../../state/EntityCollection.js'
import { type EntityRef } from '../../state/EntityStore.js'
import {
  readBoolean,
  readNumber,
  readNumberOrNull,
  readString,
  readStringOrNull,
} from '../../state/fieldReaders.js'
import {
  HIDDEN_VALUE,
  type Hideable,
  isHiddenValue,
} from '../../state/hiddenValue.js'
import { type ScopeManager } from '../../state/ScopeManager.js'
import {
  computedSignal,
  createSignal,
  type ReadonlySignal,
  subscribeSignal,
} from '../../state/signal.js'
import { type TableRow } from '../../state/TableRowsStore.js'
import { bindTableViewport } from '../../subscription/bindTableViewport.js'
import {
  HILOS_TABLE_ACTIONS_KEY,
  type HilosTableColumnOf,
} from '../../table/hilosTableColumn.js'
import { type HilosTableFrame } from '../../table/tableFrame.js'
import { type HilosTableProgress } from '../../table/tableProgress.js'
import { TableViewportController } from '../../table/TableViewportController.js'
import { ANALYTICS_PERSON_ROUTE_PARAM } from '../analytics/hilosAnalyticsPerson.js'
import { hiddenAsWord } from '../../state/viewMode.js'
import { readableHilosAccountMergeProgress } from './hilosAccountMergePrivacy.js'
import { hilosUserMergeSection } from './hilosUserMergeSection.js'

export {
  SIGNAL_ACCOUNT_STANDING_STATE,
  accountStandingStateSchema,
  ACCOUNT_STANDING_SIGNAL_SCHEMAS,
} from '../../protocol/accountStandingSignals.js'

/**
 * A user's connection presence: at least one live connection, connections that
 * all stopped answering the server's ping, or none at all (HIL-1566).
 */
export type HilosPresence = 'online' | 'probably_offline' | 'offline'

const PRESENCE_VALUES: readonly HilosPresence[] = [
  'online',
  'probably_offline',
  'offline',
]

/**
 * Narrow a raw slot value to a HilosPresence, defaulting to `offline`.
 *
 * @param value The raw presence value from a payload slot.
 */
export function toHilosPresence(value: unknown): HilosPresence {
  return PRESENCE_VALUES.includes(value as HilosPresence)
    ? (value as HilosPresence)
    : 'offline'
}

/**
 * The badge a presence is drawn as, in the people list and on the card alike: a
 * word, so the state never rests on its color alone, and a Bootstrap tone.
 */
export interface HilosPresenceBadge {
  /** The badge's word. */
  readonly label: 'online' | 'probably offline' | 'offline'
  /** The Bootstrap color of the badge. */
  readonly tone: 'success' | 'warning' | 'secondary'
}

/**
 * The widest word a presence badge says. An invisible twin of the badge holds it,
 * so the badge keeps one width while the presence changes under it live
 * (styling-rules.md, "The room a live message takes").
 */
export const HILOS_PRESENCE_WIDEST_LABEL: HilosPresenceBadge['label'] =
  'probably offline'

/**
 * The badge for a presence: green for a live connection, yellow for connections
 * that are all in doubt, gray for none.
 *
 * @param presence The presence shown.
 */
export function hilosPresenceBadge(
  presence: HilosPresence,
): HilosPresenceBadge {
  switch (presence) {
    case 'online':
      return { label: 'online', tone: 'success' }
    case 'probably_offline':
      return { label: 'probably offline', tone: 'warning' }
    default:
      return { label: 'offline', tone: 'secondary' }
  }
}

/** One row of the Hilos users table — the framework users view-model. */
export interface HilosUserRow {
  /** User id; also the table row key. */
  readonly id: number
  /**
   * Display name (from the `users` entity slot, so a rename fans out for free), or
   * {@link HIDDEN_VALUE} for a viewer of the admin view mode, who is sent it hidden.
   */
  readonly name: Hideable<string>
  /** Whether the account is blocked from signing in, from the user entity. */
  readonly block: boolean
  /** Ready dateTime display text in the reader's zone, or null without a valid moment. */
  readonly lastActivity: string | null
  /** Live connection presence (from the inline `connections` slot). */
  readonly presence: HilosPresence
  /** Count of the user's currently open sessions. */
  readonly onlineSessionCount: number
  /** Distinct sessions with registered connections, or null when unknown. */
  readonly openSessionCount: number | null
  /**
   * Whether the account was folded into another one by a merge (HIL-1292), from
   * the inline `merge` slot of the people list; the card's own table carries no
   * such slot and reads it from the person's standing instead.
   */
  readonly merged: boolean
  /** Reservation and merge eligibility from the inline merge slot, or null when unreadable. */
  readonly mergeAvailability: HilosAccountMergeAvailability | null
}

/** One user-detail row, including whether its account owns a password identity. */
export interface HilosUserDetailRow extends HilosUserRow {
  /** The person's own IANA time zone, null for Automatic, or hidden in view mode. */
  readonly timeZone: Hideable<string | null>
  /** Whether the account currently owns a password identity. */
  readonly hasPassword: boolean
  /** Confirmed-app presence, hidden from a viewer of the admin view mode. */
  readonly hasSecondFactor: Hideable<boolean>
  /**
   * Sign-in address of the unconfirmed password identity, or null when the password is
   * confirmed, absent, or hidden from a viewer of the admin view mode.
   */
  readonly unverifiedPasswordAddress: string | null
  /** Whether the account can open the admin panel. */
  readonly admin: boolean
  /** Scheduled erasure in absolute server epoch milliseconds, or null when none stands. */
  readonly deletionEffectiveAt: number | null
  /** Positive whole-day duration fixed by that deletion request, or null. */
  readonly deletionGraceDays: number | null
}

/** One safe sign-in identity shown while choosing an account to merge. */
export interface HilosMergeCandidateIdentity {
  /** Identity kind, for example email or passkey. */
  readonly type: string
  /** Public identifier; hidden by the view for passkeys. */
  readonly identifier: string
  /** Provider name when the identity came from an external provider. */
  readonly provider: string | null
  /** Whether the identity has been verified. */
  readonly verified: boolean
}

/** One account that may be merged into the user whose card is open. */
export interface HilosMergeCandidateRow {
  /** Candidate user id; also the table row key. */
  readonly id: number
  /**
   * Candidate display name.
   *
   * Hidden from a viewer of the admin view mode.
   */
  readonly name: Hideable<string>
  /** Ready dateTime display text in the reader's zone, or null without a valid moment. */
  readonly lastActivity: string | null
  /**
   * Safe sign-in identity metadata.
   *
   * Hidden from a viewer of the admin view mode.
   */
  readonly identities: Hideable<readonly HilosMergeCandidateIdentity[]>
  /** Whether the candidate currently owns a password identity. */
  readonly hasPassword: boolean
  /** Confirmed-app presence, hidden from a viewer of the admin view mode. */
  readonly hasSecondFactor: Hideable<boolean>
  /**
   * Sign-in address of the unconfirmed password identity, or null when the password is
   * confirmed, absent, or hidden from a viewer of the admin view mode.
   */
  readonly unverifiedPasswordAddress: string | null
  /** Reservation and merge eligibility from the inline merge slot, or null when unreadable. */
  readonly mergeAvailability: HilosAccountMergeAvailability | null
}

/** Password identity outcome when both accounts currently own a password. */
export type HilosPasswordFate = 'survivor' | 'loser' | 'none'

/** Protection an administrator preserves when folding a protected account. */
export type HilosSecondFactorFate = 'survivor' | 'both'

/** One safe protection choice and its consequences. */
export interface HilosSecondFactorFateChoice {
  readonly value: HilosSecondFactorFate
  readonly label: string
  readonly consequence: string
}

/**
 * Choices preserving the survivor's factor and the loser's protected ways in.
 * @param survivor The account that remains.
 * @param loser The account being folded.
 */
export function hilosSecondFactorFateChoices(
  survivor: Pick<HilosUserDetailRow, 'hasSecondFactor'> | null | undefined,
  loser: Pick<HilosMergeCandidateRow, 'hasSecondFactor'> | null | undefined,
): readonly HilosSecondFactorFateChoice[] {
  if (
    loser?.hasSecondFactor !== true ||
    typeof survivor?.hasSecondFactor !== 'boolean'
  )
    return []
  const both: HilosSecondFactorFateChoice = {
    value: 'both',
    label: survivor.hasSecondFactor
      ? 'Add the other account’s protection'
      : 'Transfer the other account’s protection',
    consequence: survivor.hasSecondFactor
      ? 'A code from an authenticator app or an unused backup code of either account will open the survivor.'
      : 'Every sign-in method of the survivor will require the other account’s authenticator app or an unused backup code. The survivor’s current sessions will end.',
  }
  return survivor.hasSecondFactor
    ? [
        {
          value: 'survivor',
          label: 'Keep only the survivor’s protection',
          consequence:
            'The other account’s apps and backup codes will be deleted. Its moved sign-in methods will require the survivor’s code.',
        },
        both,
      ]
    : [both]
}

/** Shared explanation of the two accounts' current protection. */
export const HILOS_ACCOUNT_MERGE_SECOND_FACTOR_COPY = {
  legend: 'Second-factor protection',
  survivor: 'Survivor has a confirmed authenticator:',
  loser: 'Other account has a confirmed authenticator:',
  trusts: 'Trusted browsers of both accounts will be forgotten.',
} as const

/**
 * Row payload key of the live presence, inside the inline `connections` slot.
 * Exported because it is also the table column key the three views declare, so the
 * wire name has one owner instead of a copy per view.
 */
export const USER_PRESENCE_FIELD = 'presence'

/** Row payload key of the open-session count, inside the inline `connections` slot. */
export const USER_ONLINE_SESSION_COUNT_FIELD = 'onlineSessionCount'

/** Row payload key of the distinct open-session count in the `connections` slot. */
export const USER_OPEN_SESSION_COUNT_FIELD = 'openSessionCount'

// Wire keys: the framework users table and the single-user detail table, which
// carry the same row slots so both resolve through resolveHilosUserRow. A project
// binds its backend tables to these keys.
const HILOS_USERS_TABLE = 'hilosUsers'
const USER_DETAIL_TABLE = 'userDetail'
const USER_PHOTO_TABLE = 'userPhoto'
const MERGE_CANDIDATES_TABLE = 'mergeCandidates'
// Row slots: the user entity (typed `user` via pageEntityTypes) and the inline
// runtime connection summary a project fills on its backend.
const USER_SLOT = 'users'
/** Row payload key of the user id, also the table row key. */
const USER_ID_FIELD = 'id'
/** Row payload key of whether the account is blocked from signing in. */
const USER_BLOCK_FIELD = 'block'
/** Field of the user entity carrying the display name (`userFromFields`). */
export const USER_NAME_FIELD = 'name'
/** Field of the user entity carrying the person's own time zone. */
const USER_TIME_ZONE_FIELD = 'timeZone'
const USER_IDENTITIES_SLOT = 'identities'
const USER_SECOND_FACTORS_SLOT = 'secondFactors'
const USER_DELETION_SLOT = 'accountDeletions'
const USER_PHOTO_SLOT = 'userPhotos'
/** Row payload key of the published photo URL in the admin card's photo slot. */
export const USER_PHOTO_FIELD = 'photo'
/** Row payload key of the standing deletion request's erasure time. */
const USER_DELETION_EFFECTIVE_AT_FIELD = 'deletionEffectiveAt'
/** Row payload key of the standing deletion request's whole-day duration. */
const USER_DELETION_GRACE_DAYS_FIELD = 'deletionGraceDays'
const USER_DELETION_GRACE_DAYS_KEY = 'accountDeletionGraceDays'
/** Page data key of the impersonation settings the card's takeover section reads (PHP `AbstractHilosUserPage::IMPERSONATION`). */
const USER_IMPERSONATION_KEY = 'impersonation'
const MERGE_SLOT = 'merge'
/** People-row payload key of whether the account was merged into another one, in the inline merge slot (HIL-1292). */
export const USER_MERGED_FIELD = 'merged'
const MERGE_IDENTITY_TYPE_FIELD = 'type'
const MERGE_IDENTITY_IDENTIFIER_FIELD = 'identifier'
const MERGE_IDENTITY_PROVIDER_FIELD = 'provider'
const MERGE_IDENTITY_VERIFIED_FIELD = 'verified'

/** Candidate-row payload key of safe identity metadata. */
export const USER_IDENTITIES_FIELD = 'identities'

/** Candidate/detail-row payload key of password presence. */
export const USER_HAS_PASSWORD_FIELD = 'hasPassword'

/** Candidate/detail-row payload key of confirmed second-factor presence. */
export const USER_HAS_SECOND_FACTOR_FIELD = 'hasSecondFactor'

/** Candidate/detail-row payload key of an unconfirmed password identity's sign-in address. */
export const USER_UNVERIFIED_PASSWORD_ADDRESS_FIELD =
  'unverifiedPasswordAddress'

/** Candidate-table filter key that excludes the account whose card is open. */
export const USER_MERGE_SURVIVOR_FILTER = 'survivor'

/**
 * Users-table filter key narrowing the list to the people past one legal
 * document's deadline, whatever the refusal setting says (PHP
 * `AbstractHilosUsersTable::FILTER_LAPSED`, HIL-945). Its value is the document
 * key, and the same key names the optional tail of the list's address.
 */
export const HILOS_USERS_LAPSED_FILTER = 'lapsed'

/**
 * Page data key of the standing of the person the card shows (PHP
 * `AbstractHilosUserPage::ACCOUNT_STANDING`, HIL-945).
 */
export const HILOS_USER_STANDING_SECTION = 'accountStanding'

/** Page data key of the erasure progress of the person the card shows. */
export const HILOS_USER_ERASURE_SECTION = 'accountErasure'

/** Page data key of the merge progress of the person the card shows. */
export const HILOS_USER_MERGE_SECTION = 'accountMerge'

/** Page data key of the merge availability of the person the card shows. */
export const HILOS_USER_MERGE_AVAILABILITY_SECTION = 'accountMergeAvailability'

/** Row payload key of the merge availability in the inline merge slot. */
const USER_MERGE_AVAILABILITY_FIELD = 'accountMergeAvailability'

/** Row payload key of the current or accepted merge operation. */
const ACCOUNT_MERGE_OPERATION_ID_FIELD = 'operationId'

/** Key of the merge progress bar under either person's people-list row. */
export const HILOS_USERS_MERGE_PROGRESS_KEY = 'hilos-account-merge'

/**
 * Key of the bar of work under a people-list row whose account's erasure has
 * begun (PHP `AbstractHilosUsersTable::PROGRESS_KEY_ERASURE`, HIL-1955). The
 * bar's `detail` is the block the card reads from
 * {@link HILOS_USER_ERASURE_SECTION}.
 */
export const HILOS_USERS_ERASURE_PROGRESS_KEY = 'hilos-account-erasure'

/**
 * Row slot key of the inline connection summary.
 *
 * Exported for the same reason as {@link USER_PRESENCE_FIELD} next door: the three
 * views name this slot when they declare which source their presence columns are
 * built from, and a string literal repeated in each of them is three places where a
 * typo silently takes the freshness mark off.
 */
export const USER_CONNECTIONS_SLOT = 'connections'

// Action / ack signal names (the rename round-trip). The fail ack carries no
// registered schema, so the view observes its type only.
const HILOS_USER_UPDATE_ACTION = 'hilos_user_update'
const HILOS_USER_UPDATE_FAIL = 'hilos_user_update_fail'
// The takeover the users list offers on every row but your own. Owned by the
// framework Hilos users page since HIL-824 (it was the sessions library's before,
// and the ADMIN level that closes it is a thing only a page carries), so the SDK
// draws the control and no project restates the name.
const HILOS_IMPERSONATE_START_ACTION = 'hilos_impersonate_start'
const HILOS_USER_MERGE_ACTION = 'hilos_user_merge'
const HILOS_USER_MERGE_CANCEL_ACTION = 'hilos_user_merge_cancel'
const HILOS_USER_ADMIN_SET_ACTION = 'hilos_user_admin_set'
const HILOS_USER_BLOCK_SET_ACTION = 'hilos_user_block_set'
const HILOS_USER_DELETION_SET_ACTION = 'hilos_user_deletion_set'

/**
 * The project-supplied context the users admin reads from: the scope-partitioned
 * stores, the live connection, the action lifecycle its tracked actions dispatch
 * over, and the typed user collection. Everything else (the table keys, slot
 * names, view-model, and behavior) is the framework's.
 */
export interface HilosUsersContext<TUser extends User = User> {
  /** The scope manager that owns the page-scoped table rows. */
  readonly scopes: ScopeManager
  /** The live connection the rename action and its fail ack ride. */
  readonly connection: HilosConnection
  /** The action lifecycle the impersonation tracked action dispatches over. */
  readonly actions: ActionLifecycle
  /** The typed user collection that resolves the `users` entity slot. */
  readonly users: EntityCollection<TUser>
  /** Whether this project exposes browser account merge on the user card. */
  readonly accountMerge?: boolean
}

/** The impersonation control the person's card binds to (HIL-1170). */
export interface HilosImpersonate {
  /**
   * The signed-in user's own id, or null before the handshake answers. The card
   * that carries it offers the takeover switched off: the backend refuses taking
   * yourself over.
   */
  readonly currentUserId: ReadonlySignal<number | null>
  /**
   * Dispatch one takeover as a tracked action.
   *
   * @param targetUserId The user id to act as.
   */
  start(targetUserId: number): ActionHandle
}

/** The rename action surface a user-detail view binds to. */
export interface HilosUserRename {
  /** The latest rename failure reason, or null when the form is clear. */
  readonly renameError: ReadonlySignal<string | null>
  /** Clear the rename error (on opening or cancelling the edit form). */
  clearRenameError(): void
  /**
   * Submit a user rename: clear any prior error and send the update action.
   * Returns false, sending nothing, when the connection is not `connected`.
   *
   * @param id The user id to rename.
   * @param name The new display name.
   */
  submitRename(id: number, name: string): boolean
}

/** Acceptance of a merge request; its outcome arrives through live progress. */
export interface HilosAccountMergeAccepted {
  readonly operationId: number
}

/** The account-merge action surface a user-detail view binds to. */
export interface HilosAccountMerge {
  /**
   * Dispatch one merge as a tracked action.
   *
   * @param survivorUserId The account that remains.
   * @param loserUserId The account merged into the survivor.
   * @param passwordFate Which password remains, only when the choice is required.
   * @param secondFactorFate Whose protection remains, only when the loser has an app.
   * @param expectedSurvivorHasSecondFactor Confirmed-app presence shown for the survivor.
   * @param expectedLoserHasSecondFactor Confirmed-app presence shown for the loser.
   */
  merge(
    survivorUserId: number,
    loserUserId: number,
    passwordFate: HilosPasswordFate | undefined,
    secondFactorFate: HilosSecondFactorFate | undefined,
    expectedSurvivorHasSecondFactor: boolean,
    expectedLoserHasSecondFactor: boolean,
  ): ActionHandle<HilosAccountMergeAccepted>
  /**
   * Request cancellation. Acceptance is not the end; the outcome arrives on
   * userStanding.merge.
   *
   * @param operationId The existing merge operation to cancel.
   */
  cancel(operationId: number): ActionHandle
}

/** Read a row slot as an inline record, or undefined when it is not one. */
function recordSlot(slot: unknown): Record<string, unknown> | undefined {
  return typeof slot === 'object' && slot !== null && !Array.isArray(slot)
    ? (slot as Record<string, unknown>)
    : undefined
}

/**
 * Resolve one raw users-table row into its view-model: the referenced user
 * entity folded together with the inline connection summary. Shared by the list
 * and the single-user detail page, which deliver the same row shape. Reading the
 * entity through the collection keeps the resolved row reactive to a rename.
 *
 * @param row The raw table row from the page-scoped table store.
 * @param users The project's user collection resolving the `users` entity slot.
 */
export function resolveHilosUserRow<TUser extends User>(
  row: TableRow,
  users: EntityCollection<TUser>,
): HilosUserRow {
  const ref = row.slots[USER_SLOT] as EntityRef | undefined
  const user = ref ? users.signal(ref).get() : undefined
  const connection = recordSlot(row.slots[USER_CONNECTIONS_SLOT])
  const merge = recordSlot(row.slots[MERGE_SLOT])
  const openSessionCount = connection
    ? readNumberOrNull(connection, USER_OPEN_SESSION_COUNT_FIELD)
    : null

  // The typed person keeps a string name for every reader outside the admin
  // section; the row asks the collection whether it arrived hidden.
  const nameHidden = ref ? users.hidden(ref, USER_NAME_FIELD).get() : false

  return {
    id: Number(user?.id ?? row.rowKey),
    name: nameHidden ? HIDDEN_VALUE : (user?.name ?? ''),
    block: user?.block ?? false,
    lastActivity:
      user?.lastActivity == null ? null : formatMoment(user.lastActivity),
    presence: toHilosPresence(connection?.[USER_PRESENCE_FIELD]),
    onlineSessionCount: connection
      ? readNumber(connection, USER_ONLINE_SESSION_COUNT_FIELD)
      : 0,
    openSessionCount: Number.isInteger(openSessionCount)
      ? openSessionCount
      : null,
    merged: merge ? readBoolean(merge, USER_MERGED_FIELD) : false,
    mergeAvailability: readHilosAccountMergeAvailability(
      merge?.[USER_MERGE_AVAILABILITY_FIELD],
    ),
  }
}

/** Narrow a raw candidate identity to the safe view-model shape. */
function resolveMergeIdentity(
  value: unknown,
): HilosMergeCandidateIdentity | null {
  const identity = recordSlot(value)
  if (identity === undefined) {
    return null
  }

  return {
    type: readString(identity, MERGE_IDENTITY_TYPE_FIELD),
    identifier: readString(identity, MERGE_IDENTITY_IDENTIFIER_FIELD),
    provider: readStringOrNull(identity, MERGE_IDENTITY_PROVIDER_FIELD),
    verified: readBoolean(identity, MERGE_IDENTITY_VERIFIED_FIELD),
  }
}

/**
 * Resolve one raw merge-candidate row into its framework view-model.
 *
 * @param row The raw table row from the page-scoped table store.
 * @param users The project's user collection resolving the `users` entity slot.
 */
export function resolveHilosMergeCandidateRow<TUser extends User>(
  row: TableRow,
  users: EntityCollection<TUser>,
): HilosMergeCandidateRow {
  const ref = row.slots[USER_SLOT] as EntityRef | undefined
  const user = ref ? users.signal(ref).get() : undefined
  const nameHidden =
    ref !== undefined && users.hidden(ref, USER_NAME_FIELD).get()
  const merge = recordSlot(row.slots[MERGE_SLOT])
  const rawIdentities = merge?.[USER_IDENTITIES_FIELD]
  const identities: Hideable<readonly HilosMergeCandidateIdentity[]> =
    isHiddenValue(rawIdentities)
      ? HIDDEN_VALUE
      : Array.isArray(rawIdentities)
        ? rawIdentities
            .map(resolveMergeIdentity)
            .filter(
              (identity): identity is HilosMergeCandidateIdentity =>
                identity !== null,
            )
        : []

  return {
    id: Number(user?.id ?? row.rowKey),
    name: nameHidden ? HIDDEN_VALUE : (user?.name ?? ''),
    lastActivity:
      user?.lastActivity == null ? null : formatMoment(user.lastActivity),
    identities,
    hasPassword:
      merge === undefined ? false : readBoolean(merge, USER_HAS_PASSWORD_FIELD),
    hasSecondFactor:
      typeof merge?.[USER_HAS_SECOND_FACTOR_FIELD] === 'boolean'
        ? (merge[USER_HAS_SECOND_FACTOR_FIELD] as boolean)
        : HIDDEN_VALUE,
    unverifiedPasswordAddress:
      merge === undefined
        ? null
        : readStringOrNull(merge, USER_UNVERIFIED_PASSWORD_ADDRESS_FIELD),
    mergeAvailability: readHilosAccountMergeAvailability(
      merge?.[USER_MERGE_AVAILABILITY_FIELD],
    ),
  }
}

/**
 * Where the users list reads and writes its address (HIL-945). The lapsed filter
 * lives in the address as an optional tail — `/hilos/users/terms` — so the link
 * from the legal section's root opens the list narrowed, and a reload or a
 * copied link opens what is on the screen. {@link HilosRouter} is a structural
 * fit; a test passes a fake. Rewriting rather than navigating keeps the page
 * subscribed — the filter narrows the same table.
 */
export interface HilosUsersAddress {
  /** The matched route, whose params carry the lapsed filter when the address names one. */
  readonly currentRoute: ReadonlySignal<PageRouteMatch>
  /**
   * Rewrite the current address without re-subscribing the page.
   *
   * @param pathname The address the current lapsed filter resolves to.
   */
  replacePath(pathname: string): void
}

/**
 * Read the lapsed filter an address names: a legal document key, or `''` for
 * the whole list. An unknown tail reads as no tail rather than as a refusal:
 * the address came from outside, and the filter has no other value to land on.
 *
 * @param params The route params of the users-list route.
 */
export function readHilosUsersAddress(
  params: Record<string, string>,
): HilosLegalDocumentKey | '' {
  const value = params[HILOS_USERS_LAPSED_FILTER]

  return value === 'terms' || value === 'privacy' ? value : ''
}

/**
 * The address of the users list narrowed to the people past a document's
 * deadline, or of the whole list for `''`.
 *
 * @param lapsed The document key, `''` when none.
 */
export function hilosUsersPath(lapsed: string): string {
  return resolveHilosPath(
    HilosPages.USERS,
    lapsed === '' ? {} : { [HILOS_USERS_LAPSED_FILTER]: lapsed },
  )
}

/** The users table handle a users view drives: the controller plus its mount lifecycle. */
export interface HilosUsersTable {
  /** The server-windowed controller the view renders rows, descriptor, and pending from. */
  readonly controller: TableViewportController<HilosUserRow>
  /** The current session's user id, or null before identity is known. */
  readonly currentUserId: ReadonlySignal<number | null>
  /**
   * The erasure caption above each row bar about an account being erased, by
   * row key (the account's id as a string); a row whose bar is about other work
   * has no entry (HIL-1956).
   */
  readonly erasures: ReadonlySignal<
    ReadonlyMap<string, HilosUsersErasureCaption>
  >
  /** Readable merge progress by row key, excluding bars about other work. */
  readonly merges: ReadonlySignal<
    ReadonlyMap<string, HilosAccountMergeProgress>
  >
  /** Readable merge captions by row key, excluding bars about other work. */
  readonly mergeCaptions: ReadonlySignal<
    ReadonlyMap<string, HilosUsersMergeCaption>
  >
  /** Bind the table to the connection and request the first window — call on mount. */
  start(): void
  /** Unbind from the connection — call on unmount. */
  dispose(): void
}

/** Compatible presentation options for the shared users-list frame. */
export interface HilosUsersTableOptions {
  /**
   * Draw the id inside Name instead of a separate column; defaults to false.
   */
  readonly idInName?: boolean
}

/** The merge-candidates table handle a user-detail view drives while its modal is open. */
export interface HilosMergeCandidates {
  /** The server-windowed candidate controller. */
  readonly controller: TableViewportController<HilosMergeCandidateRow>
  /** Available live candidate ids, excluding pending removals and placeholders before Apply. */
  readonly selectableIds: ReadonlySignal<ReadonlySet<number>>
  /**
   * Bind the table to the connection for one survivor.
   *
   * @param survivorId The open card's account, excluded by the reset-safe preset.
   */
  start(survivorId: number): void
  /** Unbind from the connection — call when the modal closes. */
  dispose(): void
}

/**
 * The columns of the users table, in display order. The two presence columns name
 * the connections slot they are built from: that runtime summary is the one thing
 * on the row that can stop being current, while the rest comes from the user
 * record in the database, and a database does not go quiet.
 */
const USERS_COLUMNS: HilosTableColumnOf<HilosUserRow>[] = [
  {
    key: USER_ID_FIELD,
    label: 'ID',
    sortable: true,
    cellClass: 'text-body-secondary',
  },
  {
    key: USER_NAME_FIELD,
    label: 'Name',
    sortable: true,
    cellClass: 'fw-medium',
    reads: [USER_MERGED_FIELD],
    heightContent: 'parts',
  },
  {
    key: USER_PRESENCE_FIELD,
    label: 'Presence',
    sortable: true,
    source: USER_CONNECTIONS_SLOT,
  },
  {
    key: USER_OPEN_SESSION_COUNT_FIELD,
    label: 'Sessions',
    sortable: true,
    headerClass: 'text-end',
    cellClass: 'text-end',
    source: USER_CONNECTIONS_SLOT,
    heightContent: 'text',
  },
  {
    key: 'lastActivity',
    label: 'Last activity',
    sortable: true,
    heightContent: 'text',
  },
  {
    key: HILOS_TABLE_ACTIONS_KEY,
    label: '',
    headerClass: 'text-end',
    cellClass: 'text-end',
    // The takeover button stands on every row but the reader's own.
    reads: [USER_ID_FIELD],
  },
]

/**
 * What the users table declares about its frame. No title: the page heading above
 * already names it, and the table takes its accessible name from there.
 */
const USERS_FRAME: HilosTableFrame = {
  search: { placeholder: 'Search users…' },
  columns: USERS_COLUMNS,
  rowHeight: { mode: 'height', rem: 4.5 },
  empty: { title: 'No users yet.' },
  filters: [
    {
      kind: 'select',
      key: HILOS_USERS_LAPSED_FILTER,
      // One label for both refusal settings: the list page carries no setting,
      // and "past deadline" is true of everybody the filter keeps under either.
      label: 'Past deadline on',
      anyLabel: 'All',
      options: () =>
        (['terms', 'privacy'] as const).map((document) => ({
          value: document,
          label: hilosLegalDocumentLabel(document),
        })),
    },
  ],
}

/**
 * The users-table controller, whose reset returns the WHOLE list. An address
 * carrying a lapsed tail opens the table with that filter as its preset — so
 * the unfiltered first window is never shown — but the filter is one of the
 * bar's own, and resetting back to the preset would leave its badge and its
 * reset control saying what they said before the press.
 */
class HilosUsersController extends TableViewportController<HilosUserRow> {
  override resetFilters(): void {
    this.setFilters(
      Object.fromEntries(
        Object.keys(this.filter.get()).map((key) => [key, null]),
      ),
    )
  }
}

/** Candidate columns shared by all three account-merge views. */
const MERGE_CANDIDATE_COLUMNS: HilosTableColumnOf<HilosMergeCandidateRow>[] = [
  {
    key: HILOS_TABLE_ACTIONS_KEY,
    label: '',
    source: MERGE_SLOT,
    reads: [
      USER_HAS_PASSWORD_FIELD,
      USER_HAS_SECOND_FACTOR_FIELD,
      USER_MERGE_AVAILABILITY_FIELD,
    ],
  },
  { key: 'name', label: 'Account', card: 'title' },
  {
    key: USER_IDENTITIES_FIELD,
    label: 'Sign-in methods',
    source: MERGE_SLOT,
  },
  { key: 'lastActivity', label: 'Last activity' },
]

/** The merge picker frame; search is server-side through the candidate table. */
const MERGE_CANDIDATES_FRAME: HilosTableFrame = {
  search: { placeholder: 'Search by name, address or ID' },
  columns: MERGE_CANDIDATE_COLUMNS,
  empty: { title: 'No accounts match.' },
}

/**
 * The server-windowed controller for the Hilos users table: search, sort, and
 * paging change the viewport descriptor sent over the connection, and the backend
 * replies a window plus live deltas scoped to the table's (page, tableKey)
 * address. Rows resolve through {@link resolveHilosUserRow} against the context's
 * user collection; the `users` entity slot is normalized under that collection's
 * type so a window row dedupes against the same user wherever it appears (and a
 * rename fans out for free). The returned handle's `start` binds the table and
 * requests the first window; `dispose` unbinds it (the view calls them on mount /
 * unmount).
 *
 * The lapsed filter lives in the address too (HIL-945): an address carrying a
 * document tail opens the table with that filter, and whenever the filter moves
 * — by its control or by a reset — the address is rewritten in place to match.
 * Without a navigator there is neither a preset nor a rewrite.
 *
 * @param context The project context (connection, scopes, and user collection).
 * @param address The navigator the lapsed filter is read from and written to, or none.
 * @param options Compatible users-list presentation options.
 */
export function createHilosUsersTable<TUser extends User>(
  context: HilosUsersContext<TUser>,
  address?: HilosUsersAddress,
  options: HilosUsersTableOptions = {},
): HilosUsersTable {
  const entered =
    address === undefined
      ? ''
      : readHilosUsersAddress(address.currentRoute.get().params)
  const controller = new HilosUsersController({
    resolve: (row) => resolveHilosUserRow(row, context.users),
    sendViewport: (descriptor) =>
      context.connection.sendTableViewport(
        HilosPages.USERS,
        HILOS_USERS_TABLE,
        descriptor,
      ),
    sendRendered: (rendered) =>
      context.connection.sendTableRendered(
        HilosPages.USERS,
        HILOS_USERS_TABLE,
        rendered,
      ),
    frame: options.idInName
      ? {
          ...USERS_FRAME,
          columns: USERS_COLUMNS.filter(
            (column) => column.key !== USER_ID_FIELD,
          ).map((column) =>
            column.key === USER_NAME_FIELD
              ? {
                  ...column,
                  reads: [USER_ID_FIELD, USER_BLOCK_FIELD, USER_MERGED_FIELD],
                }
              : column,
          ),
        }
      : USERS_FRAME,
    initialFilter:
      entered === '' ? undefined : { [HILOS_USERS_LAPSED_FILTER]: entered },
  })
  const lapsed = computedSignal(() => {
    const value = controller.filter.get()[HILOS_USERS_LAPSED_FILTER]

    return typeof value === 'string' ? value : ''
  })
  const erasures = computedSignal(() => {
    const captions = new Map<string, HilosUsersErasureCaption>()

    for (const [rowKey, bar] of controller.progress.rows.get()) {
      const rowId = Number(rowKey)
      const caption = Number.isInteger(rowId)
        ? hilosUsersErasureCaption(bar, rowId)
        : null

      if (caption !== null) {
        captions.set(rowKey, caption)
      }
    }
    return captions
  })
  const merges = computedSignal(() => {
    const progress = new Map<string, HilosAccountMergeProgress>()

    for (const [rowKey, bar] of controller.progress.rows.get()) {
      if (bar.progressKey !== HILOS_USERS_MERGE_PROGRESS_KEY) continue
      const merge = readHilosAccountMerge(bar.detail)
      if (merge !== null) progress.set(rowKey, merge)
    }
    return progress
  })
  const mergeCaptions = computedSignal(() => {
    const captions = new Map<string, HilosUsersMergeCaption>()
    const mergeProgress = merges.get()

    for (const [rowKey, bar] of controller.progress.rows.get()) {
      if (bar.progressKey !== HILOS_USERS_MERGE_PROGRESS_KEY) continue
      const rowId = Number(rowKey)
      if (!Number.isInteger(rowId) || rowId <= 0) continue

      const merge = mergeProgress.get(rowKey) ?? null
      const caption = hilosUsersMergeCaption(bar, rowId, merge)
      if (caption !== null) {
        captions.set(rowKey, caption)
      }
    }
    return captions
  })
  const teardown: Array<() => void> = []

  return {
    controller,
    currentUserId: sessionUserId(context.scopes),
    erasures,
    merges,
    mergeCaptions,
    start() {
      teardown.push(
        bindTableViewport(
          context.connection,
          context.scopes,
          { page: HilosPages.USERS, tableKey: HILOS_USERS_TABLE },
          controller,
          // The `users` slot is the project's user entity; normalize it under the
          // collection's type so the row resolves through context.users.
          { entityTypes: { [USER_SLOT]: context.users.type } },
        ),
      )
      if (address !== undefined) {
        teardown.push(
          subscribeSignal(lapsed, (value) => {
            if (
              value !== readHilosUsersAddress(address.currentRoute.get().params)
            ) {
              address.replacePath(hilosUsersPath(value))
            }
          }),
        )
      }
    },
    dispose() {
      for (const off of teardown.splice(0)) {
        off()
      }
    },
  }
}

/**
 * Build the server-windowed account picker for one survivor account.
 *
 * @param context The project context (connection, scopes, and user collection).
 */
export function createHilosMergeCandidates<TUser extends User>(
  context: HilosUsersContext<TUser>,
): HilosMergeCandidates {
  const initialFilter = { [USER_MERGE_SURVIVOR_FILTER]: 0 }
  const controller = new TableViewportController<HilosMergeCandidateRow>({
    resolve: (row) => resolveHilosMergeCandidateRow(row, context.users),
    sendViewport: (descriptor) =>
      context.connection.sendTableViewport(
        HilosPages.USER,
        MERGE_CANDIDATES_TABLE,
        descriptor,
      ),
    sendRendered: (rendered) =>
      context.connection.sendTableRendered(
        HilosPages.USER,
        MERGE_CANDIDATES_TABLE,
        rendered,
      ),
    initialFilter,
    frame: MERGE_CANDIDATES_FRAME,
  })
  const selectableIds = computedSignal(() => {
    const ids = new Set<number>()

    for (const entry of controller.rows.get()) {
      if (
        !entry.placeholder &&
        entry.pending !== 'remove' &&
        entry.row?.mergeAvailability?.available === true
      ) {
        ids.add(entry.row.id)
      }
    }
    return ids
  })
  const teardown: Array<() => void> = []

  return {
    controller,
    selectableIds,
    start(survivorId) {
      initialFilter[USER_MERGE_SURVIVOR_FILTER] = survivorId
      const reset = controller.windowControlsAvailable.get()
      controller.initializeFilter(initialFilter)
      teardown.push(
        bindTableViewport(
          context.connection,
          context.scopes,
          { page: HilosPages.USER, tableKey: MERGE_CANDIDATES_TABLE },
          controller,
          { entityTypes: { [USER_SLOT]: context.users.type } },
        ),
      )
      if (reset) controller.resetFilters()
    },
    dispose() {
      for (const off of teardown.splice(0)) {
        off()
      }
    },
  }
}

/**
 * The requested user's detail row, or undefined until the single-row detail
 * table lands. The backend filters the table to the route's userId, so the first
 * (only) row is the requested user.
 *
 * @param context The project context (scopes + user collection).
 */
export function createHilosUserDetail<TUser extends User>(
  context: HilosUsersContext<TUser>,
): ReadonlySignal<HilosUserDetailRow | undefined> {
  const detailRows = context.scopes.pageTableSignal(USER_DETAIL_TABLE)

  return computedSignal(() => {
    const rows = detailRows.get()

    if (rows.length === 0) {
      return undefined
    }
    const row = rows[0]
    const identities = recordSlot(row.slots[USER_IDENTITIES_SLOT])
    const secondFactor = recordSlot(row.slots[USER_SECOND_FACTORS_SLOT])?.[
      USER_HAS_SECOND_FACTOR_FIELD
    ]
    const ref = row.slots[USER_SLOT] as EntityRef | undefined
    const user = ref ? context.users.signal(ref).get() : undefined
    const timeZoneHidden = ref
      ? context.users.hidden(ref, USER_TIME_ZONE_FIELD).get()
      : false
    const deletion = recordSlot(row.slots[USER_DELETION_SLOT])
    const deletionEffectiveAt = deletion
      ? readNumberOrNull(deletion, USER_DELETION_EFFECTIVE_AT_FIELD)
      : null
    const deletionGraceDays = deletion
      ? readNumberOrNull(deletion, USER_DELETION_GRACE_DAYS_FIELD)
      : null

    return {
      ...resolveHilosUserRow(row, context.users),
      timeZone: timeZoneHidden ? HIDDEN_VALUE : (user?.timeZone ?? null),
      admin: user?.admin ?? false,
      deletionEffectiveAt,
      deletionGraceDays:
        deletionGraceDays !== null &&
        Number.isInteger(deletionGraceDays) &&
        deletionGraceDays > 0
          ? deletionGraceDays
          : null,
      hasSecondFactor:
        typeof secondFactor === 'boolean' ? secondFactor : HIDDEN_VALUE,
      hasPassword:
        identities === undefined
          ? false
          : readBoolean(identities, USER_HAS_PASSWORD_FIELD),
      unverifiedPasswordAddress:
        identities === undefined
          ? null
          : readStringOrNull(
              identities,
              USER_UNVERIFIED_PASSWORD_ADDRESS_FIELD,
            ),
    }
  })
}

/**
 * The requested person's published photo URL; hidden fields and absent rows read as null.
 *
 * @param context The project context containing the user page's table scope.
 */
export function createHilosUserPhoto<TUser extends User>(
  context: HilosUsersContext<TUser>,
): ReadonlySignal<string | null> {
  const photoRows = context.scopes.pageTableSignal(USER_PHOTO_TABLE)

  return computedSignal(() => {
    const row = photoRows.get()[0]
    if (!row) return null
    const photo = recordSlot(row.slots[USER_PHOTO_SLOT])

    return photo === undefined
      ? null
      : readStringOrNull(photo, USER_PHOTO_FIELD)
  })
}

/** One participant's erasure part and the owner responsible for it. */
export interface HilosAccountErasurePart {
  /** The participant whose part this is. */
  readonly participant: string
  /** The owner responsible for erasing this part. */
  readonly owner: string
  /** The person whose part is being erased. */
  readonly userId: number
  /** Whether this part has finished. */
  readonly done: boolean
}

/** One participant whose work the erasure is waiting for. */
export interface HilosAccountErasureWait {
  /** The participant whose work is still awaited. */
  readonly participant: string
  /** The person whose work is still awaited. */
  readonly userId: number
}

/** The safe reason an account's erasure final was refused, kept until it passes. */
export interface HilosAccountErasureRefusal {
  /** The person whose final was refused. */
  readonly userId: number
  /** The table still referencing the person, or `null` when the refusal named none. */
  readonly table: string | null
}

/** The progress of a begun account erasure, as the card reads it. */
export interface HilosAccountErasure {
  /** The operation request's start, in absolute server epoch milliseconds. */
  readonly startedAt: number
  /** The participants' erasure parts. */
  readonly parts: readonly HilosAccountErasurePart[]
  /** The participants whose work is still awaited. */
  readonly waits: readonly HilosAccountErasureWait[]
  /** The reasons of refused finals, in the circle's order; empty when none stands. */
  readonly refusals: readonly HilosAccountErasureRefusal[]
}

/** Erasure envelope; its entries are read independently below. */
const accountErasureSchema = z.looseObject({
  startedAt: z.number().int(),
  parts: z.array(z.unknown()),
  waits: z.array(z.unknown()),
  refusals: z.array(z.unknown()).optional(),
})

/** One erasure part as the wire carries it. */
const accountErasurePartSchema = z.looseObject({
  participant: z.string(),
  owner: z.string(),
  userId: z.number().int(),
  done: z.boolean(),
})

/** One erasure wait as the wire carries it. */
const accountErasureWaitSchema = z.looseObject({
  participant: z.string(),
  userId: z.number().int(),
})

/** One erasure refusal as the wire carries it. */
const accountErasureRefusalSchema = z.looseObject({
  userId: z.number().int(),
  table: z.string().nullable(),
})

/**
 * Read erasure progress, or null when its envelope cannot be read. A malformed
 * or hidden part, wait or refusal drops out alone, preserving its readable
 * neighbors; an envelope without refusals has none.
 *
 * @param raw The progress as the page data or live frame carried it.
 */
export function readHilosAccountErasure(
  raw: unknown,
): HilosAccountErasure | null {
  const parsed = accountErasureSchema.safeParse(raw)
  if (!parsed.success) {
    return null
  }
  const parts: HilosAccountErasurePart[] = []
  for (const entry of parsed.data.parts) {
    const part = accountErasurePartSchema.safeParse(entry)
    if (part.success) {
      parts.push({
        participant: part.data.participant,
        owner: part.data.owner,
        userId: part.data.userId,
        done: part.data.done,
      })
    }
  }
  const waits: HilosAccountErasureWait[] = []
  for (const entry of parsed.data.waits) {
    const wait = accountErasureWaitSchema.safeParse(entry)
    if (wait.success) {
      waits.push({
        participant: wait.data.participant,
        userId: wait.data.userId,
      })
    }
  }

  const refusals: HilosAccountErasureRefusal[] = []
  for (const entry of parsed.data.refusals ?? []) {
    const refusal = accountErasureRefusalSchema.safeParse(entry)
    if (refusal.success) {
      refusals.push({
        userId: refusal.data.userId,
        table: refusal.data.table,
      })
    }
  }

  return { startedAt: parsed.data.startedAt, parts, waits, refusals }
}

/**
 * Read the erasure block of a people-list row's bar, or null when the bar is
 * about other work or its block cannot be read. The block is the card's, so a
 * malformed or hidden part, wait or refusal drops out alone, as
 * {@link readHilosAccountErasure} reads it.
 *
 * @param progress The row's bar, as the table's viewport controller holds it.
 */
export function readHilosUsersErasureBar(
  progress: HilosTableProgress,
): HilosAccountErasure | null {
  if (progress.progressKey !== HILOS_USERS_ERASURE_PROGRESS_KEY) {
    return null
  }
  return readHilosAccountErasure(progress.detail)
}

/** One participant's merge part and the owner responsible for it. */
export interface HilosAccountMergePart {
  /** The participant whose part this is. */
  readonly participant: string
  /** The owner responsible for this part. */
  readonly owner: string
  /** The person whose part this is, or null when hidden. */
  readonly userId: number | null
  /** Whether this part has finished. */
  readonly done: boolean
}

/** One participant whose work the merge is waiting for. */
export interface HilosAccountMergeWait {
  /** The participant whose work is still awaited. */
  readonly participant: string
  /** The person whose work is awaited, or null when hidden. */
  readonly userId: number | null
}

/** The recorded merge choice, without inspecting current sign-in methods. */
export interface HilosAccountMergeChoice {
  /** The recorded password choice, or null when absent or hidden. */
  readonly passwordFate: HilosPasswordFate | null
  /** The recorded protection choice, or null when absent or hidden. */
  readonly secondFactorFate: HilosSecondFactorFate | null
  /** The recorded survivor protection expectation, or null when absent or hidden. */
  readonly expectedSurvivorHasSecondFactor: boolean | null
  /** The recorded loser protection expectation, or null when absent or hidden. */
  readonly expectedLoserHasSecondFactor: boolean | null
}

/** A merge refusal and the server's ready-to-display words. */
export interface HilosAccountMergeRefusal {
  /** The existing backend refusal code; it supplies no local refusal sentence. */
  readonly code:
    | 'missing'
    | 'survivor_merged'
    | 'loser_merged'
    | 'being_deleted'
    | 'occupied'
    | 'password_fate_required'
    | 'protection_changed'
    | 'second_factor_fate_required'
    | 'loser_without_second_factor'
    | 'survivor_without_second_factor'
    | 'loser_pending_removal'
    | 'survivor_pending_removal'
  /** The server reason, preserved verbatim. */
  readonly reason: string
}

/** Safe merge progress shared by administrators and viewers of admin view mode. */
export interface HilosAccountMergeProgress {
  /** The operation identifier, or null when hidden. */
  readonly operationId: number | null
  /** The surviving person, or null when hidden. */
  readonly survivorUserId: number | null
  /** The folded person, or null when hidden. */
  readonly loserUserId: number | null
  /** The common progress state; end alone does not mean success. */
  readonly state: 'preparing' | 'wait' | 'refusal' | 'end'
  /** The operation stage, or null when hidden. */
  readonly stage: 'preparing' | 'go' | 'cancelling' | null
  /** The explicit outcome; only completed means success. Null reveals no outcome. */
  readonly outcome: 'completed' | 'not_started' | null
  /** Whether the merge has given its work. */
  readonly given: boolean
  /** Whether the merge has received its work. */
  readonly received: boolean
  /** The recorded choice, or null when hidden. */
  readonly choice: HilosAccountMergeChoice | null
  /** The server refusal, or null when absent or hidden. */
  readonly refusal: HilosAccountMergeRefusal | null
  /** The independently readable, distinct participant parts. */
  readonly parts: readonly HilosAccountMergePart[]
  /** The independently readable, distinct waits. */
  readonly waits: readonly HilosAccountMergeWait[]
}

/** Read a private field strictly, normalizing only the wire's hidden mark to null. */
function mergePrivateField<T extends z.ZodType>(schema: T) {
  return z.preprocess(
    (raw) => (isHiddenValue(raw) ? null : raw),
    schema.nullable(),
  )
}

const accountMergeIdSchema = mergePrivateField(z.number().int().positive())
const accountMergeChoiceSchema = z.object({
  passwordFate: mergePrivateField(z.enum(['survivor', 'loser', 'none'])),
  secondFactorFate: mergePrivateField(z.enum(['survivor', 'both'])),
  expectedSurvivorHasSecondFactor: mergePrivateField(z.boolean()),
  expectedLoserHasSecondFactor: mergePrivateField(z.boolean()),
})
const accountMergeRefusalSchema = z.object({
  code: z.enum([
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
  ]),
  reason: z.string(),
})
const accountMergeProgressSchema = z.object({
  [ACCOUNT_MERGE_OPERATION_ID_FIELD]: accountMergeIdSchema,
  survivorUserId: accountMergeIdSchema,
  loserUserId: accountMergeIdSchema,
  state: z.enum(['preparing', 'wait', 'refusal', 'end']),
  stage: mergePrivateField(z.enum(['preparing', 'go', 'cancelling'])),
  outcome: mergePrivateField(z.enum(['completed', 'not_started'])),
  given: z.boolean(),
  received: z.boolean(),
  choice: mergePrivateField(accountMergeChoiceSchema),
  refusal: mergePrivateField(accountMergeRefusalSchema),
  parts: z.array(z.unknown()),
  waits: z.array(z.unknown()),
})
const accountMergePartSchema = z.object({
  participant: z.string(),
  owner: z.string(),
  userId: accountMergeIdSchema,
  done: z.boolean(),
})
const accountMergeWaitSchema = z.object({
  participant: z.string(),
  userId: accountMergeIdSchema,
})

/**
 * Read the safe merge projection. An invalid envelope reads as null; a malformed
 * part or wait drops out alone. Hidden private fields become null, preserving
 * common progress. Repeated part and wait tuples keep their first readable entry.
 * Unknown fields never enter the returned model.
 *
 * @param raw The progress as the page data or live frame carried it.
 */
export function readHilosAccountMerge(
  raw: unknown,
): HilosAccountMergeProgress | null {
  const parsed = accountMergeProgressSchema.safeParse(raw)
  if (!parsed.success) return null

  const parts: HilosAccountMergePart[] = []
  const partKeys = new Set<string>()
  for (const entry of parsed.data.parts) {
    const part = accountMergePartSchema.safeParse(entry)
    if (!part.success) continue
    const key = JSON.stringify([
      part.data.participant,
      part.data.owner,
      part.data.userId,
    ])
    if (partKeys.has(key)) continue
    partKeys.add(key)
    parts.push(part.data)
  }

  const waits: HilosAccountMergeWait[] = []
  const waitKeys = new Set<string>()
  for (const entry of parsed.data.waits) {
    const wait = accountMergeWaitSchema.safeParse(entry)
    if (!wait.success) continue
    const key = JSON.stringify([wait.data.participant, wait.data.userId])
    if (waitKeys.has(key)) continue
    waitKeys.add(key)
    waits.push(wait.data)
  }

  return { ...parsed.data, parts, waits }
}

/** Reservation and eligibility facts, without granting permission to mutate. */
export interface HilosAccountMergeAvailability {
  /** Whether a durable operation currently reserves the person. */
  readonly reserved: boolean
  /** Whether the person may currently be selected for a merge. */
  readonly available: boolean
}

/**
 * Read merge eligibility without coercion; unknown, hidden or contradictory facts stay unknown.
 *
 * @param raw The availability block from the merge slot, page section or standing frame.
 */
export function readHilosAccountMergeAvailability(
  raw: unknown,
): HilosAccountMergeAvailability | null {
  const value = recordSlot(raw)
  if (
    value === undefined ||
    isHiddenValue(raw) ||
    typeof value['reserved'] !== 'boolean' ||
    typeof value['available'] !== 'boolean' ||
    (value['reserved'] && value['available'])
  ) {
    return null
  }
  return { reserved: value['reserved'], available: value['available'] }
}

/** The person's standing and operation progress, and their mount lifecycle. */
export interface HilosUserStanding {
  /**
   * The standing, or `null` before the page answered and wherever it cannot be
   * read — a viewer of the admin view mode is sent it hidden.
   */
  readonly standing: ReadonlySignal<HilosAccountStanding | null>
  /** The begun erasure's progress, or null when absent or unreadable. */
  readonly erasure: ReadonlySignal<HilosAccountErasure | null>
  /** The begun merge's progress, or null when absent or unreadable. */
  readonly merge: ReadonlySignal<HilosAccountMergeProgress | null>
  /** Current reservation and merge eligibility, or null when absent or unreadable. */
  readonly mergeAvailability: ReadonlySignal<HilosAccountMergeAvailability | null>
  /** Start taking standing and operation progress from page data and live frames. */
  start(): void
  /** Stop taking them and forget them — call on unmount. */
  dispose(): void
}

/**
 * The one verdict a user card reads its person's standing from (HIL-945): the
 * page's standing, operation progress and merge availability data, then every
 * `hilos_account_standing_state` frame after it — whichever arrived last.
 * A frame naming another person than the card's row is a late one from the
 * card left behind and is not taken.
 *
 * @param context The project context (the scope stores and the connection the frames ride).
 */
export function createHilosUserStanding(
  context: Pick<HilosUsersContext, 'scopes' | 'connection'>,
): HilosUserStanding {
  const standing = createSignal<HilosAccountStanding | null>(null)
  const erasure = createSignal<HilosAccountErasure | null>(null)
  const merge = createSignal<HilosAccountMergeProgress | null>(null)
  const mergeAvailability = createSignal<HilosAccountMergeAvailability | null>(
    null,
  )
  const detailRows = context.scopes.pageTableSignal(USER_DETAIL_TABLE)
  let stop: (() => void) | null = null
  // Remember the source identity through stop/start; rereading a consumed
  // snapshot must not restore progress forgotten by access, person or dispose.
  let mergeSnapshot:
    { page: ReturnType<ScopeManager['page']>; raw: unknown } | undefined

  /**
   * Whether a frame speaks about the person the card shows: the card's row names
   * them once it has arrived, and until then the frame is this card's by address.
   *
   * @param userId The person the frame names.
   */
  function aboutShownPerson(userId: unknown): boolean {
    const row = detailRows.get()[0]

    return row === undefined || Number(row.rowKey) === userId
  }

  return {
    standing,
    erasure,
    merge,
    mergeAvailability,
    start() {
      stop?.()
      const section = context.scopes.pageDataSignal(HILOS_USER_STANDING_SECTION)
      standing.set(readHilosAccountStanding(section.get()))
      const offSection = subscribeSignal(section, (raw) =>
        standing.set(readHilosAccountStanding(raw)),
      )
      const erasureSection = context.scopes.pageDataSignal(
        HILOS_USER_ERASURE_SECTION,
      )
      erasure.set(readHilosAccountErasure(erasureSection.get()))
      const offErasureSection = subscribeSignal(erasureSection, (raw) =>
        erasure.set(readHilosAccountErasure(raw)),
      )
      const mergeSection = context.scopes.pageDataSignal(
        HILOS_USER_MERGE_SECTION,
      )
      let mergePerson = detailRows.get()[0]?.rowKey
      const takeMerge = (raw: unknown): void => {
        mergePerson = detailRows.get()[0]?.rowKey
        merge.set(
          readableHilosAccountMergeProgress(
            readHilosAccountMerge(raw),
            hilosAdminAccess.get(),
          ),
        )
      }
      const takeMergeSection = (raw: unknown): void => {
        mergeSnapshot = { page: context.scopes.page(), raw }
        takeMerge(raw)
      }
      const rawMerge = mergeSection.get()
      if (
        mergeSnapshot === undefined ||
        mergeSnapshot.page !== context.scopes.page() ||
        !Object.is(mergeSnapshot.raw, rawMerge)
      ) {
        takeMergeSection(rawMerge)
      }
      const offMergeSection = subscribeSignal(mergeSection, (raw) =>
        takeMergeSection(raw),
      )
      // A withheld replacement may precede the session verdict. Keep it whole;
      // every other access change forgets the snapshot until a fresh source.
      const offMergeAccess = subscribeSignal(hilosAdminAccess, (access) =>
        merge.set(
          access === 'view'
            ? readableHilosAccountMergeProgress(merge.get(), access)
            : null,
        ),
      )
      const shownPerson = computedSignal(() => detailRows.get()[0]?.rowKey)
      const offMergePerson = subscribeSignal(shownPerson, (person) => {
        if (person !== undefined) {
          // Page data can precede its first row. That row adopts the source;
          // replacing an already named person forgets the previous source.
          if (mergePerson !== undefined && person !== mergePerson) {
            merge.set(null)
          }
          mergePerson = person
        }
      })
      const availabilitySection = context.scopes.pageDataSignal(
        HILOS_USER_MERGE_AVAILABILITY_SECTION,
      )
      mergeAvailability.set(
        readHilosAccountMergeAvailability(availabilitySection.get()),
      )
      const offAvailabilitySection = subscribeSignal(
        availabilitySection,
        (raw) => mergeAvailability.set(readHilosAccountMergeAvailability(raw)),
      )
      const offFrames = context.connection.on(
        'projectSignal',
        (signal: ProjectSignal) => {
          if (signal.type !== SIGNAL_ACCOUNT_STANDING_STATE) {
            return
          }
          const frame = signal.data as z.infer<
            typeof accountStandingStateSchema
          >
          if (aboutShownPerson(frame.userId)) {
            standing.set(readHilosAccountStanding(frame.accountStanding))
            erasure.set(readHilosAccountErasure(frame.accountErasure))
          }
          const row = detailRows.get()[0]
          if (row !== undefined && Number(row.rowKey) === frame.userId) {
            takeMerge(frame.accountMerge)
            mergeAvailability.set(
              readHilosAccountMergeAvailability(frame.accountMergeAvailability),
            )
          }
        },
      )
      stop = () => {
        offSection()
        offErasureSection()
        offMergeSection()
        offMergeAccess()
        offMergePerson()
        offAvailabilitySection()
        offFrames()
      }
    },
    dispose() {
      stop?.()
      stop = null
      standing.set(null)
      erasure.set(null)
      merge.set(null)
      mergeAvailability.set(null)
    },
  }
}

/**
 * The badge a card's header shows for the standing shown (HIL-945); the people
 * list shows the merged one beside the name (HIL-1292). The ladder of what is
 * shown runs merged → erasing → blocked → frozen → deletion scheduled; a begun
 * erasure reads "Being deleted" (HIL-1957).
 */
export interface HilosStandingBadge {
  /** The badge's word. */
  readonly label:
    'Merged' | 'Being deleted' | 'Blocked' | 'Frozen' | 'Deletion scheduled'
  /** The Bootstrap color of the badge, the one the shell uses for the same standing. */
  readonly tone: HilosStandingTone
  /** The Bootstrap Icon beside the word. */
  readonly icon:
    'bi-sign-merge-left' | 'bi-slash-circle' | 'bi-snow' | 'bi-trash'
}

/**
 * The badge beside the presence in a card's header: one, for the standing
 * shown — merged, erasing, blocked, frozen or deletion scheduled, in that order
 * of precedence — in the color and with the icon the shell uses for it, or
 * `null` for an account with nothing standing against it.
 *
 * @param kind The standing shown.
 */
export function hilosStandingBadge(
  kind: HilosAccountStandingKind,
): HilosStandingBadge | null {
  switch (kind) {
    case 'merged':
      return {
        label: 'Merged',
        tone: hilosStandingTone(kind),
        icon: 'bi-sign-merge-left',
      }
    case 'erasing':
      return {
        label: 'Being deleted',
        tone: hilosStandingTone(kind),
        icon: 'bi-trash',
      }
    case 'blocked':
      return {
        label: 'Blocked',
        tone: hilosStandingTone(kind),
        icon: 'bi-slash-circle',
      }
    case 'frozen':
      return { label: 'Frozen', tone: hilosStandingTone(kind), icon: 'bi-snow' }
    case 'deletion_scheduled':
      return {
        label: 'Deletion scheduled',
        tone: hilosStandingTone(kind),
        icon: 'bi-trash',
      }
    default:
      return null
  }
}

/** What the card of a merged account says in place of its action sections (HIL-1292). */
export const HILOS_USER_MERGED_COPY = {
  into: 'This account was merged into',
  gone: 'This account was merged into another one.',
  open: 'Open card',
} as const

/**
 * The notice a card draws under its header for a merged account (HIL-1292): the
 * account it went into, down the chain to its live end, and the way there.
 */
export interface HilosUserMergedNotice {
  /** The live end of the merge chain, or `null` when the chain leads nowhere. */
  readonly userId: number | null
  /** That account's name, hidden for a viewer of the admin view mode, or `null` with no account to name. */
  readonly name: Hideable<string> | null
  /** The path of that account's card, or `null` when there is no account to open. */
  readonly path: string | null
}

/**
 * The merged notice of a card, or `null` for an account that was never merged
 * or while the card has no standing to read it from. The card of a merged
 * account draws this and no action section: every action over it is refused
 * by the server, so there is nothing to offer.
 *
 * @param standing The person's standing, or `null` while the card has none.
 */
export function hilosUserMergedNotice(
  standing: HilosAccountStanding | null,
): HilosUserMergedNotice | null {
  if (standing === null || standing.shown !== 'merged') {
    return null
  }
  const userId = standing.mergedInto

  return {
    userId,
    name: standing.mergedIntoName,
    path:
      userId === null
        ? null
        : resolveHilosPath(HilosPages.USER, { userId: String(userId) }),
  }
}

/**
 * Whether the card offers any action over the account: not for a merged one
 * (HIL-1292), whose every action the server refuses, and not for one whose
 * erasure has begun (HIL-1957), which cannot be taken back. While the card has
 * no standing yet, it offers them as before the verdict existed.
 *
 * @param standing The person's standing, or `null` while the card has none.
 */
export function hilosUserOffersActions(
  standing: HilosAccountStanding | null,
): boolean {
  return (
    standing === null ||
    (standing.shown !== 'merged' && standing.shown !== 'erasing')
  )
}

/**
 * What the card of an account being erased says (HIL-1957): the line under its
 * header, and the section that shows the erasure's progress. The line is the
 * sentence the server refuses a sign-in of such an account with.
 */
export const HILOS_USER_ERASURE_COPY = {
  notice: 'This account is being deleted.',
  title: 'Account erasure',
  inProgress: 'Erasure in progress',
  started: 'Started {dateTime} — it cannot be canceled',
  parts: 'Parts',
  expected: 'Expected',
  done: 'Done',
  waits: 'Waiting for an owner',
  refusals: 'Refused',
  refusedTable: 'Table {table} still references the account',
  refusedOther: 'Another table still references the account',
} as const

/**
 * The line a card draws under its header while the account is being erased,
 * or `null` for any other standing and while the card has none.
 *
 * @param standing The person's standing, or `null` while the card has none.
 */
export function hilosUserErasingNotice(
  standing: HilosAccountStanding | null,
): string | null {
  return standing?.shown === 'erasing' ? HILOS_USER_ERASURE_COPY.notice : null
}

/** One erasure part as the card's erasure section lists it. */
export interface HilosUserErasurePartLine {
  /** The line's key among the parts. */
  readonly key: string
  /** The participant's key, as the wire carried it. */
  readonly participant: string
  /** The other account the part is about, or `null` when it is the card's own. */
  readonly account: number | null
  /** Whether the part has finished. */
  readonly done: boolean
  /** The part's state in words. */
  readonly state: string
}

/** One awaited owner as the card's erasure section lists it. */
export interface HilosUserErasureWaitLine {
  /** The line's key among the waits. */
  readonly key: string
  /** The participant's key, as the wire carried it. */
  readonly participant: string
  /** The other account the wait is about, or `null` when it is the card's own. */
  readonly account: number | null
}

/** One refused final as the card's erasure section lists it. */
export interface HilosUserErasureRefusalLine {
  /** The line's key among the refusals. */
  readonly key: string
  /** The other account refused, or `null` when it is the card's own. */
  readonly account: number | null
  /** The refusal in words. */
  readonly text: string
}

/** The card's section about a begun erasure (HIL-1957). */
export interface HilosUserErasureSection {
  /** When the erasure started, and that it cannot be canceled. */
  readonly started: string
  /** The participants' parts, in the wire's order. */
  readonly parts: readonly HilosUserErasurePartLine[]
  /** The owners still awaited, in the wire's order. */
  readonly waits: readonly HilosUserErasureWaitLine[]
  /** The refused finals, in the wire's order. */
  readonly refusals: readonly HilosUserErasureRefusalLine[]
}

/**
 * The card's erasure section, or `null` while no erasure progress stands. A
 * line about the card's own person names no account; a line about an account
 * merged into it names that account. Participant keys and table names are shown
 * as they came. The start is presented in the reader's zone, so call this inside
 * a computed signal.
 *
 * @param erasure The erasure progress, or `null` when none stands.
 * @param shownUserId The person the card shows, absent until the table arrives.
 */
export function hilosUserErasureSection(
  erasure: HilosAccountErasure | null,
  shownUserId: number | undefined,
): HilosUserErasureSection | null {
  if (erasure === null) {
    return null
  }
  const copy = HILOS_USER_ERASURE_COPY
  const account = (userId: number): number | null =>
    userId === shownUserId ? null : userId

  return {
    started: copy.started.replace(
      '{dateTime}',
      formatMoment(erasure.startedAt, { kind: 'dateTime' }) ?? '—',
    ),
    parts: erasure.parts.map((part) => ({
      key: `${part.participant}:${part.owner}:${String(part.userId)}`,
      participant: part.participant,
      account: account(part.userId),
      done: part.done,
      state: part.done ? copy.done : copy.expected,
    })),
    waits: erasure.waits.map((wait) => ({
      key: `${wait.participant}:${String(wait.userId)}`,
      participant: wait.participant,
      account: account(wait.userId),
    })),
    refusals: erasure.refusals.map((refusal) => ({
      key: String(refusal.userId),
      account: account(refusal.userId),
      text:
        refusal.table === null
          ? copy.refusedOther
          : copy.refusedTable.replace('{table}', refusal.table),
    })),
  }
}

/** Page data key of whether the card links to the person's sessions in Analytics (HIL-1420). */
export const HILOS_USER_ANALYTICS_ENABLED_KEY = 'analyticsEnabled'

/** Caption of the card's link to the person's sessions in Analytics. */
export const HILOS_USER_ANALYTICS_LINK_LABEL = 'Actions in Analytics'

/**
 * Whether the card may link to the person's page in Analytics: the project has
 * the feature and serves the page. Anything but a literal `true` — absent,
 * hidden, malformed — keeps the link away.
 *
 * @param scopes The page scope holding the card's answer.
 */
export function hilosUserAnalyticsEnabled(
  scopes: ScopeManager,
): ReadonlySignal<boolean> {
  const source = scopes.pageDataSignal(HILOS_USER_ANALYTICS_ENABLED_KEY)

  return computedSignal(() => source.get() === true)
}

/**
 * The address of the person's page in Analytics, or `null` when the card draws
 * no link: Analytics is off, the card has no valid person yet, or the
 * application has no address for the page.
 *
 * @param enabled Whether the card may link to Analytics.
 * @param userId The person on the card, or `undefined` before the card has one.
 * @param resolvePath The application's resolver over its merged route map.
 */
export function hilosUserAnalyticsPath(
  enabled: boolean,
  userId: number | undefined,
  resolvePath: HilosPathResolver,
): string | null {
  if (
    !enabled ||
    userId === undefined ||
    !Number.isSafeInteger(userId) ||
    userId <= 0
  ) {
    return null
  }

  return (
    resolvePath(HilosPages.ANALYTICS_PERSON, {
      [ANALYTICS_PERSON_ROUTE_PARAM]: String(userId),
    }) ?? null
  )
}

/**
 * The rename action surface for the user-detail view. The backend acks a rename
 * through dedicated project signals rather than the framework action_error, so
 * success is observed state-driven in the view (the committed name reaches the
 * name it sent) while a failure is surfaced here from the fail ack. The fail signal has
 * no registered schema, so it arrives as an `unknownSignal`; we react to its type
 * only and never read its raw payload (the parse boundary stays the one place
 * that interprets a frame — wire-protocol.md).
 *
 * @param context The project context (the live connection the rename rides).
 */
export function createHilosUserRename(
  context: HilosUsersContext,
): HilosUserRename {
  const error = createSignal<string | null>(null)

  // A rejected rename arrives as the backend's fail ack; surface a generic
  // message (the reason text stays backend-side, behind the unregistered schema).
  context.connection.on('unknownSignal', (signal) => {
    if (signal.type === HILOS_USER_UPDATE_FAIL) {
      error.set('Could not rename the user. Please try again.')
    }
  })

  return {
    renameError: error,
    clearRenameError: () => error.set(null),
    submitRename(id, name) {
      error.set(null)

      return context.connection.sendAction(HILOS_USER_UPDATE_ACTION, {
        id,
        name,
      })
    },
  }
}

/**
 * The impersonation surface for the person's card (on the users list until
 * HIL-1170): the takeover submits as a
 * tracked action over the lifecycle, returning an ActionHandle whose `done`
 * resolves on the page's `::success` ack and rejects with the reason on `::fail`
 * — the confirm modal closes on the first and stays open with the sentence on the
 * second (authoritative-backend). Success needs nothing else: the takeover
 * arrives as the rebound session on the handshake broadcast, which redraws the
 * shell and drops this admin-only page on its own.
 *
 * @param context The project context (the scope stores and the action lifecycle).
 */
export function createHilosImpersonate(
  context: HilosUsersContext,
): HilosImpersonate {
  return {
    currentUserId: sessionUserId(context.scopes),
    start(targetUserId) {
      return context.actions.dispatch(HILOS_IMPERSONATE_START_ACTION, {
        targetUserId,
      })
    },
  }
}

/** English copy for the account-merge password fate choices. */
export const HILOS_ACCOUNT_MERGE_PASSWORD_COPY = {
  legend: 'Both accounts have a password. Which one stays?',
  survivor: 'The survivor password',
  loser: 'The other account password',
  none: 'Neither password; set a new one in Profile',
  otherRemoved: '{address} is not confirmed and will be removed, not moved.',
  survivorRemoved: '{address} is not confirmed and will be removed.',
} as const

/** One password fate choice presented in the account merge window. */
export interface HilosPasswordFateChoice {
  /** The value sent to the merge action. */
  readonly value: HilosPasswordFate
  /** Option label in the radio group. */
  readonly label: string
  /** Explanatory removal notices for unverified addresses that will be removed under this choice. */
  readonly removes: readonly string[]
}

/**
 * Resolves the password fate choices and their removal warnings for the account merge dialog.
 *
 * When both accounts own a password, the merge keeps at most one password. Any password identity
 * that is not kept is removed rather than demoted to a link if its sign-in address is unverified
 * ({@see Identities::demotePasswordToMagicLink()}, HIL-692/HIL-713). The dialog warns about each
 * address that will be removed under each choice.
 *
 * @param survivor The survivor account detail, or null/undefined if not available.
 * @param loser The candidate account to be merged, or null/undefined if not available.
 * @returns The fate choices in order: survivor, loser, none.
 */
export function hilosPasswordFateChoices(
  survivor:
    Pick<HilosUserDetailRow, 'unverifiedPasswordAddress'> | null | undefined,
  loser:
    | Pick<HilosMergeCandidateRow, 'unverifiedPasswordAddress'>
    | null
    | undefined,
): readonly HilosPasswordFateChoice[] {
  const loserAddress = loser?.unverifiedPasswordAddress
  const survivorAddress = survivor?.unverifiedPasswordAddress
  const loserNotice =
    typeof loserAddress === 'string' && loserAddress.length > 0
      ? HILOS_ACCOUNT_MERGE_PASSWORD_COPY.otherRemoved.replace(
          '{address}',
          loserAddress,
        )
      : null
  const survivorNotice =
    typeof survivorAddress === 'string' && survivorAddress.length > 0
      ? HILOS_ACCOUNT_MERGE_PASSWORD_COPY.survivorRemoved.replace(
          '{address}',
          survivorAddress,
        )
      : null

  return [
    {
      value: 'survivor',
      label: HILOS_ACCOUNT_MERGE_PASSWORD_COPY.survivor,
      removes: loserNotice ? [loserNotice] : [],
    },
    {
      value: 'loser',
      label: HILOS_ACCOUNT_MERGE_PASSWORD_COPY.loser,
      removes: survivorNotice ? [survivorNotice] : [],
    },
    {
      value: 'none',
      label: HILOS_ACCOUNT_MERGE_PASSWORD_COPY.none,
      removes: [
        ...(loserNotice ? [loserNotice] : []),
        ...(survivorNotice ? [survivorNotice] : []),
      ],
    },
  ]
}

const accountMergeAcceptedSchema = z
  .object({ [ACCOUNT_MERGE_OPERATION_ID_FIELD]: z.number().int().positive() })
  .strict()

/**
 * The tracked account-merge action for a user-detail view.
 *
 * @param context The project context whose action lifecycle dispatches the merge.
 */
export function createHilosAccountMerge(
  context: HilosUsersContext,
): HilosAccountMerge {
  return {
    merge(
      survivorUserId,
      loserUserId,
      passwordFate,
      secondFactorFate,
      expectedSurvivorHasSecondFactor,
      expectedLoserHasSecondFactor,
    ) {
      return context.actions.dispatch(
        HILOS_USER_MERGE_ACTION,
        {
          survivorUserId,
          loserUserId,
          ...(passwordFate === undefined ? {} : { passwordFate }),
          ...(secondFactorFate === undefined ? {} : { secondFactorFate }),
          expectedSurvivorHasSecondFactor,
          expectedLoserHasSecondFactor,
        },
        { replySchema: accountMergeAcceptedSchema },
      )
    },
    cancel(operationId) {
      return context.actions.dispatch(HILOS_USER_MERGE_CANCEL_ACTION, {
        operationId,
      })
    },
  }
}

/** The tracked account-card operations and the identity behind their controls. */
export interface HilosUserLifecycle {
  /** Person behind the current session. */
  readonly currentUserId: ReadonlySignal<number | null>
  /** Deletion grace period from the page's first answer, or hidden for a view-mode viewer. */
  readonly graceDays: ReadonlySignal<Hideable<number> | null>
  /** The impersonation settings from the page's first answer, or null when it carried none (HIL-1170). */
  readonly impersonation: ReadonlySignal<HilosUserImpersonationSettings | null>
  /**
   * Grant or remove administrator rights.
   * @param userId The target account.
   * @param admin The requested rights flag.
   */
  setAdmin(userId: number, admin: boolean): ActionHandle
  /**
   * Block the account or lift its block.
   * @param userId The target account.
   * @param block The requested block flag.
   */
  setBlock(userId: number, block: boolean): ActionHandle
  /**
   * Schedule deletion or cancel the standing request.
   * @param userId The target account.
   * @param scheduled Whether a deletion request should stand.
   */
  setDeletion(userId: number, scheduled: boolean): ActionHandle
}

/**
 * Account-card controls read committed state and dispatch tracked page actions.
 * @param context The page stores and the action lifecycle.
 */
export function createHilosUserLifecycle(
  context: HilosUsersContext,
): HilosUserLifecycle {
  const graceDays = context.scopes.pageDataSignal(USER_DELETION_GRACE_DAYS_KEY)
  const impersonation = context.scopes.pageDataSignal(USER_IMPERSONATION_KEY)
  const sessionPolicySlot = context.scopes.session.data.signal(
    IMPERSONATION_POLICY_KEY,
  )

  return {
    currentUserId: sessionUserId(context.scopes),
    impersonation: computedSignal(() => {
      const pageSettings = readHilosUserImpersonationSettings(
        impersonation.get(),
      )
      if (pageSettings === null) {
        return null
      }
      const rawSlot = sessionPolicySlot.get()
      const parsedSession = impersonationPolicySchema.safeParse(rawSlot)
      if (parsedSession.success) {
        const policy = parsedSession.data

        return {
          allowed: policy.allowed,
          scope: policy.viewOnly ? 'view' : 'act',
          carryAdmin: policy.carryAdmin,
          blocked: policy.blocked,
          frozen: policy.frozen,
          equal: policy.equal,
        }
      }

      return pageSettings
    }),
    graceDays: computedSignal(() => {
      const value = graceDays.get()

      if (isHiddenValue(value)) {
        return value
      }

      return typeof value === 'number' && Number.isInteger(value) && value >= 1
        ? value
        : null
    }),
    setAdmin: (userId, admin) =>
      context.actions.dispatch(HILOS_USER_ADMIN_SET_ACTION, { userId, admin }),
    setBlock: (userId, block) =>
      context.actions.dispatch(HILOS_USER_BLOCK_SET_ACTION, { userId, block }),
    setDeletion: (userId, scheduled) =>
      context.actions.dispatch(HILOS_USER_DELETION_SET_ACTION, {
        userId,
        scheduled,
      }),
  }
}

/**
 * Presentation copy for the users list.
 */
export const HILOS_USERS_LIST_COPY = { you: 'You' } as const

/**
 * What the users list says above the bar of an account being erased
 * (HIL-1956), beside the card's {@link HILOS_USER_ERASURE_COPY}.
 */
export const HILOS_USERS_ERASURE_COPY = {
  count: '{done} of {total} parts done',
  started: 'started {dateTime}',
  more: '+{count} more',
} as const

/** How many entries one line of the list's erasure caption shows before "+N more". */
export const HILOS_USERS_ERASURE_LIMIT = 3

/** One line of the list's erasure caption: the entries it shows and what it leaves out. */
export interface HilosUsersErasureList<L> {
  /** The first entries, at most {@link HILOS_USERS_ERASURE_LIMIT}, in the wire's order. */
  readonly shown: readonly L[]
  /** "+N more" for the entries left to the card, or null when none are left out. */
  readonly more: string | null
}

/** The caption the users list draws above the bar of an account being erased. */
export interface HilosUsersErasureCaption {
  /** "Erasure in progress", then the count of parts done and the start when known. */
  readonly summary: string
  /** The parts not done yet. */
  readonly expected: HilosUsersErasureList<HilosUserErasurePartLine>
  /** The owners still awaited. */
  readonly waits: HilosUsersErasureList<HilosUserErasureWaitLine>
  /** The refused finals. */
  readonly refusals: HilosUsersErasureList<HilosUserErasureRefusalLine>
}

/**
 * The caption above a users-list row's bar, or `null` when the bar is about
 * other work. Only what stands in the way is listed: parts not done, owners
 * awaited, refusals — the done parts are what the bar counts. A block that
 * cannot be read leaves the summary alone and every list empty. An entry about
 * another account of the row's circle names that account. The start is
 * presented in the reader's zone, so call this inside a computed signal.
 *
 * @param progress The row's bar, as the table's viewport controller holds it.
 * @param rowId The account the row shows.
 */
export function hilosUsersErasureCaption(
  progress: HilosTableProgress,
  rowId: number,
): HilosUsersErasureCaption | null {
  if (progress.progressKey !== HILOS_USERS_ERASURE_PROGRESS_KEY) {
    return null
  }
  const erasure = readHilosUsersErasureBar(progress)
  const summary: string[] = [HILOS_USER_ERASURE_COPY.inProgress]

  if (erasure !== null && progress.total !== null) {
    summary.push(
      HILOS_USERS_ERASURE_COPY.count
        .replace('{done}', String(progress.current))
        .replace('{total}', String(progress.total)),
    )
  }
  if (erasure !== null) {
    summary.push(
      HILOS_USERS_ERASURE_COPY.started.replace(
        '{dateTime}',
        formatMoment(erasure.startedAt, { kind: 'dateTime' }) ?? '—',
      ),
    )
  }
  const section = hilosUserErasureSection(erasure, rowId)

  return {
    summary: summary.join(' · '),
    expected: erasureList(section?.parts.filter((part) => !part.done) ?? []),
    waits: erasureList(section?.waits ?? []),
    refusals: erasureList(section?.refusals ?? []),
  }
}

/**
 * Cut one caption line down to {@link HILOS_USERS_ERASURE_LIMIT} entries.
 *
 * @param entries Every entry of the line, in the wire's order.
 */
function erasureList<L>(entries: readonly L[]): HilosUsersErasureList<L> {
  const rest = entries.length - HILOS_USERS_ERASURE_LIMIT

  return {
    shown: entries.slice(0, HILOS_USERS_ERASURE_LIMIT),
    more:
      rest > 0
        ? HILOS_USERS_ERASURE_COPY.more.replace('{count}', String(rest))
        : null,
  }
}

/**
 * Presentation copy for the users list's account merge progress caption (HIL-2005).
 */
export const HILOS_USERS_MERGE_COPY = {
  preparing: 'Preparing merge',
  inProgress: 'Merge in progress',
  refused: 'Merge refused',
  cancelling: 'Cancelling merge preparation',
  count: '{done} of {total} parts done',
  expected: 'Expected',
  waits: 'Waiting for an owner',
  more: '+{count} more',
} as const

/** How many entries one line of the list's merge caption shows before "+N more". */
export const HILOS_USERS_MERGE_LIMIT = 3

/** One item line in an account merge progress caption (HIL-2005). */
export interface HilosUsersMergeLine {
  readonly key: string
  /** The duty's name, or the server's own words for any other participant. */
  readonly participant: string
  readonly account: number | null
}

/** One section list in an account merge progress caption (HIL-2005). */
export interface HilosUsersMergeList {
  readonly shown: readonly HilosUsersMergeLine[]
  readonly more: string | null
}

/** The caption the users list draws above the bar of an account being merged (HIL-2005). */
export interface HilosUsersMergeCaption {
  readonly summary: string
  readonly expected: HilosUsersMergeList
  readonly waits: HilosUsersMergeList
  readonly refusal: string | null
}

/**
 * The caption above a users-list row's merge bar, or `null` when the bar is about
 * other work. Only what stands in the way is listed: unfinished parts, owners
 * awaited, refusal. A known duty is named in the words of the card's section
 * ({@link hilosUserMergeSection}), and any other participant in the server's
 * own words. A null or unreadable merge detail keeps the summary alone and empty
 * lists.
 *
 * @param progress The row's bar, as the table's viewport controller holds it.
 * @param rowId The account the row shows.
 * @param merge The safe merge progress model, or null when missing or unreadable.
 */
export function hilosUsersMergeCaption(
  progress: HilosTableProgress,
  rowId: number,
  merge: HilosAccountMergeProgress | null,
): HilosUsersMergeCaption | null {
  if (progress.progressKey !== HILOS_USERS_MERGE_PROGRESS_KEY) {
    return null
  }
  if (merge === null) {
    return {
      summary: HILOS_USERS_MERGE_COPY.inProgress,
      expected: { shown: [], more: null },
      waits: { shown: [], more: null },
      refusal: null,
    }
  }

  const status =
    merge.refusal !== null
      ? HILOS_USERS_MERGE_COPY.refused
      : merge.stage === 'cancelling'
        ? HILOS_USERS_MERGE_COPY.cancelling
        : merge.stage === 'preparing'
          ? HILOS_USERS_MERGE_COPY.preparing
          : HILOS_USERS_MERGE_COPY.inProgress

  const summaryParts: string[] = [status]
  if (progress.total !== null) {
    summaryParts.push(
      HILOS_USERS_MERGE_COPY.count
        .replace('{done}', String(progress.current))
        .replace('{total}', String(progress.total)),
    )
  }

  const section = hilosUserMergeSection(merge, rowId)

  return {
    summary: summaryParts.join(' · '),
    expected: mergeList(section?.pendingParts ?? []),
    waits: mergeList(section?.waits ?? []),
    refusal: merge.refusal?.reason ?? null,
  }
}

/**
 * Cut one merge caption line down to {@link HILOS_USERS_MERGE_LIMIT} entries.
 *
 * @param entries Every entry of the line, in the wire's order.
 */
function mergeList(
  entries: readonly HilosUsersMergeLine[],
): HilosUsersMergeList {
  const rest = entries.length - HILOS_USERS_MERGE_LIMIT

  return {
    shown: entries.slice(0, HILOS_USERS_MERGE_LIMIT),
    more:
      rest > 0
        ? HILOS_USERS_MERGE_COPY.more.replace('{count}', String(rest))
        : null,
  }
}

/** Presentation copy for the user Overview, without changing lifecycle verdicts. */
export const HILOS_USER_OVERVIEW_COPY = {
  openConnections: 'Open connections',
  openNow: (count: number): string => `${count} open now`,
  profile: 'Profile',
  displayName: 'Display name',
  timeZone: 'Time zone',
  automaticTimeZone: 'Automatic — follows the browser',
  changeName: 'Change name',
  accountState: 'Account state',
  actingAs: 'Acting as another person',
  dangerZone: 'Danger zone',
  states: {
    admin: { active: 'Administrator', inactive: 'Not an administrator' },
    block: { active: 'Blocked', inactive: 'Not blocked' },
    frozen: { active: 'Frozen', inactive: 'Not frozen' },
    deletion: {
      active: 'Deletion scheduled',
      inactive: 'No deletion is scheduled',
    },
  },
} as const

/** English copy shared by the three account-card views. */
export const HILOS_USER_LIFECYCLE_COPY = {
  rights: 'Rights',
  access: 'Access to the product',
  administrator: 'Administrator',
  administratorHint: 'Opens the whole admin panel of this project',
  blocked: 'Blocked',
  blockedHint: 'Sessions end, sign-in is closed',
  deletionScheduled: 'Deletion scheduled',
  deletionSummary: 'Erased on {date} — {days} left',
  deletionNone: 'No deletion is scheduled',
  frozen: 'Frozen',
  frozenNone: 'Not frozen',
  pastDeadline: 'Past deadline',
  remindersOnly: 'reminders only',
  lapsedLine: '{document} — deadline passed {date}',
  yes: 'Yes',
  no: 'No',
  grant: 'Grant rights',
  revoke: 'Remove rights',
  block: 'Block',
  unblock: 'Lift the block',
  delete: 'Delete account…',
  cancelDeletion: 'Cancel deletion',
  cancel: 'Cancel',
  actionUnavailable: 'This action is no longer available.',
  actionChanged: 'This account changed. Close this window and confirm again.',
  ownRevokeReason: 'You cannot remove your own rights',
  ownBlockReason: 'You cannot block yourself',
  ownDeleteReason: 'Delete your own account from your profile',
  adminDeleteReason: 'Remove the admin rights first',
  confirmations: {
    grant: {
      title: 'Grant admin rights',
      paragraphs: [
        'This person will have access to the whole admin panel: settings, logs, backups and users, including this screen.',
        'Rights apply immediately, without signing in again. Open tabs are updated with the access they now have.',
        'Any administrator may remove these rights, except when this is the last active administrator.',
      ],
      confirm: 'Grant rights',
      danger: false,
    },
    revoke: {
      title: 'Remove admin rights',
      paragraphs: [
        'This person will lose access to the admin panel immediately. Open admin screens will show an access refusal.',
        'Their sessions stay open and they remain signed in to the product. Only admin rights are removed.',
      ],
      confirm: 'Remove rights',
      danger: true,
    },
    block: {
      title: 'Block account',
      paragraphs: [
        'All sessions of this person end immediately. They cannot sign in again while the account is blocked.',
        'No reason is stored: the person sees that access is closed, not why.',
        'Blocking is reversible and deletes nothing. Lifting the block restores sign-in immediately.',
      ],
      confirm: 'Block',
      danger: true,
    },
    unblock: {
      title: 'Lift the block',
      paragraphs: [
        'This person can sign in again immediately, without waiting or receiving a message.',
        'Browsers still showing them "Access closed" come back signed in, without signing in again.',
      ],
      confirm: 'Lift the block',
      danger: false,
    },
    delete: {
      title: 'Delete account',
      paragraphs: [
        'After {graceDays} the account and its data are erased for good.',
        'Until then, an administrator can cancel deletion here, and the person can cancel it from their profile.',
      ],
      confirm: 'Schedule deletion',
      danger: true,
    },
    cancelDeletion: {
      title: 'Cancel deletion',
      paragraphs: [
        'The scheduled deletion is canceled. The account and its data remain.',
      ],
      confirm: 'Cancel deletion',
      danger: false,
    },
  },
} as const

/** The six parameter-free confirmations offered by the account card. */
export type HilosUserLifecycleChoice =
  keyof typeof HILOS_USER_LIFECYCLE_COPY.confirmations

/** A confirmation snapshots its addressee so a later row update cannot retarget it. */
export interface HilosUserLifecyclePrompt {
  readonly userId: number
  readonly choice: HilosUserLifecycleChoice
  readonly title: string
  readonly paragraphs: readonly string[]
  readonly confirm: string
  readonly danger: boolean
}

/** A status row and its visible reason when the control is unavailable. */
export interface HilosUserLifecycleRow {
  readonly key: 'admin' | 'block' | 'deletion'
  readonly title: string
  readonly hint: string
  readonly state: boolean
  readonly choice: HilosUserLifecycleChoice
  readonly disabled: boolean
  readonly reason: string | null
  readonly reasonSpace: string
}

/**
 * The freeze row of the access section (HIL-945): a fact without a control —
 * only the person's own acceptance lifts a freeze, and an administrator has
 * nothing to press. It is drawn between the block row and the deletion row.
 */
export interface HilosUserFrozenRow {
  readonly key: 'frozen'
  readonly title: string
  /** Whether the account is frozen. */
  readonly state: boolean
  /**
   * What the row says under its title: nothing more while frozen (the lapsed
   * lines say it), "Past deadline — reminders only" while a deadline has passed
   * under the reminding setting, "Not frozen" otherwise.
   */
  readonly hint: string | null
  /** One line per document whose deadline has passed: the document and the day. */
  readonly lapsed: readonly string[]
}

/** One account-card section, rendered alike by all three SDKs. */
export interface HilosUserLifecycleSection {
  readonly key: 'rights' | 'access'
  readonly title: string
  readonly rows: readonly HilosUserLifecycleRow[]
}

/**
 * Present the three independent states and the controls the current card offers.
 *
 * The block and the deletion are read from the person's standing when the card
 * has one (HIL-945) — the verdict the header badge shows too — and from the
 * committed row only while it has none, as before the verdict existed. A merged
 * account has no sections at all (HIL-1292): the server refuses every action
 * over it, and the card says where the account went instead. Nor has an account
 * whose erasure has begun (HIL-1957): it cannot be taken back, and the card
 * shows the erasure's progress instead.
 *
 * @param detail The committed user row, absent until the table arrives.
 * @param currentUserId The person behind this session.
 * @param graceDays The subscription's grace-period snapshot, or hidden for a viewer.
 * @param now The current local epoch milliseconds, for the remaining days.
 * @param standing The person's standing, or `null` while the card has none.
 */
export function hilosUserLifecycleSections(
  detail: HilosUserDetailRow | undefined,
  currentUserId: number | null,
  graceDays: Hideable<number> | null,
  now: number,
  standing: HilosAccountStanding | null = null,
): readonly HilosUserLifecycleSection[] {
  if (!detail || !hilosUserOffersActions(standing)) return []
  const copy = HILOS_USER_LIFECYCLE_COPY
  const own = detail.id === currentUserId
  const blocked = standing?.blocked ?? detail.block
  const deletionEffectiveAt =
    standing === null
      ? detail.deletionEffectiveAt
      : standing.deletionEffectiveAt
  const deletionGraceDays =
    standing === null ? detail.deletionGraceDays : standing.deletionGraceDays
  const scheduled = deletionEffectiveAt !== null
  const deletionReason = scheduled
    ? null
    : own
      ? copy.ownDeleteReason
      : detail.admin
        ? copy.adminDeleteReason
        : null

  return [
    {
      key: 'rights',
      title: copy.rights,
      rows: [
        {
          key: 'admin',
          title: copy.administrator,
          hint: copy.administratorHint,
          state: detail.admin,
          choice: detail.admin ? 'revoke' : 'grant',
          disabled: own && detail.admin,
          reason: own && detail.admin ? copy.ownRevokeReason : null,
          reasonSpace: copy.ownRevokeReason,
        },
      ],
    },
    {
      key: 'access',
      title: copy.access,
      rows: [
        {
          key: 'block',
          title: copy.blocked,
          hint: copy.blockedHint,
          state: blocked,
          choice: blocked ? 'unblock' : 'block',
          disabled: own && !blocked,
          reason: own && !blocked ? copy.ownBlockReason : null,
          reasonSpace: copy.ownBlockReason,
        },
        {
          key: 'deletion',
          title: copy.deletionScheduled,
          hint:
            deletionEffectiveAt === null
              ? copy.deletionNone
              : copy.deletionSummary
                  .replace('{date}', formatCalendarDate(deletionEffectiveAt))
                  .replace(
                    '{days}',
                    formatAccountDeletionDays(
                      accountDeletionDaysLeft(
                        deletionEffectiveAt,
                        now,
                        deletionGraceDays,
                      ),
                    ),
                  ),
          state: scheduled,
          choice: scheduled ? 'cancelDeletion' : 'delete',
          disabled:
            !scheduled && (deletionReason !== null || graceDays === null),
          reason: deletionReason,
          reasonSpace: copy.ownDeleteReason,
        },
      ],
    },
  ]
}

/**
 * The freeze row of a card (HIL-945), or `null` while the card has no standing
 * to read it from — a freeze is computed on the backend and nowhere else, so
 * there is no row flag to fall back to.
 *
 * Frozen: the lapsed documents with the day each deadline passed. Past a
 * deadline under the reminding setting: "Past deadline — reminders only" and the
 * same lines. Otherwise "Not frozen".
 *
 * @param standing The person's standing, or `null` while the card has none.
 */
export function hilosUserFrozenRow(
  standing: HilosAccountStanding | null,
): HilosUserFrozenRow | null {
  if (standing === null) {
    return null
  }
  const copy = HILOS_USER_LIFECYCLE_COPY
  const lapsed = standing.lapsed.map((lapse) =>
    copy.lapsedLine
      .replace('{document}', hilosLegalDocumentLabel(lapse.document))
      .replace('{date}', formatHilosLegalDate(lapse.deadline)),
  )

  return {
    key: 'frozen',
    title: copy.frozen,
    state: standing.frozen,
    hint: standing.frozen
      ? null
      : lapsed.length > 0
        ? `${copy.pastDeadline} — ${copy.remindersOnly}`
        : copy.frozenNone,
    lapsed,
  }
}

/**
 * Freeze the person and the confirmation text at the moment a control is pressed.
 * @param detail The account whose control was pressed.
 * @param choice The requested operation.
 * @param graceDays The grace period named by this page's subscription, or hidden for a viewer.
 */
export function hilosUserLifecyclePrompt(
  detail: HilosUserDetailRow,
  choice: HilosUserLifecycleChoice,
  graceDays: Hideable<number> | null,
): HilosUserLifecyclePrompt {
  const copy = HILOS_USER_LIFECYCLE_COPY.confirmations[choice]

  return {
    userId: detail.id,
    choice,
    title: `${copy.title} · ${hiddenAsWord(detail.name)}`,
    paragraphs: copy.paragraphs.map((line) =>
      line.replace(
        '{graceDays}',
        graceDays === null
          ? ''
          : isHiddenValue(graceDays)
            ? String(hiddenAsWord(graceDays))
            : formatAccountDeletionDays(graceDays),
      ),
    ),
    confirm: copy.confirm,
    danger: copy.danger,
  }
}

/**
 * Dispatch the operation that was confirmed, keeping its original account and choice.
 * @param lifecycle The tracked account-card actions.
 * @param prompt The confirmation that was shown.
 */
export function submitHilosUserLifecycle(
  lifecycle: HilosUserLifecycle,
  prompt: HilosUserLifecyclePrompt,
): ActionHandle {
  switch (prompt.choice) {
    case 'grant':
      return lifecycle.setAdmin(prompt.userId, true)
    case 'revoke':
      return lifecycle.setAdmin(prompt.userId, false)
    case 'block':
      return lifecycle.setBlock(prompt.userId, true)
    case 'unblock':
      return lifecycle.setBlock(prompt.userId, false)
    case 'delete':
      return lifecycle.setDeletion(prompt.userId, true)
    case 'cancelDeletion':
      return lifecycle.setDeletion(prompt.userId, false)
  }
}

/**
 * Whether the confirmed choice is still offered by the account card.
 *
 * @param prompt The open confirmation window's snapshot.
 * @param detail The committed user row, absent until the table arrives.
 * @param sections The current lifecycle sections offered by the card.
 */
export function hilosUserLifecyclePromptOffered(
  prompt: HilosUserLifecyclePrompt,
  detail: HilosUserDetailRow | undefined,
  sections: readonly HilosUserLifecycleSection[],
): boolean {
  if (detail?.id !== prompt.userId) {
    return false
  }

  return sections.some((section) =>
    section.rows.some((row) => row.choice === prompt.choice && !row.disabled),
  )
}

/**
 * The impersonation settings the card's takeover section is drawn from
 * (HIL-1170, PHP `ImpersonationCardSettings`): settings of the installation, not
 * facts about the person, so a viewer of the admin view mode is sent them too.
 */
export interface HilosUserImpersonationSettings {
  /** Whether impersonation exists in the product; off, the card has no section. */
  readonly allowed: boolean
  /** What may be done inside: `view` — only look, `act` — look and act. */
  readonly scope: 'view' | 'act'
  /** Whether the administrator carries their own admin rights inside. */
  readonly carryAdmin: boolean
  /** Whether a blocked person may be taken over. */
  readonly blocked: boolean
  /** Whether a frozen person may be taken over. */
  readonly frozen: boolean
  /** Whether another administrator may be taken over. */
  readonly equal: boolean
}

/** Wire keys of the card's impersonation settings (PHP `ImpersonationCardSettings`). */
export const HilosUserImpersonationSettingsKey = {
  allowed: 'allowed',
  scope: 'scope',
  carryAdmin: 'carryAdmin',
  blocked: 'blocked',
  frozen: 'frozen',
  equal: 'equal',
} as const

/**
 * Read the card's impersonation settings off the page data, or null when the
 * answer carried none or a value hidden from a viewer.
 *
 * @param value The page data under the impersonation key.
 * @returns The settings, or null.
 */
export function readHilosUserImpersonationSettings(
  value: unknown,
): HilosUserImpersonationSettings | null {
  const record = isHiddenValue(value) ? undefined : recordSlot(value)
  if (record === undefined) {
    return null
  }
  const keys = HilosUserImpersonationSettingsKey

  return {
    allowed: record[keys.allowed] === true,
    scope: record[keys.scope] === 'view' ? 'view' : 'act',
    carryAdmin: record[keys.carryAdmin] === true,
    blocked: record[keys.blocked] === true,
    frozen: record[keys.frozen] === true,
    equal: record[keys.equal] === true,
  }
}

/** English copy of the card's takeover section and its window (HIL-1170). */
export const HILOS_USER_IMPERSONATION_COPY = {
  title: 'Impersonation',
  row: 'Act as {name}',
  open: 'Impersonate',
  withoutRights:
    'You will see the product through their eyes, without your admin rights',
  withRights:
    'You will see the product through their eyes, with your admin rights',
  viewOnly: 'You will only look: nothing can be changed',
  windowTitle: 'Impersonate · {name}',
  strip:
    'While the impersonation lasts, a strip with their name and a way out stands under the navigation.',
  journal:
    'Everything you do in their name is written to the journal as done by you.',
  confirm: 'Impersonate',
  cancel: 'Cancel',
  ownReason: 'You cannot impersonate yourself',
  blockedReason: 'Impersonating a blocked person is switched off',
  frozenReason: 'Impersonating a frozen person is switched off',
  equalReason: 'Impersonating another administrator is switched off',
} as const

/** The takeover section of the person's card (HIL-1170). */
export interface HilosUserImpersonationSection {
  readonly title: string
  /** "Act as <name>". */
  readonly rowTitle: string
  /** What the takeover will be, by the settings. */
  readonly hint: string
  readonly disabled: boolean
  /** Why the button is switched off, or null when it is not. */
  readonly reason: string | null
  /** The longest reason, so the room under the button never changes height. */
  readonly reasonSpace: string
  /** The window's title. */
  readonly windowTitle: string
  /** The window's paragraphs: what the takeover will be, and the strip. */
  readonly paragraphs: readonly string[]
  /** The window's note about the journal. */
  readonly note: string
}

/**
 * The card's takeover section, or `null` when impersonation is switched off,
 * the card has no settings to read (HIL-1170), or the account was merged into
 * another one (HIL-1292) or is being erased (HIL-1957) — a tombstone, or one
 * about to be, is nobody to act as.
 *
 * The button is switched off with its reason on the person's own card, and on a
 * blocked person, a frozen person or another administrator while the row of the
 * settings that would allow it is off. The server judges the same at the start,
 * so a setting changed while the card is open is refused in the same words.
 *
 * @param detail The committed user row, absent until the table arrives.
 * @param currentUserId The person behind this session.
 * @param settings The card's impersonation settings, or null.
 * @param standing The person's standing, or `null` while the card has none.
 */
export function hilosUserImpersonationSection(
  detail: HilosUserDetailRow | undefined,
  currentUserId: number | null,
  settings: HilosUserImpersonationSettings | null,
  standing: HilosAccountStanding | null = null,
): HilosUserImpersonationSection | null {
  if (
    !detail ||
    settings === null ||
    !settings.allowed ||
    !hilosUserOffersActions(standing)
  ) {
    return null
  }
  const copy = HILOS_USER_IMPERSONATION_COPY
  const name = String(hiddenAsWord(detail.name))
  const blocked = standing?.blocked ?? detail.block
  const frozen = standing?.frozen ?? false
  const reason =
    detail.id === currentUserId
      ? copy.ownReason
      : blocked && !settings.blocked
        ? copy.blockedReason
        : frozen && !settings.frozen
          ? copy.frozenReason
          : detail.admin && !settings.equal
            ? copy.equalReason
            : null
  const hint =
    settings.scope === 'view'
      ? copy.viewOnly
      : settings.carryAdmin
        ? copy.withRights
        : copy.withoutRights

  return {
    title: copy.title,
    rowTitle: copy.row.replace('{name}', name),
    hint,
    disabled: reason !== null,
    reason,
    reasonSpace: copy.equalReason,
    windowTitle: copy.windowTitle.replace('{name}', name),
    paragraphs: [`${hint}.`, copy.strip],
    note: copy.journal,
  }
}

/**
 * The step-up operation behind each account-card window that takes something
 * away from the person (HIL-1275), the takeover (HIL-1170), and ending one or
 * all of the person's sessions (HIL-1662), both under one operation. Lifting a
 * block and calling a deletion off give back rather than take, so their windows
 * have no operation.
 */
export const HILOS_USER_CARD_STEP_UP_OPERATIONS = {
  merge: 'merge_accounts',
  grant: 'grant_admin',
  revoke: 'revoke_admin',
  block: 'block_account',
  delete: 'delete_other_account',
  impersonate: 'impersonate',
  endSession: 'end_user_sessions',
  endAllSessions: 'end_user_sessions',
} as const

/**
 * A window of the account card: one of the six confirmations, the merge, the
 * takeover, or ending one or all of the person's sessions.
 */
export type HilosUserCardWindow =
  | HilosUserLifecycleChoice
  | 'merge'
  | 'impersonate'
  | 'endSession'
  | 'endAllSessions'

/** The confirmation step of one account-card window (HIL-1275). */
export interface HilosUserCardStepUp {
  /** The step the window draws while it asks; the shared step-up body binds to it. */
  readonly step: HilosStepUpStep
  /**
   * Ask the server whether the window's operation needs a fresh confirmation of
   * the administrator. A viewer of the admin view mode skips the step without
   * asking the server, because the viewer cannot act and opening the step would
   * send a code to their address. A window without an operation answers `skip`
   * and sends nothing; every other window asks, whatever the installation's
   * list says — which windows ask is the list's answer, not the view's.
   *
   * @param window The window being opened.
   */
  open(window: HilosUserCardWindow): Promise<HilosStepUpOpenOutcome>
}

/** The operation a window confirms, or undefined for a window that gives back. */
function cardOperation(window: HilosUserCardWindow): string | undefined {
  switch (window) {
    case 'unblock':
    case 'cancelDeletion':
      return undefined
    default:
      return HILOS_USER_CARD_STEP_UP_OPERATIONS[window]
  }
}

/**
 * The confirmation step an account-card window opens with (HIL-1275): the
 * administrator confirms it is them before an action over another person's
 * account, by the method their own account can prove. A viewer of the admin view
 * mode skips the step without asking the server (HIL-1263): the viewer acts on
 * nothing, and opening the step on a signed-in non-admin would send a code to
 * their unconfirmed address.
 *
 * @param context The project context whose action lifecycle carries the step.
 * @param onPassed Continuation when a repeat finds the operation already
 *   confirmed, or another tab of the session confirms it (HIL-1330).
 * @param canContinue Whether the open window still permits sending proof
 *   or applying a successful Send again reply.
 */
export function createHilosUserCardStepUp(
  context: HilosUsersContext,
  onPassed?: () => void | Promise<void>,
  canContinue?: () => boolean,
): HilosUserCardStepUp & {
  readonly step: ReturnType<typeof createHilosStepUpStep>
} {
  const step = createHilosStepUpStep(
    createHilosStepUpActions(context.actions),
    onPassed,
    canContinue,
  )

  return {
    step,
    open(window) {
      if (hilosAdminAccess.get() === 'view') {
        return Promise.resolve('skip')
      }
      const operation = cardOperation(window)

      return operation === undefined
        ? Promise.resolve('skip')
        : step.open(operation)
    },
  }
}
