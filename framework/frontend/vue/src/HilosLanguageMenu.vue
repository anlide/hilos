<!-- HilosLanguageMenu — the shell's language icon and menu (HIL-2301). It reads
hilosLanguageMenu and draws nothing when that signal is null (tab language not
yet resolved). The icon is bi-translate, named "Language: English" and so on;
the menu is the current language, then browser suggestions, a separator, and
"All languages…". The current language is checked with aria-checked and active;
suggestions are menuitemradio; "All languages…" is menuitem. Selecting any row
closes the menu and does not pick; picking connects in HIL-2304. "All
languages…" then opens the shell's language window (HIL-114), which gives focus
back to the icon when it closes. Open/close, outside-click, Escape and arrow-roving mirror
HilosThemeMenu. Bootstrap classes only, no CSS of its own. -->
<script setup lang="ts">
import {
  hilosImpersonation,
  hilosLanguageMenu,
  hilosSignedIn,
  LANGUAGE_MENU_COPY,
  openLanguageWindow,
} from '@hilos/core/base'
import {
  computed,
  nextTick,
  onBeforeUnmount,
  onMounted,
  ref,
  useId,
  watch,
} from 'vue'

import { useSignal } from './useSignal.js'

const menuModel = useSignal(hilosLanguageMenu)
const signedIn = useSignal(hilosSignedIn)
const impersonation = useSignal(hilosImpersonation)

const open = ref(false)
const menuId = useId()
const root = ref<HTMLElement>()
const menuRef = ref<HTMLElement>()
const toggleButton = ref<HTMLButtonElement>()

const rows = computed(() => {
  const currentMenu = menuModel.value
  if (currentMenu === null) {
    return []
  }

  return [currentMenu.current, ...currentMenu.suggestions]
})

function itemButtons(): HTMLButtonElement[] {
  return menuRef.value
    ? Array.from(
        menuRef.value.querySelectorAll<HTMLButtonElement>(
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
  if (hilosLanguageMenu.get() === null) {
    return
  }
  open.value = true
  if (focus !== 'none') {
    void nextTick(() => focusItem(focus))
  }
}

function close(returnFocus = false): void {
  if (!open.value) {
    return
  }
  open.value = false
  if (returnFocus) {
    toggleButton.value?.focus()
  }
}

/** "All languages…": the menu hands focus back to the icon, then the window opens. */
function openAllLanguages(): void {
  close(true)
  openLanguageWindow()
}

function toggle(): void {
  if (open.value) {
    close()
  } else {
    openMenu()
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
  }
}

function onDocumentClick(event: MouseEvent): void {
  if (root.value && !root.value.contains(event.target as Node)) {
    close()
  }
}

// The control leaves the header when tab language is null; an open menu leaves
// with it and must not still be open if the icon comes back.
watch(menuModel, async (next) => {
  if (next === null) {
    open.value = false
    return
  }
  if (!open.value) {
    return
  }
  const wasInMenu =
    menuRef.value !== undefined &&
    menuRef.value.contains(document.activeElement)
  await nextTick()
  if (
    open.value &&
    wasInMenu &&
    menuRef.value !== undefined &&
    !menuRef.value.contains(document.activeElement)
  ) {
    focusItem('first')
  }
})

// Sign-in, sign-out, start or stop impersonation closes an open menu.
watch([signedIn, impersonation], () => close(true))

onMounted(() => document.addEventListener('click', onDocumentClick))
onBeforeUnmount(() => document.removeEventListener('click', onDocumentClick))
</script>

<template>
  <div v-if="menuModel !== null" ref="root" class="dropdown">
    <button
      ref="toggleButton"
      type="button"
      class="btn btn-link nav-link d-inline-flex align-items-center p-0 fs-5"
      data-id="nav-language"
      aria-haspopup="menu"
      :aria-expanded="open"
      :aria-controls="menuId"
      :aria-label="menuModel.label"
      :title="menuModel.label"
      @click="toggle"
      @keydown.down.prevent="openMenu('first')"
      @keydown.up.prevent="openMenu('last')"
      @keydown.esc.prevent="close(true)"
    >
      <i class="bi bi-translate" aria-hidden="true"></i>
    </button>
    <div
      v-show="open"
      :id="menuId"
      ref="menuRef"
      class="dropdown-menu dropdown-menu-end show"
      role="menu"
      :aria-label="LANGUAGE_MENU_COPY.menu"
      data-id="nav-language-menu"
      @keydown="onMenuKeydown"
      @keydown.esc.prevent="close(true)"
    >
      <button
        v-for="row in rows"
        :key="row.languageCode"
        type="button"
        class="dropdown-item d-flex align-items-center gap-2"
        role="menuitemradio"
        :aria-checked="row.languageCode === menuModel.current.languageCode"
        :aria-label="
          row.countryName ? `${row.name}, ${row.countryName}` : undefined
        "
        :class="{ active: row.languageCode === menuModel.current.languageCode }"
        :data-id="`nav-language-option-${row.languageCode}`"
        @click="close(true)"
      >
        <span aria-hidden="true" :class="{ invisible: !row.flag }">{{
          row.flag || '🏳'
        }}</span>
        <span class="flex-grow-1" :lang="row.languageCode">{{ row.name }}</span
        ><span v-if="row.countryName" class="visually-hidden"
          >, {{ row.countryName }}</span
        >
        <i
          v-if="row.languageCode === menuModel.current.languageCode"
          class="bi bi-check2"
          aria-hidden="true"
        ></i>
      </button>
      <hr class="dropdown-divider" role="separator" />
      <button
        type="button"
        class="dropdown-item"
        role="menuitem"
        data-id="nav-language-all"
        @click="openAllLanguages"
      >
        {{ LANGUAGE_MENU_COPY.allLanguages }}
      </button>
    </div>
  </div>
</template>
