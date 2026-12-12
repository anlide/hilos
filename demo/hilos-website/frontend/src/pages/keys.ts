// The application's own page keys: the identifier each app page subscribes
// under, mirroring the demo-specific values in backend `PageConstants`. The
// framework's `hilos_*` keys are not restated here — they come from
// `@hilos/core` (`HilosPages`/`HILOS_PAGE_ROUTES`), which the router in
// routes.ts merges in. Values must stay byte-for-byte equal to the backend page
// keys — they are the subscription wire identity.

export const PAGE_MAIN = 'main'
export const PAGE_HISTORY = 'history'
export const PAGE_FACTORY = 'factory'
export const PAGE_FACTORY_PIPELINE = 'factory_pipeline'
export const PAGE_FACTORY_CHECKS = 'factory_checks'
export const PAGE_FACTORY_DARK = 'factory_dark'
export const PAGE_DEMOS = 'demos'
export const PAGE_VIDEO = 'video'
