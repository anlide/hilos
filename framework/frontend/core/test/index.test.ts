// Pins the public surface of the owning entries this file imports. Behavior is
// covered by the module tests.
import { expect, it } from 'vitest'
import {
  HilosConnection,
  parseSignal,
  assertNever,
  computeBackoffDelay,
  isReconnectDragging,
  RECONNECT_DRAGGING_COPY,
  browserRefusesCookies,
  COOKIES_REFUSED_COPY,
  createPageRouter,
  createAppPageRouter,
  createHilosRouter,
  browserNavigationEnvironment,
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
  createHilosConnection,
  bindSessionScope,
  sessionUserName,
  sessionAdminViewMode,
  bindAdminAccess,
  hilosAdminAccess,
  type HilosAdminAccess,
  IMPERSONATION_ERROR_CODE,
  hiddenAsWord,
  HILOS_VIEW_MODE_COPY,
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  VIEW_MODE_ERROR_CODE,
  HIDDEN_VALUE,
  isHiddenValue,
  readHideableString,
  readHideableStringOrNull,
  type Hideable,
  SESSION_SIGNAL_SCHEMAS,
  applyServerTime,
  offsetMs,
  toLocal,
  bootHilos,
  createAuthGate,
  createAuthFlow,
  PASSWORD_FLOW_METHOD,
  HilosPages,
  HILOS_ROUTE_DECLARATIONS,
  HILOS_PAGE_ROUTES,
  HILOS_PUBLIC_CONTACTS_LIST,
  HILOS_PUBLIC_CONTACTS_INTRO_LINE_KEY,
  createHilosPublicContacts,
  groupPublicContacts,
  SIGNAL_TYPE_PAGE_RESPONSE,
  createDeferredFlagState,
  DEFAULT_SKELETON_DELAY_MS,
  HILOS_SKELETON_LINES,
  bindAccountBlocked,
  hilosAccountBlocked,
  dismissAccountBlocked,
  sessionAccountBlocked,
  ACCOUNT_BLOCKED_ACTION_DISMISS,
  ACCOUNT_BLOCKED_COPY,
  OAUTH_REASON_ACCOUNT_BLOCKED,
  bindAccountStanding,
  hilosAccountStanding,
  hilosDeletionStrip,
  hilosSessionAvatarMark,
  hilosStandingTone,
  keepMyAccount,
  sessionAccountStanding,
  readHilosAccountStanding,
  ACCOUNT_FROZEN_ERROR_CODE,
  ACCOUNT_STANDING_STRIP_COPY,
  HILOS_FROZEN_OPEN_PAGES,
  SIGNAL_ACCOUNT_STANDING_STATE,
  bindUploads,
  cancelUpload,
  uploadFile,
  createHilosUploadField,
  HILOS_UPLOAD_FIELD_COPY,
  HILOS_UPLOAD_FIELD_CHIP_CLASS,
  HILOS_UPLOAD_FIELD_CHIP_CALM_CLASS,
  HILOS_UPLOAD_FIELD_CHIP_FAILED_CLASS,
  HILOS_UPLOAD_FIELD_CHIP_CANCELING_CLASS,
  HILOS_UPLOAD_FIELD_OVERLAY_CLASS,
  type HilosUploadField,
  type HilosUploadFieldFile,
  UPLOAD_ACTION_INIT,
  resolveTimeZone,
  readBrowserTimeZone,
  bindTimeZoneState,
  hilosTimeZone,
  hilosOwnTimeZone,
  hilosBrowserTimeZone,
  type DeferredDelay,
  type DeferredFlagState,
  formatMoment,
  type MomentFormatOptions,
} from '../src/base/index.js'
import {
  createHilosUserStanding,
  HILOS_USER_ERASURE_SECTION,
  HILOS_USERS_ERASURE_PROGRESS_KEY,
  readHilosAccountErasure,
  readHilosUsersErasureBar,
  hilosUsersErasureCaption,
  HILOS_USERS_ERASURE_COPY,
  HILOS_USERS_ERASURE_LIMIT,
  hilosStandingBadge,
  hilosUserFrozenRow,
  hilosUserOffersActions,
  HILOS_USER_ERASURE_COPY,
  hilosUserErasingNotice,
  hilosUserErasureSection,
  hilosUsersPath,
} from '../src/admin/users/index.js'
import {
  hilosLegalLapsedHref,
  hilosLegalLapsedLabel,
  HILOS_LEGAL_LAPSED_COPY,
} from '../src/admin/legal/index.js'
import { logLineClock } from '../src/admin/logs/index.js'

it('exports the @hilos/core public surface', () => {
  expect(logLineClock('2026-09-06T10:00:02.250Z')).toBe('10:00:02.250')
  expect(HilosConnection).toBeTypeOf('function')
  expect(parseSignal).toBeTypeOf('function')
  expect(assertNever).toBeTypeOf('function')
  expect(computeBackoffDelay).toBeTypeOf('function')
  expect(isReconnectDragging).toBeTypeOf('function')
  expect(RECONNECT_DRAGGING_COPY.dragging).toBeTypeOf('string')
  expect(browserRefusesCookies).toBeTypeOf('function')
  expect(COOKIES_REFUSED_COPY.title).toBeTypeOf('string')
  expect(createPageRouter).toBeTypeOf('function')
  expect(createAppPageRouter).toBeTypeOf('function')
  expect(createHilosRouter).toBeTypeOf('function')
  expect(browserNavigationEnvironment).toBeTypeOf('function')
  expect(bindPageScope).toBeTypeOf('function')
  expect(PAGE_SIGNAL_SCHEMAS[SIGNAL_TYPE_PAGE_RESPONSE]).toBeDefined()
  expect(createHilosConnection).toBeTypeOf('function')
  expect(bindSessionScope).toBeTypeOf('function')
  expect(sessionUserName).toBeTypeOf('function')
  expect(sessionAdminViewMode).toBeTypeOf('function')
  expect(bindAdminAccess).toBeTypeOf('function')
  const access: HilosAdminAccess = hilosAdminAccess.get()
  expect(access).toBe('none')
  expect(IMPERSONATION_ERROR_CODE).toEqual({
    viewOnly: 'impersonation_view_only',
    accountAccess: 'impersonated',
  })
  expect(HILOS_VIEW_MODE_COPY).toEqual({
    mark: 'View mode',
    explanation: 'You can look around, but not change anything.',
    hidden: 'Hidden',
  })
  expect(HILOS_VIEW_MODE_STRIP_TEXT_ID).toBeTypeOf('string')
  expect(VIEW_MODE_ERROR_CODE).toBeTypeOf('string')
  expect(hiddenAsWord).toBeTypeOf('function')
  const hidden: Hideable<string> = HIDDEN_VALUE
  expect(isHiddenValue(hidden)).toBe(true)
  expect(readHideableString).toBeTypeOf('function')
  expect(readHideableStringOrNull).toBeTypeOf('function')
  expect(SESSION_SIGNAL_SCHEMAS['handshake_response']).toBeDefined()
  expect(applyServerTime).toBeTypeOf('function')
  expect(offsetMs).toBeTypeOf('function')
  expect(toLocal).toBeTypeOf('function')
  expect(bootHilos).toBeTypeOf('function')
  expect(createAuthGate).toBeTypeOf('function')
  expect(createAuthFlow).toBeTypeOf('function')
  expect(PASSWORD_FLOW_METHOD.kind).toBe('identifier')
  expect(HILOS_ROUTE_DECLARATIONS).toBeTypeOf('object')
  expect(HILOS_PAGE_ROUTES).toBeTypeOf('object')
  expect(SIGNAL_TYPE_PAGE_RESPONSE).toBe('page_response')
  expect(createDeferredFlagState).toBeTypeOf('function')
  expect(DEFAULT_SKELETON_DELAY_MS).toBeTypeOf('number')
  expect(HILOS_SKELETON_LINES).toEqual([9, 6, 10])
  expect(bindAccountBlocked).toBeTypeOf('function')
  expect(hilosAccountBlocked.get()).toBeNull()
  expect(dismissAccountBlocked).toBeTypeOf('function')
  expect(sessionAccountBlocked).toBeTypeOf('function')
  expect(ACCOUNT_BLOCKED_ACTION_DISMISS).toBe('hilos_dismiss_account_blocked')
  expect(ACCOUNT_BLOCKED_COPY.title).toBe('Access closed')
  expect(OAUTH_REASON_ACCOUNT_BLOCKED).toBe('account_blocked')
  expect(bindAccountStanding).toBeTypeOf('function')
  expect(hilosAccountStanding.get()).toBeNull()
  expect(hilosDeletionStrip.get()).toBeNull()
  expect(hilosSessionAvatarMark.get()).toBeNull()
  expect(hilosStandingTone('frozen')).toBe('info')
  expect(keepMyAccount).toBeTypeOf('function')
  expect(sessionAccountStanding).toBeTypeOf('function')
  expect(readHilosAccountStanding(null)).toBeNull()
  expect(ACCOUNT_FROZEN_ERROR_CODE).toBe('account_frozen')
  expect(ACCOUNT_STANDING_STRIP_COPY.keep).toBe('Keep my account')
  expect(HILOS_FROZEN_OPEN_PAGES).toHaveLength(8)
  expect(HILOS_FROZEN_OPEN_PAGES).toContain(HilosPages.PUBLIC_CONTACTS)
  expect(HILOS_PUBLIC_CONTACTS_LIST).toBe('hilosPublicContacts')
  expect(HILOS_PUBLIC_CONTACTS_INTRO_LINE_KEY).toBe('introLine')
  expect(createHilosPublicContacts).toBeTypeOf('function')
  expect(groupPublicContacts).toBeTypeOf('function')
  expect(createHilosUserStanding).toBeTypeOf('function')
  expect(HILOS_USER_ERASURE_SECTION).toBe('accountErasure')
  expect(readHilosAccountErasure).toBeTypeOf('function')
  expect(HILOS_USERS_ERASURE_PROGRESS_KEY).toBe('hilos-account-erasure')
  expect(readHilosUsersErasureBar).toBeTypeOf('function')
  expect(hilosUsersErasureCaption).toBeTypeOf('function')
  expect(HILOS_USERS_ERASURE_COPY.more).toBe('+{count} more')
  expect(HILOS_USERS_ERASURE_LIMIT).toBe(3)
  expect(hilosStandingBadge('none')).toBeNull()
  expect(hilosUserFrozenRow(null)).toBeNull()
  expect(hilosUserOffersActions(null)).toBe(true)
  expect(HILOS_USER_ERASURE_COPY.title).toBe('Account erasure')
  expect(hilosUserErasingNotice(null)).toBeNull()
  expect(hilosUserErasureSection(null, undefined)).toBeNull()
  expect(hilosUsersPath('privacy')).toBe('/hilos/users/privacy')
  expect(hilosLegalLapsedHref('terms')).toBe('/hilos/users/terms')
  expect(hilosLegalLapsedLabel(undefined)).toBe(HILOS_LEGAL_LAPSED_COPY.freeze)
  expect(SIGNAL_ACCOUNT_STANDING_STATE).toBe('hilos_account_standing_state')
  expect(bindUploads).toBeTypeOf('function')
  expect(uploadFile).toBeTypeOf('function')
  expect(cancelUpload).toBeTypeOf('function')
  expect(HILOS_UPLOAD_FIELD_COPY.overlay).toBe('Drop files to upload')
  expect(HILOS_UPLOAD_FIELD_CHIP_CLASS).toContain('badge')
  expect(HILOS_UPLOAD_FIELD_CHIP_CALM_CLASS).toContain('bg-secondary-subtle')
  expect(HILOS_UPLOAD_FIELD_CHIP_FAILED_CLASS).toContain('bg-danger-subtle')
  expect(HILOS_UPLOAD_FIELD_CHIP_CANCELING_CLASS).toBe('opacity-50')
  expect(HILOS_UPLOAD_FIELD_OVERLAY_CLASS).toContain('bg-primary-subtle')
  const field: HilosUploadField = createHilosUploadField({ target: 'probe' })
  const chips: readonly HilosUploadFieldFile[] = field.files.get()
  expect(chips).toEqual([])
  field.dispose()
  expect(UPLOAD_ACTION_INIT).toBe('hilos_upload_init')
  const delay: DeferredDelay = DEFAULT_SKELETON_DELAY_MS
  const flag: DeferredFlagState = createDeferredFlagState(delay)
  expect(flag.shown.get()).toBe(false)
  flag.dispose()
  expect(resolveTimeZone(null, null, 'Europe/Warsaw')).toBe('Europe/Warsaw')
  expect(readBrowserTimeZone).toBeTypeOf('function')
  expect(bindTimeZoneState).toBeTypeOf('function')
  expect(hilosTimeZone.get()).toBe('UTC')
  expect(hilosOwnTimeZone.get()).toBeNull()
  expect(hilosBrowserTimeZone.get()).toBeNull()
  const momentOptions: MomentFormatOptions = { kind: 'date' }
  expect(formatMoment('2026-01-01T00:00:00Z', momentOptions)).toBe('01.01.2026')
  expect(formatMoment(NaN)).toBeNull()
})
