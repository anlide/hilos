import { useId, type FormEvent, type ReactNode } from 'react'
import {
  HILOS_CONTACT_ADD_COPY as copy,
  type HilosAdminContactBlock,
  type HilosContactAdd as ContactAdd,
  type HilosContactAddDraft,
  type HilosContactEdit as ContactEdit,
  type HilosContactTypeOption,
} from '@hilos/core/admin/contacts'

import { ConflictActions } from '../../ConflictActions.js'
import { HilosActionError } from '../../HilosActionError.js'
import { HilosEditNotice } from '../../HilosEditNotice.js'
import { HilosModal } from '../../HilosModal.js'
import { LoadingButton } from '../../LoadingButton.js'
import { useLookOnly } from '../../hilosLookOnly.js'
import { useSignal } from '../../useSignal.js'
import type { TrackedAction } from '../../useTrackedAction.js'
import { useContactsAction } from './useContactsAction.js'

interface ContactCatalogs {
  blocks: readonly HilosAdminContactBlock[]
  contactTypes: readonly HilosContactTypeOption[]
}

interface ContactModalProps extends ContactCatalogs {
  add: ContactAdd
  edit: ContactEdit
}

/**
 * Open the shared contact form with a fresh runner for the current controller.
 *
 * @param props The page-owned controllers and live form catalogs.
 */
export function HilosContactModal({
  add,
  edit,
  ...catalogs
}: ContactModalProps) {
  const adding = useSignal(add.openState)
  const editing = useSignal(edit.opened)
  const target = useSignal(edit.row)
  if (editing && target) {
    return <EditDialog key={target.id} edit={edit} {...catalogs} />
  }
  return adding ? <AddDialog add={add} {...catalogs} /> : null
}

function AddDialog({
  add,
  ...catalogs
}: ContactCatalogs & { add: ContactAdd }) {
  const draft = useSignal(add.draft)
  const selectedType = useSignal(add.selectedType)
  const dirty = useSignal(add.dirty)
  const saving = useSignal(add.saving)
  const available = useSignal(add.submitAvailable)
  const { action, run } = useContactsAction(() => add.openState.get())
  const { locked } = useLookOnly()
  const blockDeleted =
    draft.blockId !== null &&
    !catalogs.blocks.some(({ id }) => id === draft.blockId)

  return (
    <ContactDialog
      {...catalogs}
      title={copy.title}
      refusalTitle={copy.detailsTitle}
      draft={draft}
      selectedType={selectedType}
      blockDeleted={blockDeleted}
      dirty={dirty}
      saving={saving}
      noticeKind={blockDeleted ? 'deleted' : null}
      noticeText={copy.deletedBlockNotice}
      action={action}
      onClose={add.close}
      onSubmit={() => {
        if (!locked && add.canSubmit.get()) void add.submit(run)
      }}
      onTypeChange={add.setType}
      onValueChange={add.setValue}
      onLabelChange={add.setLabel}
      onBlockChange={add.setBlockId}
      submitLabel={copy.submitLabel}
      available={available}
    />
  )
}

function EditDialog({
  edit,
  ...catalogs
}: ContactCatalogs & { edit: ContactEdit }) {
  const draft = useSignal(edit.form)
  const state = useSignal(edit.state)
  const saving = useSignal(edit.saving)
  const available = useSignal(edit.saveAvailable)
  const submitLabel = useSignal(edit.saveLabel)
  const notice = useSignal(edit.noticeText)
  const target = useSignal(edit.row)
  const { action, run } = useContactsAction(
    () => edit.opened.get() && edit.row.get() === target,
  )
  const { locked } = useLookOnly()
  const selectedType = catalogs.contactTypes.find(
    ({ key }) => key === draft.type,
  )
  const blockDeleted = !catalogs.blocks.some(({ id }) => id === draft.blockId)
  const conflict = state.conflict && !saving
  const liveNotice = state.notice?.kind ?? null
  // A normalized value can arrive in the live row before the Save reply.
  const noticeKind =
    blockDeleted && !conflict
      ? 'deleted'
      : liveNotice === 'conflict' && saving
        ? null
        : liveNotice
  let noticeText = notice
  if (blockDeleted && !state.gone) {
    const deletedBlock =
      'The selected block was deleted. Choose another block to save this contact.'
    noticeText = conflict ? `${deletedBlock} ${notice}` : deletedBlock
  }

  return (
    <ContactDialog
      {...catalogs}
      title="Edit contact"
      refusalTitle="Couldn't save the contact"
      draft={draft}
      selectedType={selectedType ?? null}
      blockDeleted={blockDeleted}
      dirty={state.dirty}
      saving={saving}
      noticeKind={noticeKind}
      noticeText={noticeText}
      action={action}
      onClose={edit.close}
      onSubmit={() => {
        if (!locked && edit.canSave.get()) void edit.save(run)
      }}
      onTypeChange={(type) => edit.patchForm({ type })}
      onValueChange={(value) => edit.patchForm({ value })}
      onLabelChange={(label) => edit.patchForm({ label })}
      onBlockChange={(blockId) => edit.patchForm({ blockId })}
      submitLabel={submitLabel}
      available={available}
      choices={{
        conflict,
        keepMine: edit.keepMine,
        takeTheirs: edit.takeTheirs,
      }}
    />
  )
}

interface ContactDialogProps extends ContactCatalogs {
  title: string
  refusalTitle: string
  draft: HilosContactAddDraft
  selectedType: HilosContactTypeOption | null
  blockDeleted: boolean
  dirty: boolean
  saving: boolean
  noticeKind: 'updated' | 'conflict' | 'deleted' | null
  noticeText: string
  action: TrackedAction
  onClose(): void
  onSubmit(): void
  onTypeChange(type: string): void
  onValueChange(value: string): void
  onLabelChange(label: string): void
  onBlockChange(blockId: number): void
  submitLabel: string
  available: boolean
  choices?: {
    conflict: boolean
    keepMine(): void
    takeTheirs(): void
  }
}

function ContactDialog({
  blocks,
  contactTypes,
  title,
  refusalTitle,
  draft,
  selectedType,
  blockDeleted,
  dirty,
  saving,
  noticeKind,
  noticeText,
  action,
  onClose,
  onSubmit,
  onTypeChange,
  onValueChange,
  onLabelChange,
  onBlockChange,
  submitLabel,
  available,
  choices,
}: ContactDialogProps) {
  const id = useId()
  const formId = `${id}-form`
  const typeId = `${id}-type`
  const valueId = `${id}-value`
  const valueHintId = `${id}-value-hint`
  const labelId = `${id}-label`
  const labelHintId = `${id}-label-hint`
  const blockId = `${id}-block`
  const selectedBlock = draft.blockId === null ? '' : String(draft.blockId)

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    onSubmit()
  }

  function saveButton(disabled: boolean): ReactNode {
    return (
      <LoadingButton
        className="btn-primary"
        type="submit"
        form={formId}
        loading={saving}
        disabled={disabled}
        data-id="hilos-contact-modal-submit"
      >
        {submitLabel}
      </LoadingButton>
    )
  }

  return (
    <HilosModal
      open
      title={title}
      confirmOnClose={dirty}
      busy={saving}
      onClose={onClose}
      actions={({ requestClose }) => {
        const cancel = (
          <button
            type="button"
            className="btn btn-secondary"
            disabled={saving}
            data-id="hilos-contact-modal-cancel"
            onClick={requestClose}
          >
            {copy.cancelLabel}
          </button>
        )
        return choices ? (
          <ConflictActions
            conflict={choices.conflict}
            disableChoices={saving}
            disableSave={!available}
            saveLabel={submitLabel}
            onAcceptMine={choices.keepMine}
            onAcceptTheirs={choices.takeTheirs}
            cancelButton={cancel}
            saveButton={({ disabled }) => saveButton(disabled)}
          />
        ) : (
          <>
            {cancel}
            {saveButton(!available)}
          </>
        )
      }}
    >
      <div data-id="hilos-contact-modal">
        <div data-id="hilos-contact-modal-error">
          <HilosActionError action={action} detailsTitle={refusalTitle} />
        </div>
        <form id={formId} onSubmit={submit}>
          <div className="mb-3">
            <label className="form-label" htmlFor={typeId}>
              {copy.typeLabel}
            </label>
            <select
              id={typeId}
              className="form-select"
              value={draft.type}
              data-id="hilos-contact-modal-type"
              data-autofocus=""
              onChange={(event) => onTypeChange(event.currentTarget.value)}
            >
              {!contactTypes.some(({ key }) => key === draft.type) && (
                <option value={draft.type} disabled>
                  {draft.type}
                </option>
              )}
              {contactTypes.map((option) => (
                <option key={option.key} value={option.key}>
                  {option.label}
                </option>
              ))}
            </select>
          </div>
          <div className="mb-3">
            <label className="form-label" htmlFor={valueId}>
              {copy.valueLabel}
            </label>
            <div className="input-group">
              {selectedType && (
                <span className="input-group-text">
                  <i
                    className={`bi ${selectedType.icon}`}
                    aria-hidden="true"
                    data-id="hilos-contact-modal-value-icon"
                  />
                </span>
              )}
              <input
                id={valueId}
                type="text"
                className="form-control"
                value={draft.value}
                aria-describedby={selectedType ? valueHintId : undefined}
                data-id="hilos-contact-modal-value"
                onChange={(event) => onValueChange(event.currentTarget.value)}
              />
            </div>
            {selectedType && (
              <div
                id={valueHintId}
                className="form-text"
                data-id="hilos-contact-modal-value-hint"
              >
                {selectedType.hint}
              </div>
            )}
          </div>
          <div className="mb-3">
            <label className="form-label" htmlFor={labelId}>
              {copy.labelLabel}
            </label>
            <input
              id={labelId}
              type="text"
              className="form-control"
              value={draft.label}
              aria-describedby={labelHintId}
              data-id="hilos-contact-modal-label"
              onChange={(event) => onLabelChange(event.currentTarget.value)}
            />
            <div
              id={labelHintId}
              className="form-text"
              data-id="hilos-contact-modal-label-hint"
            >
              {copy.labelHint}
            </div>
          </div>
          <div className="mb-2">
            <label className="form-label" htmlFor={blockId}>
              {copy.blockLabel}
            </label>
            <select
              id={blockId}
              className="form-select"
              value={selectedBlock}
              data-id="hilos-contact-modal-block"
              onChange={(event) =>
                onBlockChange(Number(event.currentTarget.value))
              }
            >
              {blockDeleted && (
                <option
                  value={selectedBlock}
                  disabled
                  data-id="hilos-contact-modal-deleted-block"
                >
                  {copy.deletedBlockLabel}
                </option>
              )}
              {blocks.map((block) => (
                <option key={block.id} value={block.id}>
                  {block.title}
                </option>
              ))}
            </select>
          </div>
        </form>
        <HilosEditNotice
          kind={noticeKind}
          text={noticeText}
          dataId="hilos-contact-modal-block-notice"
        />
      </div>
    </HilosModal>
  )
}
