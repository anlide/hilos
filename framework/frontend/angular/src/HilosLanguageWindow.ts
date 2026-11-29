// HilosLanguageWindow — the Angular port of HIL-114 and HIL-2304. The shell
// mounts it above any page. The header and the profile open its simple view;
// the full view also offers regions. A successful choice closes the simple
// view and leaves the full view open. Each answer belongs to its own opening.
// A hidden marker tells tests when the catalog is ready. Bootstrap classes only.
import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  ElementRef,
  Injector,
  afterNextRender,
  effect,
  inject,
  signal,
  untracked,
  viewChild,
} from '@angular/core'
import {
  closeLanguageWindow,
  focusInitial,
  hilosImpersonation,
  hilosLanguageWindowContent,
  hilosLanguageWindowView,
  hilosSignedIn,
  LANGUAGE_WINDOW_COPY,
  sendHilosLanguageChoice,
  showLanguageWindowView,
  subscribeSignal,
  type HilosLanguageChoice,
} from '@hilos/core/base'

import { HilosActionError } from './HilosActionError.js'
import { HilosModal } from './HilosModal.js'
import { hilosSignal } from './hilosSignal.js'
import { HilosSkeleton } from './HilosSkeleton.js'
import { createHilosTrackedAction } from './hilosTrackedAction.js'

let languageWindowSeq = 0

/** The shell's live language and region picker. */
@Component({
  selector: 'hilos-language-window',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosActionError, HilosModal, HilosSkeleton],
  template: `
    <hilos-modal
      [open]="view() !== null"
      [title]="view() === 'full' ? copy.fullTitle : copy.simpleTitle"
      [busy]="busy()"
      initialFocus="dialog"
      (openChange)="onOpenChange($event)"
    >
      <ng-template #modalBody let-modalBusy="busy">
        <div #windowBody data-id="language-window">
          <fieldset class="m-0 p-0 border-0" [disabled]="modalBusy">
            <hilos-action-error
              [action]="action"
              [suppressed]="suppressActionError()"
              detailsTitle="Couldn't change language"
            />
            <div
              data-id="hilos-language-window-state"
              [attr.data-state]="content() === null ? 'loading' : 'ready'"
              hidden
            ></div>
            @if (content(); as model) {
              @if (model.suggestions.length > 0) {
                <h6
                  class="small text-uppercase fw-semibold text-body-secondary mb-1"
                >
                  {{ copy.suggested }}
                </h6>
                <div class="list-group">
                  @for (row of model.suggestions; track row.languageId) {
                    @let key = 'language-window-suggestion-' + row.languageCode;
                    <button
                      type="button"
                      class="list-group-item list-group-item-action d-flex align-items-center gap-2 position-relative"
                      [attr.aria-current]="row.marked ? 'true' : null"
                      [attr.aria-busy]="pending(key) || null"
                      [attr.data-id]="
                        'language-window-suggestion-' + row.languageCode
                      "
                      (click)="choose(row.choice, key)"
                    >
                      <span aria-hidden="true" [class.invisible]="!row.flag">{{
                        row.flag || '🏳'
                      }}</span>
                      <span class="fw-medium" [attr.lang]="row.languageCode">{{
                        row.name
                      }}</span>
                      <span class="flex-grow-1 text-body-secondary">{{
                        row.countryName ?? ''
                      }}</span>
                      @if (row.marked) {
                        <i
                          class="bi bi-check2"
                          [class.invisible]="spinning(key)"
                          aria-hidden="true"
                        ></i>
                      }
                      @if (spinning(key)) {
                        <span
                          class="position-absolute top-50 end-0 translate-middle-y me-3 spinner-border spinner-border-sm"
                          role="status"
                          data-id="language-window-loading"
                          ><span class="visually-hidden">Loading…</span></span
                        >
                      }
                    </button>
                  }
                </div>
              }
              <h6
                class="small text-uppercase fw-semibold text-body-secondary mb-1"
                [class.mt-3]="model.suggestions.length > 0"
              >
                {{ copy.allLanguages }}
              </h6>
              @if (view() === 'full') {
                <div class="list-group list-group-flush">
                  @for (lang of model.languages; track lang.languageId) {
                    @let id = nameId(lang.languageCode);
                    <div
                      class="list-group-item px-0"
                      [attr.data-id]="
                        'language-window-row-' + lang.languageCode
                      "
                    >
                      <div class="row g-2 align-items-start">
                        <div class="col-12 col-sm-3 fw-semibold">
                          <span
                            [attr.id]="id"
                            [attr.lang]="lang.languageCode"
                            >{{ lang.name }}</span
                          >
                          @if (lang.markedWithoutRegion) {
                            <i class="bi bi-check2 ms-1" aria-hidden="true"></i>
                            <span class="visually-hidden"
                              >, {{ copy.defaultRegion }}</span
                            >
                          }
                        </div>
                        @if (lang.variants.length > 0) {
                          <div
                            class="col-12 col-sm-9 d-flex flex-wrap gap-2"
                            role="group"
                            [attr.aria-labelledby]="id"
                          >
                            @for (
                              variant of lang.variants;
                              track variant.localeId
                            ) {
                              @let key =
                                'language-window-variant-' + variant.localeCode;
                              <button
                                type="button"
                                class="btn btn-sm d-inline-flex align-items-center gap-1 position-relative"
                                [class]="
                                  variant.pressed
                                    ? 'btn-primary'
                                    : 'btn-outline-secondary'
                                "
                                [attr.aria-pressed]="
                                  variant.pressed ? 'true' : 'false'
                                "
                                [attr.aria-busy]="pending(key) || null"
                                [title]="
                                  (variant.countryName ?? copy.noRegion) +
                                  ' · ' +
                                  variant.localeCode
                                "
                                [attr.data-id]="
                                  'language-window-variant-' +
                                  variant.localeCode
                                "
                                (click)="choose(variant.choice, key)"
                              >
                                @if (variant.countryName === null) {
                                  <i
                                    class="bi bi-globe"
                                    [class.invisible]="spinning(key)"
                                    aria-hidden="true"
                                  ></i>
                                } @else {
                                  <span
                                    aria-hidden="true"
                                    [class.invisible]="spinning(key)"
                                    >{{ variant.flag }}</span
                                  >
                                }
                                <span>{{
                                  variant.countryName ?? copy.noRegion
                                }}</span>
                                @if (spinning(key)) {
                                  <span
                                    class="position-absolute top-50 start-0 translate-middle-y ms-2 spinner-border spinner-border-sm"
                                    role="status"
                                    data-id="language-window-loading"
                                    ><span class="visually-hidden"
                                      >Loading…</span
                                    ></span
                                  >
                                }
                              </button>
                            }
                          </div>
                        } @else {
                          <div
                            class="col-12 col-sm-9 small text-body-secondary"
                            [attr.data-id]="
                              'language-window-no-regions-' + lang.languageCode
                            "
                          >
                            {{ copy.noRegions }}
                          </div>
                        }
                      </div>
                    </div>
                  }
                </div>
              } @else {
                <div class="list-group">
                  @for (lang of model.languages; track lang.languageId) {
                    @let key = 'language-window-language-' + lang.languageCode;
                    <button
                      type="button"
                      class="list-group-item list-group-item-action d-flex align-items-center gap-2 position-relative"
                      [class.active]="lang.marked"
                      [attr.aria-current]="lang.marked ? 'true' : null"
                      [attr.aria-busy]="pending(key) || null"
                      [attr.data-id]="
                        'language-window-language-' + lang.languageCode
                      "
                      (click)="choose(lang.choice, key)"
                    >
                      <span class="fw-medium" [attr.lang]="lang.languageCode">{{
                        lang.name
                      }}</span>
                      <span class="flex-grow-1 small">{{
                        lang.markedCountryName ?? ''
                      }}</span>
                      @if (lang.marked) {
                        <i
                          class="bi bi-check2"
                          [class.invisible]="spinning(key)"
                          aria-hidden="true"
                        ></i>
                      }
                      @if (spinning(key)) {
                        <span
                          class="position-absolute top-50 end-0 translate-middle-y me-3 spinner-border spinner-border-sm"
                          role="status"
                          data-id="language-window-loading"
                          ><span class="visually-hidden">Loading…</span></span
                        >
                      }
                    </button>
                  }
                </div>
              }
            } @else {
              <hilos-skeleton [label]="copy.loading" />
            }
          </fieldset>
        </div>
      </ng-template>
      <ng-template #modalActions let-requestClose="requestClose">
        @if (view() === 'full') {
          <button
            type="button"
            class="btn btn-outline-secondary me-auto"
            [disabled]="busy()"
            data-id="language-window-simple"
            (click)="showView('simple')"
          >
            <i class="bi bi-arrow-left me-1" aria-hidden="true"></i
            >{{ copy.toSimple }}
          </button>
        } @else {
          <button
            type="button"
            class="btn btn-outline-secondary me-auto"
            [disabled]="busy()"
            data-id="language-window-full"
            (click)="showView('full')"
          >
            <i class="bi bi-sliders me-1" aria-hidden="true"></i
            >{{ copy.toFull }}
          </button>
        }
        <button
          type="button"
          class="btn btn-outline-secondary"
          [disabled]="busy()"
          data-id="language-window-close"
          (click)="requestClose()"
        >
          {{ copy.close }}
        </button>
      </ng-template>
    </hilos-modal>
  `,
})
export class HilosLanguageWindow {
  protected readonly view = hilosSignal(hilosLanguageWindowView)
  protected readonly content = hilosSignal(hilosLanguageWindowContent)
  private readonly signedIn = hilosSignal(hilosSignedIn)
  private readonly impersonation = hilosSignal(hilosImpersonation)
  protected readonly action = createHilosTrackedAction()
  protected readonly suppressActionError = signal(true)
  protected readonly busy = this.action.busy
  protected readonly copy = LANGUAGE_WINDOW_COPY
  protected readonly showView = showLanguageWindowView

  private readonly submitted = signal<string | null>(null)
  private readonly namePrefix = `hilos-language-window-${languageWindowSeq++}`
  private readonly windowBody = viewChild<ElementRef<HTMLElement>>('windowBody')
  private readonly injector = inject(Injector)
  private opening = 0

  constructor() {
    // The reply can arrive between renders. Observe every open/close boundary
    // synchronously, including a close and reopen in the same render pass.
    let open = this.view() !== null
    const stop = subscribeSignal(hilosLanguageWindowView, (view) => {
      const next = view !== null
      if (next === open) {
        return
      }
      open = next
      this.opening++
      this.suppressActionError.set(true)
      if (open) {
        this.action.clearError()
      }
    })
    inject(DestroyRef).onDestroy(() => {
      stop()
      this.opening++
    })

    let signedIn = this.signedIn()
    let impersonation = this.impersonation()
    effect(() => {
      const nextSignedIn = this.signedIn()
      const nextImpersonation = this.impersonation()
      if (nextSignedIn === signedIn && nextImpersonation === impersonation) {
        return
      }
      signedIn = nextSignedIn
      impersonation = nextImpersonation
      untracked(closeLanguageWindow)
    })

    let previousView = this.view()
    effect(() => {
      const view = this.view()
      this.content()
      const switchedView = previousView !== null && view !== previousView
      previousView = view
      if (view !== null) {
        untracked(() => this.keepDialogFocus(switchedView))
      }
    })
  }

  protected onOpenChange(open: boolean): void {
    if (!open) {
      closeLanguageWindow()
    }
  }

  protected nameId(languageCode: string): string {
    return `${this.namePrefix}-${languageCode}`
  }

  protected pending(key: string): boolean {
    return this.busy() && this.submitted() === key
  }

  protected spinning(key: string): boolean {
    return this.action.loading() && this.submitted() === key
  }

  protected async choose(
    choice: HilosLanguageChoice,
    key: string,
  ): Promise<void> {
    if (
      hilosLanguageWindowView.get() === null ||
      this.busy() ||
      hilosImpersonation.get() !== null
    ) {
      return
    }

    const sentFrom = this.opening
    this.submitted.set(key)
    const success = await this.action.run(sendHilosLanguageChoice(choice))
    if (this.opening !== sentFrom) {
      return
    }
    if (!success) {
      this.suppressActionError.set(false)
    } else if (hilosLanguageWindowView.get() === 'simple') {
      closeLanguageWindow()
    }
  }

  // A view change announces the new title. A live redraw only repairs focus
  // if it took away the element that was focused inside the dialog.
  private keepDialogFocus(switchedView: boolean): void {
    const dialog =
      this.windowBody()?.nativeElement.closest<HTMLElement>('[role="dialog"]')
    if (
      !dialog ||
      (!switchedView && !dialog.contains(dialog.ownerDocument.activeElement))
    ) {
      return
    }
    afterNextRender(
      () => {
        if (
          dialog.isConnected &&
          this.view() !== null &&
          (switchedView || !dialog.contains(dialog.ownerDocument.activeElement))
        ) {
          focusInitial(dialog, 'dialog')
        }
      },
      { injector: this.injector },
    )
  }
}
