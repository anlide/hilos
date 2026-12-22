<!-- The server's effective frame supplies the preview; only the core editor
owns the draft and its merge. Frame HTML never enters the admin document. -->
<script setup lang="ts">
import { HilosPages } from '@hilos/core/base'
import {
  createHilosChannelFrame,
  createHilosChannelFrameEdit,
  createHilosChannelFrameReset,
  createHilosChannelSummary,
  createHilosCommunicationsActions,
  type HilosCommunicationsContext,
} from '@hilos/core/admin/communications'
import {
  computed,
  effectScope,
  onMounted,
  onScopeDispose,
  proxyRefs,
  shallowRef,
  watch,
} from 'vue'

import ConflictActions from '../../ConflictActions.vue'
import ConflictHeader from '../../ConflictHeader.vue'
import HilosActionError from '../../HilosActionError.vue'
import HilosEditNotice from '../../HilosEditNotice.vue'
import HilosHiddenMark from '../../HilosHiddenMark.vue'
import HilosHideable from '../../HilosHideable.vue'
import HilosModal from '../../HilosModal.vue'
import LoadingButton from '../../LoadingButton.vue'
import { useSignal } from '../../useSignal.js'
import { useTrackedAction } from '../../useTrackedAction.js'
import HilosCommunicationsChannelHead from './HilosCommunicationsChannelHead.vue'

const props = defineProps<{ context: HilosCommunicationsContext }>()
function bindContext(context: HilosCommunicationsContext) {
  const summary = createHilosChannelSummary(context)
  const source = createHilosChannelFrame(context)
  const actions = createHilosCommunicationsActions(context)
  const editor = createHilosChannelFrameEdit(source, actions)
  const resetter = createHilosChannelFrameReset(context, source, actions)

  onScopeDispose(() => {
    editor.dispose()
    resetter.dispose()
  })

  return proxyRefs({
    summary,
    frame: useSignal(source),
    editor,
    resetter,
    opened: useSignal(editor.opened),
    form: useSignal(editor.form),
    live: useSignal(editor.state),
    notice: useSignal(editor.noticeText),
    saveLabel: useSignal(editor.saveLabel),
    canSave: useSignal(editor.saveAvailable),
    saving: useSignal(editor.saving),
    resetOpen: useSignal(resetter.openState),
    resetShown: useSignal(resetter.shown),
    resetSaving: useSignal(resetter.saving),
    resetAvailable: useSignal(resetter.submitAvailable),
    resetNotice: useSignal(resetter.notice),
    start() {
      editor.start()
      resetter.start()
    },
  })
}

let contextScope = effectScope()
const page = shallowRef(contextScope.run(() => bindContext(props.context))!)
onMounted(() => {
  page.value.start()
  watch(
    () => props.context,
    (context) => {
      contextScope.stop()
      contextScope = effectScope()
      page.value = contextScope.run(() => bindContext(context))!
      page.value.start()
    },
    { flush: 'sync' },
  )
})
onScopeDispose(() => contextScope.stop())

const editor = computed(() => page.value.editor)
const editOpen = computed({
  get: () => page.value.opened,
  set: (next: boolean) => {
    if (!next) editor.value.close()
  },
})
const resetter = computed(() => page.value.resetter)
const resetOpen = computed({
  get: () => page.value.resetOpen,
  set: (next: boolean) => {
    if (!next) resetter.value.close()
  },
})
const resetAction = shallowRef(useTrackedAction())

const frame = computed(() => page.value.frame)
const html = computed({
  get: () => page.value.form.html,
  set: (value: string) => editor.value.patchForm({ html: value }),
})
const edit = shallowRef(useTrackedAction())
const SOURCE_LABEL = {
  settings: 'Override',
  project: 'Project',
  default: 'Default',
}
const resetSourceLabel = computed(() => {
  const shown = page.value.resetShown
  return shown ? SOURCE_LABEL[shown.source] : ''
})
const incomingHtml = computed(() => page.value.live.fields.html.incoming)

function openEdit(): void {
  if (resetter.value.saving.get()) return
  resetter.value.close()
  const window = editor.value
  if (window.open()) {
    const action = useTrackedAction({
      isCurrent: () => edit.value === action && window.opened.get(),
    })
    edit.value = action
  }
}

function submitEdit(): void {
  void editor.value.save(edit.value.run)
}

function openReset(): void {
  if (editor.value.saving.get()) return
  editor.value.close()
  const window = resetter.value
  if (window.open()) {
    const action = useTrackedAction({
      isCurrent: () => resetAction.value === action && window.openState.get(),
    })
    resetAction.value = action
  }
}

function submitReset(): void {
  void resetter.value.submit(resetAction.value.run)
}
</script>

<template>
  <HilosCommunicationsChannelHead
    :page="HilosPages.COMMUNICATIONS_CHANNEL_FRAME"
    :scopes="context.scopes"
    :summary="page.summary"
  >
    <section v-if="frame" class="card" data-id="hilos-channel-frame">
      <div class="card-header d-flex flex-wrap align-items-center gap-2">
        <div class="flex-grow-1">
          <h2 class="h6 mb-1">Letter frame</h2>
          <div class="small text-body-secondary">
            Header, footer and styles around every letter
          </div>
        </div>
        <span
          class="badge text-bg-secondary-subtle text-secondary-emphasis"
          data-id="hilos-channel-frame-source"
          >{{ SOURCE_LABEL[frame.source] }}</span
        >
        <div class="d-flex gap-1">
          <button
            type="button"
            class="btn btn-sm btn-outline-primary"
            title="Edit frame"
            aria-label="Edit frame"
            data-id="hilos-channel-frame-edit"
            @click="openEdit"
          >
            <i class="bi bi-pencil" aria-hidden="true"></i>
          </button>
          <button
            type="button"
            class="btn btn-sm btn-outline-secondary"
            title="Reset frame"
            aria-label="Reset frame"
            :disabled="frame.source !== 'settings'"
            data-id="hilos-channel-frame-reset"
            @click="openReset"
          >
            <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
          </button>
        </div>
      </div>
      <div class="card-body">
        <div class="rounded-3 p-3 p-sm-4 bg-body-tertiary">
          <HilosHideable :value="frame.previewHtml">
            <template #default="{ value }">
              <iframe
                class="w-100 border rounded-3 bg-body"
                sandbox=""
                title="Letter frame preview"
                :srcdoc="value"
                data-id="hilos-channel-frame-preview"
              ></iframe>
            </template>
          </HilosHideable>
        </div>
        <div class="small text-body-secondary mt-2">
          Preview with <code>auth.password_reset</code> in English. Plain text
          goes without the frame.
        </div>
      </div>
    </section>
    <HilosModal
      v-model="editOpen"
      size="wide"
      aria-label="Edit · Letter frame"
      :copy-text="page.form.html"
      :confirm-on-close="page.live.dirty"
      :busy="page.saving"
      @cancel="editor.close()"
    >
      <template #header
        ><ConflictHeader
          title="Edit · Letter frame"
          :conflict="page.live.conflict"
      /></template>
      <HilosActionError
        :action="edit"
        details-title="Couldn't save the frame"
      />
      <form @submit.prevent="submitEdit">
        <label class="form-label" for="hilos-channel-frame-html"
          >Frame HTML</label
        >
        <HilosHiddenMark v-if="frame && typeof frame.html !== 'string'" />
        <textarea
          v-else
          id="hilos-channel-frame-html"
          v-model="html"
          :disabled="page.saving"
          class="form-control font-monospace small"
          rows="14"
          data-id="hilos-channel-frame-html"
          data-autofocus
        ></textarea>
        <HilosEditNotice
          :kind="page.live.notice?.kind ?? null"
          :text="page.notice"
          data-id="hilos-channel-frame-notice"
        />
        <div
          v-if="page.live.conflict"
          class="mt-2"
          data-id="hilos-channel-frame-incoming"
        >
          <div class="small text-body-secondary">Changed elsewhere</div>
          <HilosHideable :value="incomingHtml"
            ><template #default="{ value }">
              <pre class="small text-wrap text-break">{{ value }}</pre>
            </template></HilosHideable
          >
        </div>
        <div class="small mt-2">
          <div class="text-body-secondary mb-1">Placeholders</div>
          <ul class="list-unstyled mb-0">
            <li>
              <code>[[:content]]</code> — the letter itself — required, once
            </li>
            <li><code>[[:lang]]</code> — reader's language</li>
            <li>
              <code>[[:dir]]</code> — ltr or rtl, by the reader's language
            </li>
          </ul>
          <div class="form-text">
            Any other name, or no <code>[[:content]]</code>, is refused on save.
            The frame carries no words of its own: every sentence belongs to a
            template.
          </div>
        </div>
      </form>
      <template #actions="{ requestClose }">
        <ConflictActions
          :conflict="page.live.conflict"
          :disable-save="!page.canSave"
          :save-label="page.saveLabel"
          @save="submitEdit"
          @accept-mine="editor.keepMine()"
          @accept-theirs="editor.takeTheirs()"
        >
          <template #cancel-button
            ><button
              type="button"
              class="btn btn-secondary"
              :disabled="page.saving"
              data-id="hilos-channel-frame-edit-cancel"
              @click="requestClose"
            >
              Cancel
            </button></template
          >
          <template #save-button="{ disabled, onSave }"
            ><LoadingButton
              class="btn-primary"
              :loading="edit.busy.value"
              :disabled="disabled"
              data-id="hilos-channel-frame-save"
              @click="onSave"
              >{{ page.saveLabel }}</LoadingButton
            ></template
          >
        </ConflictActions>
      </template>
    </HilosModal>
    <HilosModal
      v-model="resetOpen"
      title="Reset · Letter frame"
      :busy="page.resetSaving"
      initial-focus="dialog"
    >
      <HilosActionError
        :action="resetAction"
        details-title="Couldn't reset the frame"
      />
      <dl class="row mb-0">
        <dt class="col-4">Now</dt>
        <dd class="col-8 text-break" data-id="hilos-channel-frame-reset-now">
          <span
            class="badge text-bg-secondary-subtle text-secondary-emphasis"
            >{{ resetSourceLabel }}</span
          >
        </dd>
        <dt class="col-4">Back to</dt>
        <dd class="col-8 mb-0" data-id="hilos-channel-frame-reset-back-to">
          the project frame, or the framework frame when the project has none
        </dd>
      </dl>
      <HilosEditNotice
        :kind="page.resetNotice?.kind ?? null"
        :text="page.resetNotice?.text ?? ''"
        data-id="hilos-channel-frame-reset-state"
      />
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-secondary"
          :disabled="page.resetSaving"
          @click="requestClose"
        >
          Cancel
        </button>
        <LoadingButton
          class="btn-danger"
          :loading="page.resetSaving"
          :disabled="!page.resetAvailable"
          data-id="hilos-channel-frame-reset-confirm"
          @click="submitReset"
          >Reset</LoadingButton
        >
      </template>
    </HilosModal>
  </HilosCommunicationsChannelHead>
</template>
