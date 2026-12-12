// The document titles: the title shown in the browser tab and announced on
// no-refresh navigation for the demo's own pages. The framework admin and footer
// pages are titled from their own catalogs (@hilos/core), so only the demo's own
// pages are listed here; bootHilos merges them with `appName` into the
// navigator's currentTitle for the tab and the page-change announcement
// (WCAG 2.4.2).
import {
  PAGE_DEMOS,
  PAGE_FACTORY,
  PAGE_FACTORY_CHECKS,
  PAGE_FACTORY_DARK,
  PAGE_FACTORY_PIPELINE,
  PAGE_HISTORY,
  PAGE_MAIN,
  PAGE_VIDEO,
} from './keys.js'

/** The application name composed into every document title. */
export const appName = 'Hilos'

/** Page key → browser-tab title, for the demo's own pages. */
export const pageTitles: Record<string, string> = {
  [PAGE_MAIN]: 'Real-time PHP framework',
  [PAGE_HISTORY]: 'History',
  [PAGE_FACTORY]: 'The factory',
  [PAGE_FACTORY_PIPELINE]: 'How a task travels',
  [PAGE_FACTORY_CHECKS]: 'Checks and acceptance',
  [PAGE_FACTORY_DARK]: 'Dark factory',
  [PAGE_DEMOS]: 'Demos',
  [PAGE_VIDEO]: 'Video',
}
