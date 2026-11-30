// One footer scenario text, registered by the three native Layout test entries.
import {
  createPageViewState,
  createSignal,
  HILOS_CONNECTION_STATUS_TEXT_ID,
  HilosPages,
  PROTECTED_MODE_INACTIVE,
  type HilosPageCopyright,
} from '@hilos/core/base'
import { getByRole, queryByRole } from '@testing-library/dom'
import type * as Vitest from 'vitest'
import {
  bindPageCopyright,
  unbindPageCopyright,
} from '../core/src/routing/pageCopyright.js'
import { bindReader } from '../core/test/format/readerFixture.js'
import {
  FROZEN,
  layoutChromeFeed,
  layoutChromeRouter,
  type LayoutChromeView,
  type MountLayoutChrome,
} from './layoutChromeFixtures.js'
import {
  footerBuildIsVisible,
  installFooterStylesheet,
} from './layoutFooterFixtures.js'

type LayoutFooterRunner = Pick<
  typeof Vitest,
  'describe' | 'it' | 'expect' | 'vi'
>

/** Register build snapshots, source replacement, native disposal and footer data. */
export function registerLayoutFooterCases(
  sdk: string,
  runner: LayoutFooterRunner,
  mount: MountLayoutChrome,
): void {
  const { describe, it, expect, vi } = runner

  function get(root: ParentNode, id: string): HTMLElement {
    const element = root.querySelector<HTMLElement>(`[data-id="${id}"]`)
    expect(element, id).not.toBeNull()
    return element!
  }

  function expectBuild(root: ParentNode, text: string, title = text): void {
    const badge = get(root, 'footer-build')
    expect(badge.textContent?.trim()).toBe(text)
    expect(badge.title).toBe(title)
  }

  describe(`HilosLayout footer on ${sdk}`, () => {
    it('F01–F03 reads build snapshots through drop and source replacement, then releases native resources', async () => {
      const source = layoutChromeFeed(undefined, 'A')
      let view: LayoutChromeView | undefined
      try {
        view = await mount({ connection: source.connection, nav: true })
        const root = get(view.root, 'app-root')
        expectBuild(root, 'build A')
        await view.flush(() => source.handshake('B'))
        expectBuild(root, 'build B')
        await view.flush(() => source.state('disconnected'))
        expectBuild(root, 'build B')

        const replacement = layoutChromeFeed(undefined, 'C')
        await view.update({ connection: replacement.connection })
        expect(get(view.root, 'app-root')).toBe(root)
        expectBuild(root, 'build C')
        expect(source.listenerCount('handshake')).toBe(0)
        await view.flush(() => source.handshake('old'))
        expectBuild(root, 'build C')
        await view.flush(() => replacement.handshake('D'))
        expectBuild(root, 'build D')

        const remove = vi.spyOn(window, 'removeEventListener')
        const disconnect = vi.spyOn(MutationObserver.prototype, 'disconnect')
        try {
          const mounted = view
          view = undefined
          await mounted.unmount()
          expect(replacement.listenerCount('handshake')).toBe(0)
          // Any-call evidence, without claiming ownership of every native handler.
          expect(remove.mock.calls.some(([name]) => name === 'resize')).toBe(
            true,
          )
          expect(disconnect).toHaveBeenCalled()
        } finally {
          remove.mockRestore()
          disconnect.mockRestore()
        }
      } finally {
        await view?.unmount()
      }
    })

    it('F04 keeps the build hidden until welcome and shows the footer controls', async () => {
      const removeStylesheet = installFooterStylesheet()
      const source = layoutChromeFeed()
      const reader = bindReader()
      let view: LayoutChromeView | undefined
      try {
        reader.choose('UTC')
        view = await mount({ connection: source.connection })
        const appFooter = get(view.root, 'app-footer')
        const line = get(appFooter, 'footer-build')
        expect(line.textContent?.trim()).toBe('build')
        expect(footerBuildIsVisible(line)).toBe(false)
        expect(
          Array.from(appFooter.querySelectorAll('a')).map((link) =>
            link.getAttribute('href'),
          ),
        ).toEqual(['/privacy'])
        expect(get(appFooter, 'footer-link-hilos_privacy').textContent).toBe(
          'Privacy',
        )
        const trigger = get(appFooter, 'footer-site-map')
        expect(trigger.matches('button[type="button"]')).toBe(true)
        expect(trigger.getAttribute('aria-haspopup')).toBe('dialog')
        expect(trigger.textContent?.trim()).toBe('Site map')
        expect(line.hasAttribute('title')).toBe(false)

        await view.flush(() => source.handshake('A'))
        expect(get(appFooter, 'footer-build')).toBe(line)
        expectBuild(appFooter, 'build A')
        expect(footerBuildIsVisible(line)).toBe(true)

        const build = '2026-11-27T23:45:39.123Z'
        const title = `build ${build}`
        await view.flush(() => source.handshake(build))
        expectBuild(appFooter, 'build 27.11.2026 23:45', title)
        await view.flush(() => reader.region({ date: 'MM/DD/YYYY' }))
        expectBuild(appFooter, 'build 11/27/2026 23:45', title)
        await view.flush(() => reader.choose('Europe/Warsaw'))
        expectBuild(appFooter, 'build 11/28/2026 00:45', title)
      } finally {
        try {
          await view?.unmount()
        } finally {
          try {
            reader.region(null)
            reader.choose(null)
            reader.release()
          } finally {
            removeStylesheet()
          }
        }
      }
    })

    it('F05 shows mounted pages in the Site map and closes on dismissal, navigation, connection loss and maintenance', async () => {
      const source = layoutChromeFeed()
      const { router, route } = layoutChromeRouter()
      const pageView = createPageViewState<string>(router)
      let view: LayoutChromeView | undefined
      try {
        pageView.setPages({
          [HilosPages.TERMS]: 'Terms',
          [HilosPages.TERMS_HISTORY]: 'Terms history',
          [HilosPages.PRIVACY]: 'Privacy',
        })
        const mounted = await mount({ connection: source.connection, router })
        view = mounted
        const privacy = get(view.root, `footer-link-${HilosPages.PRIVACY}`)
        const trigger = get(view.root, 'footer-site-map')
        const doc = view.root.ownerDocument
        const selector = '[data-id="site-map-window"]'
        const open = async (): Promise<HTMLElement> => {
          expect(doc.querySelector(selector)).toBeNull()
          await mounted.flush(() => trigger.click())
          const dialog = get(doc, 'site-map-window').closest<HTMLElement>(
            '[role="dialog"]',
          )
          if (dialog === null) throw new Error('Missing Site map dialog')
          expect(dialog.getAttribute('aria-label')).toBe('Site map')
          expect(doc.activeElement).toBe(dialog)
          return dialog
        }

        privacy.focus()
        expect(doc.activeElement).toBe(privacy)
        const dialog = await open()
        const body = get(dialog, 'site-map-window')
        expect(
          Array.from(body.querySelectorAll('section h2'), (h) => h.textContent),
        ).toEqual(['Legal'])
        expect(
          Array.from(body.querySelectorAll('a'), (link) => [
            link.getAttribute('data-id'),
            link.getAttribute('href'),
          ]),
        ).toEqual([
          ['site-map-link-hilos_terms', '/terms'],
          ['site-map-link-hilos_terms_history', '/terms/history'],
          ['site-map-link-hilos_privacy', '/privacy'],
        ])
        const history = get(body, 'site-map-link-hilos_terms_history')
        expect(history.textContent?.trim()).toBe('Revision history')
        expect(history.getAttribute('aria-label')).toBe(
          'Terms · Revision history',
        )
        expect(history.closest('li')).toBe(
          get(body, 'site-map-link-hilos_terms').closest('li'),
        )
        expect(
          body.querySelector('[data-id="site-map-link-status"]'),
        ).toBeNull()

        await view.flush(() => get(dialog, 'modal-close').click())
        expect(doc.querySelector(selector)).toBeNull()
        expect(doc.activeElement).toBe(trigger)

        const escapeDialog = await open()
        await view.flush(() =>
          escapeDialog.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
          ),
        )
        expect(doc.querySelector(selector)).toBeNull()
        expect(doc.activeElement).toBe(trigger)

        const backdropDialog = await open()
        await view.flush(() => backdropDialog.click())
        expect(doc.querySelector(selector)).toBeNull()
        expect(doc.activeElement).toBe(trigger)

        await open()
        await view.flush(() =>
          route.set({ page: HilosPages.PRIVACY, params: {}, admin: false }),
        )
        expect(doc.querySelector(selector)).toBeNull()

        await open()
        await view.flush(() => source.state('reconnecting'))
        expect(doc.querySelector(selector)).toBeNull()
        expect(doc.activeElement).toBe(privacy)
        expect(trigger.matches(':disabled')).toBe(true)
        await view.flush(() => trigger.click())
        expect(doc.querySelector(selector)).toBeNull()

        await view.flush(() => source.state('disconnected'))
        expect(trigger.matches(':disabled')).toBe(true)
        await view.flush(() => source.state('connected'))
        expect(doc.querySelector(selector)).toBeNull()
        expect(trigger.matches(':disabled')).toBe(false)

        await open()
        await view.flush(() => source.protectedMode(FROZEN))
        expect(doc.querySelector(selector)).toBeNull()
        expect(view.root.querySelector('[data-id="app-footer"]')).toBeNull()
        await view.flush(() => source.protectedMode(PROTECTED_MODE_INACTIVE))
        expect(doc.querySelector(selector)).toBeNull()
        expect(get(view.root, 'footer-site-map')).toBeDefined()
      } finally {
        try {
          await view?.unmount()
        } finally {
          pageView.dispose()
        }
      }
    })
  })
}

/**
 * Register the footer's copyright and About window behavior.
 *
 * @param sdk The native SDK under test.
 * @param runner The local test functions.
 * @param mount The native shell mount adapter.
 */
export function registerLayoutCopyrightCases(
  sdk: string,
  runner: Pick<LayoutFooterRunner, 'describe' | 'it' | 'expect'>,
  mount: MountLayoutChrome,
): void {
  const { describe, it, expect } = runner

  describe(`HilosLayout page copyright on ${sdk}`, () => {
    it('F06 discloses current page copyright and closes About on removal, navigation and maintenance', async () => {
      const copyright: HilosPageCopyright = {
        holder: 'Project',
        notice: 'date',
        createdOn: '2019-03-14',
        modifiedOn: '2026-07-28',
      }
      const pageCopyright = createSignal<HilosPageCopyright | null>(null)
      const source = layoutChromeFeed()
      const { router, route } = layoutChromeRouter()
      const reader = bindReader()
      bindPageCopyright(pageCopyright)
      let view: LayoutChromeView | undefined
      try {
        reader.region({ date: 'DD.MM.YYYY' })
        view = await mount({ connection: source.connection, router })
        const { root } = view
        const doc = root.ownerDocument
        const findMark = () =>
          root.querySelector('[data-id="footer-copyright"]')
        const findAbout = () =>
          doc.querySelector('[data-id="page-about-window"]')
        expect(findMark()).toBeNull()
        expect(findAbout()).toBeNull()

        await view.flush(() => pageCopyright.set(copyright))
        const trigger = findMark()
        if (!(trigger instanceof HTMLButtonElement)) {
          throw new Error('Missing the copyright button')
        }
        expect(trigger.type).toBe('button')
        expect(trigger.getAttribute('aria-haspopup')).toBe('dialog')
        const mark = '© 14.03.2019–28.07.2026 Project'
        expect(trigger.getAttribute('aria-label')).toBe(mark)
        expect(trigger.textContent).toContain(mark)
        await view.flush(() => trigger.click())

        const about = findAbout()
        if (about === null)
          throw new Error('Missing the About this page window')
        const dialog = about.closest('[role="dialog"]')
        expect(dialog?.getAttribute('aria-label')).toBe('About this page')
        const value = (id: string) =>
          about
            .querySelector(`[data-id="page-about-${id}"]`)
            ?.textContent?.trim()
        expect(value('created')).toBe('14.03.2019')
        expect(value('modified')).toBe('28.07.2026')
        expect(value('holder')).toBe('Project')

        await view.flush(() => reader.region({ date: 'MM/DD/YYYY' }))
        expect(trigger.getAttribute('aria-label')).toBe(
          '© 03/14/2019–07/28/2026 Project',
        )
        expect(value('created')).toBe('03/14/2019')
        expect(value('modified')).toBe('07/28/2026')
        await view.flush(() =>
          pageCopyright.set({ ...copyright, modifiedOn: '2026-08-01' }),
        )
        expect(findAbout()).toBe(about)
        expect(value('modified')).toBe('08/01/2026')

        await view.flush(() => pageCopyright.set(null))
        expect(findMark()).toBeNull()
        expect(findAbout()).toBeNull()
        const privacy = getByRole(root, 'link', { name: 'Privacy' })
        privacy.focus()
        await view.flush(() => pageCopyright.set(copyright))
        const restoredTrigger = getByRole(root, 'button', {
          name: '© 03/14/2019–07/28/2026 Project',
        })
        expect(findAbout()).toBeNull()
        expect(doc.activeElement).toBe(privacy)

        await view.flush(() => restoredTrigger.click())
        expect(findAbout()).not.toBeNull()
        await view.flush(() =>
          route.set({ page: HilosPages.PRIVACY, params: {}, admin: false }),
        )
        expect(findAbout()).toBeNull()
        await view.flush(() => restoredTrigger.click())
        expect(findAbout()).not.toBeNull()
        await view.flush(() => source.protectedMode(FROZEN))
        expect(findMark()).toBeNull()
        expect(findAbout()).toBeNull()
        await view.flush(() => source.protectedMode(PROTECTED_MODE_INACTIVE))
        expect(findMark()).not.toBeNull()
        expect(findAbout()).toBeNull()
      } finally {
        try {
          await view?.unmount()
        } finally {
          unbindPageCopyright(pageCopyright)
          reader.region(null)
          reader.release()
        }
      }
    })

    it('F06 closes About and disables the copyright button until the connection recovers', async () => {
      const holder =
        'The International Consortium for Public Copyright Research'
      const pageCopyright = createSignal<HilosPageCopyright | null>({
        holder,
        notice: 'none',
        createdOn: '2019-03-14',
        modifiedOn: '2026-07-28',
      })
      const source = layoutChromeFeed()
      const { router } = layoutChromeRouter()
      bindPageCopyright(pageCopyright)
      let view: LayoutChromeView | undefined
      try {
        view = await mount({ connection: source.connection, router })
        const { root } = view
        const doc = root.ownerDocument
        const trigger = getByRole(root, 'button', { name: `© ${holder}` })
        const findDialog = () =>
          queryByRole(doc.body, 'dialog', { name: 'About this page' })

        await view.flush(() => trigger.click())
        expect(
          findDialog()
            ?.querySelector('[data-id="page-about-holder"]')
            ?.textContent?.trim(),
        ).toBe(holder)

        await view.flush(() => source.state('reconnecting'))
        expect(findDialog()).toBeNull()
        expect(trigger.matches(':disabled')).toBe(true)
        expect(trigger.getAttribute('aria-describedby')).toBe(
          HILOS_CONNECTION_STATUS_TEXT_ID,
        )
        expect(
          doc.getElementById(HILOS_CONNECTION_STATUS_TEXT_ID),
        ).not.toBeNull()
        await view.flush(() => trigger.click())
        expect(findDialog()).toBeNull()

        await view.flush(() => source.state('connected'))
        expect(trigger.matches(':disabled')).toBe(false)
        expect(trigger.hasAttribute('aria-describedby')).toBe(false)
        expect(findDialog()).toBeNull()
        await view.flush(() => trigger.click())
        expect(findDialog()).not.toBeNull()
      } finally {
        try {
          await view?.unmount()
        } finally {
          unbindPageCopyright(pageCopyright)
        }
      }
    })
  })
}
