import process from 'node:process'

import {
  HILOS_PAGE_ROUTES,
  HILOS_PRERENDER_PAGES,
  HilosPages,
  resolvePageTitle,
} from '@hilos/core/base'
import { resolveSiteOrigin } from '@hilos/prerender'
import { Window } from 'happy-dom'
import { createSSRApp, h, type Component } from 'vue'
import { renderToString } from 'vue/server-renderer'

import {
  PAGE_DEMOS,
  PAGE_FACTORY,
  PAGE_FACTORY_CHECKS,
  PAGE_FACTORY_DARK,
  PAGE_FACTORY_PIPELINE,
  PAGE_HISTORY,
  PAGE_MAIN,
  PAGE_VIDEO,
} from '../src/pages/keys.js'
import { appName, pageTitles } from '../src/pages/pageTitles.js'
import { router } from '../src/pages/routes.js'
import About from '../src/views/About/About.vue'
import Contacts from '../src/views/Contacts/Contacts.vue'
import Demos from '../src/views/Demos/Demos.vue'
import Checks from '../src/views/Factory/Checks.vue'
import Dark from '../src/views/Factory/Dark.vue'
import Factory from '../src/views/Factory/Factory.vue'
import Pipeline from '../src/views/Factory/Pipeline.vue'
import History from '../src/views/History/History.vue'
import License from '../src/views/License/License.vue'
import Main from '../src/views/Main/Main.vue'
import Privacy from '../src/views/Privacy/Privacy.vue'
import Terms from '../src/views/Terms/Terms.vue'
import Video from '../src/views/Video/Video.vue'

const publicPages: Record<string, Component> = {
  [HilosPages.ABOUT]: About,
  [HilosPages.TERMS]: Terms,
  [HilosPages.PRIVACY]: Privacy,
  [HilosPages.LICENSE]: License,
}

/**
 * Framework pages the site prerenders through its own wrapper: their Site map
 * entry carries no prerender flag, so the loop over HILOS_PRERENDER_PAGES never
 * reaches them. /contacts is written as its frame before any data arrives.
 */
const siteRenderedFrameworkPages: Record<string, Component> = {
  [HilosPages.PUBLIC_CONTACTS]: Contacts,
}

/** The site's own static pages, prerendered alongside the framework pages. */
const projectPages: Record<string, Component> = {
  [PAGE_HISTORY]: History,
  [PAGE_FACTORY]: Factory,
  [PAGE_FACTORY_PIPELINE]: Pipeline,
  [PAGE_FACTORY_CHECKS]: Checks,
  [PAGE_FACTORY_DARK]: Dark,
  [PAGE_DEMOS]: Demos,
  [PAGE_VIDEO]: Video,
}

/** Resolve the build-time origin used by search-engine metadata. */
export function siteOrigin(
  env: Record<string, string | undefined> = process.env,
): string {
  return resolveSiteOrigin(env)
}

/** Escape text used in HTML attributes and XML URLs. */
function escapeAttribute(value: string): string {
  return value
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#39;')
}

/** Read the paragraph directly below the heading row in the rendered page head. */
async function readPageSubtitle(body: string): Promise<string> {
  const window = new Window({ settings: { enableJavaScriptEvaluation: false } })
  try {
    const fragment = window.document.createElement('template')
    fragment.innerHTML = body
    const heading = fragment.content.querySelector(
      '[data-id="hilos-page-head-block"] h1[data-id="hilos-page-head-title"]',
    )
    const subtitle = heading?.parentElement?.nextElementSibling
    if (subtitle?.localName === 'p') {
      return subtitle.textContent.replace(/\s+/g, ' ').trim()
    }
    return ''
  } finally {
    await window.happyDOM.close()
  }
}

/** Render one static page into the template with its search and preview metadata. */
async function renderStaticPage(
  template: string,
  page: string,
  component: Component,
  origin: string,
  route: string,
  descriptionOverride?: string,
): Promise<string> {
  const body = await renderToString(
    createSSRApp({ render: () => h(component) }),
  )
  const title = escapeAttribute(
    resolvePageTitle(page, pageTitles, appName, undefined, true),
  )
  const description = escapeAttribute(
    descriptionOverride ?? (await readPageSubtitle(body)),
  )
  const canonical = escapeAttribute(origin + route)
  const metadata = [
    description && `<meta name="description" content="${description}">`,
    '<meta property="og:type" content="website">',
    '<meta property="og:site_name" content="Hilos">',
    `<meta property="og:title" content="${title}">`,
    description && `<meta property="og:description" content="${description}">`,
    `<meta property="og:url" content="${canonical}">`,
    `<meta property="og:image" content="${escapeAttribute(origin + '/hilos-preview-512.png')}">`,
    '<meta property="og:image:type" content="image/png">',
    '<meta property="og:image:width" content="512">',
    '<meta property="og:image:height" content="512">',
    '<meta property="og:image:alt" content="Hilos logo: a blue circle with a yellow lightning bolt">',
    '<meta name="twitter:card" content="summary">',
    `<link rel="canonical" href="${canonical}">`,
  ]
    .filter(Boolean)
    .join('\n')
  return template
    .replace('<div id="app"></div>', () => `<div id="app">${body}</div>`)
    .replace(/<title>[^<]*<\/title>/, () => `<title>${title}</title>`)
    .replace('</head>', () => `${metadata}\n</head>`)
}

/** Render the site's public files without browser globals or filesystem I/O. */
export async function renderSite(
  template: string,
  origin: string,
): Promise<Record<string, string>> {
  const files: Record<string, string> = {}
  const prerenderedRoutes: string[] = []

  for (const page of HILOS_PRERENDER_PAGES) {
    const route = HILOS_PAGE_ROUTES[page]
    const component = publicPages[page]
    if (route === undefined || component === undefined) {
      continue
    }

    files[`${route.replace(/^\//, '')}.html`] = await renderStaticPage(
      template,
      page,
      component,
      origin,
      route,
    )
    prerenderedRoutes.push(route)
  }

  for (const [page, component] of Object.entries({
    ...siteRenderedFrameworkPages,
    ...projectPages,
  })) {
    const route = router.path(page)
    if (route === undefined) {
      continue
    }

    files[`${route.replace(/^\//, '')}.html`] = await renderStaticPage(
      template,
      page,
      component,
      origin,
      route,
    )
    prerenderedRoutes.push(route)
  }

  const homeRoute = '/'
  files['home.html'] = await renderStaticPage(
    template,
    PAGE_MAIN,
    Main,
    origin,
    homeRoute,
    'Hilos is a real-time PHP framework, built by an AI software factory. When something changes, every open screen that shows it is updated without a reload.',
  )
  files['robots.txt'] =
    `User-agent: *\nAllow: /\nSitemap: ${origin}/sitemap.xml\n`

  const urls = [homeRoute, ...prerenderedRoutes]
    .map((path) => `  <url><loc>${escapeAttribute(origin + path)}</loc></url>`)
    .join('\n')
  files['sitemap.xml'] =
    `<?xml version="1.0" encoding="UTF-8"?>\n` +
    `<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n` +
    `${urls}\n</urlset>\n`
  return files
}
