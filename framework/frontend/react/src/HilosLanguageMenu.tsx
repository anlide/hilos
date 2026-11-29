// HilosLanguageMenu — the shell's language icon (HIL-2307, the React port of
// HIL-2301 and HIL-2304). It reads hilosLanguageMenu and draws nothing when
// that signal is null (the tab language is not resolved yet). The icon is
// bi-translate, named "Language: English" and so on; the menu is the current
// language, then browser suggestions, a separator, and "All languages…". A row
// chooses what it shows, the current one too: the menu closes and the choice
// goes to the server — a guest's to this browser's session, a signed-in
// person's to the account. Nothing is applied here; the server's next frame
// moves the language and the check. The icon and the rows are off without a
// connection for a guest and a signed-in person alike, and under impersonation.
// "All languages…" opens the shell's language window. Open/close, outside
// click, Escape and arrow-roving mirror HilosThemeMenu, and like it the menu
// is rendered only while open. The shell mounts it; a project passes nothing.
// Bootstrap classes only, no CSS of its own.
import {
  bindPopupPlacement,
  HILOS_CONNECTION_STATUS_TEXT_ID,
  HILOS_IMPERSONATION_STRIP_TEXT_ID,
  hilosImpersonation,
  hilosLanguageMenu,
  hilosSignedIn,
  LANGUAGE_MENU_COPY,
  openLanguageWindow,
  sendHilosLanguageChoice,
  type HilosLanguageChoice,
} from '@hilos/core/base'
import {
  useCallback,
  useEffect,
  useId,
  useLayoutEffect,
  useRef,
  useState,
} from 'react'
import type { KeyboardEvent } from 'react'

import { useConnectionInteraction } from './hilosConnectionInteraction.js'
import { useSignal } from './useSignal.js'
import { useTrackedAction } from './useTrackedAction.js'

/**
 * The header's language icon and its menu of the current language, the
 * browser's suggestions, and All languages….
 */
export function HilosLanguageMenu() {
  const menuModel = useSignal(hilosLanguageMenu)
  const signedIn = useSignal(hilosSignedIn)
  const impersonation = useSignal(hilosImpersonation)
  const interaction = useConnectionInteraction()
  const unavailable = useSignal(interaction.unavailable)
  const action = useTrackedAction()
  const busy = action.busy
  const toggleDescription = [
    impersonation !== null ? HILOS_IMPERSONATION_STRIP_TEXT_ID : null,
    unavailable ? HILOS_CONNECTION_STATUS_TEXT_ID : null,
  ]
    .filter((id): id is string => id !== null)
    .join(' ')
  const describedBy = toggleDescription || undefined

  const [open, setOpen] = useState(false)
  const menuId = useId()
  const root = useRef<HTMLDivElement>(null)
  const menu = useRef<HTMLDivElement>(null)
  const toggleButton = useRef<HTMLButtonElement>(null)
  const focusFrame = useRef<number | null>(null)
  // React state lags a render: a second click in the same tick would reach
  // sendHilosLanguageChoice before `busy` turns true, so the send guards itself.
  const sending = useRef(false)
  const wasBusy = useRef(false)
  // A row unmounts while it still owns focus. The layout effect below reads
  // this after the commit, once the browser has moved that focus to the body.
  const focusedRowLeft = useRef(false)
  const rememberFocusedRow = useCallback((button: HTMLButtonElement | null) => {
    if (!button) return

    return () => {
      if (button.ownerDocument.activeElement === button) {
        focusedRowLeft.current = true
      }
    }
  }, [])

  function cancelFocusFrame(): void {
    if (focusFrame.current !== null) {
      cancelAnimationFrame(focusFrame.current)
      focusFrame.current = null
    }
  }

  function itemButtons(): HTMLButtonElement[] {
    return menu.current
      ? Array.from(
          menu.current.querySelectorAll<HTMLButtonElement>(
            '[role="menuitemradio"], [role="menuitem"]',
          ),
        ).filter((button) => !button.disabled)
      : []
  }

  function focusItem(which: 'first' | 'last'): void {
    const buttons = itemButtons()
    const target = which === 'first' ? buttons[0] : buttons[buttons.length - 1]
    target?.focus()
  }

  function openMenu(focus: 'first' | 'last' | 'none' = 'none'): void {
    if (
      sending.current ||
      hilosLanguageMenu.get() === null ||
      hilosImpersonation.get() !== null ||
      interaction.unavailable.get()
    ) {
      return
    }
    setOpen(true)
    if (focus !== 'none') {
      // The menu mounts on this tick; focus after paint.
      cancelFocusFrame()
      focusFrame.current = requestAnimationFrame(() => {
        focusFrame.current = null
        focusItem(focus)
      })
    }
  }

  function close(returnFocus = false): void {
    if (!open) {
      return
    }
    cancelFocusFrame()
    setOpen(false)
    if (returnFocus) {
      toggleButton.current?.focus()
    }
  }

  function moveFocus(delta: 1 | -1): void {
    const buttons = itemButtons()
    if (buttons.length === 0) {
      return
    }
    const index = buttons.indexOf(document.activeElement as HTMLButtonElement)
    const next =
      index === -1 ? 0 : (index + delta + buttons.length) % buttons.length
    buttons[next]?.focus()
  }

  function onToggleKeydown(event: KeyboardEvent): void {
    if (event.key === 'ArrowDown') {
      event.preventDefault()
      openMenu('first')
    } else if (event.key === 'ArrowUp') {
      event.preventDefault()
      openMenu('last')
    } else if (event.key === 'Escape') {
      event.preventDefault()
      close(true)
    }
  }

  function onMenuKeydown(event: KeyboardEvent): void {
    switch (event.key) {
      case 'ArrowDown':
        event.preventDefault()
        moveFocus(1)
        break
      case 'ArrowUp':
        event.preventDefault()
        moveFocus(-1)
        break
      case 'Home':
        event.preventDefault()
        focusItem('first')
        break
      case 'End':
        event.preventDefault()
        focusItem('last')
        break
      case 'Escape':
        event.preventDefault()
        close(true)
        break
    }
  }

  async function send(choice: HilosLanguageChoice): Promise<void> {
    if (
      sending.current ||
      interaction.unavailable.get() ||
      hilosLanguageMenu.get() === null ||
      hilosImpersonation.get() !== null
    ) {
      return
    }
    sending.current = true
    try {
      await action.run(sendHilosLanguageChoice(choice))
    } finally {
      sending.current = false
    }
  }

  function choose(choice: HilosLanguageChoice): void {
    if (interaction.unavailable.get()) {
      return
    }
    if (
      sending.current ||
      hilosLanguageMenu.get() === null ||
      hilosImpersonation.get() !== null
    ) {
      close(true)
      return
    }
    close(true)
    void send(choice)
  }

  function openAllLanguages(): void {
    close(true)
    openLanguageWindow()
  }

  // Close on an outside click while open (the SDK ships Bootstrap CSS, not its
  // JS, so the dropdown owns its own dismissal like HilosThemeMenu).
  useEffect(() => {
    if (!open) {
      return
    }
    const onDocumentClick = (event: MouseEvent): void => {
      if (root.current && !root.current.contains(event.target as Node)) {
        setOpen(false)
      }
    }
    document.addEventListener('click', onDocumentClick)

    return () => document.removeEventListener('click', onDocumentClick)
  }, [open])

  // The control leaves the header when tab language is null; an open menu
  // leaves with it and must not still be open if the icon comes back.
  useEffect(() => {
    if (menuModel === null) {
      cancelFocusFrame()
      setOpen(false)
    }
  }, [menuModel])

  // A sign-in, a sign-out or a takeover changes who the menu writes for.
  useEffect(() => {
    close(true)
  }, [signedIn, impersonation])

  // Native disabled removes focus during the action. Return it only after React
  // has committed the re-enabled button, while the control is still available.
  useEffect(() => {
    const previous = wasBusy.current
    wasBusy.current = busy
    if (
      busy ||
      !previous ||
      hilosLanguageMenu.get() === null ||
      hilosImpersonation.get() !== null
    ) {
      return
    }
    const button = toggleButton.current
    if (button?.isConnected && !button.disabled) {
      button.focus()
    }
  }, [busy])

  useEffect(() => cancelFocusFrame, [])

  const openMenuModel = open ? menuModel : null
  useLayoutEffect(() => {
    const popup = menu.current
    const anchor = toggleButton.current
    if (openMenuModel === null || popup === null || anchor === null) return
    return bindPopupPlacement(popup, anchor, 'end')
  }, [openMenuModel])

  // The focused row left on this commit (its language or variant was turned
  // off, or the browser replaced the list). Focus the first row while the
  // menu stays open; the write is not canceled and the menu is not closed.
  useLayoutEffect(() => {
    if (!focusedRowLeft.current) {
      return
    }
    focusedRowLeft.current = false
    if (!open || menu.current === null) {
      return
    }
    const { activeElement, body } = menu.current.ownerDocument
    if (activeElement === null || activeElement === body) {
      focusItem('first')
    }
  })

  if (menuModel === null) {
    return null
  }
  const rows = [menuModel.current, ...menuModel.suggestions]

  return (
    <div ref={root} className="dropdown">
      <button
        ref={toggleButton}
        type="button"
        className="btn btn-link nav-link d-inline-flex align-items-center p-0 fs-5 position-relative"
        disabled={busy || impersonation !== null || unavailable}
        aria-describedby={describedBy}
        aria-busy={busy || undefined}
        aria-expanded={open}
        aria-controls={menuId}
        aria-haspopup="menu"
        aria-label={menuModel.label}
        title={menuModel.label}
        data-id="nav-language"
        onClick={() => (open ? close() : openMenu())}
        onKeyDown={onToggleKeydown}
      >
        <i
          className={`bi bi-translate${action.loading ? ' invisible' : ''}`}
          aria-hidden="true"
        />
        {action.loading && (
          <span
            className="position-absolute top-50 start-50 translate-middle spinner-border spinner-border-sm"
            role="status"
            data-id="nav-language-loading"
          >
            <span className="visually-hidden">Loading…</span>
          </span>
        )}
      </button>
      {open && (
        <div
          id={menuId}
          ref={menu}
          className="dropdown-menu hilos-popup show"
          role="menu"
          aria-label={LANGUAGE_MENU_COPY.menu}
          data-id="nav-language-menu"
          onKeyDown={onMenuKeydown}
        >
          {rows.map((row) => {
            const current = row.languageCode === menuModel.current.languageCode

            return (
              <button
                key={row.languageCode}
                ref={rememberFocusedRow}
                type="button"
                className={`dropdown-item d-flex align-items-center gap-2${current ? ' active' : ''}`}
                role="menuitemradio"
                aria-checked={current}
                aria-label={
                  row.countryName
                    ? `${row.name}, ${row.countryName}`
                    : undefined
                }
                disabled={busy || unavailable}
                aria-describedby={
                  unavailable ? HILOS_CONNECTION_STATUS_TEXT_ID : undefined
                }
                data-id={`nav-language-option-${row.languageCode}`}
                onClick={() => choose(row.choice)}
              >
                <span
                  aria-hidden="true"
                  className={row.flag ? undefined : 'invisible'}
                >
                  {row.flag || '🏳'}
                </span>
                <span className="flex-grow-1" lang={row.languageCode}>
                  {row.name}
                </span>
                {row.countryName && (
                  <span className="visually-hidden">, {row.countryName}</span>
                )}
                {current && <i className="bi bi-check2" aria-hidden="true" />}
              </button>
            )
          })}
          <hr className="dropdown-divider" role="separator" />
          <button
            type="button"
            className="dropdown-item"
            role="menuitem"
            data-id="nav-language-all"
            onClick={openAllLanguages}
          >
            {LANGUAGE_MENU_COPY.allLanguages}
          </button>
        </div>
      )}
    </div>
  )
}
