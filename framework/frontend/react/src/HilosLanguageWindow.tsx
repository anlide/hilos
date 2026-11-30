// The tab's language window (HIL-2307, the React port of HIL-114 and
// HIL-2304). One per tab. The shell mounts it, and nothing else does: "All
// languages…" and the profile's Change open it. It stands in one of two views
// of the same dialog. The simple view lists the languages and closes when a
// choice succeeds; "Language and region…" moves to the full view, which stays
// open so the next region can be pressed. A guest's choice and a signed-in
// person's both go to the server, and nothing is applied here. The answer
// belongs to the opening that sent it. A hidden data-state marker tells tests
// whether the window has anything to draw yet. Bootstrap classes only, no CSS
// of its own (styling-rules.md).
import {
  closeLanguageWindow,
  focusInitial,
  hilosImpersonation,
  hilosLanguageWindowContent,
  hilosLanguageWindowView,
  hilosSignedIn,
  LANGUAGE_WINDOW_COPY as COPY,
  sendHilosLanguageChoice,
  showLanguageWindowView,
  type HilosLanguageChoice,
  type HilosLanguageWindowLanguage,
  type HilosLanguageWindowSuggestion,
  type HilosLanguageWindowVariant,
} from '@hilos/core/base'
import {
  useCallback,
  useEffect,
  useId,
  useLayoutEffect,
  useRef,
  useState,
} from 'react'

import { HilosActionError } from './HilosActionError.js'
import { HilosModal } from './HilosModal.js'
import { HilosSkeleton } from './HilosSkeleton.js'
import { useSignal } from './useSignal.js'
import { useTrackedAction } from './useTrackedAction.js'

/**
 * The dialog the window's body stands in, while it is open.
 *
 * @param node The window root.
 */
function dialogOf(node: HTMLElement | null): HTMLElement | null {
  return node?.closest<HTMLElement>('[role="dialog"]') ?? null
}

/**
 * The tab's language window: suggestions, every language, and its regions.
 */
export function HilosLanguageWindow() {
  const view = useSignal(hilosLanguageWindowView)
  const content = useSignal(hilosLanguageWindowContent)
  const signedIn = useSignal(hilosSignedIn)
  const impersonation = useSignal(hilosImpersonation)
  const action = useTrackedAction()
  const { busy, loading, clearError } = action
  const open = view !== null
  const root = useRef<HTMLDivElement>(null)
  const namePrefix = useId()
  /** The data-id of the row whose write is out, the one its spinner stands on. */
  const [submitted, setSubmitted] = useState<string | null>(null)
  // React state lags a render: a second click in the same tick would reach
  // sendHilosLanguageChoice before `busy` turns true, so the send guards itself.
  const sending = useRef(false)
  // An answer belongs to the opening that sent it. Closing and reopening while
  // the write is pending must not let its success close the new opening.
  const opening = useRef(0)
  // A row unmounts while it still owns focus. The layout effect below reads
  // this after the commit, once the browser has moved that focus to the body.
  const focusedRowLeft = useRef(false)
  const previousView = useRef(view)
  // The mount is not a change of person. Compared here, not skipped by a
  // one-shot flag, so a StrictMode replay of the first effect does not close
  // the window.
  const identity = useRef({ signedIn, impersonation })
  // React 19 calls this cleanup while the button still owns focus. The layout
  // effect below reads the flag after the commit, once focus has fallen to
  // the body.
  const rowRef = useCallback((button: HTMLButtonElement | null) => {
    if (!button) {
      return
    }
    return () => {
      if (button.ownerDocument.activeElement === button) {
        focusedRowLeft.current = true
      }
    }
  }, [])

  useEffect(() => {
    opening.current += 1
    if (open) {
      clearError()
    }
  }, [open, clearError])
  useEffect(
    () => () => {
      opening.current += 1
    },
    [],
  )

  // A sign-in, a sign-out or impersonation closes the open window: a guest's
  // choice and an account's are kept in different places, and a choice begun is
  // no longer addressed to the person in the tab.
  useEffect(() => {
    const previous = identity.current
    identity.current = { signedIn, impersonation }
    if (
      previous.signedIn === signedIn &&
      previous.impersonation === impersonation
    ) {
      return
    }
    closeLanguageWindow()
  }, [signedIn, impersonation])

  // The footer button that switched the view is gone with the view it named,
  // and the title changed under it: after the commit, focus goes to the
  // dialog, which says the new name.
  useLayoutEffect(() => {
    const previous = previousView.current
    previousView.current = view
    if (previous === null || view === null || previous === view) {
      return
    }
    const dialog = dialogOf(root.current)
    if (dialog !== null) {
      focusInitial(dialog, 'dialog')
    }
  }, [view])

  // The focused row left on this commit (its language or variant was turned
  // off, the browser replaced the list, or the pressed row vanished under its
  // write). Focus the dialog while the window stays open; the write is not
  // canceled and the window is not closed.
  useLayoutEffect(() => {
    if (!focusedRowLeft.current) {
      return
    }
    focusedRowLeft.current = false
    if (view === null) {
      return
    }
    const dialog = dialogOf(root.current)
    if (dialog === null) {
      return
    }
    const { activeElement, body } = dialog.ownerDocument
    if (activeElement === null || activeElement === body) {
      focusInitial(dialog, 'dialog')
    }
  })

  /**
   * The id of a language's native name, which names the group of its regions.
   *
   * @param languageCode The language whose name it is.
   */
  function nameId(languageCode: string): string {
    return `${namePrefix}-language-${languageCode}`
  }

  /**
   * Whether the row's own write is out: the row is aria-busy.
   *
   * @param key The row's data-id.
   */
  function pending(key: string): boolean {
    return busy && submitted === key
  }

  /**
   * Whether the row's own write has outlasted the deferred-loading delay: the
   * row's spinner stands in place of its mark.
   *
   * @param key The row's data-id.
   */
  function spinning(key: string): boolean {
    return loading && submitted === key
  }

  /**
   * A press on a row chooses it. The simple view closes on success; the full
   * one stays and waits for the server's handshake to move the mark.
   *
   * @param choice The language and region the row stands for.
   * @param key The row's data-id.
   */
  async function choose(
    choice: HilosLanguageChoice,
    key: string,
  ): Promise<void> {
    if (
      hilosLanguageWindowView.get() === null ||
      sending.current ||
      hilosImpersonation.get() !== null
    ) {
      return
    }
    const sentFrom = opening.current
    sending.current = true
    setSubmitted(key)
    let success: boolean
    try {
      success = await action.run(sendHilosLanguageChoice(choice))
    } finally {
      sending.current = false
    }
    if (
      success &&
      opening.current === sentFrom &&
      hilosLanguageWindowView.get() === 'simple'
    ) {
      closeLanguageWindow()
    }
  }

  function suggestionRow(row: HilosLanguageWindowSuggestion) {
    const key = `language-window-suggestion-${row.languageCode}`
    const spin = spinning(key)

    return (
      <button
        key={row.languageId}
        ref={rowRef}
        type="button"
        className="list-group-item list-group-item-action d-flex align-items-center gap-2 position-relative"
        aria-current={row.marked ? 'true' : undefined}
        aria-busy={pending(key) ? true : undefined}
        data-id={`language-window-suggestion-${row.languageCode}`}
        onClick={() => void choose(row.choice, key)}
      >
        <span aria-hidden="true" className={row.flag ? undefined : 'invisible'}>
          {row.flag || '🏳'}
        </span>
        <span className="fw-medium" lang={row.languageCode}>
          {row.name}
        </span>
        <span className="flex-grow-1 text-body-secondary">
          {row.countryName ?? ''}
        </span>
        {row.marked ? (
          <i
            className={`bi bi-check2${spin ? ' invisible' : ''}`}
            aria-hidden="true"
          />
        ) : null}
        {spin ? (
          <span
            className="position-absolute top-50 end-0 translate-middle-y me-3 spinner-border spinner-border-sm"
            role="status"
            data-id="language-window-loading"
          >
            <span className="visually-hidden">Loading…</span>
          </span>
        ) : null}
      </button>
    )
  }

  function languageRow(lang: HilosLanguageWindowLanguage) {
    const key = `language-window-language-${lang.languageCode}`
    const spin = spinning(key)

    return (
      <button
        key={lang.languageId}
        ref={rowRef}
        type="button"
        className={`list-group-item list-group-item-action d-flex align-items-center gap-2 position-relative${lang.marked ? ' active' : ''}`}
        aria-current={lang.marked ? 'true' : undefined}
        aria-busy={pending(key) ? true : undefined}
        data-id={`language-window-language-${lang.languageCode}`}
        onClick={() => void choose(lang.choice, key)}
      >
        <span className="fw-medium" lang={lang.languageCode}>
          {lang.name}
        </span>
        <span className="flex-grow-1 small">
          {lang.markedCountryName ?? ''}
        </span>
        {lang.marked ? (
          <i
            className={`bi bi-check2${spin ? ' invisible' : ''}`}
            aria-hidden="true"
          />
        ) : null}
        {spin ? (
          <span
            className="position-absolute top-50 end-0 translate-middle-y me-3 spinner-border spinner-border-sm"
            role="status"
            data-id="language-window-loading"
          >
            <span className="visually-hidden">Loading…</span>
          </span>
        ) : null}
      </button>
    )
  }

  function variantButton(variant: HilosLanguageWindowVariant) {
    const key = `language-window-variant-${variant.localeCode}`
    const spin = spinning(key)

    return (
      <button
        key={variant.localeId}
        ref={rowRef}
        type="button"
        className={`btn btn-sm d-inline-flex align-items-center gap-1 position-relative ${variant.pressed ? 'btn-primary' : 'btn-outline-secondary'}`}
        aria-pressed={variant.pressed ? 'true' : 'false'}
        aria-busy={pending(key) ? true : undefined}
        title={`${variant.countryName ?? COPY.noRegion} · ${variant.localeCode}`}
        data-id={`language-window-variant-${variant.localeCode}`}
        onClick={() => void choose(variant.choice, key)}
      >
        {variant.countryName === null ? (
          <i
            className={`bi bi-globe${spin ? ' invisible' : ''}`}
            aria-hidden="true"
          />
        ) : (
          <span aria-hidden="true" className={spin ? 'invisible' : undefined}>
            {variant.flag}
          </span>
        )}
        <span>{variant.countryName ?? COPY.noRegion}</span>
        {spin ? (
          <span
            className="position-absolute top-50 start-0 translate-middle-y ms-2 spinner-border spinner-border-sm"
            role="status"
            data-id="language-window-loading"
          >
            <span className="visually-hidden">Loading…</span>
          </span>
        ) : null}
      </button>
    )
  }

  function languageBlock(lang: HilosLanguageWindowLanguage) {
    return (
      <div
        key={lang.languageId}
        className="list-group-item px-0"
        data-id={`language-window-row-${lang.languageCode}`}
      >
        <div className="row g-2 align-items-start">
          <div className="col-12 col-sm-3 fw-semibold">
            {[
              <span
                key="name"
                id={nameId(lang.languageCode)}
                lang={lang.languageCode}
              >
                {lang.name}
              </span>,
              lang.markedWithoutRegion ? (
                <i
                  key="mark"
                  className="bi bi-check2 ms-1"
                  aria-hidden="true"
                />
              ) : null,
              lang.markedWithoutRegion ? (
                <span key="note" className="visually-hidden">
                  {`, ${COPY.defaultRegion}`}
                </span>
              ) : null,
            ]}
          </div>
          {lang.variants.length > 0 ? (
            <div
              className="col-12 col-sm-9 d-flex flex-wrap gap-2"
              role="group"
              aria-labelledby={nameId(lang.languageCode)}
            >
              {lang.variants.map(variantButton)}
            </div>
          ) : (
            <div
              className="col-12 col-sm-9 small text-body-secondary"
              data-id={`language-window-no-regions-${lang.languageCode}`}
            >
              {COPY.noRegions}
            </div>
          )}
        </div>
      </div>
    )
  }

  return (
    <HilosModal
      open={open}
      title={view === 'full' ? COPY.fullTitle : COPY.simpleTitle}
      initialFocus="dialog"
      onClose={closeLanguageWindow}
      busy={busy}
      body={({ busy: modalBusy }) => (
        <div ref={root} data-id="language-window">
          <fieldset className="m-0 p-0 border-0" disabled={modalBusy}>
            <HilosActionError
              action={action}
              detailsTitle="Couldn't change language"
            />
            <div
              data-id="hilos-language-window-state"
              data-state={content === null ? 'loading' : 'ready'}
              hidden
            />
            {content === null ? (
              <HilosSkeleton label={COPY.loading} />
            ) : (
              <>
                {content.suggestions.length > 0 ? (
                  <>
                    <h6 className="small text-uppercase fw-semibold text-body-secondary mb-1">
                      {COPY.suggested}
                    </h6>
                    <div className="list-group">
                      {content.suggestions.map(suggestionRow)}
                    </div>
                  </>
                ) : null}
                <h6
                  className={`small text-uppercase fw-semibold text-body-secondary mb-1${content.suggestions.length > 0 ? ' mt-3' : ''}`}
                >
                  {COPY.allLanguages}
                </h6>
                {view === 'full' ? (
                  <div className="list-group list-group-flush">
                    {content.languages.map(languageBlock)}
                  </div>
                ) : (
                  <div className="list-group">
                    {content.languages.map(languageRow)}
                  </div>
                )}
              </>
            )}
          </fieldset>
        </div>
      )}
      actions={({ requestClose }) => (
        <>
          {view === 'full' ? (
            <button
              type="button"
              className="btn btn-outline-secondary me-auto"
              disabled={busy}
              data-id="language-window-simple"
              onClick={() => showLanguageWindowView('simple')}
            >
              <i className="bi bi-arrow-left me-1" aria-hidden="true" />
              {COPY.toSimple}
            </button>
          ) : (
            <button
              type="button"
              className="btn btn-outline-secondary me-auto"
              disabled={busy}
              data-id="language-window-full"
              onClick={() => showLanguageWindowView('full')}
            >
              <i className="bi bi-sliders me-1" aria-hidden="true" />
              {COPY.toFull}
            </button>
          )}
          <button
            type="button"
            className="btn btn-outline-secondary"
            disabled={busy}
            data-id="language-window-close"
            onClick={requestClose}
          >
            {COPY.close}
          </button>
        </>
      )}
    />
  )
}
