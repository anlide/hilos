// HilosLanguageMenu — the shell's language icon (HIL-2308, the Angular port of
// HIL-2301, HIL-114 and HIL-2304). It shows the current language and browser
// suggestions, then opens the shell's language window from "All languages…".
// A row chooses what it shows. The menu returns focus to the icon and sends
// the choice to the server, whose next handshake applies it. The host hides
// when the tab has no language. Bootstrap classes only.
import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  ElementRef,
  HostListener,
  Injector,
  afterNextRender,
  computed,
  effect,
  inject,
  signal,
  untracked,
  viewChild,
} from '@angular/core'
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
  subscribeSignal,
  type HilosLanguageChoice,
} from '@hilos/core/base'

import { injectConnectionInteraction } from './hilosConnectionInteraction.js'
import { hilosSignal } from './hilosSignal.js'
import { createHilosTrackedAction } from './hilosTrackedAction.js'

// Distinct ids so each toggle owns its aria-controls target.
let languageMenuSeq = 0

/** The header's language icon and its menu of live choices. */
@Component({
  selector: 'hilos-language-menu',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { '[class.d-none]': 'menu() === null' },
  template: `
    @if (menu(); as model) {
      <div class="dropdown">
        <button
          #languageToggle
          type="button"
          class="btn btn-link nav-link d-inline-flex align-items-center p-0 fs-5 position-relative"
          data-id="nav-language"
          [disabled]="busy() || impersonation() !== null || unavailable()"
          [attr.aria-describedby]="toggleDescription()"
          [attr.aria-busy]="busy() || null"
          aria-haspopup="menu"
          [attr.aria-expanded]="open()"
          [attr.aria-controls]="menuId"
          [attr.aria-label]="model.label"
          [title]="model.label"
          (click)="toggle()"
          (keydown.arrowdown)="onToggleArrow($event, 'first')"
          (keydown.arrowup)="onToggleArrow($event, 'last')"
          (keydown.escape)="onEscape($event)"
        >
          <i
            class="bi bi-translate"
            [class.invisible]="loading()"
            aria-hidden="true"
          ></i>
          @if (loading()) {
            <span
              class="position-absolute top-50 start-50 translate-middle spinner-border spinner-border-sm"
              role="status"
              data-id="nav-language-loading"
              ><span class="visually-hidden">Loading…</span></span
            >
          }
        </button>
        @if (open()) {
          <div
            #menuElement
            [id]="menuId"
            class="dropdown-menu hilos-popup show"
            role="menu"
            tabindex="-1"
            [attr.aria-label]="copy.menu"
            [attr.aria-describedby]="
              unavailable() ? connectionStatusTextId : null
            "
            data-id="nav-language-menu"
            (keydown)="onMenuKeydown($event)"
          >
            @for (row of rows(); track row.languageCode) {
              @let current = row.languageCode === model.current.languageCode;
              <button
                type="button"
                class="dropdown-item d-flex align-items-center gap-2"
                role="menuitemradio"
                [attr.aria-checked]="current"
                [attr.aria-label]="
                  row.countryName ? row.name + ', ' + row.countryName : null
                "
                [class.active]="current"
                [disabled]="busy() || unavailable()"
                [attr.aria-describedby]="
                  unavailable() ? connectionStatusTextId : null
                "
                [attr.data-id]="'nav-language-option-' + row.languageCode"
                (click)="choose(row.choice)"
              >
                <span aria-hidden="true" [class.invisible]="!row.flag">{{
                  row.flag || '🏳'
                }}</span>
                <span class="flex-grow-1" [attr.lang]="row.languageCode">{{
                  row.name
                }}</span>
                @if (row.countryName) {
                  <span class="visually-hidden">, {{ row.countryName }}</span>
                }
                @if (current) {
                  <i class="bi bi-check2" aria-hidden="true"></i>
                }
              </button>
            }
            <hr class="dropdown-divider" role="separator" />
            <button
              type="button"
              class="dropdown-item"
              role="menuitem"
              data-id="nav-language-all"
              (click)="openAllLanguages()"
            >
              {{ copy.allLanguages }}
            </button>
          </div>
        }
      </div>
    }
  `,
})
export class HilosLanguageMenu {
  protected readonly menu = hilosSignal(hilosLanguageMenu)
  private readonly signedIn = hilosSignal(hilosSignedIn)
  protected readonly impersonation = hilosSignal(hilosImpersonation)
  private readonly interaction = injectConnectionInteraction()
  protected readonly unavailable = hilosSignal(this.interaction.unavailable)
  protected readonly toggleDescription = computed(() => {
    const descriptions: string[] = []
    if (this.impersonation() !== null) {
      descriptions.push(HILOS_IMPERSONATION_STRIP_TEXT_ID)
    }
    if (this.unavailable()) {
      descriptions.push(HILOS_CONNECTION_STATUS_TEXT_ID)
    }

    return descriptions.length > 0 ? descriptions.join(' ') : null
  })
  protected readonly rows = computed(() => {
    const menu = this.menu()

    return menu === null ? [] : [menu.current, ...menu.suggestions]
  })
  private readonly action = createHilosTrackedAction()
  protected readonly busy = this.action.busy
  protected readonly loading = this.action.loading
  protected readonly copy = LANGUAGE_MENU_COPY
  protected readonly connectionStatusTextId = HILOS_CONNECTION_STATUS_TEXT_ID
  protected readonly open = signal(false)
  protected readonly menuId = `hilos-language-menu-${languageMenuSeq++}`

  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef)
  private readonly injector = inject(Injector)
  private readonly destroyRef = inject(DestroyRef)
  private readonly toggleButton =
    viewChild<ElementRef<HTMLButtonElement>>('languageToggle')
  private readonly menuElement =
    viewChild<ElementRef<HTMLElement>>('menuElement')
  private opening = 0
  private releasePlacement: (() => void) | undefined

  constructor() {
    this.destroyRef.onDestroy(() => this.releasePlacement?.())
    // Move focus before Angular disables the focused toggle or radio row.
    this.destroyRef.onDestroy(
      subscribeSignal(this.interaction.unavailable, (unavailable) => {
        if (!unavailable || !this.open()) {
          return
        }
        const menu = this.menuElement()?.nativeElement
        if (!menu) {
          this.focusAfterRender('menu')
          return
        }
        const active = menu.ownerDocument.activeElement
        if (
          active === this.toggleButton()?.nativeElement ||
          (active?.matches('[role="menuitemradio"]') && menu.contains(active))
        ) {
          this.placeMenu()
          menu.focus()
        }
      }),
    )
    effect(() => {
      const menu = this.menu()
      untracked(() => {
        if (menu === null) {
          this.close()
        } else {
          this.keepFocusOnRedraw()
        }
      })
    })
    // A sign-in, sign-out or takeover changes who the menu writes for.
    effect(() => {
      this.signedIn()
      this.impersonation()
      untracked(() => this.close(true))
    })
  }

  // Close on an outside click while open (the SDK ships Bootstrap CSS, not its
  // JS, so the dropdown owns its own dismissal like HilosNotificationBell).
  @HostListener('document:click', ['$event'])
  onDocumentClick(event: MouseEvent): void {
    if (
      this.open() &&
      !this.host.nativeElement.contains(event.target as Node)
    ) {
      this.close()
    }
  }

  protected toggle(): void {
    if (this.open()) {
      this.close()
    } else {
      this.openMenu()
    }
  }

  protected onToggleArrow(event: Event, which: 'first' | 'last'): void {
    event.preventDefault()
    this.openMenu(which)
  }

  protected onEscape(event: Event): void {
    event.preventDefault()
    this.close(true)
  }

  protected onMenuKeydown(event: KeyboardEvent): void {
    switch (event.key) {
      case 'ArrowDown':
        event.preventDefault()
        this.moveFocus(1)
        break
      case 'ArrowUp':
        event.preventDefault()
        this.moveFocus(-1)
        break
      case 'Home':
        event.preventDefault()
        this.focusItem('first')
        break
      case 'End':
        event.preventDefault()
        this.focusItem('last')
        break
      case 'Escape':
        this.onEscape(event)
        break
    }
  }

  protected choose(choice: HilosLanguageChoice): void {
    if (this.interaction.unavailable.get()) {
      return
    }
    if (
      this.busy() ||
      hilosLanguageMenu.get() === null ||
      hilosImpersonation.get() !== null
    ) {
      this.close(true)
      return
    }
    this.close(true)
    void this.send(choice)
  }

  protected openAllLanguages(): void {
    this.close(true)
    openLanguageWindow()
  }

  private openMenu(focus: 'first' | 'last' | 'none' = 'none'): void {
    if (
      this.busy() ||
      hilosLanguageMenu.get() === null ||
      hilosImpersonation.get() !== null ||
      this.interaction.unavailable.get()
    ) {
      return
    }
    this.open.set(true)
    const opening = this.opening
    // Register placement before the focus callback, including pointer opens.
    afterNextRender(
      () => {
        if (
          this.open() &&
          this.opening === opening &&
          this.releasePlacement === undefined
        ) {
          this.placeMenu()
        }
      },
      { injector: this.injector },
    )
    if (focus !== 'none') {
      this.focusAfterRender(focus)
    }
  }

  private placeMenu(): void {
    const menu = this.menuElement()?.nativeElement
    const anchor = this.toggleButton()?.nativeElement
    if (!menu?.isConnected || !anchor) return

    this.releasePlacement?.()
    this.releasePlacement = bindPopupPlacement(menu, anchor, 'end')
  }

  private focusAfterRender(target: 'first' | 'last' | 'menu'): void {
    const toggle = this.toggleButton()?.nativeElement
    if (!toggle || toggle.ownerDocument.activeElement !== toggle) {
      return
    }
    const opening = this.opening
    const alreadyPlaced = this.releasePlacement !== undefined
    afterNextRender(
      () => {
        const menu = this.menuElement()?.nativeElement
        if (
          !this.open() ||
          this.opening !== opening ||
          this.toggleButton()?.nativeElement !== toggle ||
          !menu?.isConnected
        ) {
          return
        }

        const { activeElement, body } = toggle.ownerDocument
        const unavailable = this.interaction.unavailable.get()
        // Native disabled can drop the toggle's focus onto the body.
        const canFocus =
          target === 'menu'
            ? unavailable &&
              (activeElement === toggle || activeElement === body)
            : !unavailable && activeElement === toggle
        if (!canFocus) return

        // Opening places the new menu before this callback. A later render
        // can change the width of a menu that was already placed.
        if (alreadyPlaced || this.releasePlacement === undefined) {
          this.placeMenu()
        }
        if (target === 'menu') {
          menu.focus()
        } else {
          this.focusItem(target)
        }
      },
      { injector: this.injector },
    )
  }

  private close(returnFocus = false): void {
    if (!this.open()) {
      return
    }
    this.opening += 1
    this.open.set(false)
    this.releasePlacement?.()
    this.releasePlacement = undefined
    if (returnFocus) {
      this.toggleButton()?.nativeElement.focus()
    }
  }

  // Native disabled can take focus away until the answer enables the icon.
  private async send(choice: HilosLanguageChoice): Promise<void> {
    await this.action.run(sendHilosLanguageChoice(choice))
    if (this.destroyRef.destroyed) {
      return
    }
    afterNextRender(
      () => {
        const button = this.toggleButton()?.nativeElement
        if (button?.isConnected && !button.disabled) {
          button.focus()
        }
      },
      { injector: this.injector },
    )
  }

  private keepFocusOnRedraw(): void {
    const menu = this.menuElement()?.nativeElement
    if (!this.open() || !menu?.contains(menu.ownerDocument.activeElement)) {
      return
    }
    const opening = this.opening
    afterNextRender(
      () => {
        if (
          this.open() &&
          this.opening === opening &&
          !menu.contains(menu.ownerDocument.activeElement)
        ) {
          this.placeMenu()
          this.focusItem('first')
        }
      },
      { injector: this.injector },
    )
  }

  private itemButtons(): HTMLButtonElement[] {
    const menu = this.menuElement()?.nativeElement

    return menu
      ? Array.from(
          menu.querySelectorAll<HTMLButtonElement>(
            '[role="menuitemradio"], [role="menuitem"]',
          ),
        ).filter((button) => !button.disabled)
      : []
  }

  private focusItem(which: 'first' | 'last'): void {
    const buttons = this.itemButtons()
    const target = which === 'first' ? buttons[0] : buttons[buttons.length - 1]
    target?.focus()
  }

  private moveFocus(delta: 1 | -1): void {
    const buttons = this.itemButtons()
    if (buttons.length === 0) {
      return
    }
    const index = buttons.indexOf(document.activeElement as HTMLButtonElement)
    const next =
      index === -1 ? 0 : (index + delta + buttons.length) % buttons.length
    buttons[next]?.focus()
  }
}
