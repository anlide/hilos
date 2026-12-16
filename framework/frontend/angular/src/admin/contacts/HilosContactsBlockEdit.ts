import {
  ChangeDetectionStrategy,
  Component,
  effect,
  input,
  signal,
} from '@angular/core'
import {
  HILOS_CONTACTS_BLOCK_EDIT_COPY,
  type HilosContactsBlockEdit as BlockEdit,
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

/** Edit the title and description of one live block. */
@Component({
  selector: 'hilos-contacts-block-edit',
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
        <div data-id="contacts-block-edit">
          <div data-id="contacts-block-edit-error">
            <hilos-action-error
              [action]="action()"
              [detailsTitle]="copy.refusalTitle"
            />
          </div>
          <form id="contacts-block-edit-form" (submit)="submit($event)">
            <div class="mb-3">
              <label class="form-label" for="contacts-block-edit-title">
                {{ copy.titleLabel }}
              </label>
              <input
                #titleInput
                id="contacts-block-edit-title"
                type="text"
                class="form-control"
                [value]="form().title"
                data-id="contacts-block-edit-title"
                data-autofocus
                required
                (input)="edit().patchForm({ title: titleInput.value })"
              />
            </div>
            <div>
              <label class="form-label" for="contacts-block-edit-description">
                {{ copy.descriptionLabel }}
              </label>
              <input
                #descriptionInput
                id="contacts-block-edit-description"
                type="text"
                class="form-control"
                [value]="form().description"
                aria-describedby="contacts-block-edit-description-hint"
                data-id="contacts-block-edit-description"
                (input)="
                  edit().patchForm({ description: descriptionInput.value })
                "
              />
              <div id="contacts-block-edit-description-hint" class="form-text">
                {{ copy.descriptionHint }}
              </div>
            </div>
            <hilos-edit-notice
              [kind]="state().notice?.kind ?? null"
              [text]="noticeText()"
              dataId="contacts-block-edit-notice"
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
                data-id="contacts-block-edit-cancel"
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
                form="contacts-block-edit-form"
                [loading]="saving()"
                [disabled]="disabled"
                data-id="contacts-block-edit-submit"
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
export class HilosContactsBlockEdit {
  readonly edit = input.required<BlockEdit>()

  protected readonly copy = HILOS_CONTACTS_BLOCK_EDIT_COPY
  protected readonly opened = signal(false)
  protected readonly form = signal({ title: '', description: '' })
  protected readonly state = signal(
    hilosRowEditIdle({ title: '', description: '' }),
  )
  protected readonly noticeText = signal('')
  protected readonly saving = signal(false)
  protected readonly saveAvailable = signal(false)
  protected readonly saveLabel = signal('Save')
  private readonly lookOnly = injectLookOnly()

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
