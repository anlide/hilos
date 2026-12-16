import {
  ChangeDetectionStrategy,
  Component,
  effect,
  input,
  signal,
} from '@angular/core'
import {
  HILOS_CONTACTS_INTRO_LINE_EDIT_COPY,
  type HilosContactsIntroLineEdit as IntroLineEdit,
} from '@hilos/core/admin/contacts'
import { hilosRowEditIdle } from '@hilos/core/base'
import {
  ConflictActions,
  HilosActionError,
  HilosEditNotice,
  HilosModal,
  LoadingButton,
  injectLookOnly,
  mirrorHilosSignal,
} from '@hilos/angular/base'

import { createContactsDialogAction } from './contactsDialogAction.js'

/** Edit the public Contacts intro line through its live page data. */
@Component({
  selector: 'hilos-contacts-intro-line-edit',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    ConflictActions,
    HilosActionError,
    HilosEditNotice,
    HilosModal,
    LoadingButton,
  ],
  template: `
    @if (opened()) {
      <hilos-modal
        [open]="opened()"
        (openChange)="$event || edit().close()"
        [title]="copy.title"
        [busy]="saving()"
        [confirmOnClose]="state().dirty"
      >
        <div data-id="contacts-intro-line-edit">
          <div data-id="contacts-intro-line-edit-error">
            <hilos-action-error
              [action]="action()"
              [detailsTitle]="copy.refusalTitle"
            />
          </div>
          <form id="contacts-intro-line-edit-form" (submit)="submit($event)">
            <label class="form-label" for="contacts-intro-line-edit-input">
              {{ copy.label }}
            </label>
            <input
              #introInput
              id="contacts-intro-line-edit-input"
              type="text"
              class="form-control"
              [value]="form().introLine"
              [readOnly]="lookOnly.locked()"
              data-id="contacts-intro-line-edit-input"
              data-autofocus
              (input)="edit().patchForm({ introLine: introInput.value })"
            />
            <hilos-edit-notice
              [kind]="state().notice?.kind ?? null"
              [text]="noticeText()"
              dataId="contacts-intro-line-edit-notice"
            />
          </form>
        </div>
        <ng-template #modalActions let-requestClose="requestClose">
          <div
            hilosConflictActions
            [conflict]="state().conflict && !saving()"
            [disableSave]="!saveAvailable()"
            [saveLabel]="saveLabel()"
            (acceptMine)="edit().keepMine()"
            (acceptTheirs)="edit().takeTheirs()"
          >
            <ng-template #cancelButton>
              <button
                type="button"
                class="btn btn-secondary"
                [disabled]="saving()"
                data-id="contacts-intro-line-edit-cancel"
                (click)="requestClose()"
              >
                {{ copy.cancel }}
              </button>
            </ng-template>
            <ng-template #saveButton let-disabled="disabled">
              <button
                hilosLoadingButton
                class="btn-primary"
                type="submit"
                form="contacts-intro-line-edit-form"
                [loading]="saving()"
                [disabled]="disabled"
                data-id="contacts-intro-line-edit-submit"
              >
                {{ saveLabel() }}
              </button>
            </ng-template>
          </div>
        </ng-template>
      </hilos-modal>
    }
  `,
})
export class HilosContactsIntroLineEdit {
  readonly edit = input.required<IntroLineEdit>()

  protected readonly copy = HILOS_CONTACTS_INTRO_LINE_EDIT_COPY
  protected readonly opened = signal(false)
  protected readonly form = signal({ introLine: '' })
  protected readonly state = signal(hilosRowEditIdle({ introLine: '' }))
  protected readonly noticeText = signal('')
  protected readonly saving = signal(false)
  protected readonly saveAvailable = signal(false)
  protected readonly saveLabel = signal('Save')
  protected readonly lookOnly = injectLookOnly()

  private readonly attempt = createContactsDialogAction()
  protected readonly action = this.attempt.action

  constructor() {
    effect((onCleanup) => {
      const edit = this.edit()
      const stop = [
        mirrorHilosSignal(edit.opened, this.opened),
        mirrorHilosSignal(edit.form, this.form),
        mirrorHilosSignal(edit.state, this.state),
        mirrorHilosSignal(edit.noticeText, this.noticeText),
        mirrorHilosSignal(edit.saving, this.saving),
        mirrorHilosSignal(edit.saveAvailable, this.saveAvailable),
        mirrorHilosSignal(edit.saveLabel, this.saveLabel),
        this.attempt.bind(edit.opened),
      ]
      onCleanup(() => stop.forEach((release) => release()))
    })
  }

  protected submit(event: Event): void {
    event.preventDefault()
    const edit = this.edit()
    if (!this.lookOnly.locked() && edit.canSave.get()) {
      void edit.save(this.attempt.run)
    }
  }
}
