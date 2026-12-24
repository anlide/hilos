// The test-only entry of @hilos/core: what a test of a page needs to stand in for
// the server. It is outside the browser graph — no runtime entry imports it — and
// depends on no test runner and no view framework.

export {
  createTableWindowServer,
  type TableWindowFrame,
  type TableWindowRefusedFrame,
  type TableWindowRequest,
  type TableWindowSection,
  type TableWindowServer,
  type TableWindowServerConnection,
  type TableWindowServerFrame,
  type TableWindowServerOptions,
  type TableWindowServerRow,
  type TableWindowServerSort,
  type TableWindowSource,
  type TableWindowState,
} from './tableWindowServer.js'
