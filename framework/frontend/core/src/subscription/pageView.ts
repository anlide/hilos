// The page view a page_subscribe stands for, told to the server's analytics
// beside the page and its params (wire-protocol.md). One opening of a page has
// one key: a change of its params and a technical repeat go out under that key,
// so the server tells a new view from the same view asked for again. Everything
// here lives in the tab's memory and never decides whether a page is asked for.

import { pageAnalyticsEnabled } from '../connection/HilosConnection.js'
import {
  FIELD_PAGE_OPENING_KEY,
  FIELD_PAGE_VIEW_KIND,
} from '../protocol/constants.js'
import { type Scope } from '../state/ScopeManager.js'

/** Why a page is asked for (PHP `AnalyticsPageViewKind`). */
export type PageViewKind = 'open' | 'change' | 'repeat'

/** One page view: the opening it belongs to and the params it shows. */
export interface PageView {
  readonly openingKey: string
  readonly kind: PageViewKind
  /** The params as the frame carries them, detached from the caller's objects. */
  readonly params: unknown
}

/** The opening of the page on screen, with the last view the server was sent. */
export interface PageViewHolder {
  sentView?: PageView
}

/** The member of a connection that says whether views are collected on its socket. */
interface PageAnalyticsConnection {
  [pageAnalyticsEnabled]?(): boolean
}

/** Random bytes in an opening key. */
const PAGE_OPENING_KEY_BYTES = 16

/** Weak on purpose: a scope the page has left keeps nothing here. */
const holders = new WeakMap<Scope, PageViewHolder>()

/**
 * Decide which view the next page_subscribe of a page stands for. The caller
 * keeps the result as the holder's sent view only once the frame has gone out,
 * so a frame that never left spends no opening.
 *
 * @param connection The connection the frame is about to be sent on.
 * @param sentView The last view this opening sent, if it has sent one.
 * @param visited Whether a visit asks for the page, not a technical repeat.
 * @param params The prepared params of the frame.
 * @returns The view, or null when the socket collects none or no key can be minted.
 */
export function nextPageView(
  connection: PageAnalyticsConnection,
  sentView: PageView | undefined,
  visited: boolean,
  params: Readonly<Record<string, unknown>>,
): PageView | null {
  if (connection[pageAnalyticsEnabled]?.() !== true) return null

  const wireParams: unknown = JSON.parse(JSON.stringify(params))
  if (sentView) {
    const { openingKey } = sentView
    if (!sameParams(sentView.params, wireParams))
      return { openingKey, kind: 'change', params: wireParams }
    if (!visited) return { openingKey, kind: 'repeat', params: wireParams }
  }
  const openingKey = mintPageOpeningKey()

  return openingKey === null
    ? null
    : { openingKey, kind: 'open', params: wireParams }
}

/**
 * The page_subscribe fields that name a view; no fields without one.
 *
 * @param view The view the frame stands for.
 */
export function pageViewFields(
  view: Pick<PageView, 'openingKey' | 'kind'> | null,
): Record<string, string> {
  return view
    ? {
        [FIELD_PAGE_OPENING_KEY]: view.openingKey,
        [FIELD_PAGE_VIEW_KIND]: view.kind,
      }
    : {}
}

/**
 * Let a request made past the page subscription find the opening on screen.
 *
 * @param scope The page scope the opening has just been given.
 * @param holder The opening that owns the scope.
 */
export function bindPageView(scope: Scope, holder: PageViewHolder): void {
  holders.set(scope, holder)
}

/**
 * The page_subscribe fields of a request that asks again for the page on
 * screen without a visit: the opening already sent, as a repeat.
 *
 * @param connection The connection the frame is about to be sent on.
 * @param scope The page scope on screen.
 * @returns The fields, none when the socket collects no views or the opening has sent none.
 */
export function repeatedPageViewFields(
  connection: PageAnalyticsConnection,
  scope: Scope | undefined,
): Record<string, string> {
  const view = scope && holders.get(scope)?.sentView

  return pageViewFields(
    view && connection[pageAnalyticsEnabled]?.() === true
      ? { openingKey: view.openingKey, kind: 'repeat' }
      : null,
  )
}

/** Mint the key of an opening as lowercase hex; null when the platform gives no random bytes. */
function mintPageOpeningKey(): string | null {
  try {
    const bytes = crypto.getRandomValues(new Uint8Array(PAGE_OPENING_KEY_BYTES))

    return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join(
      '',
    )
  } catch {
    return null
  }
}

/** Compare JSON param values, preserving array order while ignoring map key order. */
export function sameParams(left: unknown, right: unknown): boolean {
  if (left === right) return true
  if (
    left === null ||
    right === null ||
    typeof left !== 'object' ||
    typeof right !== 'object' ||
    Array.isArray(left) !== Array.isArray(right)
  ) {
    return false
  }
  const leftMap = left as Record<string, unknown>
  const rightMap = right as Record<string, unknown>
  const keys = Object.keys(leftMap)
  return (
    keys.length === Object.keys(rightMap).length &&
    keys.every(
      (key) =>
        Object.hasOwn(rightMap, key) && sameParams(leftMap[key], rightMap[key]),
    )
  )
}
