import {
  computedSignal,
  createHilosProfileSessionEndWindows,
  createSignal,
  formatProfileDateTime,
  type HilosProfileSession,
  type HilosProfileSessionActions,
  type HilosProfileSessionEndWindows,
  hilosReaderDisplay,
} from '@hilos/core/base'
import { useLayoutEffect, useState } from 'react'

import { HilosEditNotice } from '../HilosEditNotice.js'
import { HilosFormError } from '../HilosFormError.js'
import { HilosModal } from '../HilosModal.js'
import { LoadingButton } from '../LoadingButton.js'
import { useLookOnly } from '../hilosLookOnly.js'
import { useSignal } from '../useSignal.js'
import { useTrackedAction } from '../useTrackedAction.js'

/** Props for {@link HilosProfileSessions}. */
export interface HilosProfileSessionsProps {
  readonly sessions: readonly HilosProfileSession[]
  readonly actions: HilosProfileSessionActions
}

/**
 * Display form of a tab key.
 *
 * Eight characters or fewer stay whole. A longer key keeps four characters
 * at each end. The list identity stays the full accept key.
 */
function tabKeyLabel(acceptKey: string): string {
  if (acceptKey.length <= 8) {
    return acceptKey
  }
  return `${acceptKey.slice(0, 4)}…${acceptKey.slice(-4)}`
}

/** The shared session list, tab disclosure, and end-session controls. */
export function HilosProfileSessions({
  sessions,
  actions,
}: HilosProfileSessionsProps) {
  useSignal(hilosReaderDisplay)
  const [expanded, setExpanded] = useState<ReadonlySet<number>>(new Set())
  const [source] = useState(() => createSignal({ sessions, actions }))
  const [{ endSession, endOtherSessions, endableCount }] = useState(() =>
    createHilosProfileSessionEndWindows(
      {
        endSession: (id) => source.get().actions.endSession(id),
        endOtherSessions: () => source.get().actions.endOtherSessions(),
      },
      { sessions: computedSignal(() => source.get().sessions) },
    ),
  )
  const [endOpening] = useState(() => createSignal(0))
  const [endOthersOpening] = useState(() => createSignal(0))
  const endGeneration = useSignal(endOpening)
  const endOthersGeneration = useSignal(endOthersOpening)
  const endOpen = useSignal(endSession.openState)
  const endOthersOpen = useSignal(endOtherSessions.openState)
  const endingSessionId = useSignal(endSession.target)
  const otherSessionCount = useSignal(endableCount)

  useLayoutEffect(() => {
    source.set({ sessions, actions })
  }, [source, sessions, actions])

  useLayoutEffect(() => {
    endSession.start()
    endOtherSessions.start()
    return () => {
      endSession.dispose()
      endOtherSessions.dispose()
    }
  }, [endSession, endOtherSessions])

  function toggleTabs(sessionId: number): void {
    const next = new Set(expanded)
    if (next.has(sessionId)) {
      next.delete(sessionId)
    } else {
      next.add(sessionId)
    }
    setExpanded(next)
  }

  function openEnd(sessionId: number): void {
    if (endSession.open(sessionId)) {
      endOpening.set(endOpening.get() + 1)
    }
  }

  function openEndOthers(): void {
    if (endOtherSessions.open()) {
      endOthersOpening.set(endOthersOpening.get() + 1)
    }
  }

  return (
    <section aria-label="Sessions" data-id="profile-sessions">
      <p className="small text-body-secondary">
        {
          'A session is a browser that signed in. Its open tabs are listed inside it. Ending a session takes effect at once.'
        }
      </p>
      {sessions.length === 0 ? (
        <div className="text-body-secondary">No sessions.</div>
      ) : (
        <div>
          {sessions.map((session) => (
            <article
              key={session.id}
              className="border-bottom"
              data-id="profile-session-row"
            >
              <div className="d-flex flex-wrap align-items-center gap-2 py-3">
                {session.impersonated ? (
                  <i
                    className="bi bi-people-fill fs-5 text-warning-emphasis"
                    aria-hidden="true"
                  />
                ) : (
                  <i
                    className="bi bi-window fs-5 text-body-secondary"
                    aria-hidden="true"
                  />
                )}
                <div className="flex-grow-1 text-break">
                  <h3 className="h6 mb-1">
                    {`Session #${session.id}`}
                    {session.current ? (
                      <span
                        className="badge text-bg-success ms-1"
                        data-id="profile-session-this"
                      >
                        this one
                      </span>
                    ) : null}
                    {session.impersonated ? (
                      <span
                        className="badge bg-warning-subtle text-warning-emphasis ms-1"
                        data-id="profile-session-impersonated"
                      >
                        an administrator is working as you
                      </span>
                    ) : null}
                  </h3>
                  <div data-id="profile-session-device">
                    {session.deviceName ?? 'Unknown device'}
                    {session.browserTimeZone !== null ? (
                      <span className="text-body-secondary">
                        {` · ${session.browserTimeZone}`}
                      </span>
                    ) : null}
                  </div>
                  <div className="small text-body-secondary">
                    {`created ${formatProfileDateTime(session.createdAt)} · last seen ${
                      session.tabs.length > 0
                        ? 'now'
                        : formatProfileDateTime(session.lastSeenAt)
                    } · expires ${formatProfileDateTime(session.expiresAt)}`}
                  </div>
                </div>
                <button
                  type="button"
                  className="btn btn-link btn-sm p-0 text-decoration-none"
                  aria-expanded={expanded.has(session.id)}
                  data-id="profile-session-tabs"
                  onClick={() => toggleTabs(session.id)}
                >
                  <i
                    className={`bi ${
                      expanded.has(session.id)
                        ? 'bi-caret-down-fill'
                        : 'bi-caret-right-fill'
                    }`}
                    aria-hidden="true"
                  />
                  {`tabs: ${session.tabs.length}`}
                </button>
                {!session.current && !session.impersonated ? (
                  <button
                    type="button"
                    className="btn btn-outline-danger btn-sm"
                    data-id="profile-session-revoke"
                    onClick={() => openEnd(session.id)}
                  >
                    Revoke
                  </button>
                ) : null}
              </div>
              {expanded.has(session.id) ? (
                <div className="bg-body-tertiary rounded-2 mb-2 px-2 py-1">
                  {session.tabs.length === 0 ? (
                    <p className="text-body-secondary small mb-0">
                      {
                        'No open tabs: the sign-in stays valid, but the browser is closed right now.'
                      }
                    </p>
                  ) : (
                    <ul className="list-unstyled mb-0">
                      {session.tabs.map((tab) => (
                        <li
                          key={tab.acceptKey}
                          className="d-flex flex-wrap align-items-center gap-2 py-1"
                          data-id="profile-session-tab"
                        >
                          <i
                            className="bi bi-plug text-body-secondary"
                            aria-hidden="true"
                          />
                          <code>{tabKeyLabel(tab.acceptKey)}</code>
                          <span className="small text-body-secondary">
                            {`opened ${formatProfileDateTime(tab.connectedAt)}`}
                          </span>
                          {/* A newline between the tags is dropped, so the
                              boundary is its own text node, and only while
                              this tab is shown. */}
                          {tab.current ? (
                            <>
                              {' '}
                              <span
                                className="small text-body-secondary"
                                data-id="profile-session-tab-this"
                              >
                                this tab
                              </span>
                            </>
                          ) : null}
                        </li>
                      ))}
                    </ul>
                  )}
                </div>
              ) : null}
            </article>
          ))}
        </div>
      )}
      <button
        type="button"
        className="btn btn-outline-danger btn-sm mt-3"
        disabled={otherSessionCount === 0}
        data-id="profile-sessions-end-others"
        onClick={openEndOthers}
      >
        Sign out everywhere else
      </button>

      {endOpen && endingSessionId !== null && (
        <ProfileSessionEndDialog
          key={endGeneration}
          end={endSession}
          sessionId={endingSessionId}
          isCurrent={() =>
            endOpening.get() === endGeneration && endSession.openState.get()
          }
        />
      )}
      {endOthersOpen && (
        <ProfileSessionEndOthersDialog
          key={endOthersGeneration}
          end={endOtherSessions}
          count={otherSessionCount}
          isCurrent={() =>
            endOthersOpening.get() === endOthersGeneration &&
            endOtherSessions.openState.get()
          }
        />
      )}
    </section>
  )
}

function ProfileSessionEndDialog({
  end,
  sessionId,
  isCurrent,
}: {
  end: HilosProfileSessionEndWindows['endSession']
  sessionId: number
  isCurrent: () => boolean
}) {
  const saving = useSignal(end.saving)
  const available = useSignal(end.submitAvailable)
  const notice = useSignal(end.notice)
  const { locked } = useLookOnly()
  const action = useTrackedAction({ isCurrent })

  return (
    <HilosModal
      open
      title={`End session #${sessionId}`}
      initialFocus="dialog"
      onClose={end.close}
      busy={saving}
      actions={({ requestClose }) => (
        <>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={saving}
            onClick={requestClose}
          >
            Cancel
          </button>
          <LoadingButton
            className="btn-danger"
            loading={saving}
            disabled={!available}
            data-id="profile-session-end-confirm"
            onClick={() => {
              if (!locked && end.canSubmit.get()) void end.submit(action.run)
            }}
          >
            End
          </LoadingButton>
        </>
      )}
    >
      <p>
        Tabs of this session lose the account at once: where an account is
        needed, the sign-in form takes the place of the content.
      </p>
      <p>Your other sessions are not touched.</p>
      <HilosFormError
        message={action.error}
        dataId="profile-session-end-error"
        announce
      />
      <HilosEditNotice
        kind={notice?.kind ?? null}
        text={notice?.text ?? ''}
        dataId="profile-session-end-notice"
      />
    </HilosModal>
  )
}

function ProfileSessionEndOthersDialog({
  end,
  count,
  isCurrent,
}: {
  end: HilosProfileSessionEndWindows['endOtherSessions']
  count: number
  isCurrent: () => boolean
}) {
  const saving = useSignal(end.saving)
  const available = useSignal(end.submitAvailable)
  const notice = useSignal(end.notice)
  const { locked } = useLookOnly()
  const action = useTrackedAction({ isCurrent })

  return (
    <HilosModal
      open
      title="Sign out everywhere else"
      initialFocus="dialog"
      onClose={end.close}
      busy={saving}
      actions={({ requestClose }) => (
        <>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={saving}
            onClick={requestClose}
          >
            Cancel
          </button>
          <LoadingButton
            className="btn-danger"
            loading={saving}
            disabled={!available}
            data-id="profile-sessions-end-others-confirm"
            onClick={() => {
              if (!locked && end.canSubmit.get()) void end.submit(action.run)
            }}
          >
            Sign out
          </LoadingButton>
        </>
      )}
    >
      <p>
        Other sessions that will end:{' '}
        <strong data-id="profile-sessions-end-others-count">{count}</strong>.
      </p>
      <p>
        Their tabs lose the account at once: where an account is needed, the
        sign-in form takes the place of the content.
      </p>
      <p>This session stays signed in.</p>
      <HilosFormError
        message={action.error}
        dataId="profile-sessions-end-others-error"
        announce
      />
      <HilosEditNotice
        kind={notice?.kind ?? null}
        text={notice?.text ?? ''}
        dataId="profile-sessions-end-others-notice"
      />
    </HilosModal>
  )
}
