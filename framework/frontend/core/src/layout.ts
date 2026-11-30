import { formatMoment } from './format/moment.js'

/** Shared shell words, kept together so the view packages use the same copy. */
export const HILOS_LAYOUT_COPY = {
  navigation: 'Navigation',
  siteMap: 'Site map',
  build: 'build',
  pageAbout: 'About this page',
  pageCreated: 'Created',
  pageModified: 'Modified',
  copyrightHolder: 'Copyright holder',
  pageRights:
    'The project holds the rights to the design, code and materials. Messages and files of users belong to their authors.',
} as const

/** The displayed build badge and its full build identifier. */
export interface HilosBuildBadge {
  readonly text: string
  readonly title: string
}

/**
 * Format the build moment at minute precision for the reader. Development
 * labels are displayed verbatim, and the title always carries the raw value.
 *
 * @param build The server's build value, if supplied.
 */
export function hilosBuildBadge(
  build: string | undefined,
): HilosBuildBadge | null {
  if (build === undefined) return null
  return {
    text: formatMoment(build, { kind: 'dateTime', seconds: false }) ?? build,
    title: `${HILOS_LAYOUT_COPY.build} ${build}`,
  }
}
