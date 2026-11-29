// The SSG route table Angular's native prerenderer walks. Each key in
// HILOS_PRERENDER_PAGES produces a static <route>/index.html the nginx hybrid
// config serves (docs/agents/frontend/build-and-docker.md). The authed, real-time
// area is never prerendered, so no other route is listed and no server/CSR
// fallback is declared. The matching @angular/router config lives in main.server.ts.
import { RenderMode, type ServerRoute } from '@angular/ssr'
import { HILOS_PAGE_ROUTES, HILOS_PRERENDER_PAGES } from '@hilos/core/base'

export const serverRoutes: ServerRoute[] = HILOS_PRERENDER_PAGES.flatMap(
  (page) => {
    const route = HILOS_PAGE_ROUTES[page]
    return route === undefined
      ? []
      : [{ path: route.replace(/^\//, ''), renderMode: RenderMode.Prerender }]
  },
)
