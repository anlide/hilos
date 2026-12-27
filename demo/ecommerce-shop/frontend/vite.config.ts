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

// Dev/build config for the ecommerce-shop demo — an end project that consumes
// @hilos/react. The dev server listens on every interface so the host browser
// reaches it through the container's port mapping. HMR runs on native
// filesystem events (see docs/agents/frontend/build-and-docker.md).
export default defineConfig(({ mode, command, isSsrBuild }) => {
  // The proxy targets default to the local daemon service by its compose name;
  // VITE_WS_TARGET / VITE_DATA_EXPORT_TARGET override them. Test and prod use
  // nginx, so both proxies are dev-only.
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
      // Allow the in-tailnet names (ecommerce-shop.hilos, ...) so a reverse proxy
      // can reach the dev server by hostname without Vite's host-check rejecting
      // it. Harmless for normal localhost dev.
      allowedHosts: ['.hilos'],
      proxy: {
        // Public Status JSON comes from the shared-volume nginx gateway.
        '/status-data': {
          target: 'http://ecommerce-shop-files-local',
        },
        // A published file: the same gateway asks the files library, then streams it via X-Accel.
        '/_hilos/file': {
          target: 'http://ecommerce-shop-files-local',
        },
        '/_hilos/data-export': {
          target:
            env.VITE_DATA_EXPORT_TARGET ||
            'http://ecommerce-shop-daemon-local:8090',
        },
        '^/mcp(?:[?]|$)': {
          target:
            env.VITE_DATA_EXPORT_TARGET ||
            'http://ecommerce-shop-daemon-local:8090',
        },
        // The WebAuthn related origins document, answered by the daemon.
        '/.well-known/webauthn': {
          target:
            env.VITE_DATA_EXPORT_TARGET ||
            'http://ecommerce-shop-daemon-local:8090',
        },
        // Same-origin WebSocket: serving the page and the socket from the same
        // origin lets the session cookie (SameSite=Strict) and rotation ticket
        // ride the connection without cross-site issues; in test/prod nginx does the same.
        '/ws': {
          target:
            env.VITE_WS_TARGET || 'http://ecommerce-shop-daemon-local:8092',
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
