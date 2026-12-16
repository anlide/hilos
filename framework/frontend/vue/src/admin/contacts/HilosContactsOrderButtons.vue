<!-- The up and down arrows of one row on /hilos/contacts — a block head or a
contact row. An action with no parameter, so no window (rules-and-violations.md,
section E): a press sends one step and the row moves live for every reader, so a
success says nothing and a refusal is the action's own error toast. Both arrows
are LoadingButtons, so a press while the row's step is in flight is swallowed and
the admin view mode turns them off. The arrow toward the edge is off on the first
and the last row. The focus follows the row: once the row has changed place, it
goes back to the pressed arrow, or to the other arrow when the pressed one went
off at the edge, unless the reader has already taken it elsewhere. Styling is
Bootstrap classes only (styling-rules.md). -->
<script setup lang="ts">
import {
  dispatchHilosContactsMove,
  HILOS_CONTACTS_MOVE_COPY,
  hilosContactsMoveFocusTarget,
  type HilosContactsAdminContext,
  type HilosContactsMoveDirection,
} from '@hilos/core/admin/contacts'
import { watch } from 'vue'

import LoadingButton from '../../LoadingButton.vue'
import { useTrackedAction } from '../../useTrackedAction.js'

const props = defineProps<{
  /** Whether the row is a contact block or a contact. */
  kind: 'block' | 'contact'
  /** Primary id of the row. */
  id: number
  /** What the row is called: the block title or the contact's display text. */
  name: string
  /** The row's place among its siblings; a change says the row has moved. */
  index: number
  /** Whether the row is the first of its siblings: the up arrow is off. */
  isFirst: boolean
  /** Whether the row is the last of its siblings: the down arrow is off. */
  isLast: boolean
  /** The project's current page scopes and action lifecycle. */
  context: HilosContactsAdminContext
}>()

const { busy, run } = useTrackedAction()

// The arrow whose press still waits for the row to change place.
let pending: HilosContactsMoveDirection | null = null

/**
 * The hook of one arrow of this row.
 *
 * @param direction The way the arrow steps the row.
 */
function dataId(direction: HilosContactsMoveDirection): string {
  return `contacts-admin-${props.kind}-move-${direction}-${props.id}`
}

/**
 * The accessible name of one arrow of this row.
 *
 * @param direction The way the arrow steps the row.
 */
function label(direction: HilosContactsMoveDirection): string {
  return props.kind === 'block'
    ? HILOS_CONTACTS_MOVE_COPY.blockFor(props.name, direction)
    : HILOS_CONTACTS_MOVE_COPY.contactFor(props.name, direction)
}

/**
 * Send one step of the row and wait for it to change place.
 *
 * @param direction The way the pressed arrow steps the row.
 */
async function press(direction: HilosContactsMoveDirection): Promise<void> {
  if (busy.value) {
    return
  }
  pending = direction
  const success = await dispatchHilosContactsMove(
    props.context,
    props.kind,
    props.id,
    direction,
    run,
  )
  if (!success && pending === direction) {
    pending = null
  }
}

/**
 * Find one arrow of this row by its hook.
 *
 * @param direction The way the arrow steps the row.
 */
function arrow(direction: HilosContactsMoveDirection): HTMLElement | null {
  return document.querySelector<HTMLElement>(`[data-id="${dataId(direction)}"]`)
}

// After the redraw that moved the row: a moved node loses its focus, and the
// page's root keeps whatever falls back to it in a tick of its own, which comes
// after this one. The focus is taken back only from the row's arrows or from
// where it fell — the body, the page's root — never from a control the reader
// went to meanwhile.
watch(
  () => props.index,
  () => {
    const pressed = pending
    if (pressed === null) {
      return
    }
    pending = null
    const target = hilosContactsMoveFocusTarget(
      pressed,
      props.isFirst,
      props.isLast,
    )
    const up = arrow('up')
    const down = arrow('down')
    const active = document.activeElement
    const fellBack =
      active === null ||
      (up !== null && active.contains(up)) ||
      (down !== null && active.contains(down))
    if (target === null || !fellBack) {
      return
    }
    arrow(target)?.focus()
  },
  { flush: 'post' },
)
</script>

<template>
  <LoadingButton
    class="btn-sm btn-outline-secondary"
    :loading="busy"
    :disabled="isFirst"
    :title="label('up')"
    :aria-label="label('up')"
    :data-id="dataId('up')"
    @click="press('up')"
  >
    <i class="bi bi-arrow-up" aria-hidden="true"></i>
  </LoadingButton>
  <LoadingButton
    class="btn-sm btn-outline-secondary"
    :loading="busy"
    :disabled="isLast"
    :title="label('down')"
    :aria-label="label('down')"
    :data-id="dataId('down')"
    @click="press('down')"
  >
    <i class="bi bi-arrow-down" aria-hidden="true"></i>
  </LoadingButton>
</template>
