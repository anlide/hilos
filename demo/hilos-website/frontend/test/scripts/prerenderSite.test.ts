// @vitest-environment node
import { HilosStaticPage } from '@hilos/vue/base'
import { Window } from 'happy-dom'
import { describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'

import originsFixture from '../../../../../framework/tests/Fixtures/installation-origins.json'
import { renderSite, siteOrigin } from '../../scripts/prerenderSite.js'

const TEMPLATE =
  '<!doctype html><html><head><title>Shell</title></head><body><div id="app"></div></body></html>'
const HOME_DESCRIPTION =
  'Hilos is a real-time PHP framework, built by an AI software factory. When something changes, every open screen that shows it is updated without a reload.'
const PUBLIC_FILES = {
  '/': 'home.html',
  '/about': 'about.html',
  '/terms': 'terms.html',
  '/privacy': 'privacy.html',
  '/license': 'license.html',
  '/history': 'history.html',
  '/factory': 'factory.html',
  '/factory/pipeline': 'factory/pipeline.html',
  '/factory/checks': 'factory/checks.html',
  '/factory/dark': 'factory/dark.html',
  '/demos': 'demos.html',
  '/video': 'video.html',
  '/contacts': 'contacts.html',
}

function normalizeText(text: string | null | undefined): string {
  return text?.replace(/\s+/g, ' ').trim() ?? ''
}

function expectPreviewMetadata(
  document: Window['document'],
  origin: string,
  route: string,
  description: string,
): void {
  const { head, title } = document
  const url = origin + route
  expect(head.querySelectorAll('title'), url).toHaveLength(1)
  expect(title, url).toBeTruthy()
  expect(
    [...head.querySelectorAll('link[rel="canonical"]')].map((link) =>
      link.getAttribute('href'),
    ),
    url,
  ).toEqual([url])

  const descriptions = description ? [description] : []
  for (const [selector, contents] of Object.entries({
    '[name="description"]': descriptions,
    '[property="og:description"]': descriptions,
    '[property="og:url"]': [url],
    '[property="og:title"]': [title],
    '[property="og:type"]': ['website'],
    '[property="og:site_name"]': ['Hilos'],
    '[property="og:image"]': [`${origin}/hilos-preview-512.png`],
    '[property="og:image:type"]': ['image/png'],
    '[property="og:image:width"]': ['512'],
    '[property="og:image:height"]': ['512'],
    '[property="og:image:alt"]': [
      'Hilos logo: a blue circle with a yellow lightning bolt',
    ],
    '[name="twitter:card"]': ['summary'],
  })) {
    expect(
      [...head.querySelectorAll(`meta${selector}`)].map((meta) =>
        meta.getAttribute('content'),
      ),
      `${url} meta${selector}`,
    ).toEqual(contents)
  }
}

describe('siteOrigin', () => {
  it.each(originsFixture.valid)(
    'accepts: $name',
    ({ appEnv, input, primaryOrigin }) => {
      expect(
        siteOrigin({ HILOS_ORIGINS: input, APP_ENV: appEnv ?? undefined }),
      ).toBe(primaryOrigin)
    },
  )

  it.each(originsFixture.invalid)('refuses: $name', ({ appEnv, input }) => {
    expect(() =>
      siteOrigin({ HILOS_ORIGINS: input, APP_ENV: appEnv ?? undefined }),
    ).toThrow("'HILOS_ORIGINS'")
  })

  it('takes the address from HILOS_ORIGINS alone', () => {
    const HILOS_SITE_ORIGIN = 'https://preview.example'
    expect(
      siteOrigin({
        HILOS_ORIGINS: 'https://hilos-dev.org',
        HILOS_SITE_ORIGIN,
      }),
    ).toBe('https://hilos-dev.org')
    expect(() => siteOrigin({ HILOS_SITE_ORIGIN })).toThrow("'HILOS_ORIGINS'")
    expect(() => siteOrigin({ HILOS_ORIGINS: '', HILOS_SITE_ORIGIN })).toThrow(
      "'HILOS_ORIGINS'",
    )
  })
})

describe('renderSite', () => {
  it('renders the home content and search metadata without browser globals', async () => {
    const files = await renderSite(TEMPLATE, 'https://hilos-dev.org')
    const window = new Window()
    window.document.write(files['home.html'])
    const document = window.document

    expect(document.querySelectorAll('#app h1')).toHaveLength(1)
    expect(normalizeText(document.querySelector('#app h1')?.textContent)).toBe(
      'Hilos',
    )
    expect(
      [...document.querySelectorAll('#app header > p')].map((paragraph) =>
        normalizeText(paragraph.textContent),
      ),
    ).toEqual([
      'A real-time PHP framework, built by an AI software factory.',
      'Hilos keeps a PHP application running as a daemon: workers do its work, and agents look after the people, data and live pages it is made of. When something changes, every open screen that shows it is updated without a reload. In the browser, an SDK brings the same model to Vue, React and Angular.',
      'Since July 2026 Hilos has been built by an AI software factory: one person sets the goals and accepts the result; agents write, review and test the code. Software Factory is the only supported way to build with Hilos. Manual development and standalone AI coding workflows are unsupported.',
    ])
    expect(
      [...document.querySelectorAll('#app header + ul > li a')].map((link) => [
        normalizeText(link.textContent),
        link.getAttribute('href'),
      ]),
    ).toEqual([
      ['The factory', '/factory'],
      ['Demos', '/demos'],
      ['Video', '/video'],
      ['History', '/history'],
    ])
    expect(document.querySelectorAll('#app section')).toHaveLength(0)
    expect(
      [...document.querySelectorAll('#app a[href="/contacts"]')].map((link) => [
        normalizeText(link.textContent),
        normalizeText(link.parentElement?.textContent),
      ]),
    ).toEqual([['Contacts', 'To write to the author, see Contacts.']])
    expect(document.querySelectorAll('#app article')).toHaveLength(0)
    expect(document.title).toBe('Real-time PHP framework · Hilos')
    expectPreviewMetadata(
      document,
      'https://hilos-dev.org',
      '/',
      HOME_DESCRIPTION,
    )
    expect(files['robots.txt']).toBe(
      'User-agent: *\nAllow: /\nSitemap: https://hilos-dev.org/sitemap.xml\n',
    )
    expect(files['sitemap.xml'].match(/<loc>[^<]+<\/loc>/g)?.sort()).toEqual([
      '<loc>https://hilos-dev.org/</loc>',
      '<loc>https://hilos-dev.org/about</loc>',
      '<loc>https://hilos-dev.org/contacts</loc>',
      '<loc>https://hilos-dev.org/demos</loc>',
      '<loc>https://hilos-dev.org/factory/checks</loc>',
      '<loc>https://hilos-dev.org/factory/dark</loc>',
      '<loc>https://hilos-dev.org/factory/pipeline</loc>',
      '<loc>https://hilos-dev.org/factory</loc>',
      '<loc>https://hilos-dev.org/history</loc>',
      '<loc>https://hilos-dev.org/license</loc>',
      '<loc>https://hilos-dev.org/privacy</loc>',
      '<loc>https://hilos-dev.org/terms</loc>',
      '<loc>https://hilos-dev.org/video</loc>',
    ])
    for (const filename of Object.values(PUBLIC_FILES)) {
      expect(files[filename]).toContain('<div id="app"><')
    }
    expect(files['index.html']).toBeUndefined()
    expect(document.querySelector('#app video')).toBeNull()
    await window.happyDOM.close()
  })

  it('renders unique page descriptions and sitemap URLs in every public head', async () => {
    const origin = siteOrigin({ HILOS_ORIGINS: 'https://preview.example' })
    const files = await renderSite(TEMPLATE, origin)
    const canonicalUrls = new Set<string | null | undefined>()
    const descriptions = new Set<string | null | undefined>()
    const window = new Window()
    try {
      for (const [route, filename] of Object.entries(PUBLIC_FILES)) {
        const document = new window.DOMParser().parseFromString(
          files[filename],
          'text/html',
        )
        const subtitle = document.querySelector(
          '#app [data-id="hilos-page-head-block"] p',
        )
        const description =
          route === '/'
            ? HOME_DESCRIPTION
            : normalizeText(subtitle?.textContent)
        // The Contacts page has no line under its heading, so both
        // description tags are left out of its head.
        if (route === '/contacts') {
          expect(description, route).toBe('')
        } else {
          expect(description, route).toBeTruthy()
        }
        if (route === '/factory/dark') {
          expect(description).toBe(
            "A dark factory runs with nobody on the floor. Hilos's factory keeps a person in the loop, on purpose.",
          )
        }
        expectPreviewMetadata(document, origin, route, description)
        canonicalUrls.add(
          document.head
            .querySelector('link[rel="canonical"]')
            ?.getAttribute('href'),
        )
        if (description) {
          descriptions.add(
            document.head
              .querySelector('meta[name="description"]')
              ?.getAttribute('content'),
          )
        }
      }
    } finally {
      await window.happyDOM.close()
    }
    expect(canonicalUrls.size).toBe(Object.keys(PUBLIC_FILES).length)
    expect(descriptions.size).toBe(Object.keys(PUBLIC_FILES).length - 1)
    expect(files['sitemap.xml'].match(/<loc>[^<]+<\/loc>/g)?.sort()).toEqual(
      [...canonicalUrls].map((url) => `<loc>${url}</loc>`).sort(),
    )
  })

  it('writes the first address of the list into every public file', async () => {
    const app = 'https://app.example.org:8443'
    const www = 'https://www.example.org'
    const appFirst = await renderSite(
      TEMPLATE,
      siteOrigin({ HILOS_ORIGINS: `${app},${www}` }),
    )
    const wwwFirst = await renderSite(
      TEMPLATE,
      siteOrigin({ HILOS_ORIGINS: `${www},${app}` }),
    )

    expect(Object.keys(appFirst).sort()).toEqual(
      [...Object.values(PUBLIC_FILES), 'robots.txt', 'sitemap.xml'].sort(),
    )
    expect(Object.keys(wwwFirst)).toEqual(Object.keys(appFirst))
    for (const [filename, content] of Object.entries(appFirst)) {
      expect(content, filename).toContain(app)
      expect(content, filename).not.toContain(www)
      // The order of the list changes the address and nothing else.
      expect(wwwFirst[filename], filename).toBe(content.replaceAll(app, www))
    }
  })

  it.each([
    { subtitle: undefined, description: '' },
    { subtitle: ' \n\t ', description: '' },
    { subtitle: '  Design &\n  "review"  ', description: 'Design & "review"' },
  ])(
    'uses the heading subtitle ($subtitle) as the only description source',
    async ({ subtitle, description }) => {
      vi.resetModules()
      vi.doMock(import('../../src/views/History/History.vue'), () => ({
        default: defineComponent({
          render: () =>
            h(HilosStaticPage, { title: 'History', subtitle }, () =>
              h('p', { 'data-id': 'body-copy' }, 'Text in the page body.'),
            ),
        }),
      }))

      const window = new Window()
      try {
        const { renderSite } = await import('../../scripts/prerenderSite.js')
        const origin = 'https://preview.example'
        const files = await renderSite(TEMPLATE, origin)
        window.document.write(files['history.html'])
        expect(
          window.document.querySelector('#app [data-id="body-copy"]')
            ?.textContent,
        ).toBe('Text in the page body.')
        expectPreviewMetadata(window.document, origin, '/history', description)
      } finally {
        vi.doUnmock(import('../../src/views/History/History.vue'))
        await window.happyDOM.close()
      }
    },
  )

  it('renders the history text without browser globals', async () => {
    const files = await renderSite(TEMPLATE, 'https://hilos-dev.org')
    const window = new Window()
    window.document.write(files['history.html'])
    const document = window.document

    expect(document.title).toBe('History · Hilos')
    expect(document.querySelector('#app h1')?.textContent?.trim()).toBe(
      'History',
    )
    expect(document.querySelectorAll('#app h2')).toHaveLength(7)
    expect(document.querySelector('#app blockquote')).not.toBeNull()
    await window.happyDOM.close()
  })

  it('renders the about text and links without browser globals', async () => {
    const files = await renderSite(TEMPLATE, 'https://hilos-dev.org')
    const window = new Window()
    window.document.write(files['about.html'])
    const document = window.document

    const lead = document.querySelector('#app p.lead')
    const site = lead?.nextElementSibling
    const navigation = site?.nextElementSibling

    expect(lead?.textContent?.replace(/\s+/g, ' ').trim()).toContain(
      'This is the official website of Hilos',
    )
    expect(site?.textContent?.replace(/\s+/g, ' ').trim()).toBe(
      "The site is itself an application on Hilos, built from the same SDK as the framework's demos and by the same factory that builds the framework.",
    )
    expect(navigation?.textContent?.replace(/\s+/g, ' ').trim()).toBe(
      'On it: what Hilos is, how the factory works, the demos, a video and the history of the project since 2009.',
    )
    expect(
      Array.from(navigation?.querySelectorAll('a') ?? [], (link) =>
        link.getAttribute('href'),
      ),
    ).toEqual(['/factory', '/demos', '/video', '/history'])
    await window.happyDOM.close()
  })

  it('renders the demo catalog without browser globals', async () => {
    const files = await renderSite(TEMPLATE, 'https://hilos-dev.org')
    const window = new Window()
    window.document.write(files['demos.html'])
    const document = window.document

    expect(document.title).toBe('Demos · Hilos')
    expect(document.querySelector('#app h1')?.textContent?.trim()).toBe('Demos')
    const names = [...document.querySelectorAll('#app article h3')].map(
      (heading) => heading.textContent?.trim(),
    )
    expect(names.sort()).toEqual([
      'BTC tracker',
      'Chat',
      'Concert tickets',
      'E-commerce shop',
      'File gallery manager',
      'Online testing',
      'PMD',
      'Polls',
      'Preferans',
      'Roblox game server',
      'Solar system model',
      'Tasks',
    ])
    await window.happyDOM.close()
  })

  it('renders the video page without browser globals', async () => {
    const files = await renderSite(TEMPLATE, 'https://hilos-dev.org')
    const window = new Window()
    window.document.write(files['video.html'])
    const document = window.document

    expect(document.title).toBe('Video · Hilos')
    expect(document.querySelector('#app h1')?.textContent?.trim()).toBe('Video')
    expect(document.querySelector('#app video')?.getAttribute('src')).toBe(
      '/media/hilos.mp4',
    )
    await window.happyDOM.close()
  })

  it('renders the contacts frame without data or browser globals', async () => {
    const files = await renderSite(TEMPLATE, 'https://hilos-dev.org')
    const window = new Window()
    window.document.write(files['contacts.html'])
    const document = window.document

    expect(document.title).toBe('Contacts · Hilos')
    expect(document.querySelector('#app h1')?.textContent?.trim()).toBe(
      'Contacts',
    )
    await window.happyDOM.close()
  })

  it('titles the tab of each factory page', async () => {
    const files = await renderSite(TEMPLATE, 'https://hilos-dev.org')
    for (const [filename, title] of Object.entries({
      'factory.html': 'The factory · Hilos',
      'factory/pipeline.html': 'How a task travels · Hilos',
      'factory/checks.html': 'Checks and acceptance · Hilos',
      'factory/dark.html': 'Dark factory · Hilos',
    })) {
      const window = new Window()
      window.document.write(files[filename])

      expect(window.document.title).toBe(title)
      await window.happyDOM.close()
    }
  })

  it('escapes the origin in HTML attributes and XML URLs', async () => {
    const files = await renderSite(TEMPLATE, `https://example.test/?a="<&'`)
    expect(files['home.html']).toContain(
      'href="https://example.test/?a=&quot;&lt;&amp;&#39;/"',
    )
    expect(files['home.html']).toContain(
      'content="https://example.test/?a=&quot;&lt;&amp;&#39;/hilos-preview-512.png"',
    )
    expect(files['sitemap.xml']).toContain(
      '<loc>https://example.test/?a=&quot;&lt;&amp;&#39;/</loc>',
    )
  })
})
