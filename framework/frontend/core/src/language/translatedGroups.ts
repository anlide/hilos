// The joins of the groups whose content the server writes in the tab's
// language: the language list and the strings groups. A connection keeps them in
// one place, so one rule decides when a group is joined, when it is joined
// again and whose answer still counts. What an answer holds is known only to
// the binder that opened the group. What the server does with these joins is in
// docs/agents/signals/subscriptions.md.
import {
  isProjectSignalFromCurrentSocket,
  type HilosConnection,
} from '../connection/HilosConnection.js'
import {
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_GROUP_RESPONSE,
  SIGNAL_TYPE_GROUP_SUBSCRIPTION_ERROR,
} from '../protocol/constants.js'
import {
  type GroupResponse,
  type GroupSubscriptionError,
} from '../protocol/groupError.js'
import { subscribeSignal, type ReadonlySignal } from '../state/signal.js'
import { handshakeTabLanguageSchema } from './tabLanguageState.js'

/** A translated group as the binder that reads it opens it. */
export interface TranslatedGroup {
  /** Full group name, the one the join sends and both answers carry. */
  readonly name: string
  /** What a console warning calls the group. */
  readonly label: string
  /**
   * Take the content of an answer to this tab's join.
   *
   * @param payload The content as it arrived, not validated yet.
   */
  accept(payload: GroupResponse['payload']): void
}

/** The translated groups of one connection. */
export interface TranslatedGroups {
  /**
   * Join the group as soon as the current socket's handshake response names a
   * language, and keep it joined. Each call holds a join of its own, so a binder
   * with several readers opens the group once.
   *
   * @param group The group and the reader of its content.
   * @returns Stops following the group. No leave frame is sent.
   */
  open(group: TranslatedGroup): () => void
  /**
   * Whether a group is opened under this full name.
   *
   * @param name Full group name.
   */
  has(name: string): boolean
  /**
   * Count an outcome of a decision, an answer or a refusal, for the joins that
   * stand now. An outcome counts when it arrives, even if its content waits for
   * the rest of the translation set.
   *
   * @param name Full group name the outcome carries.
   * @param revision The decision it is numbered with.
   */
  noteOutcome(name: string, revision: number): void
  /**
   * Whether a standing join of this group has had its outcome of a decision.
   *
   * @param name Full group name.
   * @param revision The decision's number.
   */
  hasOutcome(name: string, revision: number): boolean
  /**
   * Whether any standing join still owes its outcome of a decision.
   *
   * @param revision The decision's number.
   */
  awaits(revision: number): boolean
  /**
   * Take the joins that gave no outcome of a decision for dropped by the server
   * and send each of them again.
   *
   * @param revision The decision's number.
   */
  rejoinSilent(revision: number): void
}

/** The latest handshake response of the current socket. */
interface SessionAnswer {
  readonly namesLanguage: boolean
  /** Whether the socket is still open and has had no later response. */
  readonly isCurrent: () => boolean
}

/** A numbered language decision of the current socket. */
interface LanguageDecision {
  readonly revision: number
  readonly languageId: number | null
  readonly localeId: number | null
}

interface Membership {
  readonly group: TranslatedGroup
  /** Whether an answer under the group's name belongs to this tab's join. */
  joined: boolean
  /** Whether the next cue sends a join. */
  due: boolean
  /** The handshake response the last join followed. */
  followed: SessionAnswer | null
  /** The last decision this join has had an outcome of. */
  outcome: number | null
}

/**
 * A new number over an unchanged language and region: the server gave the
 * connection a new generation and dropped its groups. Under another language or
 * region it refreshes the joined groups itself.
 *
 * @param previous The last numbered decision of this socket.
 * @param next The decision that came after it.
 */
function dropsGroups(
  previous: LanguageDecision,
  next: LanguageDecision,
): boolean {
  return (
    previous.revision !== next.revision &&
    previous.languageId === next.languageId &&
    previous.localeId === next.localeId
  )
}

function createTranslatedGroups(
  connection: HilosConnection,
  userId: ReadonlySignal<number | null>,
): TranslatedGroups {
  const memberships = new Set<Membership>()
  let answer: SessionAnswer | null = null
  let decision: LanguageDecision | null = null

  function join(membership: Membership): void {
    if (
      membership.due &&
      connection.state === 'connected' &&
      answer?.namesLanguage &&
      answer.isCurrent() &&
      connection.subscribeToGroup(membership.group.name)
    ) {
      membership.joined = true
      membership.due = false
      membership.followed = answer
      membership.outcome = null
    }
  }

  function joinDue(): void {
    memberships.forEach(join)
  }

  /** The server holds the join no more, and its answers no longer count. */
  function forget(membership: Membership): void {
    membership.joined = false
    membership.due = true
  }

  /** The joins the server answers now, under one name or all of them. */
  function standing(name?: string): Membership[] {
    return [...memberships].filter(
      ({ joined, group }) =>
        joined && (name === undefined || group.name === name),
    )
  }

  function takeResponse(response: GroupResponse): void {
    for (const { group, joined } of memberships) {
      if (joined && group.name === response.group) {
        group.accept(response.payload)
      }
    }
  }

  function takeRefusal(refusal: GroupSubscriptionError): void {
    const { translationRevision: revision, errorCode, message } = refusal
    for (const membership of memberships) {
      if (membership.group.name !== refusal.group) {
        continue
      }
      const { label } = membership.group
      if (revision === undefined) {
        forget(membership)
        console.warn(
          `[hilos] ${label} group join refused: ${errorCode} - ${message}`,
        )
      } else {
        // Only the content for this decision failed. The join stands, so a
        // later answer counts, and the next cue asks again.
        membership.due = true
        console.warn(
          `[hilos] ${label} group has no content for decision ${revision}: ${errorCode} - ${message}`,
        )
      }
    }
  }

  connection.on('projectSignal', (signal) => {
    switch (signal.type) {
      case SIGNAL_HANDSHAKE_RESPONSE: {
        if (!isProjectSignalFromCurrentSocket(signal)) break
        const response = handshakeTabLanguageSchema.safeParse(signal.data)
        const told = response.success ? response.data.data : null
        answer = {
          // A malformed node leaves the tab's last answer in place. The check
          // still follows this frame so an identity update cannot join ahead of
          // the next handshake, which might name no language.
          namesLanguage:
            told === null
              ? answer?.namesLanguage === true
              : told.tabLanguage !== null,
          isCurrent: () => isProjectSignalFromCurrentSocket(signal),
        }
        // A response without a number tells of no decision to compare with.
        if (told?.translationRevision !== undefined) {
          const next: LanguageDecision = {
            revision: told.translationRevision,
            languageId: told.tabLanguage?.languageId ?? null,
            localeId: told.tabLanguage?.localeId ?? null,
          }
          if (decision !== null && dropsGroups(decision, next)) {
            memberships.forEach(forget)
          }
          decision = next
        }
        joinDue()
        break
      }
      case SIGNAL_TYPE_GROUP_RESPONSE:
        takeResponse(signal.data as GroupResponse)
        break
      case SIGNAL_TYPE_GROUP_SUBSCRIPTION_ERROR:
        takeRefusal(signal.data as GroupSubscriptionError)
        break
    }
  })

  connection.on('state', (state) => {
    if (state !== 'connected') {
      answer = null
      decision = null
      memberships.forEach(forget)
    }
  })
  // After a freeze the database may have changed. Joining fetches fresh content.
  connection.on('protectedMode', (status) => {
    if (status.active) {
      memberships.forEach(forget)
      return
    }
    joinDue()
  })
  // A change of person drops the connection's groups (HIL-1284). The person
  // comes with a handshake response. Where this module heard that response before
  // the session scope did, a join that followed it is the new person's already.
  subscribeSignal(userId, () => {
    for (const membership of memberships) {
      if (membership.followed !== answer || !answer?.isCurrent()) {
        forget(membership)
      }
    }
    joinDue()
  })

  return {
    open(group) {
      const membership: Membership = {
        group,
        joined: false,
        due: true,
        followed: null,
        outcome: null,
      }
      memberships.add(membership)
      join(membership)

      return () => {
        memberships.delete(membership)
      }
    },
    has: (name) => [...memberships].some(({ group }) => group.name === name),
    noteOutcome(name, revision) {
      for (const membership of standing(name)) {
        membership.outcome = revision
      }
    },
    hasOutcome: (name, revision) =>
      standing(name).some(({ outcome }) => outcome === revision),
    awaits: (revision) =>
      standing().some(({ outcome }) => outcome !== revision),
    rejoinSilent(revision) {
      for (const membership of standing()) {
        if (membership.outcome !== revision) {
          forget(membership)
          join(membership)
        }
      }
    },
  }
}

const groupsByConnection = new WeakMap<HilosConnection, TranslatedGroups>()

/**
 * The translated groups of a connection. The first call starts following the
 * connection and its person, so make it before the socket opens; later calls
 * answer with the same groups and do not read their `userId`.
 *
 * @param connection The application's Hilos connection.
 * @param userId The session's current user id signal.
 */
export function translatedGroupsOf(
  connection: HilosConnection,
  userId: ReadonlySignal<number | null>,
): TranslatedGroups {
  let groups = groupsByConnection.get(connection)
  if (groups === undefined) {
    groups = createTranslatedGroups(connection, userId)
    groupsByConnection.set(connection, groups)
  }

  return groups
}
