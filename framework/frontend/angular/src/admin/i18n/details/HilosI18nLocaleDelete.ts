// HilosI18nLocaleDelete — the delete confirmation of one locale of the
// language, opened from its row in the locales table. Its core window, which
// the page creates (createHilosI18nLocaleDeleteWindow), fixes the pair's codes
// and labels at the moment it opens, and follows the live pair after that: a
// locale gone while the window stands idle is said in the notice row and blocks
// the confirm — and so does a change to what it names, as a conflict — until
// the window is opened again, and the window stays open until it is closed by
// hand. Its own deletion is different: the echo that takes the locale away
// while the action is in flight says nothing, the window keeps its target and
// its action, and only `::success` closes it — the pair's row stays in the
// table, now without a locale. Whether the locale may go is the server's alone:
// it refuses an enabled locale, a country's chosen default and a locale any
// name override still uses, empty ones included, and its refusal stays in the
// reserved row. A viewer of the admin view mode opens and reads the window,
// while the confirm stands disabled. Bootstrap classes only (styling-rules.md).
import {
  ChangeDetectionStrategy,
  Component,
  effect,
  input,
  signal,
} from '@angular/core'
import { HILOS_I18N_LOCALE_DELETE_COPY } from '@hilos/core/admin/i18n'
import type { HilosI18nLocaleDeleteTarget } from '@hilos/core/admin/i18n'
import {
  subscribeSignal,
  type ActionHandle,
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

/** The delete confirmation of one locale. */
@Component({
  selector: 'hilos-i18n-locale-delete',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosActionError, HilosEditNotice, HilosModal, LoadingButton],
  template: `
    <hilos-modal
      [open]="open()"
      (openChange)="$event || remove().close()"
      [title]="
        copy.title(target()?.nativeName ?? '', target()?.countryLabel ?? null)
      "
      [busy]="saving()"
      initialFocus="dialog"
    >
      <div data-id="i18n-locale-delete-window">
        <div data-id="i18n-locale-delete-error">
          <hilos-action-error
            [action]="action()"
            [detailsTitle]="copy.refusalTitle"
          />
        </div>
        <p>
          {{
            copy.body(
              target()?.languageCode ?? '',
              target()?.countryCode ?? null
            )
          }}
        </p>
        <div class="alert alert-warning small py-2 mb-0">{{ copy.note }}</div>
        <hilos-edit-notice
          [kind]="notice()?.kind ?? null"
          [text]="notice()?.text ?? ''"
          dataId="i18n-locale-delete-notice"
        />
      </div>
      <ng-template #modalActions let-requestClose="requestClose">
        <button
          type="button"
          class="btn btn-secondary"
          [disabled]="saving()"
          data-id="i18n-locale-delete-cancel"
          (click)="requestClose()"
        >
          {{ copy.cancel }}
        </button>
        <button
          hilosLoadingButton
          class="btn-danger"
          [loading]="saving()"
          [disabled]="!submitAvailable()"
          data-id="i18n-locale-delete-confirm"
          (click)="confirm()"
        >
          {{ copy.confirm }}
        </button>
      </ng-template>
    </hilos-modal>
  `,
})
export class HilosI18nLocaleDelete {
  /** The window the locales page creates over its table and the language card. */
  readonly remove =
    input.required<HilosRowDelete<HilosI18nLocaleDeleteTarget>>()
  /** The page's tracked deletion dispatch (createHilosI18nLocaleDelete). */
  readonly deleteLocale =
    input.required<
      (
        languageId: number,
        countryId: number | null,
        localeId: number,
      ) => ActionHandle
    >()

  protected readonly copy = HILOS_I18N_LOCALE_DELETE_COPY
  protected readonly open = signal(false)
  protected readonly target = signal<HilosI18nLocaleDeleteTarget | null>(null)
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
    const action = this.action()
    const deleteLocale = this.deleteLocale()
    await window.submit(
      (opened) =>
        deleteLocale(opened.languageId, opened.countryId, opened.localeId),
      (handle) => action.run(handle),
    )
  }
}
