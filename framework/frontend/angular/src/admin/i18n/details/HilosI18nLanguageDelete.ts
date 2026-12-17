// HilosI18nLanguageDelete — the one delete confirmation of a language, opened
// from a languages-table row (the row in focus) or from the main card (its page
// datum). Its core window, which the opener creates
// (createHilosI18nLanguageDeleteWindow), fixes the language and its name at the
// moment it opens, and follows the live source after that: a language gone
// while the window stands idle is said in the notice row and blocks the confirm
// — and so does a change to what it names, as a conflict — until the window is
// opened again, and the window stays open until it is closed by hand. Its own
// deletion is different: the echo that takes the source away while the action
// is in flight says nothing, the window keeps its target and its action, and
// only `::success` closes it and tells the page — a card returns to the list
// from there. The dependency verdict that opened it is a hint; the server
// checks again when the action runs, and its refusal stays in the reserved row.
// A viewer of the admin view mode opens and reads the window, while the confirm
// stands disabled. Bootstrap classes only (styling-rules.md).
import {
  ChangeDetectionStrategy,
  Component,
  effect,
  input,
  signal,
} from '@angular/core'
import {
  HILOS_I18N_LANGUAGE_DELETE_ACTION,
  HILOS_I18N_LANGUAGE_DELETE_COPY,
  HILOS_I18N_LANGUAGE_ROW_DELETE_ACTION,
  createHilosI18nLanguageDelete,
} from '@hilos/core/admin/i18n'
import type {
  HilosI18nLanguageContext,
  HilosI18nLanguageDeleteTarget,
} from '@hilos/core/admin/i18n'
import {
  subscribeSignal,
  type HilosRowDelete,
  type HilosRowDeleteNotice,
} from '@hilos/core/base'

import {
  HilosActionError,
  HilosEditNotice,
  HilosModal,
  LoadingButton,
  createHilosTrackedAction,
  injectLookOnly,
  mirrorHilosSignal,
} from '@hilos/angular/base'

/** The delete action of the page that opens the confirmation. */
type LanguageDeleteAction =
  | typeof HILOS_I18N_LANGUAGE_DELETE_ACTION
  | typeof HILOS_I18N_LANGUAGE_ROW_DELETE_ACTION

/** The shared delete confirmation of a language row and of its card. */
@Component({
  selector: 'hilos-i18n-language-delete',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosActionError, HilosEditNotice, HilosModal, LoadingButton],
  template: `
    <hilos-modal
      [open]="open()"
      (openChange)="$event || remove().close()"
      [title]="copy.title(target()?.nativeName ?? '')"
      [busy]="saving()"
      initialFocus="dialog"
    >
      <div data-id="i18n-language-delete-window">
        <div data-id="i18n-language-delete-error">
          <hilos-action-error
            [action]="action()"
            [detailsTitle]="copy.refusalTitle"
          />
        </div>
        <p>{{ copy.body }}</p>
        <div class="alert alert-secondary small py-2 mb-0">
          {{ copy.note }}
        </div>
        <hilos-edit-notice
          [kind]="notice()?.kind ?? null"
          [text]="notice()?.text ?? ''"
          dataId="i18n-language-delete-notice"
        />
      </div>
      <ng-template #modalActions let-requestClose="requestClose">
        <button
          type="button"
          class="btn btn-secondary"
          [disabled]="saving()"
          data-id="i18n-language-delete-cancel"
          (click)="requestClose()"
        >
          {{ copy.cancel }}
        </button>
        <button
          hilosLoadingButton
          class="btn-danger"
          [loading]="saving()"
          [disabled]="!submitAvailable()"
          data-id="i18n-language-delete-confirm"
          (click)="confirm()"
        >
          {{ copy.confirm }}
        </button>
      </ng-template>
    </hilos-modal>
  `,
})
export class HilosI18nLanguageDelete {
  /** The window its opener creates over the languages table or the card. */
  readonly remove =
    input.required<HilosRowDelete<HilosI18nLanguageDeleteTarget>>()
  /** The project context whose action lifecycle the deletion runs on. */
  readonly context = input.required<HilosI18nLanguageContext>()
  /** The delete action of the page that opens the window. */
  readonly actionName = input.required<LanguageDeleteAction>()

  protected readonly copy = HILOS_I18N_LANGUAGE_DELETE_COPY
  protected readonly open = signal(false)
  protected readonly target = signal<HilosI18nLanguageDeleteTarget | null>(null)
  protected readonly saving = signal(false)
  protected readonly submitAvailable = signal(false)
  protected readonly notice = signal<HilosRowDeleteNotice | null>(null)
  protected readonly action = signal(createHilosTrackedAction())
  private readonly lookOnly = injectLookOnly()

  constructor() {
    effect((onCleanup) => {
      const window = this.remove()
      const off = [
        mirrorHilosSignal(window.openState, this.open),
        mirrorHilosSignal(window.target, this.target),
        mirrorHilosSignal(window.saving, this.saving),
        mirrorHilosSignal(window.submitAvailable, this.submitAvailable),
        mirrorHilosSignal(window.notice, this.notice),
        // A replacement confirmation must not inherit an old runner or its
        // late refusal.
        subscribeSignal(window.target, () =>
          this.action.set(createHilosTrackedAction()),
        ),
      ]
      onCleanup(() => {
        for (const stop of off) stop()
      })
    })
  }

  protected async confirm(): Promise<void> {
    const window = this.remove()
    if (this.lookOnly.locked() || !window.canSubmit.get()) return
    // The opening hint may have changed; the server's live verdict decides.
    const action = this.action()
    const { deleteLanguage } = createHilosI18nLanguageDelete(
      this.context(),
      this.actionName(),
    )
    await window.submit(
      (opened) => deleteLanguage(opened.languageId),
      (handle) => action.run(handle),
    )
  }
}
