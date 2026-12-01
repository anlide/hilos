import { HilosPages } from '@hilos/core/base'
import type { InjectionKey, Ref } from 'vue'

/** The current card's permitted words and the owner of the merge announcement. */
export interface HilosUserCardLiveStatus {
  userId: number
  standing: string | null
  merge: string | null
  mergeOpened: boolean
}

/** A tab's contribution to its outlet's card regions. */
export interface HilosUserCardLiveSource {
  page: string
  status: Readonly<Ref<HilosUserCardLiveStatus | null>>
}

/** The mounted shell lends its words to the outlet that outlives its tab. */
export const hilosUserCardLiveKey: InjectionKey<
  Ref<HilosUserCardLiveSource | null>
> = Symbol('hilosUserCardLive')

/** Whether the page is a tab of the user card. */
export function isHilosUserCardPage(page: string | null | undefined): boolean {
  return (
    page === HilosPages.USER ||
    page === HilosPages.USER_ROLES ||
    page === HilosPages.USER_ACCESS ||
    page === HilosPages.USER_SESSIONS
  )
}
