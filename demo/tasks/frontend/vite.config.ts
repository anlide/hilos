import react from '@vitejs/plugin-react'
import { initialBundleBudget } from '@hilos/core/build/initial-bundle-budget'
import { defineConfig, loadEnv, type Plugin } from 'vite'
import { appRouteCheck } from '../../../framework/frontend/scripts/app-route-check.mjs'

// Stamp the frontend build timestamp into the dist output. The daemon reads
// dist/build-timestamp.txt at startup and ships it in the handshake welcome
// frame, and the frontend forces a refresh when a reconnect reports a newer
// build (docs/agents/frontend/build-and-docker.md). Build-only: the dev server
// leaves HILOS_BUILD_TIMESTAMP at its 'dev' default. The file is emitted through
// Rollup so this config needs no node: imports (and thus no @types/node).
function buildTimestampPlugin(): Plugin {
  return {
    name: 'hilos-build-timestamp',
    apply: 'build',
    generateBundle() {
      this.emitFile({
        type: 'asset',
        fileName: 'build-timestamp.txt',
        source: new Date().toISOString(),
      })
    },
  }
}

// Dev/build config for the tasks demo — the end project that consumes
// @hilos/react and doubles as the React conformance demo
// (docs/agents/frontend/multiframework-core.md). The dev server listens on
// every interface so the host browser reaches it through the container's port
// mapping. HMR runs on native filesystem events: the project lives on the WSL2
// filesystem, so inotify works and no polling is needed (see
// docs/agents/frontend/build-and-docker.md).
export default defineConfig(({ mode, command, isSsrBuild }) => {
  // VITE_DISABLE_HMR is set by docker-compose.preview.yml to turn HMR off under
  // the TLS preview proxy; normal localhost dev leaves it unset.
  const env = loadEnv(mode, '.', 'VITE_')

  return {
    plugins: [
      react(),
      buildTimestampPlugin(),
      command === 'build' &&
        !isSsrBuild &&
        appRouteCheck('src/pages/routes.ts'),
      command === 'build' &&
        !isSsrBuild &&
        initialBundleBudget({
          warningBytes: 4000000,
          errorBytes: 5000000,
          projectSources: {
            routes: 'src/pages/routes.ts',
            views: 'src/App.tsx',
          },
        }),
    ],
    resolve: {
      // The @hilos/react file: dependency carries its own react copy (a
      // devDependency for the adapter unit tests), reachable through the
      // symlink's real path. Dedupe forces every react import — including the
      // SDK's — onto this app's single copy; with two copies the SDK hooks
      // would run against a second React with a null dispatcher.
      dedupe: ['react', 'react-dom'],
    },
    server: {
      host: true,
      port: 5173,
      strictPort: true,
      // Allow the in-tailnet preview names (tasks.hilos, ws.tasks.hilos, ...) so the
      // Caddy reverse proxy can reach the dev server by hostname without Vite's
      // host-check rejecting it. Harmless for normal localhost dev.
      allowedHosts: ['.hilos'],
      // HMR's own WebSocket can't traverse the TLS preview proxy cleanly and is
      // pointless there (the preview shows finished work, not live edits), so the
      // preview sets VITE_DISABLE_HMR to turn it off. Undefined keeps the normal
      // localhost-dev default.
      hmr: env.VITE_DISABLE_HMR ? false : undefined,
      proxy: {
        // Public Status JSON comes from the shared-volume nginx gateway.
        '/status-data': {
          target: env.VITE_FILES_TARGET || 'http://tasks-files-local',
        },
        '/_hilos/data-export': {
          target:
            env.VITE_DATA_EXPORT_TARGET || 'http://tasks-daemon-local:8090',
        },
        // The WebAuthn related origins document, answered by the daemon.
        '/.well-known/webauthn': {
          target:
            env.VITE_DATA_EXPORT_TARGET || 'http://tasks-daemon-local:8090',
        },
        // Same-origin download: keep page and legal acceptances export on one
        // origin; in test/prod nginx does the same.
        '/_hilos/legal-acceptances-export': {
          target:
            env.VITE_DATA_EXPORT_TARGET || 'http://tasks-daemon-local:8090',
        },
        '/_hilos/file': {
          target: env.VITE_FILES_TARGET || 'http://tasks-files-local',
        },
        '/ws': {
          target: env.VITE_WS_TARGET || 'http://tasks-daemon-local:8092',
          ws: true,
        },
      },
      fs: {
        // Serve the SDK's bundled assets in dev. @hilos/react is a file:
        // dependency symlinked from framework/frontend, whose node_modules (the
        // Bootstrap-Icons font lives there) sits outside this app's root — so the
        // monorepo root must be in Vite's serving allow list. The path is
        // relative to this config's directory (the app root); the production
        // build inlines the font, so this is a dev-only concern.
        allow: ['../../..'],
      },
    },
  }
})
